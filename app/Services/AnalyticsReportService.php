<?php

namespace App\Services;

use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Models\NavigationSession;
use App\Models\RouteLog;
use App\Models\SearchLog;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Generates privacy-preserving, aggregated analytics across searches, routes,
 * accessibility usage, hourly kiosk demand, and QR session outcomes (CP-030).
 */
final class AnalyticsReportService
{
    /**
     * @param array{activity?: string|null, days?: string|int|null, map_version_id?: int|null} $filters
     * @return array<string, mixed>
     */
    public function generate(array $filters = []): array
    {
        $now = now();
        $activityRaw = (string) ($filters['activity'] ?? 'real');
        $activity = in_array($activityRaw, ['real', 'test', 'all'], true) ? $activityRaw : 'real';

        $daysRaw = (string) ($filters['days'] ?? 'all');
        $days = in_array($daysRaw, ['7', '30', '90', '365', 'all'], true) ? $daysRaw : 'all';
        $cutoff = $days !== 'all' ? $now->copy()->subDays((int) $days)->startOfDay() : null;

        $mapVersionId = isset($filters['map_version_id']) && (int) $filters['map_version_id'] > 0
            ? (int) $filters['map_version_id']
            : null;

        // Fetch date + version scoped logs (explicit column projection: zero token hashes, zero user/PII columns)
        $allSearchLogs = $this->scopeBase(
            SearchLog::query()->with([
                'matchedRoom:id,building_id,floor_id,name,room_number',
                'matchedRoom.building:id,code,name',
                'matchedRoom.floor:id,display_name',
            ]),
            $cutoff,
            $mapVersionId,
        )->get(['id', 'map_version_id', 'kiosk_id', 'query_text', 'matched_room_id', 'result_count', 'is_test', 'created_at']);

        $allRouteLogs = $this->scopeBase(
            RouteLog::query()->with([
                'originNode:id,building_id,floor_id,is_outdoor,label',
                'originNode.building:id,code,name',
                'originNode.floor:id,display_name',
                'destinationRoom:id,building_id,floor_id,name,room_number',
                'destinationRoom.building:id,code,name',
                'destinationRoom.floor:id,display_name',
            ]),
            $cutoff,
            $mapVersionId,
        )->get(['id', 'map_version_id', 'kiosk_id', 'origin_node_id', 'destination_room_id', 'destination_count', 'route_mode', 'route_found', 'qr_generated', 'is_test', 'created_at']);

        $allSessions = $this->scopeBase(
            NavigationSession::query(),
            $cutoff,
            $mapVersionId,
        )->get(['id', 'kiosk_id', 'map_version_id', 'route_mode', 'confirmed_steps_json', 'created_at', 'expires_at', 'ended_at', 'end_reason', 'is_test']);

        $overview = [
            'real' => $this->buildOverviewBucket($allSearchLogs, $allRouteLogs, $allSessions, false),
            'test' => $this->buildOverviewBucket($allSearchLogs, $allRouteLogs, $allSessions, true),
        ];

        $searchLogs = $this->filterByActivity($allSearchLogs, $activity);
        $routeLogs = $this->filterByActivity($allRouteLogs, $activity);
        $sessions = $this->filterByActivity($allSessions, $activity);

        $kioskData = $this->aggregateKioskUsageByHour($searchLogs, $routeLogs, $sessions, $mapVersionId);

        $versions = MapVersion::query()
            ->orderByDesc('version_number')
            ->get(['id', 'version_number', 'label', 'status'])
            ->map(fn (MapVersion $v): array => [
                'id' => (int) $v->id,
                'version_number' => (int) $v->version_number,
                'label' => $v->label,
                'status' => $v->status->value,
            ])
            ->values()
            ->all();

        return [
            'privacy' => [
                'aggregated_only' => true,
                'contains_personal_or_location_data' => false,
            ],
            'filters' => [
                'activity' => $activity,
                'days' => $days,
                'map_version_id' => $mapVersionId,
                'cutoff_at' => $cutoff?->toIso8601String(),
                'generated_at' => $now->toIso8601String(),
            ],
            'overview' => $overview,
            'popular_searches' => $this->aggregatePopularSearches($searchLogs),
            'failed_searches' => $this->aggregateFailedSearches($searchLogs),
            'popular_routes' => $this->aggregatePopularRoutes($routeLogs),
            'accessible_usage' => $this->aggregateAccessibleUsage($routeLogs, $sessions),
            'kiosk_usage_by_hour' => $kioskData['hours'],
            'kiosk_totals' => $kioskData['kiosk_totals'],
            'non_kiosk_portal_counts' => $kioskData['non_kiosk_portal_counts'],
            'qr_sessions_by_end_reason' => $this->aggregateQrSessionsByEndReason($sessions, $allSessions, $now),
            'versions' => $versions,
        ];
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     * @param Builder<TModel> $query
     * @return Builder<TModel>
     */
    private function scopeBase(Builder $query, ?Carbon $cutoff, ?int $mapVersionId): Builder
    {
        return $query
            ->when($cutoff !== null, fn (Builder $q) => $q->where('created_at', '>=', $cutoff))
            ->when($mapVersionId !== null, fn (Builder $q) => $q->where('map_version_id', $mapVersionId));
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     * @param Collection<int, TModel> $items
     * @return Collection<int, TModel>
     */
    private function filterByActivity(Collection $items, string $activity): Collection
    {
        if ($activity === 'all') {
            return $items->values();
        }

        $wantTest = $activity === 'test';

        return $items
            ->filter(fn ($row): bool => (bool) $row->is_test === $wantTest)
            ->values();
    }

    /**
     * @param Collection<int, SearchLog> $searches
     * @param Collection<int, RouteLog> $routes
     * @param Collection<int, NavigationSession> $sessions
     * @return array{searches: int, routes: int, qr_generated: int, qr_sessions: int}
     */
    private function buildOverviewBucket(Collection $searches, Collection $routes, Collection $sessions, bool $isTest): array
    {
        $filteredRoutes = $routes->filter(fn (RouteLog $r): bool => (bool) $r->is_test === $isTest);

        return [
            'searches' => $searches->filter(fn (SearchLog $s): bool => (bool) $s->is_test === $isTest)->count(),
            'routes' => $filteredRoutes->count(),
            'qr_generated' => $filteredRoutes->filter(fn (RouteLog $r): bool => (bool) $r->qr_generated)->count(),
            'qr_sessions' => $sessions->filter(fn (NavigationSession $n): bool => (bool) $n->is_test === $isTest)->count(),
        ];
    }

    /**
     * @param Collection<int, SearchLog> $searchLogs
     * @return list<array<string, mixed>>
     */
    private function aggregatePopularSearches(Collection $searchLogs): array
    {
        $groups = [];

        foreach ($searchLogs as $log) {
            $trimmed = trim((string) $log->query_text);
            if ((int) $log->result_count <= 0 || $trimmed === '') {
                continue;
            }

            $key = mb_strtolower($trimmed);
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'query_normalized' => $key,
                    'casings' => [],
                    'search_count' => 0,
                    'result_sum' => 0,
                    'kiosk_count' => 0,
                    'portal_count' => 0,
                    'matched_rooms' => [],
                    'last_at' => null,
                ];
            }

            $groups[$key]['casings'][$trimmed] = ($groups[$key]['casings'][$trimmed] ?? 0) + 1;
            $groups[$key]['search_count']++;
            $groups[$key]['result_sum'] += (int) $log->result_count;
            if ($log->kiosk_id !== null) {
                $groups[$key]['kiosk_count']++;
            } else {
                $groups[$key]['portal_count']++;
            }

            if ($log->matchedRoom) {
                $rId = (int) $log->matchedRoom->id;
                if (! isset($groups[$key]['matched_rooms'][$rId])) {
                    $room = $log->matchedRoom;
                    $groups[$key]['matched_rooms'][$rId] = [
                        'count' => 0,
                        'data' => [
                            'id' => $rId,
                            'name' => $room->name,
                            'room_number' => $room->room_number,
                            'building_code' => $room->building?->code ?? '',
                            'building_name' => $room->building?->name ?? 'Campus',
                            'floor_name' => $room->floor?->display_name ?? 'Campus Outdoors',
                        ],
                    ];
                }
                $groups[$key]['matched_rooms'][$rId]['count']++;
            }

            if ($log->created_at && ($groups[$key]['last_at'] === null || $log->created_at->gt($groups[$key]['last_at']))) {
                $groups[$key]['last_at'] = $log->created_at;
            }
        }

        $rows = [];
        foreach ($groups as $g) {
            arsort($g['casings']);
            $displayQuery = (string) array_key_first($g['casings']);

            $matchedRoom = null;
            if ($g['matched_rooms'] !== []) {
                usort($g['matched_rooms'], fn (array $a, array $b): int => $b['count'] <=> $a['count']);
                $matchedRoom = $g['matched_rooms'][0]['data'];
            }

            $rows[] = [
                'query_normalized' => $g['query_normalized'],
                'display_query' => $displayQuery,
                'search_count' => $g['search_count'],
                'avg_result_count' => round($g['result_sum'] / max(1, $g['search_count']), 1),
                'kiosk_count' => $g['kiosk_count'],
                'portal_count' => $g['portal_count'],
                'matched_room' => $matchedRoom,
                'last_searched_at' => $g['last_at']?->toIso8601String(),
            ];
        }

        usort($rows, function (array $a, array $b): int {
            if ($a['search_count'] !== $b['search_count']) {
                return $b['search_count'] <=> $a['search_count'];
            }
            $timeCmp = strcmp((string) ($b['last_searched_at'] ?? ''), (string) ($a['last_searched_at'] ?? ''));

            return $timeCmp !== 0 ? $timeCmp : strcmp($a['query_normalized'], $b['query_normalized']);
        });

        return array_slice($rows, 0, 25);
    }

    /**
     * @param Collection<int, SearchLog> $searchLogs
     * @return list<array<string, mixed>>
     */
    private function aggregateFailedSearches(Collection $searchLogs): array
    {
        $groups = [];
        $totalFailed = 0;

        foreach ($searchLogs as $log) {
            $trimmed = trim((string) $log->query_text);
            if ((int) $log->result_count !== 0 || $trimmed === '') {
                continue;
            }

            $totalFailed++;
            $key = mb_strtolower($trimmed);
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'query_normalized' => $key,
                    'casings' => [],
                    'failed_count' => 0,
                    'kiosk_count' => 0,
                    'portal_count' => 0,
                    'last_at' => null,
                ];
            }

            $groups[$key]['casings'][$trimmed] = ($groups[$key]['casings'][$trimmed] ?? 0) + 1;
            $groups[$key]['failed_count']++;
            if ($log->kiosk_id !== null) {
                $groups[$key]['kiosk_count']++;
            } else {
                $groups[$key]['portal_count']++;
            }

            if ($log->created_at && ($groups[$key]['last_at'] === null || $log->created_at->gt($groups[$key]['last_at']))) {
                $groups[$key]['last_at'] = $log->created_at;
            }
        }

        $rows = [];
        foreach ($groups as $g) {
            arsort($g['casings']);
            $rows[] = [
                'query_normalized' => $g['query_normalized'],
                'display_query' => (string) array_key_first($g['casings']),
                'failed_count' => $g['failed_count'],
                'share_percent' => $totalFailed > 0 ? round(($g['failed_count'] / $totalFailed) * 100, 1) : 0.0,
                'kiosk_count' => $g['kiosk_count'],
                'portal_count' => $g['portal_count'],
                'last_searched_at' => $g['last_at']?->toIso8601String(),
            ];
        }

        usort($rows, function (array $a, array $b): int {
            if ($a['failed_count'] !== $b['failed_count']) {
                return $b['failed_count'] <=> $a['failed_count'];
            }
            $timeCmp = strcmp((string) ($b['last_searched_at'] ?? ''), (string) ($a['last_searched_at'] ?? ''));

            return $timeCmp !== 0 ? $timeCmp : strcmp($a['query_normalized'], $b['query_normalized']);
        });

        return array_slice($rows, 0, 25);
    }

    /**
     * @param Collection<int, RouteLog> $routeLogs
     * @return list<array<string, mixed>>
     */
    private function aggregatePopularRoutes(Collection $routeLogs): array
    {
        $groups = [];

        foreach ($routeLogs as $log) {
            $originId = $log->origin_node_id !== null ? (int) $log->origin_node_id : null;
            $destId = $log->destination_room_id !== null ? (int) $log->destination_room_id : null;
            $key = ($originId ?? 0).':'.($destId ?? 0);

            if (! isset($groups[$key])) {
                $origin = $log->originNode;
                $dest = $log->destinationRoom;

                $originContext = $origin
                    ? ($origin->is_outdoor
                        ? 'Campus Outdoors'
                        : trim(($origin->building?->code ?? '').' · '.($origin->floor?->display_name ?? ''), ' ·'))
                    : 'Archived / Removed';

                $destName = $dest?->name ?: 'Unknown Destination';
                $destPlace = $dest
                    ? trim(($dest->building?->code ?? '').' · '.($dest->floor?->display_name ?? 'Campus Outdoors'), ' ·')
                    : 'Archived / Removed';

                $groups[$key] = [
                    'origin_node_id' => $originId,
                    'origin_label' => $origin?->label ?: 'Unknown Origin',
                    'origin_context' => $originContext,
                    'destination_room_id' => $destId,
                    'destination_room_name' => $destName,
                    'destination_label' => "{$destName} ({$destPlace})",
                    'total_requests' => 0,
                    'route_found_count' => 0,
                    'route_blocked_count' => 0,
                    'standard_count' => 0,
                    'accessible_count' => 0,
                    'qr_generated_count' => 0,
                    'multi_stop_count' => 0,
                    'last_at' => null,
                ];
            }

            $groups[$key]['total_requests']++;
            if ($log->route_found) {
                $groups[$key]['route_found_count']++;
            } else {
                $groups[$key]['route_blocked_count']++;
            }

            if ($log->route_mode === 'accessible') {
                $groups[$key]['accessible_count']++;
            } else {
                $groups[$key]['standard_count']++;
            }

            if ($log->qr_generated) {
                $groups[$key]['qr_generated_count']++;
            }
            if ((int) $log->destination_count > 1) {
                $groups[$key]['multi_stop_count']++;
            }

            if ($log->created_at && ($groups[$key]['last_at'] === null || $log->created_at->gt($groups[$key]['last_at']))) {
                $groups[$key]['last_at'] = $log->created_at;
            }
        }

        $rows = array_map(function (array $g): array {
            $g['last_requested_at'] = $g['last_at']?->toIso8601String();
            unset($g['last_at']);

            return $g;
        }, array_values($groups));

        usort($rows, function (array $a, array $b): int {
            if ($a['route_found_count'] !== $b['route_found_count']) {
                return $b['route_found_count'] <=> $a['route_found_count'];
            }
            if ($a['total_requests'] !== $b['total_requests']) {
                return $b['total_requests'] <=> $a['total_requests'];
            }

            return strcmp((string) ($b['last_requested_at'] ?? ''), (string) ($a['last_requested_at'] ?? ''));
        });

        return array_slice($rows, 0, 25);
    }

    /**
     * @param Collection<int, RouteLog> $routeLogs
     * @param Collection<int, NavigationSession> $sessions
     * @return array<string, mixed>
     */
    private function aggregateAccessibleUsage(Collection $routeLogs, Collection $sessions): array
    {
        $totalRoutes = $routeLogs->count();
        $standardCount = 0;
        $accessibleCount = 0;
        $accessibleFound = 0;
        $accessibleBlocked = 0;
        $standardFound = 0;
        $standardBlocked = 0;
        $accessibleQr = 0;
        $standardQr = 0;

        foreach ($routeLogs as $log) {
            if ($log->route_mode === 'accessible') {
                $accessibleCount++;
                if ($log->route_found) {
                    $accessibleFound++;
                } else {
                    $accessibleBlocked++;
                }
                if ($log->qr_generated) {
                    $accessibleQr++;
                }
            } else {
                $standardCount++;
                if ($log->route_found) {
                    $standardFound++;
                } else {
                    $standardBlocked++;
                }
                if ($log->qr_generated) {
                    $standardQr++;
                }
            }
        }

        $qrTotal = $sessions->count();
        $qrAccessible = $sessions->filter(fn (NavigationSession $s): bool => $s->route_mode === 'accessible')->count();
        $qrStandard = $qrTotal - $qrAccessible;

        return [
            'total_route_requests' => $totalRoutes,
            'standard_count' => $standardCount,
            'accessible_count' => $accessibleCount,
            'accessible_share_percent' => $totalRoutes > 0 ? round(($accessibleCount / $totalRoutes) * 100, 1) : 0.0,
            'accessible_found_count' => $accessibleFound,
            'accessible_blocked_count' => $accessibleBlocked,
            'standard_found_count' => $standardFound,
            'standard_blocked_count' => $standardBlocked,
            'accessible_qr_count' => $accessibleQr,
            'standard_qr_count' => $standardQr,
            'qr_sessions' => [
                'total' => $qrTotal,
                'standard_count' => $qrStandard,
                'accessible_count' => $qrAccessible,
                'accessible_share_percent' => $qrTotal > 0 ? round(($qrAccessible / $qrTotal) * 100, 1) : 0.0,
            ],
        ];
    }

    /**
     * @param Collection<int, SearchLog> $searchLogs
     * @param Collection<int, RouteLog> $routeLogs
     * @param Collection<int, NavigationSession> $sessions
     * @return array{hours: list<array<string, mixed>>, kiosk_totals: list<array<string, mixed>>, non_kiosk_portal_counts: array<string, int>}
     */
    private function aggregateKioskUsageByHour(
        Collection $searchLogs,
        Collection $routeLogs,
        Collection $sessions,
        ?int $mapVersionId,
    ): array {
        $hours = [];
        for ($h = 0; $h < 24; $h++) {
            $hours[$h] = [
                'hour' => $h,
                'hour_label' => sprintf('%02d:00', $h),
                'searches' => 0,
                'routes' => 0,
                'qr_sessions' => 0,
                'total_events' => 0,
            ];
        }

        $kiosksById = Kiosk::query()
            ->with(['building:id,code,name', 'floor:id,display_name'])
            ->when($mapVersionId !== null, fn (Builder $q) => $q->where('map_version_id', $mapVersionId))
            ->get(['id', 'map_version_id', 'building_id', 'floor_id', 'code', 'name', 'is_active'])
            ->keyBy('id');

        $kioskTotals = [];
        $nonKiosk = [
            'searches' => 0,
            'routes' => 0,
            'qr_sessions' => 0,
            'total_events' => 0,
        ];

        $recordEvent = function (?int $kioskId, mixed $createdAt, string $metric) use (&$hours, &$kioskTotals, &$nonKiosk, $kiosksById): void {
            if ($kioskId === null) {
                $nonKiosk[$metric]++;
                $nonKiosk['total_events']++;

                return;
            }

            if ($createdAt !== null) {
                $hour = (int) Carbon::parse($createdAt)->hour;
                $hours[$hour][$metric]++;
                $hours[$hour]['total_events']++;
            }

            if (! isset($kioskTotals[$kioskId])) {
                /** @var Kiosk|null $kiosk */
                $kiosk = $kiosksById->get($kioskId);
                $kioskTotals[$kioskId] = [
                    'kiosk_id' => $kioskId,
                    'code' => $kiosk?->code ?? "KIOSK-#{$kioskId}",
                    'name' => $kiosk?->name ?? 'Archived / Removed Kiosk',
                    'location_label' => $kiosk
                        ? trim(($kiosk->building?->code ?? '').' · '.($kiosk->floor?->display_name ?? 'Campus Outdoors'), ' ·')
                        : 'Removed',
                    'searches' => 0,
                    'routes' => 0,
                    'qr_sessions' => 0,
                    'total_events' => 0,
                ];
            }

            $kioskTotals[$kioskId][$metric]++;
            $kioskTotals[$kioskId]['total_events']++;
        };

        foreach ($searchLogs as $log) {
            $recordEvent($log->kiosk_id !== null ? (int) $log->kiosk_id : null, $log->created_at, 'searches');
        }
        foreach ($routeLogs as $log) {
            $recordEvent($log->kiosk_id !== null ? (int) $log->kiosk_id : null, $log->created_at, 'routes');
        }
        foreach ($sessions as $session) {
            $recordEvent($session->kiosk_id !== null ? (int) $session->kiosk_id : null, $session->created_at, 'qr_sessions');
        }

        $kioskList = array_values($kioskTotals);
        usort($kioskList, function (array $a, array $b): int {
            if ($a['total_events'] !== $b['total_events']) {
                return $b['total_events'] <=> $a['total_events'];
            }

            return strcmp($a['code'], $b['code']);
        });

        return [
            'hours' => array_values($hours),
            'kiosk_totals' => $kioskList,
            'non_kiosk_portal_counts' => $nonKiosk,
        ];
    }

    /**
     * @param Collection<int, NavigationSession> $sessions
     * @param Collection<int, NavigationSession> $allSessions
     * @return array<string, mixed>
     */
    private function aggregateQrSessionsByEndReason(Collection $sessions, Collection $allSessions, Carbon $now): array
    {
        $summary = $this->summarizeQrReasons($sessions, $now);

        $realSummary = $this->summarizeQrReasons(
            $allSessions->filter(fn (NavigationSession $s): bool => ! (bool) $s->is_test),
            $now,
        );
        $testSummary = $this->summarizeQrReasons(
            $allSessions->filter(fn (NavigationSession $s): bool => (bool) $s->is_test),
            $now,
        );

        return [
            ...$summary,
            'real_vs_test' => [
                'real' => $realSummary['counts'],
                'test' => $testSummary['counts'],
            ],
        ];
    }

    /**
     * @param Collection<int, NavigationSession> $sessions
     * @return array<string, mixed>
     */
    private function summarizeQrReasons(Collection $sessions, Carbon $now): array
    {
        $keys = ['user_ended', 'expired', 'active', 'completed', 'other'];
        $counts = array_fill_keys($keys, 0);
        $byMode = [
            'standard' => array_fill_keys($keys, 0),
            'accessible' => array_fill_keys($keys, 0),
        ];
        $confirmedSum = 0;

        foreach ($sessions as $session) {
            $reason = $this->classifySessionReason($session, $now);
            $counts[$reason]++;

            $modeKey = $session->route_mode === 'accessible' ? 'accessible' : 'standard';
            $byMode[$modeKey][$reason]++;

            $confirmedSum += is_array($session->confirmed_steps_json) ? count($session->confirmed_steps_json) : 0;
        }

        $total = $sessions->count();
        $shares = [];
        foreach ($keys as $k) {
            $shares[$k] = $total > 0 ? round(($counts[$k] / $total) * 100, 1) : 0.0;
        }

        return [
            'total' => $total,
            'counts' => $counts,
            'shares' => $shares,
            'avg_confirmed_steps' => $total > 0 ? round($confirmedSum / $total, 1) : 0.0,
            'by_mode' => $byMode,
        ];
    }

    private function classifySessionReason(NavigationSession $session, Carbon $now): string
    {
        if ($session->end_reason === 'user_ended') {
            return 'user_ended';
        }
        if ($session->end_reason === 'completed') {
            return 'completed';
        }
        if ($session->end_reason === 'expired' || ($session->ended_at === null && $session->expires_at !== null && $session->expires_at->lte($now))) {
            return 'expired';
        }
        if ($session->ended_at !== null) {
            return 'other';
        }

        return 'active';
    }
}

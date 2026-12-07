<?php

namespace App\Services;

use App\Enums\MapVersionStatus;
use App\Models\Building;
use App\Models\Floor;
use App\Models\FloorConnector;
use App\Models\FloorConnectorStop;
use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\Room;
use App\Models\User;
use App\Support\DraftMapGuard;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Shared transactional verification and D-2 publishing operations for web and CLI triggers.
 */
final class MapVersionVerificationService
{
    public function verifyScope(
        MapVersion $mapVersion,
        string $scope,
        ?int $floorId,
        string $fallbackRef,
    ): int {
        $confirmedCount = 0;

        DB::transaction(function () use ($scope, $floorId, $mapVersion, $fallbackRef, &$confirmedCount): void {
            if ($scope === 'floor') {
                $floor = Floor::query()
                    ->where('map_version_id', $mapVersion->id)
                    ->findOrFail((int) $floorId);

                $building = Building::query()->findOrFail($floor->building_id);
                if (! $building->is_verified) {
                    DraftMapGuard::run(fn () => $building->update([
                        'is_verified' => true,
                        'source_reference' => $building->source_reference ?: $fallbackRef,
                    ]));
                    $confirmedCount++;
                }

                if (! $floor->is_verified) {
                    DraftMapGuard::run(fn () => $floor->update([
                        'is_verified' => true,
                        'source_reference' => $floor->source_reference ?: $fallbackRef,
                    ]));
                    $confirmedCount++;
                }

                $rooms = Room::query()->where('floor_id', $floor->id)->where('is_verified', false)->get();
                foreach ($rooms as $room) {
                    DraftMapGuard::run(fn () => $room->update([
                        'is_verified' => true,
                        'source_reference' => $room->source_reference ?: $fallbackRef,
                    ]));
                    $confirmedCount++;
                }

                $nodes = NavNode::query()->where('floor_id', $floor->id)->get();
                $nodeIds = $nodes->pluck('id')->all();
                foreach ($nodes->where('is_verified', false) as $node) {
                    DraftMapGuard::run(fn () => $node->update([
                        'is_verified' => true,
                        'source_reference' => $node->source_reference ?: $fallbackRef,
                    ]));
                    $confirmedCount++;
                }

                if ($nodeIds !== []) {
                    $edges = NavEdge::query()
                        ->where('map_version_id', $mapVersion->id)
                        ->where('is_verified', false)
                        ->where(function ($q) use ($nodeIds): void {
                            $q->whereIn('from_node_id', $nodeIds)
                                ->orWhereIn('to_node_id', $nodeIds);
                        })
                        ->get();

                    foreach ($edges as $edge) {
                        DraftMapGuard::run(fn () => $edge->update([
                            'is_verified' => true,
                            'source_reference' => $edge->source_reference ?: $fallbackRef,
                        ]));
                        $confirmedCount++;
                    }
                }

                $stops = FloorConnectorStop::query()
                    ->where('floor_id', $floor->id)
                    ->where('is_verified', false)
                    ->get();

                $touchedConnectorIds = [];
                foreach ($stops as $stop) {
                    DraftMapGuard::run(fn () => $stop->update(['is_verified' => true]));
                    $touchedConnectorIds[] = (int) $stop->floor_connector_id;
                    $confirmedCount++;
                }

                if ($touchedConnectorIds !== []) {
                    foreach (array_unique($touchedConnectorIds) as $connId) {
                        $remainingUnverifiedStops = FloorConnectorStop::query()
                            ->where('floor_connector_id', $connId)
                            ->where('is_verified', false)
                            ->exists();

                        if (! $remainingUnverifiedStops) {
                            $connector = FloorConnector::query()->find($connId);
                            if ($connector && ! $connector->is_verified) {
                                DraftMapGuard::run(fn () => $connector->update([
                                    'is_verified' => true,
                                    'source_reference' => $connector->source_reference ?: $fallbackRef,
                                ]));
                                $confirmedCount++;
                            }
                        }
                    }
                }

                $kiosks = Kiosk::query()->where('floor_id', $floor->id)->where('is_verified', false)->get();
                foreach ($kiosks as $kiosk) {
                    DraftMapGuard::run(fn () => $kiosk->update([
                        'is_verified' => true,
                        'source_reference' => $kiosk->source_reference ?: $fallbackRef,
                    ]));
                    $confirmedCount++;
                }

                return;
            }

            $outdoorBuildings = Building::query()
                ->where('map_version_id', $mapVersion->id)
                ->where('has_indoor_plans', false)
                ->where('is_verified', false)
                ->get();

            foreach ($outdoorBuildings as $b) {
                DraftMapGuard::run(fn () => $b->update([
                    'is_verified' => true,
                    'source_reference' => $b->source_reference ?: $fallbackRef,
                ]));
                $confirmedCount++;
            }

            $landmarkRooms = Room::query()
                ->where('map_version_id', $mapVersion->id)
                ->whereNull('floor_id')
                ->where('is_verified', false)
                ->get();

            foreach ($landmarkRooms as $room) {
                DraftMapGuard::run(fn () => $room->update([
                    'is_verified' => true,
                    'source_reference' => $room->source_reference ?: $fallbackRef,
                ]));
                $confirmedCount++;
            }

            $outdoorNodes = NavNode::query()
                ->where('map_version_id', $mapVersion->id)
                ->where('is_outdoor', true)
                ->get();

            $outdoorNodeIds = $outdoorNodes->pluck('id')->all();
            foreach ($outdoorNodes->where('is_verified', false) as $node) {
                DraftMapGuard::run(fn () => $node->update([
                    'is_verified' => true,
                    'source_reference' => $node->source_reference ?: $fallbackRef,
                ]));
                $confirmedCount++;
            }

            if ($outdoorNodeIds !== []) {
                $outdoorEdges = NavEdge::query()
                    ->where('map_version_id', $mapVersion->id)
                    ->where('is_verified', false)
                    ->where(function ($q) use ($outdoorNodeIds): void {
                        $q->whereIn('from_node_id', $outdoorNodeIds)
                            ->orWhereIn('to_node_id', $outdoorNodeIds);
                    })
                    ->get();

                foreach ($outdoorEdges as $edge) {
                    DraftMapGuard::run(fn () => $edge->update([
                        'is_verified' => true,
                        'source_reference' => $edge->source_reference ?: $fallbackRef,
                    ]));
                    $confirmedCount++;
                }

                $outdoorKiosks = Kiosk::query()
                    ->where('map_version_id', $mapVersion->id)
                    ->whereIn('assigned_node_id', $outdoorNodeIds)
                    ->where('is_verified', false)
                    ->get();

                foreach ($outdoorKiosks as $kiosk) {
                    DraftMapGuard::run(fn () => $kiosk->update([
                        'is_verified' => true,
                        'source_reference' => $kiosk->source_reference ?: $fallbackRef,
                    ]));
                    $confirmedCount++;
                }
            }
        });

        return $confirmedCount;
    }

    /**
     * Confirm every indoor floor and outdoor overview scope inside a Draft MapVersion.
     *
     * @return array{floors_reviewed: int, confirmed_count: int, readiness: array<string, mixed>}
     */
    public function verifyAllScopes(
        MapVersion $mapVersion,
        MapVersionReadinessService $readiness,
        string $floorFallbackRef = '[ADMIN REVIEWED FLOOR]',
        string $overviewFallbackRef = '[ADMIN REVIEWED OVERVIEW]',
    ): array {
        DraftMapGuard::assertEditableVersion($mapVersion);

        $floors = Floor::query()
            ->where('map_version_id', $mapVersion->id)
            ->orderBy('building_id')
            ->orderBy('level_order')
            ->get();

        $totalConfirmed = 0;
        foreach ($floors as $floor) {
            $totalConfirmed += $this->verifyScope($mapVersion, 'floor', (int) $floor->id, $floorFallbackRef);
        }

        $totalConfirmed += $this->verifyScope($mapVersion, 'overview', null, $overviewFallbackRef);

        return [
            'floors_reviewed' => $floors->count(),
            'confirmed_count' => $totalConfirmed,
            'readiness' => $readiness->summarize($mapVersion->fresh()),
        ];
    }

    /**
     * Enforce D-2 readiness, critical connectivity/missing-data validation, and active kiosk checks before publish.
     *
     * @return array{version: MapVersion, readiness: array<string, mixed>, validation: array<string, mixed>}
     */
    public function publishVersion(
        MapVersion $mapVersion,
        int $adminUserId,
        MapVersionReadinessService $readiness,
        ?MapVersionValidationService $validator = null,
        ?array $lineageMeta = null,
    ): array {
        $publisher = User::query()->find($adminUserId);
        if (! $publisher || ! $publisher->is_active || ! $publisher->isAdmin()) {
            throw new DomainException('Only an active Administrator can publish a map version.');
        }

        if ($mapVersion->status !== MapVersionStatus::Draft) {
            throw new DomainException('Only a Draft map version can be published.');
        }

        $validator ??= new MapVersionValidationService($readiness);
        $validation = $validator->validate($mapVersion);
        $summary = $validation['readiness'];

        if (! $summary['can_publish']) {
            throw new DomainException("Cannot publish yet: {$summary['unverified_count']} unverified item(s) remain.");
        }

        if ($validation['critical_count'] > 0) {
            $firstCritical = $validation['critical_failures'][0]['message'] ?? 'Critical validation failure detected.';
            throw new DomainException(
                "Cannot publish yet: {$validation['critical_count']} critical validation failure(s) — {$firstCritical}",
            );
        }

        $hasActiveVerifiedKiosk = Kiosk::query()
            ->where('map_version_id', $mapVersion->id)
            ->where('is_active', true)
            ->where('is_verified', true)
            ->exists();

        if (! $hasActiveVerifiedKiosk) {
            throw new DomainException('Configure and verify at least 1 active kiosk station before publishing.');
        }

        $published = DB::transaction(function () use ($mapVersion, $adminUserId, $summary, $validation, $lineageMeta): MapVersion {
            MapVersion::query()
                ->where('status', MapVersionStatus::Published->value)
                ->whereKeyNot($mapVersion->id)
                ->get()
                ->each
                ->update(['status' => MapVersionStatus::Archived]);

            $summaryWithValidation = $summary;
            $summaryWithValidation['validation_summary'] = [
                'critical_count' => $validation['critical_count'],
                'warning_count' => $validation['warning_count'],
            ];
            if ($lineageMeta !== null) {
                $summaryWithValidation['lineage'] = $lineageMeta;
            }

            $mapVersion->update([
                'status' => MapVersionStatus::Published,
                'published_by' => $adminUserId,
                'published_at' => now(),
                'validation_summary_json' => $summaryWithValidation,
            ]);

            return $mapVersion->fresh();
        });

        return [
            'version' => $published,
            'readiness' => $summary,
            'validation' => $validation,
        ];
    }
}

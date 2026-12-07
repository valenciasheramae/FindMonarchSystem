<?php

namespace App\Http\Controllers\Public;

use App\Enums\NodeType;
use App\Http\Controllers\Controller;
use App\Models\NavNode;
use App\Models\NavigationSession;
use App\Models\RouteLog;
use App\Services\CampusRouteFinder;
use App\Support\PublicMapResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Manages local QR handoff session creation, mobile resume views, GPS-free relocation,
 * manual step confirmations, and non-extendable 8-hour expiry (D-3, D-4, D-8).
 */
class NavigationSessionController extends Controller
{
    public function store(Request $request, CampusRouteFinder $routeFinder): JsonResponse
    {
        ['version' => $version, 'is_preview' => $isPreview] = PublicMapResolver::resolvePublishedOnly($request);

        if (! $version) {
            return response()->json([
                'message' => 'Cannot generate QR navigation link until a campus map is published.',
            ], 404);
        }

        $validated = $request->validate([
            'origin_node_id' => ['required', 'integer', 'exists:nav_nodes,id'],
            'destination_room_ids' => ['required', 'array', 'min:1', 'max:8'],
            'destination_room_ids.*' => ['required', 'integer', 'exists:rooms,id'],
            'route_mode' => ['sometimes', 'in:standard,accessible'],
            'kiosk_id' => ['nullable', 'integer', 'exists:kiosks,id'],
        ]);

        $routeMode = $validated['route_mode'] ?? 'standard';
        $destIds = array_values(array_map('intval', $validated['destination_room_ids']));
        $kioskId = isset($validated['kiosk_id']) ? (int) $validated['kiosk_id'] : null;
        $isTest = PublicMapResolver::isTestActivity($request, $isPreview);
        $rawToken = Str::random(40);
        $tokenHash = hash('sha256', $rawToken);

        try {
            PublicMapResolver::assertPublicKioskValid($kioskId, $version, $isPreview);

            $snapshot = $routeFinder->findMultiStopRoute(
                version: $version,
                originNodeId: (int) $validated['origin_node_id'],
                destinationRoomIds: $destIds,
                routeMode: $routeMode,
                sessionToken: $rawToken,
                isPreview: $isPreview,
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        if (! ($snapshot['route_found'] ?? false)) {
            return response()->json($snapshot, 422);
        }

        $session = NavigationSession::query()->create([
            'token_hash' => $tokenHash,
            'kiosk_id' => $validated['kiosk_id'] ?? null,
            'map_version_id' => $version->id,
            'origin_node_id' => (int) $validated['origin_node_id'],
            'route_mode' => $routeMode,
            'destination_room_ids_json' => $destIds,
            'route_snapshot_json' => $snapshot,
            'current_step_index' => 0,
            'confirmed_steps_json' => [],
            'is_test' => $isTest,
        ]);

        RouteLog::query()->create([
            'map_version_id' => $version->id,
            'kiosk_id' => $validated['kiosk_id'] ?? null,
            'origin_node_id' => (int) $validated['origin_node_id'],
            'destination_room_id' => $destIds[0] ?? null,
            'destination_count' => count($destIds),
            'route_mode' => $routeMode,
            'route_found' => true,
            'qr_generated' => true,
            'is_test' => $isTest,
        ]);

        $shareUrl = rtrim($request->getSchemeAndHttpHost(), '/')."/nav/{$rawToken}";

        return response()->json([
            'token' => $rawToken,
            'share_url' => $shareUrl,
            'expires_at' => $session->expires_at->toIso8601String(),
            'expires_in_hours' => 8,
            'map_version_id' => (int) $session->map_version_id,
            'is_preview' => $isPreview,
            'is_test' => $isTest,
        ], 201);
    }

    public function showPage(string $token): Response
    {
        $resolved = $this->resolveActiveSession($token, asJson: false);
        if ($resolved instanceof Response) {
            return $resolved;
        }

        return response()
            ->view('public.mobile-nav', [
                'bootstrap' => $this->activePayload($resolved, $token),
            ], 200)
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function showState(string $token): JsonResponse
    {
        $resolved = $this->resolveActiveSession($token, asJson: true);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        return response()
            ->json($this->activePayload($resolved, $token))
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function locations(string $token): JsonResponse
    {
        $resolved = $this->resolveActiveSession($token, asJson: true);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $allowedTypes = [
            NodeType::BuildingEntrance->value,
            NodeType::Kiosk->value,
            NodeType::Landmark->value,
            NodeType::Hallway->value,
            NodeType::Elevator->value,
            NodeType::Ramp->value,
        ];

        $nodes = NavNode::query()
            ->with(['building:id,code,name', 'floor:id,display_name,level_order'])
            ->where('map_version_id', $resolved->map_version_id)
            ->where('is_verified', true)
            ->whereIn('node_type', $allowedTypes)
            ->whereNotNull('label')
            ->where('label', '!=', '')
            ->get()
            ->sortBy([
                fn (NavNode $n): int => $n->is_outdoor ? 0 : 1,
                fn (NavNode $n): string => $n->building?->name ?? 'Campus Outdoors',
                fn (NavNode $n): int => $n->floor?->level_order ?? 0,
                fn (NavNode $n): string => $n->label ?? '',
            ])
            ->values();

        return response()->json([
            'state' => 'active',
            'map_version_id' => (int) $resolved->map_version_id,
            'locations' => $nodes->map(fn (NavNode $n): array => [
                'id' => (int) $n->id,
                'label' => $n->label,
                'node_type' => $n->node_type->value,
                'building_id' => $n->building_id !== null ? (int) $n->building_id : null,
                'building_code' => $n->building?->code ?? 'CAMPUS',
                'building_name' => $n->building?->name ?? 'Campus Outdoors',
                'floor_id' => $n->floor_id !== null ? (int) $n->floor_id : null,
                'floor_name' => $n->floor?->display_name ?? 'Campus Outdoors',
                'floor_level_order' => $n->floor?->level_order ?? 0,
                'is_outdoor' => (bool) $n->is_outdoor,
            ])->all(),
        ]);
    }

    public function progress(Request $request, string $token, CampusRouteFinder $routeFinder): JsonResponse
    {
        $resolved = $this->resolveActiveSession($token, asJson: true);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }
        $session = $resolved;

        $validated = $request->validate([
            'action' => ['required', 'in:confirm_step,set_step,add_destination,relocate,end_session'],
            'step_index' => ['sometimes', 'integer', 'min:0'],
            'destination_room_id' => ['required_if:action,add_destination', 'integer', 'exists:rooms,id'],
            'current_node_id' => ['required_if:action,relocate', 'integer', 'exists:nav_nodes,id'],
            'route_mode' => ['sometimes', 'in:standard,accessible'],
        ]);

        $action = $validated['action'];

        if ($action === 'end_session') {
            $session->update([
                'ended_at' => now(),
                'end_reason' => 'user_ended',
            ]);

            return response()->json([
                'state' => 'ended',
                'ended_at' => $session->ended_at?->toIso8601String(),
            ]);
        }

        $snapshot = $session->route_snapshot_json;
        $maxStep = max(0, ((int) ($snapshot['step_count'] ?? 1)) - 1);

        if ($action === 'set_step') {
            $targetStep = min($maxStep, (int) ($validated['step_index'] ?? 0));
            $session->update(['current_step_index' => $targetStep]);

            return $this->activeSessionJson($session->fresh(), $token);
        }

        if ($action === 'confirm_step') {
            $stepIndex = min($maxStep, (int) ($validated['step_index'] ?? $session->current_step_index));
            $confirmed = array_values(array_unique(array_merge(
                array_map('intval', $session->confirmed_steps_json ?? []),
                [$stepIndex],
            )));
            sort($confirmed);

            $nextIndex = $stepIndex < $maxStep ? $stepIndex + 1 : $maxStep;

            $session->update([
                'confirmed_steps_json' => $confirmed,
                'current_step_index' => $nextIndex,
            ]);

            return $this->activeSessionJson($session->fresh(), $token);
        }

        $pinnedVersion = $session->mapVersion()->firstOrFail();

        if ($action === 'relocate') {
            $currentNode = NavNode::query()
                ->where('map_version_id', $pinnedVersion->id)
                ->where('is_verified', true)
                ->find((int) $validated['current_node_id']);

            if (! $currentNode) {
                return response()->json([
                    'message' => 'Selected current location node is unavailable or unverified in this pinned map version.',
                ], 422);
            }

            $destIds = array_values(array_map('intval', $session->destination_room_ids_json ?? []));
            $mode = $validated['route_mode'] ?? $session->route_mode;

            try {
                $newSnapshot = $routeFinder->findMultiStopRoute(
                    version: $pinnedVersion,
                    originNodeId: (int) $currentNode->id,
                    destinationRoomIds: $destIds,
                    routeMode: $mode,
                    sessionToken: $token,
                    isPreview: false,
                );
            } catch (\InvalidArgumentException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            if (! ($newSnapshot['route_found'] ?? false)) {
                return response()->json($newSnapshot, 422);
            }

            $session->update([
                'origin_node_id' => (int) $currentNode->id,
                'route_mode' => $mode,
                'route_snapshot_json' => $newSnapshot,
                'current_step_index' => 0,
                'confirmed_steps_json' => [],
            ]);

            return $this->activeSessionJson($session->fresh(), $token);
        }

        // action === 'add_destination' (pinned strictly to session->map_version_id per D-8 and D-3)
        $nextDestId = (int) $validated['destination_room_id'];
        $existingDestIds = array_values(array_map('intval', $session->destination_room_ids_json ?? []));
        $updatedDestIds = array_merge($existingDestIds, [$nextDestId]);
        $mode = $validated['route_mode'] ?? $session->route_mode;

        try {
            $newSnapshot = $routeFinder->findMultiStopRoute(
                version: $pinnedVersion,
                originNodeId: (int) $session->origin_node_id,
                destinationRoomIds: $updatedDestIds,
                routeMode: $mode,
                sessionToken: $token,
                isPreview: false,
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if (! ($newSnapshot['route_found'] ?? false)) {
            return response()->json($newSnapshot, 422);
        }

        $resumeIndex = min(
            max(0, ((int) ($newSnapshot['step_count'] ?? 1)) - 1),
            (int) $session->current_step_index,
        );

        $session->update([
            'route_mode' => $mode,
            'destination_room_ids_json' => $updatedDestIds,
            'route_snapshot_json' => $newSnapshot,
            'current_step_index' => $resumeIndex,
        ]);

        return $this->activeSessionJson($session->fresh(), $token);
    }

    private function resolveActiveSession(string $token, bool $asJson): NavigationSession|JsonResponse|Response
    {
        $session = PublicMapResolver::findSessionByRawToken($token);

        if (! $session) {
            if ($asJson) {
                return response()->json(['message' => 'Navigation session not found.'], 404);
            }

            return response()
                ->view('public.mobile-nav', [
                    'bootstrap' => [
                        'state' => 'invalid',
                        'message' => 'This navigation QR link is invalid or does not exist.',
                    ],
                ], 404)
                ->header('Cache-Control', 'private, no-store, max-age=0');
        }

        if (! $session->isActive()) {
            $reason = $session->ended_at !== null
                ? 'This navigation session was ended by the visitor.'
                : 'This navigation link expired after the 8-hour lifetime.';

            if ($asJson) {
                return response()->json([
                    'state' => 'expired',
                    'end_reason' => $session->end_reason ?? 'expired',
                    'message' => $reason,
                    'expired_at' => $session->expires_at->toIso8601String(),
                ], 410);
            }

            return response()
                ->view('public.mobile-nav', [
                    'bootstrap' => [
                        'state' => 'expired',
                        'end_reason' => $session->end_reason ?? 'expired',
                        'message' => $reason,
                        'expired_at' => $session->expires_at->toIso8601String(),
                    ],
                ], 410)
                ->header('Cache-Control', 'private, no-store, max-age=0');
        }

        return $session;
    }

    /**
     * @return array<string, mixed>
     */
    private function activePayload(NavigationSession $session, string $token): array
    {
        return [
            'state' => 'active',
            'token' => $token,
            'map_version_id' => (int) $session->map_version_id,
            'route_mode' => $session->route_mode,
            'current_step_index' => (int) $session->current_step_index,
            'confirmed_steps' => array_values($session->confirmed_steps_json ?? []),
            'destination_room_ids' => array_values($session->destination_room_ids_json ?? []),
            'expires_at' => $session->expires_at->toIso8601String(),
            'route' => $session->route_snapshot_json,
        ];
    }

    private function activeSessionJson(NavigationSession $session, string $token): JsonResponse
    {
        return response()
            ->json($this->activePayload($session, $token))
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }
}

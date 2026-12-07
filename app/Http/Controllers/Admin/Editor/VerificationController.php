<?php

namespace App\Http\Controllers\Admin\Editor;

use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\Floor;
use App\Models\FloorConnector;
use App\Models\FloorConnectorStop;
use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\Room;
use App\Models\RouteLog;
use App\Services\CampusRouteFinder;
use App\Services\MapVersionReadinessService;
use App\Services\MapVersionValidationService;
use App\Services\MapVersionVerificationService;
use App\Support\DraftMapGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Supports D-2 one-by-one confirmation of draft/unverified map entities and readiness summaries.
 */
class VerificationController extends Controller
{
    public function summary(MapVersion $mapVersion, MapVersionReadinessService $readiness): JsonResponse
    {
        return response()->json($readiness->summarize($mapVersion));
    }

    public function validation(MapVersion $mapVersion, MapVersionValidationService $validator): JsonResponse
    {
        return response()->json($validator->validate($mapVersion));
    }

    public function validateRoute(Request $request, MapVersion $mapVersion, CampusRouteFinder $routeFinder): JsonResponse
    {
        $validated = $request->validate([
            'origin_node_id' => ['required', 'integer', 'exists:nav_nodes,id'],
            'destination_room_ids' => ['required', 'array', 'min:1', 'max:8'],
            'destination_room_ids.*' => ['required', 'integer', 'exists:rooms,id'],
            'omit_unverified_distances' => ['sometimes', 'boolean'],
        ]);

        $destIds = array_values(array_map('intval', $validated['destination_room_ids']));
        $originId = (int) $validated['origin_node_id'];
        $omit = (bool) ($validated['omit_unverified_distances'] ?? false);

        try {
            $standard = $routeFinder->findMultiStopRoute(
                version: $mapVersion,
                originNodeId: $originId,
                destinationRoomIds: $destIds,
                routeMode: 'standard',
                sessionToken: null,
                isPreview: true,
                omitUnverifiedDistances: $omit,
            );
            $accessible = $routeFinder->findMultiStopRoute(
                version: $mapVersion,
                originNodeId: $originId,
                destinationRoomIds: $destIds,
                routeMode: 'accessible',
                sessionToken: null,
                isPreview: true,
                omitUnverifiedDistances: $omit,
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        foreach (['standard' => $standard, 'accessible' => $accessible] as $mode => $result) {
            RouteLog::query()->create([
                'map_version_id' => $mapVersion->id,
                'kiosk_id' => null,
                'origin_node_id' => $originId,
                'destination_room_id' => $destIds[0] ?? null,
                'destination_count' => count($destIds),
                'route_mode' => $mode,
                'route_found' => (bool) ($result['route_found'] ?? false),
                'qr_generated' => false,
                'is_test' => true,
            ]);
        }

        return response()->json([
            'map_version_id' => (int) $mapVersion->id,
            'standard' => $standard,
            'accessible' => $accessible,
        ]);
    }

    public function verify(Request $request, MapVersion $mapVersion, MapVersionReadinessService $readiness): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($mapVersion);

        $validated = $request->validate([
            'entity_type' => ['required', 'in:building,floor,room,nav_node,nav_edge,floor_connector,floor_connector_stop,kiosk'],
            'entity_id' => ['required', 'integer'],
            'is_verified' => ['required', 'boolean'],
            'source_reference' => ['nullable', 'string', 'max:255'],
            'is_verified_accessible' => ['nullable', 'boolean'],
        ]);

        $record = $this->findScopedEntity($mapVersion, $validated['entity_type'], (int) $validated['entity_id']);
        $isVerified = (bool) $validated['is_verified'];
        $sourceRef = trim((string) ($validated['source_reference'] ?? ($record->getAttribute('source_reference') ?? '')));

        if ($isVerified && $validated['entity_type'] !== 'floor_connector_stop' && $sourceRef === '') {
            return response()->json([
                'message' => 'A source_reference is required before marking an item verified.',
                'errors' => ['source_reference' => ['A source_reference is required before marking an item verified.']],
            ], 422);
        }

        $attributes = ['is_verified' => $isVerified];
        if ($validated['entity_type'] !== 'floor_connector_stop' && $sourceRef !== '') {
            $attributes['source_reference'] = $sourceRef;
        }

        if (
            array_key_exists('is_verified_accessible', $validated)
            && $validated['is_verified_accessible'] !== null
            && in_array($validated['entity_type'], ['nav_edge', 'floor_connector'], true)
        ) {
            $attributes['is_verified_accessible'] = (bool) $validated['is_verified_accessible'];
        }

        DraftMapGuard::run(fn () => $record->update($attributes));

        return response()->json([
            'entity_type' => $validated['entity_type'],
            'entity' => $record->fresh(),
            'readiness' => $readiness->summarize($mapVersion),
        ]);
    }

    public function verifyScope(
        Request $request,
        MapVersion $mapVersion,
        MapVersionReadinessService $readiness,
        MapVersionVerificationService $verification,
    ): JsonResponse {
        DraftMapGuard::assertEditableVersion($mapVersion);

        $validated = $request->validate([
            'scope' => ['required', 'in:floor,overview'],
            'floor_id' => ['required_if:scope,floor', 'nullable', 'integer', 'exists:floors,id'],
            'source_reference' => ['nullable', 'string', 'max:255'],
        ]);

        $fallbackRef = trim((string) ($validated['source_reference'] ?? '[ADMIN FLOOR REVIEW CONFIRMED]'));
        if ($fallbackRef === '') {
            $fallbackRef = '[ADMIN FLOOR REVIEW CONFIRMED]';
        }

        $confirmedCount = $verification->verifyScope(
            $mapVersion,
            $validated['scope'],
            isset($validated['floor_id']) ? (int) $validated['floor_id'] : null,
            $fallbackRef,
        );

        return response()->json([
            'confirmed_count' => $confirmedCount,
            'readiness' => $readiness->summarize($mapVersion),
        ]);
    }

    private function findScopedEntity(MapVersion $version, string $type, int $id): Model
    {
        if ($type === 'floor_connector_stop') {
            return FloorConnectorStop::query()
                ->whereKey($id)
                ->whereHas('connector', fn ($q) => $q->where('map_version_id', $version->id))
                ->firstOrFail();
        }

        /** @var class-string<Model> $modelClass */
        $modelClass = match ($type) {
            'building' => Building::class,
            'floor' => Floor::class,
            'room' => Room::class,
            'nav_node' => NavNode::class,
            'nav_edge' => NavEdge::class,
            'floor_connector' => FloorConnector::class,
            'kiosk' => Kiosk::class,
        };

        return $modelClass::query()
            ->where('map_version_id', $version->id)
            ->findOrFail($id);
    }
}

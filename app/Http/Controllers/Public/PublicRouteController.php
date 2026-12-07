<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\RouteLog;
use App\Services\CampusRouteFinder;
use App\Support\PublicMapResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Computes and returns multi-floor, multi-destination routes for public search and kiosk screens.
 */
class PublicRouteController extends Controller
{
    public function calculate(Request $request, CampusRouteFinder $routeFinder): JsonResponse
    {
        ['version' => $version, 'is_preview' => $isPreview] = PublicMapResolver::resolvePublishedOnly($request);

        if (! $version) {
            return response()->json([
                'message' => 'No campus map version is published yet.',
            ], 404);
        }

        $validated = $request->validate([
            'origin_node_id' => ['required', 'integer', 'exists:nav_nodes,id'],
            'destination_room_ids' => ['required', 'array', 'min:1', 'max:8'],
            'destination_room_ids.*' => ['required', 'integer', 'exists:rooms,id'],
            'route_mode' => ['sometimes', 'in:standard,accessible'],
            'kiosk_id' => ['nullable', 'integer', 'exists:kiosks,id'],
            'omit_unverified_distances' => ['sometimes', 'boolean'],
        ]);

        $routeMode = $validated['route_mode'] ?? 'standard';
        $destIds = array_values(array_map('intval', $validated['destination_room_ids']));
        $kioskId = isset($validated['kiosk_id']) ? (int) $validated['kiosk_id'] : null;
        $isTest = PublicMapResolver::isTestActivity($request, $isPreview);

        try {
            PublicMapResolver::assertPublicKioskValid($kioskId, $version, $isPreview);

            $result = $routeFinder->findMultiStopRoute(
                version: $version,
                originNodeId: (int) $validated['origin_node_id'],
                destinationRoomIds: $destIds,
                routeMode: $routeMode,
                sessionToken: null,
                isPreview: $isPreview,
                omitUnverifiedDistances: (bool) ($validated['omit_unverified_distances'] ?? false),
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        RouteLog::query()->create([
            'map_version_id' => $version->id,
            'kiosk_id' => $validated['kiosk_id'] ?? null,
            'origin_node_id' => (int) $validated['origin_node_id'],
            'destination_room_id' => $destIds[0] ?? null,
            'destination_count' => count($destIds),
            'route_mode' => $routeMode,
            'route_found' => (bool) ($result['route_found'] ?? false),
            'qr_generated' => false,
            'is_test' => $isTest,
        ]);

        return response()->json($result, ($result['route_found'] ?? false) ? 200 : 422);
    }
}

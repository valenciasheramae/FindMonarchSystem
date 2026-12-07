<?php

namespace App\Http\Controllers\Public;

use App\Enums\NodeType;
use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\Floor;
use App\Models\Kiosk;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\Room;
use App\Services\RoomSearchService;
use App\Support\PublicMapResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public non-staff room/facility search and starting entrance lookup for visitors and kiosks.
 */
class PublicSearchController extends Controller
{
    public function rooms(Request $request, RoomSearchService $searchService): JsonResponse
    {
        ['version' => $version, 'is_preview' => $isPreview] = PublicMapResolver::resolveForRequest($request);

        if (! $version) {
            return response()->json([
                'published' => false,
                'rooms' => [],
            ]);
        }

        $query = (string) $request->query('q', '');
        $building = $request->query('building');
        $kioskId = $request->integer('kiosk_id') ?: null;
        $shouldLog = $request->boolean('log', true);
        $isTest = PublicMapResolver::isTestActivity($request, $isPreview);

        $results = $searchService->search(
            version: $version,
            query: $query,
            buildingCode: is_string($building) ? $building : null,
            kioskId: $kioskId,
            isPreview: $isPreview,
            logSearch: $shouldLog,
            isTest: $isTest,
        );

        return response()->json([
            'published' => ! $isPreview,
            'is_preview' => $isPreview,
            'is_test' => $isTest,
            'map_version_id' => (int) $version->id,
            'count' => count($results),
            'rooms' => $results,
        ]);
    }

    public function origins(Request $request): JsonResponse
    {
        ['version' => $version, 'is_preview' => $isPreview] = PublicMapResolver::resolvePublishedOnly($request);

        if (! $version) {
            return response()->json([
                'published' => false,
                'origins' => [],
            ]);
        }

        $kiosks = Kiosk::query()
            ->with(['building:id,code,name', 'floor:id,display_name', 'assignedNode:id,label'])
            ->where('map_version_id', $version->id)
            ->where('is_active', true)
            ->when(! $isPreview, fn ($q) => $q->where('is_verified', true))
            ->orderBy('code')
            ->get();

        $origins = [];
        foreach ($kiosks as $kiosk) {
            $origins[] = [
                'kind' => 'kiosk',
                'kiosk_id' => (int) $kiosk->id,
                'kiosk_code' => $kiosk->code,
                'node_id' => (int) $kiosk->assigned_node_id,
                'label' => "{$kiosk->name} (Kiosk)",
                'building_code' => $kiosk->building?->code ?? 'CAMPUS',
                'building_name' => $kiosk->building?->name ?? 'Campus',
                'floor_name' => $kiosk->floor?->display_name ?? 'Campus Outdoors',
            ];
        }

        $entrancesAndLandmarks = NavNode::query()
            ->with(['building:id,code,name', 'floor:id,display_name'])
            ->where('map_version_id', $version->id)
            ->whereIn('node_type', [NodeType::BuildingEntrance->value, NodeType::Landmark->value])
            ->orderBy('id')
            ->get();

        foreach ($entrancesAndLandmarks as $node) {
            $origins[] = [
                'kind' => $node->node_type === NodeType::Landmark ? 'landmark' : 'entrance',
                'kiosk_id' => null,
                'kiosk_code' => null,
                'node_id' => (int) $node->id,
                'label' => $node->label ?: 'Building Entrance',
                'building_code' => $node->building?->code ?? 'CAMPUS',
                'building_name' => $node->building?->name ?? 'Campus Outdoors',
                'floor_name' => $node->floor?->display_name ?? 'Campus Outdoors',
            ];
        }

        return response()->json([
            'published' => ! $isPreview,
            'is_preview' => $isPreview,
            'origins' => $origins,
        ]);
    }

    public function canvas(Request $request): JsonResponse
    {
        ['version' => $version, 'is_preview' => $isPreview] = PublicMapResolver::resolveForRequest($request);

        if (! $version) {
            return response()->json([
                'message' => 'No campus map version is published yet.',
            ], 404);
        }

        $floorId = $request->integer('floor_id') ?: null;
        $isOverview = $floorId === null || $request->query('scope') === 'overview';
        $assetQuery = $isPreview ? "?preview_draft=1&draft_version_id={$version->id}" : '';

        if ($isOverview) {
            $nodes = NavNode::query()
                ->where('map_version_id', $version->id)
                ->where('is_outdoor', true)
                ->orderBy('id')
                ->get();

            $nodeIds = $nodes->pluck('id')->all();
            $edges = $nodeIds === []
                ? collect()
                : NavEdge::query()
                    ->where('map_version_id', $version->id)
                    ->whereIn('from_node_id', $nodeIds)
                    ->whereIn('to_node_id', $nodeIds)
                    ->orderBy('id')
                    ->get();

            $rooms = Room::query()
                ->where('map_version_id', $version->id)
                ->whereNull('floor_id')
                ->where('staff_only', false)
                ->orderBy('id')
                ->get();

            $firstBuildingId = (int) (Building::query()->where('map_version_id', $version->id)->value('id') ?? 0);

            return response()->json([
                'is_overview' => true,
                'image_url' => "/map-assets/overview/{$version->id}{$assetQuery}",
                'floor_record' => [
                    'id' => 0,
                    'map_version_id' => (int) $version->id,
                    'building_id' => $firstBuildingId,
                    'display_name' => 'CAMPUS OVERVIEW (SCHEMATIC)',
                    'level_order' => 0,
                    'image_disk' => 'campus_maps',
                    'image_path' => 'map visualization.png',
                    'image_width_px' => 733,
                    'image_height_px' => 721,
                    'scale_meters_per_px' => null,
                    'is_not_to_scale' => true,
                    'scale_verified' => false,
                    'scale_note' => 'SCHEMATIC — NOT TO SCALE',
                    'calibration_json' => null,
                    'source_reference' => '[SRC: LAYOUT/map visualization.png]',
                    'is_verified' => true,
                ],
                'nodes' => $nodes,
                'edges' => $edges,
                'rooms' => $rooms,
            ]);
        }

        $floor = Floor::query()
            ->with('building:id,code,name')
            ->where('map_version_id', $version->id)
            ->find($floorId);

        if (! $floor) {
            return response()->json([
                'message' => 'Requested floor was not found in this map version.',
            ], 404);
        }

        $nodes = NavNode::query()
            ->where('map_version_id', $version->id)
            ->where('floor_id', $floor->id)
            ->orderBy('id')
            ->get();

        $nodeIds = $nodes->pluck('id')->all();
        $edges = $nodeIds === []
            ? collect()
            : NavEdge::query()
                ->where('map_version_id', $version->id)
                ->whereIn('from_node_id', $nodeIds)
                ->whereIn('to_node_id', $nodeIds)
                ->orderBy('id')
                ->get();

        $rooms = Room::query()
            ->where('map_version_id', $version->id)
            ->where('floor_id', $floor->id)
            ->where('staff_only', false)
            ->orderBy('id')
            ->get();

        return response()->json([
            'is_overview' => false,
            'building_name' => $floor->building?->name ?? '',
            'building_code' => $floor->building?->code ?? '',
            'image_url' => "/map-assets/floors/{$floor->id}{$assetQuery}",
            'floor_record' => $floor,
            'nodes' => $nodes,
            'edges' => $edges,
            'rooms' => $rooms,
        ]);
    }
}

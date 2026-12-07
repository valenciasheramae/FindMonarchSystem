<?php

namespace App\Http\Controllers\Admin\Editor;

use App\Enums\EdgeType;
use App\Enums\MapVersionStatus;
use App\Enums\NodeType;
use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\Floor;
use App\Models\FloorConnector;
use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\Room;
use App\Services\MapVersionCloneService;
use App\Services\MapVersionReadinessService;
use App\Services\MapVersionRollbackService;
use App\Services\MapVersionValidationService;
use App\Services\MapVersionVerificationService;
use App\Support\DraftMapGuard;
use App\Support\SampleGridPngGenerator;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Manages draft MapVersions, full editor state payloads, and the optional deletable [SAMPLE DATA] floor.
 */
class MapVersionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'versions' => MapVersion::historyQuery()->get(),
            'permissions' => $this->buildPermissionMeta($request),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $version = DB::transaction(function () use ($validated, $request): MapVersion {
            $nextNumber = ((int) MapVersion::query()->max('version_number')) + 1;

            return MapVersion::query()->create([
                'version_number' => $nextNumber,
                'label' => $validated['label'],
                'status' => MapVersionStatus::Draft,
                'notes' => $validated['notes'] ?? null,
                'created_by' => $request->user()->id,
            ]);
        });

        return response()->json(['version' => $version], 201);
    }

    public function cloneVersion(
        Request $request,
        MapVersion $mapVersion,
        MapVersionCloneService $cloner,
    ): JsonResponse {
        $validated = $request->validate([
            'label' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $cloned = $cloner->cloneToDraft(
            source: $mapVersion,
            userId: (int) $request->user()->id,
            label: $validated['label'] ?? null,
            notes: $validated['notes'] ?? null,
        );

        return response()->json(['version' => $cloned], 201);
    }

    public function show(
        Request $request,
        MapVersion $mapVersion,
        MapVersionReadinessService $readiness,
        MapVersionValidationService $validator,
    ): JsonResponse {
        return response()->json([
            'version' => $mapVersion,
            'permissions' => $this->buildPermissionMeta($request, $mapVersion),
            'buildings' => Building::query()->where('map_version_id', $mapVersion->id)->orderBy('id')->get(),
            'floors' => Floor::query()->where('map_version_id', $mapVersion->id)->orderBy('building_id')->orderBy('level_order')->get(),
            'rooms' => Room::query()->where('map_version_id', $mapVersion->id)->orderBy('id')->get(),
            'nav_nodes' => NavNode::query()->where('map_version_id', $mapVersion->id)->orderBy('id')->get(),
            'nav_edges' => NavEdge::query()->where('map_version_id', $mapVersion->id)->orderBy('id')->get(),
            'floor_connectors' => FloorConnector::query()
                ->where('map_version_id', $mapVersion->id)
                ->with('stops')
                ->orderBy('id')
                ->get(),
            'kiosks' => Kiosk::query()->where('map_version_id', $mapVersion->id)->orderBy('id')->get(),
            'readiness' => $readiness->summarize($mapVersion),
            'validation' => $validator->validate($mapVersion),
        ]);
    }

    public function createSampleData(Request $request): JsonResponse
    {
        $width = 1000;
        $height = 700;
        $relativePath = 'uploads/sample-grid-'.Str::uuid().'.png';
        Storage::disk('campus_maps')->put($relativePath, SampleGridPngGenerator::generate($width, $height));

        try {
            $version = DB::transaction(function () use ($request, $relativePath, $width, $height): MapVersion {
                $nextNumber = ((int) MapVersion::query()->max('version_number')) + 1;

                $version = MapVersion::query()->create([
                    'version_number' => $nextNumber,
                    'label' => '[SAMPLE DATA] Phase 4 Test Sandbox',
                    'status' => MapVersionStatus::Draft,
                    'notes' => 'SAMPLE DATA — deletable test fixture only; not real SISC campus data.',
                    'created_by' => $request->user()->id,
                ]);

                $building = Building::query()->create([
                    'map_version_id' => $version->id,
                    'code' => 'SAMPLE_BLDG',
                    'name' => '[SAMPLE DATA] Grid Test Building',
                    'has_indoor_plans' => true,
                    'source_reference' => '[SAMPLE DATA]',
                    'is_verified' => false,
                ]);

                $floor = Floor::query()->create([
                    'map_version_id' => $version->id,
                    'building_id' => $building->id,
                    'display_name' => '[SAMPLE DATA] TEST FLOOR',
                    'level_order' => 1,
                    'image_disk' => 'campus_maps',
                    'image_path' => $relativePath,
                    'image_width_px' => $width,
                    'image_height_px' => $height,
                    'scale_note' => 'SAMPLE DATA — NOT TO SCALE',
                    'is_not_to_scale' => true,
                    'scale_verified' => false,
                    'source_reference' => '[SAMPLE DATA]',
                    'is_verified' => false,
                ]);

                $nodeA = NavNode::query()->create([
                    'map_version_id' => $version->id,
                    'building_id' => $building->id,
                    'floor_id' => $floor->id,
                    'is_outdoor' => false,
                    'node_type' => NodeType::Hallway,
                    'label' => '[SAMPLE DATA] West Hallway Node',
                    'x' => 250,
                    'y' => 350,
                    'source_reference' => '[SAMPLE DATA]',
                    'is_verified' => false,
                ]);

                $nodeB = NavNode::query()->create([
                    'map_version_id' => $version->id,
                    'building_id' => $building->id,
                    'floor_id' => $floor->id,
                    'is_outdoor' => false,
                    'node_type' => NodeType::Hallway,
                    'label' => '[SAMPLE DATA] East Hallway Node',
                    'x' => 750,
                    'y' => 350,
                    'source_reference' => '[SAMPLE DATA]',
                    'is_verified' => false,
                ]);

                NavEdge::query()->create([
                    'map_version_id' => $version->id,
                    'from_node_id' => $nodeA->id,
                    'to_node_id' => $nodeB->id,
                    'edge_type' => EdgeType::Hallway,
                    'is_accessible' => true,
                    'is_verified_accessible' => false,
                    'one_way' => false,
                    'is_closed' => false,
                    'distance' => 10.00,
                    'distance_is_verified' => false,
                    'instruction_text' => '[SAMPLE DATA] Walk east along test hallway',
                    'reverse_instruction_text' => '[SAMPLE DATA] Walk west along test hallway',
                    'source_reference' => '[SAMPLE DATA]',
                    'is_verified' => false,
                ]);

                Room::query()->create([
                    'map_version_id' => $version->id,
                    'building_id' => $building->id,
                    'floor_id' => $floor->id,
                    'primary_node_id' => $nodeA->id,
                    'name' => 'Sample Room A',
                    'room_number' => 'S-101',
                    'category' => 'classroom',
                    'aliases_json' => ['SAMPLE DATA Room A'],
                    'keywords_text' => 'SAMPLE DATA dummy room A',
                    'staff_only' => false,
                    'is_searchable' => true,
                    'hotspot_x' => 300,
                    'hotspot_y' => 200,
                    'hotspot_polygon_json' => [[200, 120], [400, 120], [400, 280], [200, 280]],
                    'source_reference' => '[SAMPLE DATA]',
                    'is_verified' => false,
                ]);

                Room::query()->create([
                    'map_version_id' => $version->id,
                    'building_id' => $building->id,
                    'floor_id' => $floor->id,
                    'primary_node_id' => $nodeB->id,
                    'name' => 'Sample Room B',
                    'room_number' => 'S-102',
                    'category' => 'classroom',
                    'aliases_json' => ['SAMPLE DATA Room B'],
                    'keywords_text' => 'SAMPLE DATA dummy room B',
                    'staff_only' => false,
                    'is_searchable' => true,
                    'hotspot_x' => 700,
                    'hotspot_y' => 200,
                    'hotspot_polygon_json' => [[600, 120], [800, 120], [800, 280], [600, 280]],
                    'source_reference' => '[SAMPLE DATA]',
                    'is_verified' => false,
                ]);

                Kiosk::query()->create([
                    'map_version_id' => $version->id,
                    'building_id' => $building->id,
                    'floor_id' => $floor->id,
                    'assigned_node_id' => $nodeA->id,
                    'code' => 'SAMPLE-K1',
                    'name' => '[SAMPLE DATA] Test Kiosk',
                    'is_active' => true,
                    'source_reference' => '[SAMPLE DATA]',
                    'is_verified' => false,
                ]);

                return $version;
            });
        } catch (\Throwable $e) {
            Storage::disk('campus_maps')->delete($relativePath);
            throw $e;
        }

        return response()->json(['version' => $version], 201);
    }

    public function destroySampleData(MapVersion $mapVersion): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($mapVersion);

        if (! str_starts_with($mapVersion->label, '[SAMPLE DATA]')) {
            return response()->json([
                'message' => 'Only [SAMPLE DATA] draft versions may be deleted via this endpoint.',
            ], 422);
        }

        $imagePaths = Floor::query()
            ->where('map_version_id', $mapVersion->id)
            ->whereNotNull('image_path')
            ->pluck('image_path')
            ->all();

        DB::transaction(function () use ($mapVersion): void {
            // Clear restricted Kiosk node reference before version cascade deletes nodes
            Kiosk::query()->where('map_version_id', $mapVersion->id)->delete();
            $mapVersion->delete();
        });

        foreach ($imagePaths as $path) {
            if (str_starts_with($path, 'uploads/sample-grid-') && ! Floor::query()->where('image_path', $path)->exists()) {
                Storage::disk('campus_maps')->delete($path);
            }
        }

        return response()->json(['deleted' => true]);
    }

    public function publish(
        Request $request,
        MapVersion $mapVersion,
        MapVersionReadinessService $readiness,
        MapVersionValidationService $validator,
        MapVersionVerificationService $verification,
    ): JsonResponse {
        Gate::authorize('publish', $mapVersion);

        try {
            $result = $verification->publishVersion($mapVersion, (int) $request->user()->id, $readiness, $validator);
        } catch (DomainException $e) {
            $validation = $validator->validate($mapVersion);

            return response()->json([
                'message' => $e->getMessage(),
                'readiness' => $validation['readiness'],
                'validation' => $validation,
            ], 422);
        }

        return response()->json($result);
    }

    public function rollback(
        Request $request,
        MapVersion $mapVersion,
        MapVersionRollbackService $rollbackService,
        MapVersionValidationService $validator,
    ): JsonResponse {
        Gate::authorize('publish', $mapVersion);

        $validated = $request->validate([
            'label' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $result = $rollbackService->rollback(
                sourceVersion: $mapVersion,
                adminUserId: (int) $request->user()->id,
                label: $validated['label'] ?? null,
                notes: $validated['notes'] ?? null,
            );
        } catch (DomainException $e) {
            $validation = $validator->validate($mapVersion);

            return response()->json([
                'message' => $e->getMessage(),
                'readiness' => $validation['readiness'],
                'validation' => $validation,
            ], 422);
        }

        return response()->json($result, 201);
    }

    /**
     * Evaluate server-side publishing and draft-editing capabilities via MapVersionPolicy.
     *
     * @return array{role: string|null, can_edit_drafts: bool, can_publish: bool}
     */
    private function buildPermissionMeta(Request $request, ?MapVersion $mapVersion = null): array
    {
        $user = $request->user();

        return [
            'role' => $user?->role->value,
            'can_edit_drafts' => $user !== null && Gate::forUser($user)->allows('manageDrafts', MapVersion::class),
            'can_publish' => $user !== null && Gate::forUser($user)->allows('publish', $mapVersion ?? new MapVersion()),
        ];
    }
}

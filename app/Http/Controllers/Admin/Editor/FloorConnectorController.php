<?php

namespace App\Http\Controllers\Admin\Editor;

use App\Enums\ConnectorType;
use App\Http\Controllers\Controller;
use App\Models\FloorConnector;
use App\Models\FloorConnectorStop;
use App\Models\MapVersion;
use App\Support\DraftMapGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CRUD endpoints for multi-floor vertical connectors (stairs, elevators, ramps) and their floor stops.
 */
class FloorConnectorController extends Controller
{
    public function store(Request $request, MapVersion $mapVersion): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($mapVersion);

        $validated = $request->validate([
            'building_id' => ['required', 'integer', 'exists:buildings,id'],
            'name' => ['required', 'string', 'max:120'],
            'connector_type' => ['required', Rule::enum(ConnectorType::class)],
            'is_accessible' => ['sometimes', 'boolean'],
            'is_verified_accessible' => ['sometimes', 'boolean'],
            'source_reference' => ['required', 'string', 'max:255'],
        ]);

        $connector = DraftMapGuard::run(fn () => FloorConnector::query()->create([
            'map_version_id' => $mapVersion->id,
            'building_id' => (int) $validated['building_id'],
            'name' => trim($validated['name']),
            'connector_type' => $validated['connector_type'],
            'is_accessible' => (bool) ($validated['is_accessible'] ?? false),
            'is_verified_accessible' => (bool) ($validated['is_verified_accessible'] ?? false),
            'source_reference' => trim($validated['source_reference']),
            'is_verified' => false,
        ]));

        return response()->json(['floor_connector' => $connector->load('stops')], 201);
    }

    public function update(Request $request, FloorConnector $floorConnector): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($floorConnector->mapVersion);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'connector_type' => ['sometimes', Rule::enum(ConnectorType::class)],
            'is_accessible' => ['sometimes', 'boolean'],
            'is_verified_accessible' => ['sometimes', 'boolean'],
            'source_reference' => ['sometimes', 'string', 'max:255'],
        ]);

        DraftMapGuard::run(fn () => $floorConnector->update($validated));

        return response()->json(['floor_connector' => $floorConnector->fresh('stops')]);
    }

    public function destroy(FloorConnector $floorConnector): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($floorConnector->mapVersion);

        $floorConnector->delete();

        return response()->json(['deleted' => true]);
    }

    public function addStop(Request $request, FloorConnector $floorConnector): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($floorConnector->mapVersion);

        $validated = $request->validate([
            'floor_id' => ['required', 'integer', 'exists:floors,id'],
            'nav_node_id' => ['required', 'integer', 'exists:nav_nodes,id'],
            'can_go_up' => ['sometimes', 'boolean'],
            'can_go_down' => ['sometimes', 'boolean'],
        ]);

        $stop = DraftMapGuard::run(fn () => FloorConnectorStop::query()->create([
            'floor_connector_id' => $floorConnector->id,
            'floor_id' => (int) $validated['floor_id'],
            'nav_node_id' => (int) $validated['nav_node_id'],
            'can_go_up' => (bool) ($validated['can_go_up'] ?? true),
            'can_go_down' => (bool) ($validated['can_go_down'] ?? true),
            'is_verified' => false,
        ]));

        return response()->json(['stop' => $stop, 'floor_connector' => $floorConnector->fresh('stops')], 201);
    }

    public function removeStop(FloorConnectorStop $stop): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($stop->connector->mapVersion);

        $stop->delete();

        return response()->json(['deleted' => true]);
    }
}

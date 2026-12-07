<?php

namespace App\Http\Controllers\Admin\Editor;

use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\Floor;
use App\Support\DraftMapGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CRUD endpoints for floors inside a draft building.
 */
class FloorController extends Controller
{
    public function store(Request $request, Building $building): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($building->mapVersion);

        $validated = $request->validate([
            'display_name' => ['required', 'string', 'max:100'],
            'level_order' => ['required', 'integer', 'min:-5', 'max:50'],
            'scale_note' => ['nullable', 'string', 'max:120'],
            'is_not_to_scale' => ['sometimes', 'boolean'],
            'source_reference' => ['required', 'string', 'max:255'],
        ]);

        $floor = DraftMapGuard::run(fn () => Floor::query()->create([
            'map_version_id' => $building->map_version_id,
            'building_id' => $building->id,
            'display_name' => trim($validated['display_name']),
            'level_order' => (int) $validated['level_order'],
            'scale_note' => $validated['scale_note'] ?? 'NOT TO SCALE',
            'is_not_to_scale' => (bool) ($validated['is_not_to_scale'] ?? true),
            'scale_verified' => false,
            'source_reference' => trim($validated['source_reference']),
            'is_verified' => false,
        ]));

        return response()->json(['floor' => $floor], 201);
    }

    public function update(Request $request, Floor $floor): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($floor->mapVersion);

        $validated = $request->validate([
            'display_name' => ['sometimes', 'string', 'max:100'],
            'level_order' => ['sometimes', 'integer', 'min:-5', 'max:50'],
            'scale_note' => ['nullable', 'string', 'max:120'],
            'is_not_to_scale' => ['sometimes', 'boolean'],
            'source_reference' => ['sometimes', 'string', 'max:255'],
        ]);

        DraftMapGuard::run(fn () => $floor->update($validated));

        return response()->json(['floor' => $floor->fresh()]);
    }

    public function destroy(Floor $floor): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($floor->mapVersion);

        $floor->delete();

        return response()->json(['deleted' => true]);
    }
}

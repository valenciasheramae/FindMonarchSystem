<?php

namespace App\Http\Controllers\Admin\Editor;

use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\MapVersion;
use App\Support\DraftMapGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CRUD endpoints for buildings inside a draft MapVersion.
 */
class BuildingController extends Controller
{
    public function store(Request $request, MapVersion $mapVersion): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($mapVersion);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:120'],
            'has_indoor_plans' => ['sometimes', 'boolean'],
            'overview_x' => ['nullable', 'numeric', 'min:0'],
            'overview_y' => ['nullable', 'numeric', 'min:0'],
            'source_reference' => ['required', 'string', 'max:255'],
        ]);

        $building = DraftMapGuard::run(fn () => Building::query()->create([
            'map_version_id' => $mapVersion->id,
            'code' => strtoupper(trim($validated['code'])),
            'name' => trim($validated['name']),
            'has_indoor_plans' => (bool) ($validated['has_indoor_plans'] ?? true),
            'overview_x' => $validated['overview_x'] ?? null,
            'overview_y' => $validated['overview_y'] ?? null,
            'source_reference' => trim($validated['source_reference']),
            'is_verified' => false,
        ]));

        return response()->json(['building' => $building], 201);
    }

    public function update(Request $request, Building $building): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($building->mapVersion);

        $validated = $request->validate([
            'code' => ['sometimes', 'string', 'max:32'],
            'name' => ['sometimes', 'string', 'max:120'],
            'has_indoor_plans' => ['sometimes', 'boolean'],
            'overview_x' => ['nullable', 'numeric', 'min:0'],
            'overview_y' => ['nullable', 'numeric', 'min:0'],
            'source_reference' => ['sometimes', 'string', 'max:255'],
        ]);

        if (isset($validated['code'])) {
            $validated['code'] = strtoupper(trim($validated['code']));
        }

        DraftMapGuard::run(fn () => $building->update($validated));

        return response()->json(['building' => $building->fresh()]);
    }

    public function destroy(Building $building): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($building->mapVersion);

        $building->delete();

        return response()->json(['deleted' => true]);
    }
}

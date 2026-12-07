<?php

namespace App\Http\Controllers\Admin\Editor;

use App\Http\Controllers\Controller;
use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Support\DraftMapGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CRUD endpoints for kiosk assignments anchored to graph nodes inside a draft MapVersion.
 */
class KioskController extends Controller
{
    public function store(Request $request, MapVersion $mapVersion): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($mapVersion);

        $validated = $request->validate([
            'building_id' => ['nullable', 'integer', 'exists:buildings,id'],
            'floor_id' => ['nullable', 'integer', 'exists:floors,id'],
            'assigned_node_id' => ['required', 'integer', 'exists:nav_nodes,id'],
            'code' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
            'source_reference' => ['nullable', 'string', 'max:255'],
        ]);

        $kiosk = DraftMapGuard::run(fn () => Kiosk::query()->create([
            'map_version_id' => $mapVersion->id,
            'building_id' => $validated['building_id'] ?? null,
            'floor_id' => $validated['floor_id'] ?? null,
            'assigned_node_id' => (int) $validated['assigned_node_id'],
            'code' => strtoupper(trim($validated['code'])),
            'name' => trim($validated['name']),
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'source_reference' => isset($validated['source_reference']) ? trim($validated['source_reference']) : '[ADMIN KIOSK CONFIG]',
            'is_verified' => false,
        ]));

        return response()->json(['kiosk' => $kiosk], 201);
    }

    public function update(Request $request, Kiosk $kiosk): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($kiosk->mapVersion);

        $validated = $request->validate([
            'building_id' => ['nullable', 'integer', 'exists:buildings,id'],
            'floor_id' => ['nullable', 'integer', 'exists:floors,id'],
            'assigned_node_id' => ['sometimes', 'integer', 'exists:nav_nodes,id'],
            'code' => ['sometimes', 'string', 'max:40'],
            'name' => ['sometimes', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
            'source_reference' => ['nullable', 'string', 'max:255'],
        ]);

        if (isset($validated['code'])) {
            $validated['code'] = strtoupper(trim($validated['code']));
        }

        DraftMapGuard::run(fn () => $kiosk->update($validated));

        return response()->json(['kiosk' => $kiosk->fresh()]);
    }

    public function destroy(Kiosk $kiosk): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($kiosk->mapVersion);

        $kiosk->delete();

        return response()->json(['deleted' => true]);
    }
}

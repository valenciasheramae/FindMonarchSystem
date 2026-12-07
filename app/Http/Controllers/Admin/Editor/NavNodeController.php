<?php

namespace App\Http\Controllers\Admin\Editor;

use App\Enums\NodeType;
use App\Http\Controllers\Controller;
use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Models\NavNode;
use App\Support\DraftMapGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CRUD endpoints for navigation graph nodes on draft floors or outdoor campus overview.
 */
class NavNodeController extends Controller
{
    public function store(Request $request, MapVersion $mapVersion): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($mapVersion);

        $validated = $request->validate([
            'building_id' => ['nullable', 'integer', 'exists:buildings,id'],
            'floor_id' => ['nullable', 'integer', 'exists:floors,id'],
            'is_outdoor' => ['sometimes', 'boolean'],
            'node_type' => ['required', Rule::enum(NodeType::class)],
            'label' => ['nullable', 'string', 'max:150'],
            'x' => ['required', 'numeric', 'min:0'],
            'y' => ['required', 'numeric', 'min:0'],
            'source_reference' => ['required', 'string', 'max:255'],
        ]);

        $node = DraftMapGuard::run(fn () => NavNode::query()->create([
            'map_version_id' => $mapVersion->id,
            'building_id' => $validated['building_id'] ?? null,
            'floor_id' => $validated['floor_id'] ?? null,
            'is_outdoor' => (bool) ($validated['is_outdoor'] ?? false),
            'node_type' => $validated['node_type'],
            'label' => $validated['label'] ?? null,
            'x' => round((float) $validated['x'], 4),
            'y' => round((float) $validated['y'], 4),
            'source_reference' => trim($validated['source_reference']),
            'is_verified' => false,
        ]));

        return response()->json(['nav_node' => $node], 201);
    }

    public function update(Request $request, NavNode $navNode): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($navNode->mapVersion);

        $validated = $request->validate([
            'node_type' => ['sometimes', Rule::enum(NodeType::class)],
            'label' => ['nullable', 'string', 'max:150'],
            'x' => ['sometimes', 'numeric', 'min:0'],
            'y' => ['sometimes', 'numeric', 'min:0'],
            'source_reference' => ['sometimes', 'string', 'max:255'],
        ]);

        if (isset($validated['x'])) {
            $validated['x'] = round((float) $validated['x'], 4);
        }
        if (isset($validated['y'])) {
            $validated['y'] = round((float) $validated['y'], 4);
        }

        DraftMapGuard::run(fn () => $navNode->update($validated));

        return response()->json(['nav_node' => $navNode->fresh()]);
    }

    public function destroy(NavNode $navNode): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($navNode->mapVersion);

        if (Kiosk::query()->where('assigned_node_id', $navNode->id)->exists()) {
            return response()->json([
                'message' => 'Cannot delete a node that has an assigned Kiosk. Reassign or delete the kiosk first.',
            ], 422);
        }

        $navNode->delete();

        return response()->json(['deleted' => true]);
    }
}

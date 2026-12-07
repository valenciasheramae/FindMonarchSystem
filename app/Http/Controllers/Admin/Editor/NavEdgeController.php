<?php

namespace App\Http\Controllers\Admin\Editor;

use App\Enums\EdgeType;
use App\Http\Controllers\Controller;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Support\DraftMapGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CRUD endpoints for directed/bidirectional navigation graph edges in a draft MapVersion.
 */
class NavEdgeController extends Controller
{
    public function store(Request $request, MapVersion $mapVersion): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($mapVersion);

        $validated = $request->validate([
            'from_node_id' => ['required', 'integer', 'exists:nav_nodes,id'],
            'to_node_id' => ['required', 'integer', 'exists:nav_nodes,id'],
            'edge_type' => ['required', Rule::enum(EdgeType::class)],
            'is_accessible' => ['sometimes', 'boolean'],
            'is_verified_accessible' => ['sometimes', 'boolean'],
            'one_way' => ['sometimes', 'boolean'],
            'is_closed' => ['sometimes', 'boolean'],
            'distance' => ['nullable', 'numeric', 'min:0'],
            'distance_is_verified' => ['sometimes', 'boolean'],
            'instruction_text' => ['required', 'string', 'max:255'],
            'reverse_instruction_text' => ['nullable', 'string', 'max:255'],
            'source_reference' => ['required', 'string', 'max:255'],
        ]);

        $distance = $validated['distance'] ?? $this->estimateDistanceBetweenNodes(
            (int) $validated['from_node_id'],
            (int) $validated['to_node_id'],
        );

        $edge = DraftMapGuard::run(fn () => NavEdge::query()->create([
            'map_version_id' => $mapVersion->id,
            'from_node_id' => (int) $validated['from_node_id'],
            'to_node_id' => (int) $validated['to_node_id'],
            'edge_type' => $validated['edge_type'],
            'is_accessible' => (bool) ($validated['is_accessible'] ?? false),
            'is_verified_accessible' => (bool) ($validated['is_verified_accessible'] ?? false),
            'one_way' => (bool) ($validated['one_way'] ?? false),
            'is_closed' => (bool) ($validated['is_closed'] ?? false),
            'distance' => round((float) $distance, 2),
            'distance_is_verified' => (bool) ($validated['distance_is_verified'] ?? false),
            'instruction_text' => trim($validated['instruction_text']),
            'reverse_instruction_text' => isset($validated['reverse_instruction_text']) ? trim($validated['reverse_instruction_text']) : null,
            'source_reference' => trim($validated['source_reference']),
            'is_verified' => false,
        ]));

        return response()->json(['nav_edge' => $edge], 201);
    }

    public function update(Request $request, NavEdge $navEdge): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($navEdge->mapVersion);

        $validated = $request->validate([
            'edge_type' => ['sometimes', Rule::enum(EdgeType::class)],
            'is_accessible' => ['sometimes', 'boolean'],
            'is_verified_accessible' => ['sometimes', 'boolean'],
            'one_way' => ['sometimes', 'boolean'],
            'is_closed' => ['sometimes', 'boolean'],
            'distance' => ['sometimes', 'numeric', 'min:0'],
            'distance_is_verified' => ['sometimes', 'boolean'],
            'instruction_text' => ['sometimes', 'string', 'max:255'],
            'reverse_instruction_text' => ['nullable', 'string', 'max:255'],
            'source_reference' => ['sometimes', 'string', 'max:255'],
        ]);

        if (isset($validated['distance'])) {
            $validated['distance'] = round((float) $validated['distance'], 2);
        }

        DraftMapGuard::run(fn () => $navEdge->update($validated));

        return response()->json(['nav_edge' => $navEdge->fresh()]);
    }

    public function destroy(NavEdge $navEdge): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($navEdge->mapVersion);

        $navEdge->delete();

        return response()->json(['deleted' => true]);
    }

    private function estimateDistanceBetweenNodes(int $fromNodeId, int $toNodeId): float
    {
        $from = NavNode::query()->with('floor')->find($fromNodeId);
        $to = NavNode::query()->with('floor')->find($toNodeId);

        if (! $from || ! $to) {
            return 0.0;
        }

        if ($from->floor_id !== null && $from->floor_id === $to->floor_id) {
            $px = hypot($to->x - $from->x, $to->y - $from->y);
            $metersPerPx = $from->floor?->scale_meters_per_px;

            return $metersPerPx ? round($px * $metersPerPx, 2) : round($px, 2);
        }

        return 0.0;
    }
}

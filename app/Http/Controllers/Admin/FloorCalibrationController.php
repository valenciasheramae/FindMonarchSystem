<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Floor;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Support\DraftMapGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Handles two-point floor-plan scale calibration while preserving NOT TO SCALE ESTIMATED rules.
 */
class FloorCalibrationController extends Controller
{
    public function update(Request $request, Floor $floor): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($floor->mapVersion);

        $validated = $request->validate([
            'point_a.x' => ['required', 'numeric', 'min:0'],
            'point_a.y' => ['required', 'numeric', 'min:0'],
            'point_b.x' => ['required', 'numeric', 'min:0'],
            'point_b.y' => ['required', 'numeric', 'min:0'],
            'reference_meters' => ['required', 'numeric', 'gt:0'],
            'is_not_to_scale' => ['required', 'boolean'],
            'scale_verified' => ['required', 'boolean'],
            'scale_note' => ['nullable', 'string', 'max:120'],
            'reestimate_unverified_edges' => ['sometimes', 'boolean'],
        ]);

        $dx = (float) $validated['point_b']['x'] - (float) $validated['point_a']['x'];
        $dy = (float) $validated['point_b']['y'] - (float) $validated['point_a']['y'];
        $pixelDistance = hypot($dx, $dy);

        if ($pixelDistance < 1.0) {
            return response()->json([
                'message' => 'Calibration points must be at least 1 pixel apart.',
                'errors' => ['point_b' => ['Calibration points must be at least 1 pixel apart.']],
            ], 422);
        }

        $metersPerPx = round(((float) $validated['reference_meters']) / $pixelDistance, 6);
        $isNotToScale = (bool) $validated['is_not_to_scale'];
        $scaleVerified = $isNotToScale ? false : (bool) $validated['scale_verified'];

        $calibrationPayload = [
            'point_a' => [
                'x' => round((float) $validated['point_a']['x'], 4),
                'y' => round((float) $validated['point_a']['y'], 4),
            ],
            'point_b' => [
                'x' => round((float) $validated['point_b']['x'], 4),
                'y' => round((float) $validated['point_b']['y'], 4),
            ],
            'reference_meters' => round((float) $validated['reference_meters'], 4),
            'pixel_distance' => round($pixelDistance, 4),
        ];

        $updatedEdgeCount = 0;

        DB::transaction(function () use (
            $floor,
            $metersPerPx,
            $isNotToScale,
            $scaleVerified,
            $validated,
            $calibrationPayload,
            &$updatedEdgeCount,
        ): void {
            $floor->update([
                'scale_meters_per_px' => $metersPerPx,
                'is_not_to_scale' => $isNotToScale,
                'scale_verified' => $scaleVerified,
                'scale_note' => $validated['scale_note'] ?? ($isNotToScale ? 'NOT TO SCALE (ESTIMATED)' : 'Calibrated'),
                'calibration_json' => $calibrationPayload,
            ]);

            if (! empty($validated['reestimate_unverified_edges'])) {
                $updatedEdgeCount = $this->reestimateSameFloorUnverifiedEdges($floor, $metersPerPx);
            }
        });

        return response()->json([
            'floor' => $floor->fresh(),
            'reestimated_edges_count' => $updatedEdgeCount,
        ]);
    }

    private function reestimateSameFloorUnverifiedEdges(Floor $floor, float $metersPerPx): int
    {
        $nodesById = NavNode::query()
            ->where('floor_id', $floor->id)
            ->get(['id', 'x', 'y'])
            ->keyBy('id');

        if ($nodesById->isEmpty()) {
            return 0;
        }

        $nodeIds = $nodesById->keys()->all();
        $edges = NavEdge::query()
            ->where('map_version_id', $floor->map_version_id)
            ->where('distance_is_verified', false)
            ->whereIn('from_node_id', $nodeIds)
            ->whereIn('to_node_id', $nodeIds)
            ->get();

        foreach ($edges as $edge) {
            $from = $nodesById->get($edge->from_node_id);
            $to = $nodesById->get($edge->to_node_id);
            if (! $from || ! $to) {
                continue;
            }

            $edgePx = hypot($to->x - $from->x, $to->y - $from->y);
            $edge->update([
                'distance' => round($edgePx * $metersPerPx, 2),
                'distance_is_verified' => false,
            ]);
        }

        return $edges->count();
    }
}

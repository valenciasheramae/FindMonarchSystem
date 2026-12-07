<?php

namespace App\Http\Controllers\Admin\Editor;

use App\Http\Controllers\Controller;
use App\Models\MapVersion;
use App\Models\Room;
use App\Support\DraftMapGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CRUD endpoints for rooms, facilities, staff-only flags, and polygon hotspots in a draft MapVersion.
 */
class RoomController extends Controller
{
    public function store(Request $request, MapVersion $mapVersion): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($mapVersion);

        $validated = $this->validateRoomPayload($request, isUpdate: false);
        [$centroidX, $centroidY] = $this->resolveHotspotPoint($validated);

        $room = DraftMapGuard::run(fn () => Room::query()->create([
            'map_version_id' => $mapVersion->id,
            'building_id' => (int) $validated['building_id'],
            'floor_id' => $validated['floor_id'] ?? null,
            'primary_node_id' => $validated['primary_node_id'] ?? null,
            'name' => trim($validated['name']),
            'room_number' => isset($validated['room_number']) && trim((string) $validated['room_number']) !== ''
                ? trim((string) $validated['room_number'])
                : null,
            'category' => trim($validated['category']),
            'aliases_json' => $validated['aliases_json'] ?? null,
            'keywords_text' => $validated['keywords_text'] ?? null,
            'area_sqm' => $validated['area_sqm'] ?? null,
            'staff_only' => (bool) ($validated['staff_only'] ?? false),
            'is_searchable' => (bool) ($validated['is_searchable'] ?? true),
            'hotspot_x' => $centroidX,
            'hotspot_y' => $centroidY,
            'hotspot_polygon_json' => $validated['hotspot_polygon_json'] ?? null,
            'source_reference' => trim($validated['source_reference']),
            'is_verified' => false,
        ]));

        return response()->json(['room' => $room], 201);
    }

    public function update(Request $request, Room $room): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($room->mapVersion);

        $validated = $this->validateRoomPayload($request, isUpdate: true);

        if (array_key_exists('room_number', $validated)) {
            $validated['room_number'] = $validated['room_number'] !== null && trim((string) $validated['room_number']) !== ''
                ? trim((string) $validated['room_number'])
                : null;
        }

        if (isset($validated['hotspot_polygon_json']) && ! isset($validated['hotspot_x']) && ! isset($validated['hotspot_y'])) {
            [$cx, $cy] = $this->resolveHotspotPoint($validated);
            $validated['hotspot_x'] = $cx;
            $validated['hotspot_y'] = $cy;
        }

        DraftMapGuard::run(fn () => $room->update($validated));

        return response()->json(['room' => $room->fresh()]);
    }

    public function destroy(Room $room): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($room->mapVersion);

        $room->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateRoomPayload(Request $request, bool $isUpdate): array
    {
        $req = $isUpdate ? 'sometimes' : 'required';

        return $request->validate([
            'building_id' => [$req, 'integer', 'exists:buildings,id'],
            'floor_id' => ['nullable', 'integer', 'exists:floors,id'],
            'primary_node_id' => ['nullable', 'integer', 'exists:nav_nodes,id'],
            'name' => [$req, 'string', 'max:150'],
            'room_number' => ['nullable', 'string', 'max:40'],
            'category' => [$req, 'string', 'max:40'],
            'aliases_json' => ['nullable', 'array'],
            'aliases_json.*' => ['string', 'max:100'],
            'keywords_text' => ['nullable', 'string', 'max:500'],
            'area_sqm' => ['nullable', 'numeric', 'min:0'],
            'staff_only' => ['sometimes', 'boolean'],
            'is_searchable' => ['sometimes', 'boolean'],
            'hotspot_x' => ['nullable', 'numeric', 'min:0'],
            'hotspot_y' => ['nullable', 'numeric', 'min:0'],
            'hotspot_polygon_json' => ['nullable', 'array', 'min:3'],
            'hotspot_polygon_json.*' => ['array', 'size:2'],
            'hotspot_polygon_json.*.*' => ['numeric', 'min:0'],
            'source_reference' => [$req, 'string', 'max:255'],
        ]);
    }

    /**
     * @param array<string, mixed> $validated
     * @return array{0: float|null, 1: float|null}
     */
    private function resolveHotspotPoint(array $validated): array
    {
        if (isset($validated['hotspot_x'], $validated['hotspot_y'])) {
            return [round((float) $validated['hotspot_x'], 4), round((float) $validated['hotspot_y'], 4)];
        }

        $polygon = $validated['hotspot_polygon_json'] ?? null;
        if (! is_array($polygon) || $polygon === []) {
            return [null, null];
        }

        $sumX = 0.0;
        $sumY = 0.0;
        foreach ($polygon as $point) {
            $sumX += (float) $point[0];
            $sumY += (float) $point[1];
        }
        $count = count($polygon);

        return [round($sumX / $count, 4), round($sumY / $count, 4)];
    }
}

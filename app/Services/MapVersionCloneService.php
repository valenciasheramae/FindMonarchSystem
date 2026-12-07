<?php

namespace App\Services;

use App\Enums\MapVersionStatus;
use App\Models\Building;
use App\Models\Floor;
use App\Models\FloorConnector;
use App\Models\FloorConnectorStop;
use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\Room;
use Illuminate\Support\Facades\DB;

/**
 * Clones any existing MapVersion (including Published or Archived versions) into an isolated editable Draft.
 */
final class MapVersionCloneService
{
    public function cloneToDraft(
        MapVersion $source,
        int $userId,
        ?string $label = null,
        ?string $notes = null,
        ?int $rolledBackFromVersionId = null,
    ): MapVersion {
        return DB::transaction(function () use ($source, $userId, $label, $notes, $rolledBackFromVersionId): MapVersion {
            $nextNumber = ((int) MapVersion::query()->lockForUpdate()->max('version_number')) + 1;
            $resolvedLabel = trim((string) ($label ?? ''));
            if ($resolvedLabel === '') {
                $resolvedLabel = mb_substr("v{$nextNumber} Draft (Cloned from v{$source->version_number})", 0, 120);
            }

            $clonedVersion = MapVersion::query()->create([
                'version_number' => $nextNumber,
                'label' => $resolvedLabel,
                'status' => MapVersionStatus::Draft,
                'notes' => $notes !== null && trim($notes) !== ''
                    ? trim($notes)
                    : "Cloned from MapVersion #{$source->id} (v{$source->version_number} — {$source->label}).",
                'created_by' => $userId,
                'cloned_from_version_id' => $source->id,
                'rolled_back_from_version_id' => $rolledBackFromVersionId,
            ]);

            $buildingMap = [];
            foreach (Building::query()->where('map_version_id', $source->id)->orderBy('id')->get() as $oldB) {
                $newB = Building::query()->create([
                    'map_version_id' => $clonedVersion->id,
                    'code' => $oldB->code,
                    'name' => $oldB->name,
                    'has_indoor_plans' => (bool) $oldB->has_indoor_plans,
                    'overview_x' => $oldB->overview_x,
                    'overview_y' => $oldB->overview_y,
                    'overview_box_json' => $oldB->overview_box_json,
                    'source_reference' => $oldB->source_reference,
                    'is_verified' => (bool) $oldB->is_verified,
                ]);
                $buildingMap[(int) $oldB->id] = (int) $newB->id;
            }

            $floorMap = [];
            foreach (Floor::query()->where('map_version_id', $source->id)->orderBy('id')->get() as $oldF) {
                $newF = Floor::query()->create([
                    'map_version_id' => $clonedVersion->id,
                    'building_id' => $buildingMap[(int) $oldF->building_id],
                    'display_name' => $oldF->display_name,
                    'level_order' => $oldF->level_order,
                    'image_disk' => $oldF->image_disk,
                    'image_path' => $oldF->image_path,
                    'image_width_px' => $oldF->image_width_px,
                    'image_height_px' => $oldF->image_height_px,
                    'public_image_disk' => $oldF->public_image_disk,
                    'public_image_path' => $oldF->public_image_path,
                    'public_image_width_px' => $oldF->public_image_width_px,
                    'public_image_height_px' => $oldF->public_image_height_px,
                    'public_viewport_transform_json' => $oldF->public_viewport_transform_json,
                    'scale_meters_per_px' => $oldF->scale_meters_per_px,
                    'is_not_to_scale' => (bool) $oldF->is_not_to_scale,
                    'scale_note' => $oldF->scale_note,
                    'scale_verified' => (bool) $oldF->scale_verified,
                    'calibration_json' => $oldF->calibration_json,
                    'source_reference' => $oldF->source_reference,
                    'is_verified' => (bool) $oldF->is_verified,
                ]);
                $floorMap[(int) $oldF->id] = (int) $newF->id;
            }

            $nodeMap = [];
            foreach (NavNode::query()->where('map_version_id', $source->id)->orderBy('id')->get() as $oldN) {
                $newN = NavNode::query()->create([
                    'map_version_id' => $clonedVersion->id,
                    'building_id' => $oldN->building_id !== null ? ($buildingMap[(int) $oldN->building_id] ?? null) : null,
                    'floor_id' => $oldN->floor_id !== null ? ($floorMap[(int) $oldN->floor_id] ?? null) : null,
                    'is_outdoor' => (bool) $oldN->is_outdoor,
                    'node_type' => $oldN->node_type,
                    'label' => $oldN->label,
                    'x' => $oldN->x,
                    'y' => $oldN->y,
                    'source_reference' => $oldN->source_reference,
                    'is_verified' => (bool) $oldN->is_verified,
                ]);
                $nodeMap[(int) $oldN->id] = (int) $newN->id;
            }

            foreach (Room::query()->where('map_version_id', $source->id)->orderBy('id')->get() as $oldR) {
                Room::query()->create([
                    'map_version_id' => $clonedVersion->id,
                    'building_id' => $buildingMap[(int) $oldR->building_id],
                    'floor_id' => $oldR->floor_id !== null ? ($floorMap[(int) $oldR->floor_id] ?? null) : null,
                    'primary_node_id' => $oldR->primary_node_id !== null ? ($nodeMap[(int) $oldR->primary_node_id] ?? null) : null,
                    'name' => $oldR->name,
                    'room_number' => $oldR->room_number,
                    'category' => $oldR->category,
                    'aliases_json' => $oldR->aliases_json,
                    'keywords_text' => $oldR->keywords_text,
                    'area_sqm' => $oldR->area_sqm,
                    'staff_only' => (bool) $oldR->staff_only,
                    'is_searchable' => (bool) $oldR->is_searchable,
                    'hotspot_x' => $oldR->hotspot_x,
                    'hotspot_y' => $oldR->hotspot_y,
                    'hotspot_polygon_json' => $oldR->hotspot_polygon_json,
                    'source_reference' => $oldR->source_reference,
                    'is_verified' => (bool) $oldR->is_verified,
                ]);
            }

            foreach (NavEdge::query()->where('map_version_id', $source->id)->orderBy('id')->get() as $oldE) {
                NavEdge::query()->create([
                    'map_version_id' => $clonedVersion->id,
                    'from_node_id' => $nodeMap[(int) $oldE->from_node_id],
                    'to_node_id' => $nodeMap[(int) $oldE->to_node_id],
                    'edge_type' => $oldE->edge_type,
                    'is_accessible' => (bool) $oldE->is_accessible,
                    'is_verified_accessible' => (bool) $oldE->is_verified_accessible,
                    'one_way' => (bool) $oldE->one_way,
                    'is_closed' => (bool) $oldE->is_closed,
                    'distance' => $oldE->distance,
                    'distance_is_verified' => (bool) $oldE->distance_is_verified,
                    'instruction_text' => $oldE->instruction_text,
                    'reverse_instruction_text' => $oldE->reverse_instruction_text,
                    'source_reference' => $oldE->source_reference,
                    'is_verified' => (bool) $oldE->is_verified,
                ]);
            }

            $connectorMap = [];
            foreach (FloorConnector::query()->where('map_version_id', $source->id)->orderBy('id')->get() as $oldC) {
                $newC = FloorConnector::query()->create([
                    'map_version_id' => $clonedVersion->id,
                    'building_id' => $buildingMap[(int) $oldC->building_id],
                    'name' => $oldC->name,
                    'connector_type' => $oldC->connector_type,
                    'is_accessible' => (bool) $oldC->is_accessible,
                    'is_verified_accessible' => (bool) $oldC->is_verified_accessible,
                    'source_reference' => $oldC->source_reference,
                    'is_verified' => (bool) $oldC->is_verified,
                ]);
                $connectorMap[(int) $oldC->id] = (int) $newC->id;
            }

            if ($connectorMap !== []) {
                foreach (
                    FloorConnectorStop::query()
                        ->whereIn('floor_connector_id', array_keys($connectorMap))
                        ->orderBy('id')
                        ->get() as $oldS
                ) {
                    FloorConnectorStop::query()->create([
                        'floor_connector_id' => $connectorMap[(int) $oldS->floor_connector_id],
                        'floor_id' => $floorMap[(int) $oldS->floor_id],
                        'nav_node_id' => $nodeMap[(int) $oldS->nav_node_id],
                        'can_go_up' => (bool) $oldS->can_go_up,
                        'can_go_down' => (bool) $oldS->can_go_down,
                        'is_verified' => (bool) $oldS->is_verified,
                    ]);
                }
            }

            foreach (Kiosk::query()->where('map_version_id', $source->id)->orderBy('id')->get() as $oldK) {
                Kiosk::query()->create([
                    'map_version_id' => $clonedVersion->id,
                    'building_id' => $oldK->building_id !== null ? ($buildingMap[(int) $oldK->building_id] ?? null) : null,
                    'floor_id' => $oldK->floor_id !== null ? ($floorMap[(int) $oldK->floor_id] ?? null) : null,
                    'assigned_node_id' => $nodeMap[(int) $oldK->assigned_node_id],
                    'code' => $oldK->code,
                    'name' => $oldK->name,
                    'is_active' => (bool) $oldK->is_active,
                    'source_reference' => $oldK->source_reference,
                    'is_verified' => (bool) $oldK->is_verified,
                ]);
            }

            return $clonedVersion->fresh();
        });
    }
}

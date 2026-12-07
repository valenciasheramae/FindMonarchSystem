<?php

namespace App\Services;

use App\Enums\ConnectorType;
use App\Enums\EdgeType;
use App\Enums\MapVersionStatus;
use App\Enums\NodeType;
use App\Models\Building;
use App\Models\Floor;
use App\Models\FloorConnector;
use App\Models\FloorConnectorStop;
use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\Room;
use App\Models\User;
use App\Support\DraftMapGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Imports verified Phase 3 East Wing data and draft graph coordinates (CP-014) into a draft MapVersion.
 */
final class EastWingImporter
{
    private const SOURCE_TAG_BUILDING = '[SRC: LAYOUT/EASTWINGGroundFloor.png–EASTWING3rdFloor.png]';

    private const ESTIMATED_METERS_PER_PIXEL = 0.04;

    private const ESTIMATED_STAIR_FLIGHT_METERS = 4.50;

    /**
     * Import East Wing into either a specified draft version or a newly created draft MapVersion.
     *
     * @return array{
     *     map_version_id: int,
     *     version_number: int,
     *     label: string,
     *     building_id: int,
     *     floors: int,
     *     rooms: int,
     *     rooms_with_node: int,
     *     rooms_without_node: list<string>,
     *     nav_nodes: int,
     *     nav_edges: int,
     *     floor_connectors: int,
     *     floor_connector_stops: int
     * }
     */
    public function import(?MapVersion $targetVersion = null, ?User $actor = null, bool $replace = false): array
    {
        return DB::transaction(function () use ($targetVersion, $actor, $replace): array {
            $version = $this->resolveDraftVersion($targetVersion, $actor);

            $existingEast = Building::query()
                ->where('map_version_id', $version->id)
                ->where('code', 'EAST')
                ->first();

            if ($existingEast) {
                if (! $replace) {
                    throw new RuntimeException(
                        "Building EAST already exists in MapVersion #{$version->id}. Re-run with --replace or omit --map-version to create a new draft.",
                    );
                }

                $eastNodeIds = NavNode::query()
                    ->where('building_id', $existingEast->id)
                    ->pluck('id');
                if ($eastNodeIds->isNotEmpty()) {
                    Kiosk::query()->whereIn('assigned_node_id', $eastNodeIds)->delete();
                }
                $existingEast->delete();
            }

            $building = DraftMapGuard::run(fn () => Building::query()->create([
                'map_version_id' => $version->id,
                'code' => 'EAST',
                'name' => 'East Wing',
                'has_indoor_plans' => true,
                'source_reference' => self::SOURCE_TAG_BUILDING,
                'is_verified' => false,
            ]));

            /** @var array<int, Floor> $floorsByLevel */
            $floorsByLevel = [];
            foreach ($this->floorDefinitions() as $floorDef) {
                [$widthPx, $heightPx] = $this->resolvePrivateImageSize($floorDef['image_path']);
                $floorsByLevel[$floorDef['level_order']] = DraftMapGuard::run(fn () => Floor::query()->create([
                    'map_version_id' => $version->id,
                    'building_id' => $building->id,
                    'display_name' => $floorDef['display_name'],
                    'level_order' => $floorDef['level_order'],
                    'image_disk' => 'campus_maps',
                    'image_path' => $floorDef['image_path'],
                    'image_width_px' => $widthPx,
                    'image_height_px' => $heightPx,
                    'is_not_to_scale' => true,
                    'scale_verified' => false,
                    'scale_note' => 'NOT TO SCALE (ESTIMATED)',
                    'source_reference' => $floorDef['source_reference'],
                    'is_verified' => false,
                ]));
            }

            /** @var array<string, NavNode> $nodesByKey */
            $nodesByKey = [];
            foreach ($this->nodeDefinitions() as $nodeDef) {
                $floor = $floorsByLevel[$nodeDef['floor']];
                $nodesByKey[$nodeDef['key']] = DraftMapGuard::run(fn () => NavNode::query()->create([
                    'map_version_id' => $version->id,
                    'building_id' => $building->id,
                    'floor_id' => $floor->id,
                    'is_outdoor' => false,
                    'node_type' => $nodeDef['node_type'],
                    'label' => $nodeDef['label'],
                    'x' => $nodeDef['x'],
                    'y' => $nodeDef['y'],
                    'source_reference' => $nodeDef['source_reference'],
                    'is_verified' => false,
                ]));
            }

            $edgeCount = 0;
            foreach ($this->edgeDefinitions() as $edgeDef) {
                $fromNode = $nodesByKey[$edgeDef['from']];
                $toNode = $nodesByKey[$edgeDef['to']];
                $distance = $edgeDef['edge_type'] === EdgeType::Stairs
                    ? self::ESTIMATED_STAIR_FLIGHT_METERS
                    : $this->estimatePlanDistance($fromNode, $toNode);

                DraftMapGuard::run(fn () => NavEdge::query()->create([
                    'map_version_id' => $version->id,
                    'from_node_id' => $fromNode->id,
                    'to_node_id' => $toNode->id,
                    'edge_type' => $edgeDef['edge_type'],
                    'is_accessible' => $edgeDef['is_accessible'],
                    'is_verified_accessible' => $edgeDef['is_verified_accessible'],
                    'one_way' => false,
                    'is_closed' => $edgeDef['is_closed'],
                    'distance' => $distance,
                    'distance_is_verified' => false,
                    'instruction_text' => $edgeDef['instruction'],
                    'reverse_instruction_text' => $edgeDef['reverse_instruction'],
                    'source_reference' => $edgeDef['source_reference'],
                    'is_verified' => false,
                ]));
                $edgeCount++;
            }

            $roomsCount = 0;
            $roomsWithNode = 0;
            /** @var list<string> $roomsWithoutNode */
            $roomsWithoutNode = [];

            foreach ($this->roomDefinitions() as $roomDef) {
                $floor = $floorsByLevel[$roomDef['floor']];
                $primaryNodeId = $roomDef['node_key'] !== null
                    ? $nodesByKey[$roomDef['node_key']]->id
                    : null;

                [$centroidX, $centroidY] = $this->polygonCentroid($roomDef['polygon']);

                DraftMapGuard::run(fn () => Room::query()->create([
                    'map_version_id' => $version->id,
                    'building_id' => $building->id,
                    'floor_id' => $floor->id,
                    'primary_node_id' => $primaryNodeId,
                    'name' => $roomDef['name'],
                    'room_number' => $roomDef['room_number'],
                    'category' => $roomDef['category'],
                    'aliases_json' => $roomDef['aliases'] !== [] ? $roomDef['aliases'] : null,
                    'area_sqm' => $roomDef['area_sqm'],
                    'staff_only' => $roomDef['staff_only'],
                    'is_searchable' => true,
                    'hotspot_x' => $centroidX,
                    'hotspot_y' => $centroidY,
                    'hotspot_polygon_json' => $roomDef['polygon'],
                    'source_reference' => $roomDef['source_reference'],
                    'is_verified' => false,
                ]));

                $roomsCount++;
                if ($primaryNodeId !== null) {
                    $roomsWithNode++;
                } else {
                    $roomsWithoutNode[] = "{$floor->display_name}: {$roomDef['name']}";
                }
            }

            $connectorCount = 0;
            $stopCount = 0;
            foreach ($this->connectorDefinitions() as $connDef) {
                $connector = DraftMapGuard::run(fn () => FloorConnector::query()->create([
                    'map_version_id' => $version->id,
                    'building_id' => $building->id,
                    'name' => $connDef['name'],
                    'connector_type' => ConnectorType::Stairs,
                    'is_accessible' => false,
                    'is_verified_accessible' => false,
                    'source_reference' => $connDef['source_reference'],
                    'is_verified' => false,
                ]));
                $connectorCount++;

                foreach ($connDef['stops'] as $stopDef) {
                    $floor = $floorsByLevel[$stopDef['floor']];
                    $node = $nodesByKey[$stopDef['node_key']];
                    DraftMapGuard::run(fn () => FloorConnectorStop::query()->create([
                        'floor_connector_id' => $connector->id,
                        'floor_id' => $floor->id,
                        'nav_node_id' => $node->id,
                        'can_go_up' => $stopDef['up'],
                        'can_go_down' => $stopDef['down'],
                        'is_verified' => false,
                    ]));
                    $stopCount++;
                }
            }

            return [
                'map_version_id' => $version->id,
                'version_number' => $version->version_number,
                'label' => $version->label,
                'building_id' => $building->id,
                'floors' => count($floorsByLevel),
                'rooms' => $roomsCount,
                'rooms_with_node' => $roomsWithNode,
                'rooms_without_node' => $roomsWithoutNode,
                'nav_nodes' => count($nodesByKey),
                'nav_edges' => $edgeCount,
                'floor_connectors' => $connectorCount,
                'floor_connector_stops' => $stopCount,
            ];
        });
    }

    private function resolveDraftVersion(?MapVersion $targetVersion, ?User $actor): MapVersion
    {
        if ($targetVersion !== null) {
            DraftMapGuard::assertEditableVersion($targetVersion);

            return $targetVersion;
        }

        $nextNumber = ((int) MapVersion::query()->max('version_number')) + 1;

        return MapVersion::query()->create([
            'version_number' => $nextNumber,
            'label' => 'East Wing Verified Draft (CP-014)',
            'status' => MapVersionStatus::Draft,
            'notes' => 'Phase 5 East Wing data imported under D-2 (coordinates require editor confirmation before publishing).',
            'created_by' => $actor?->id,
        ]);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function resolvePrivateImageSize(string $relativePath): array
    {
        $disk = Storage::disk('campus_maps');
        if (! $disk->exists($relativePath)) {
            throw new RuntimeException("Required East Wing floor plan PNG '{$relativePath}' is missing from campus_maps disk.");
        }

        $dimensions = @getimagesize($disk->path($relativePath));
        if (! is_array($dimensions) || $dimensions[0] < 1 || $dimensions[1] < 1) {
            throw new RuntimeException("Could not read PNG pixel dimensions for '{$relativePath}'.");
        }

        return [(int) $dimensions[0], (int) $dimensions[1]];
    }

    private function estimatePlanDistance(NavNode $from, NavNode $to): float
    {
        $px = hypot((float) $to->x - (float) $from->x, (float) $to->y - (float) $from->y);

        return max(1.0, round($px * self::ESTIMATED_METERS_PER_PIXEL, 2));
    }

    /**
     * @param list<array{0: float, 1: float}> $polygon
     * @return array{0: float, 1: float}
     */
    private function polygonCentroid(array $polygon): array
    {
        $count = count($polygon);
        $sumX = 0.0;
        $sumY = 0.0;
        foreach ($polygon as $point) {
            $sumX += $point[0];
            $sumY += $point[1];
        }

        return [round($sumX / $count, 4), round($sumY / $count, 4)];
    }

    /**
     * @return list<array{level_order: int, display_name: string, image_path: string, source_reference: string}>
     */
    private function floorDefinitions(): array
    {
        return [
            ['level_order' => 1, 'display_name' => 'EAST WING FIRST FLOOR', 'image_path' => 'EASTWINGGroundFloor.png', 'source_reference' => '[SRC: LAYOUT/EASTWINGGroundFloor.png, EAST WING FIRST FLOOR]'],
            ['level_order' => 2, 'display_name' => 'EAST WING SECOND FLOOR', 'image_path' => 'EASTWING2ndFloor.png', 'source_reference' => '[SRC: LAYOUT/EASTWING2ndFloor.png, EAST WING SECOND FLOOR]'],
            ['level_order' => 3, 'display_name' => 'EAST WING THIRD FLOOR', 'image_path' => 'EASTWING3rdFloor.png', 'source_reference' => '[SRC: LAYOUT/EASTWING3rdFloor.png, EAST WING THIRD FLOOR]'],
        ];
    }

    /**
     * @return list<array{
     *     floor: int,
     *     name: string,
     *     room_number: string|null,
     *     area_sqm: float|null,
     *     category: string,
     *     staff_only: bool,
     *     aliases: list<string>,
     *     node_key: string|null,
     *     polygon: list<array{0: float, 1: float}>,
     *     source_reference: string
     * }>
     */
    private function roomDefinitions(): array
    {
        return array_merge(
            $this->firstFloorRooms(),
            $this->secondFloorRooms(),
            $this->thirdFloorRooms(),
        );
    }

    /**
     * @param list<array{0: float, 1: float}> $polygon
     */
    private function r(
        int $floor,
        string $name,
        ?string $roomNumber,
        ?float $areaSqm,
        string $category,
        bool $staffOnly,
        array $aliases,
        ?string $nodeKey,
        array $polygon,
        string $sourceReference,
    ): array {
        return [
            'floor' => $floor,
            'name' => $name,
            'room_number' => $roomNumber,
            'area_sqm' => $areaSqm,
            'category' => $category,
            'staff_only' => $staffOnly,
            'aliases' => $aliases,
            'node_key' => $nodeKey,
            'polygon' => $polygon,
            'source_reference' => $sourceReference,
        ];
    }

    /**
     * First Floor: 8 named rooms + 2 Restrooms = 10 rooms.
     */
    private function firstFloorRooms(): array
    {
        $src = 'LAYOUT/EASTWINGGroundFloor.png';

        return [
            $this->r(1, "HIGHSCHOOL DEPUTY PRINCIPAL'S OFFICE", null, null, 'office', false, ['HS Deputy Principal', 'High School Deputy Principal'], null, [[276, 156], [356, 156], [356, 212], [276, 212]], "[SRC: {$src}, HIGHSCHOOL DEPUTY PRINCIPAL'S OFFICE]"),
            $this->r(1, 'CONFERENCE ROOM', null, null, 'conference', true, ['East Wing Conference Room'], 'EW1-N-CONF', [[235, 212], [356, 212], [356, 254], [235, 254]], "[SRC: {$src}, CONFERENCE ROOM]"),
            $this->r(1, 'FACULTY LOUNGE', null, null, 'lounge', true, [], 'EW1-N-LOUNGE', [[296, 254], [356, 254], [356, 318], [296, 318]], "[SRC: {$src}, FACULTY LOUNGE]"),
            $this->r(1, 'FACULTY OFFICE', null, 169.51, 'office', false, ['East Wing Faculty', 'High School Faculty'], 'EW1-N-FACULTY', [[356, 156], [490, 156], [490, 326], [592, 326], [592, 436], [235, 436], [235, 318], [356, 318]], "[SRC: {$src}, FACULTY OFFICE 169.51 sqm]"),
            $this->r(1, "PRINCIPAL'S OFFICE", null, null, 'office', false, ['HS Principal', 'Principal'], 'EW1-N-PRINCIPAL', [[490, 156], [592, 156], [592, 226], [490, 226]], "[SRC: {$src}, PRINCIPAL'S OFFICE]"),
            $this->r(1, "VISITOR'S LOUNGE", null, null, 'lounge', false, ['Visitors Lounge'], 'EW1-N-VISITOR', [[490, 226], [542, 226], [542, 294], [490, 294]], "[SRC: {$src}, VISITOR'S LOUNGE]"),
            $this->r(1, "PRINCIPAL SECRETARY'S OFFICE", null, null, 'office', false, ['Principal Secretary'], 'EW1-N-SEC', [[542, 226], [592, 226], [592, 294], [542, 294]], "[SRC: {$src}, PRINCIPAL SECRETARY'S OFFICE]"),
            $this->r(1, 'PR OFFICE', null, null, 'office', false, ['Public Relations', 'East Wing PR'], 'EW1-N-PR', [[594, 156], [685, 156], [685, 294], [594, 294]], "[SRC: {$src}, PR OFFICE]"),
            $this->r(1, 'Restroom (1st Floor Northeast)', null, null, 'restroom', false, ['CR', 'Comfort Room', 'Restroom'], 'EW1-N-WC-NE', [[685, 156], [760, 156], [760, 294], [685, 294]], "[SRC: {$src}, Northeast restroom block]"),
            $this->r(1, 'Restroom (1st Floor Southeast)', null, null, 'restroom', false, ['CR', 'Comfort Room', 'Restroom'], 'EW1-N-WC-SE', [[685, 294], [790, 294], [790, 390], [685, 390]], "[SRC: {$src}, Southeast restroom block]"),
        ];
    }

    /**
     * Second Floor: 7 named rooms + 1 Restroom = 8 rooms.
     */
    private function secondFloorRooms(): array
    {
        $src = 'LAYOUT/EASTWING2ndFloor.png';

        return [
            $this->r(2, 'ROOM 206', '206', 36.76, 'classroom', false, ['East Wing 206', 'Rm 206'], 'EW2-N-206', [[212, 136], [330, 136], [330, 250], [212, 250]], "[SRC: {$src}, ROOM 206 36.76 sqm]"),
            $this->r(2, 'ROOM 204', '204', 36.23, 'classroom', false, ['East Wing 204', 'Rm 204'], 'EW2-N-204', [[330, 136], [448, 136], [448, 250], [330, 250]], "[SRC: {$src}, ROOM 204 36.23 sqm]"),
            $this->r(2, 'ROOM 202', '202', 36.61, 'classroom', false, ['East Wing 202', 'Rm 202'], 'EW2-N-202', [[448, 136], [566, 136], [566, 250], [448, 250]], "[SRC: {$src}, ROOM 202 36.61 sqm]"),
            $this->r(2, 'ADMIN OFFICE', null, 40.13, 'office', true, ['East Wing Admin Office'], 'EW2-N-ADMIN', [[568, 136], [732, 136], [732, 250], [568, 250]], "[SRC: {$src}, ADMIN OFFICE 40.13 sqm]"),
            $this->r(2, 'ROOM 205', '205', 36.71, 'classroom', false, ['East Wing 205', 'Rm 205'], 'EW2-N-205', [[212, 282], [330, 282], [330, 408], [212, 408]], "[SRC: {$src}, ROOM 205 36.71 sqm]"),
            $this->r(2, 'ROOM 203', '203', 36.56, 'classroom', false, ['East Wing 203', 'Rm 203'], 'EW2-N-203', [[330, 282], [448, 282], [448, 408], [330, 408]], "[SRC: {$src}, ROOM 203 36.56 sqm]"),
            $this->r(2, 'ROOM 201', '201', 36.54, 'classroom', false, ['East Wing 201', 'Rm 201'], 'EW2-N-201', [[448, 282], [566, 282], [566, 408], [448, 408]], "[SRC: {$src}, ROOM 201 36.54 sqm]"),
            $this->r(2, 'Restroom (2nd Floor East)', null, null, 'restroom', false, ['CR', 'Comfort Room', 'Restroom'], 'EW2-N-WC', [[660, 252], [776, 252], [776, 344], [660, 344]], "[SRC: {$src}, East multi-stall restroom block]"),
        ];
    }

    /**
     * Third Floor: 8 named rooms + 1 Restroom = 9 rooms.
     */
    private function thirdFloorRooms(): array
    {
        $src = 'LAYOUT/EASTWING3rdFloor.png';

        return [
            $this->r(3, 'ROOM 306', '306', 37.46, 'classroom', false, ['East Wing 306', 'Rm 306'], 'EW3-N-306', [[194, 150], [312, 150], [312, 272], [194, 272]], "[SRC: {$src}, ROOM 306 37.46 sqm]"),
            $this->r(3, 'ROOM 304B', '304B', 18.08, 'classroom', false, ['East Wing 304B', 'Rm 304B'], 'EW3-N-304B', [[312, 150], [370, 150], [370, 272], [312, 272]], "[SRC: {$src}, ROOM 304B 18.08 sqm]"),
            $this->r(3, 'ROOM 304A', '304A', 18.78, 'classroom', false, ['East Wing 304A', 'Rm 304A'], 'EW3-N-304A', [[370, 150], [430, 150], [430, 272], [370, 272]], "[SRC: {$src}, ROOM 304A 18.78 sqm]"),
            $this->r(3, 'ROOM 302', '302', 37.45, 'classroom', false, ['East Wing 302', 'Rm 302'], 'EW3-N-302', [[430, 150], [548, 150], [548, 272], [430, 272]], "[SRC: {$src}, ROOM 302 37.45 sqm]"),
            $this->r(3, 'CAPS OFFICE', null, 25.28, 'office', true, ['East Wing CAPS', 'CAPS'], 'EW3-N-CAPS', [[550, 150], [728, 150], [728, 272], [550, 272]], "[SRC: {$src}, CAPS OFFICE 25.28 sqm]"),
            $this->r(3, 'ROOM 305', '305', 37.79, 'classroom', false, ['East Wing 305', 'Rm 305'], 'EW3-N-305', [[194, 300], [312, 300], [312, 430], [194, 430]], "[SRC: {$src}, ROOM 305 37.79 sqm]"),
            $this->r(3, 'ROOM 303', '303', 37.61, 'classroom', false, ['East Wing 303', 'Rm 303'], 'EW3-N-303', [[312, 300], [430, 300], [430, 430], [312, 430]], "[SRC: {$src}, ROOM 303 37.61 sqm]"),
            $this->r(3, 'ROOM 301', '301', 37.92, 'classroom', false, ['East Wing 301', 'Rm 301'], 'EW3-N-301', [[430, 300], [548, 300], [548, 430], [430, 430]], "[SRC: {$src}, ROOM 301 37.92 sqm]"),
            $this->r(3, 'Restroom (3rd Floor East)', null, null, 'restroom', false, ['CR', 'Comfort Room', 'Restroom'], 'EW3-N-WC', [[642, 272], [754, 272], [754, 368], [642, 368]], "[SRC: {$src}, East multi-stall restroom block]"),
        ];
    }

    /**
     * @return list<array{key: string, floor: int, node_type: NodeType, label: string, x: float, y: float, source_reference: string}>
     */
    private function nodeDefinitions(): array
    {
        $f1 = '[SRC: LAYOUT/EASTWINGGroundFloor.png]';
        $f2 = '[SRC: LAYOUT/EASTWING2ndFloor.png]';
        $f3 = '[SRC: LAYOUT/EASTWING3rdFloor.png]';

        return [
            // First Floor (15 nodes)
            $this->n('EW1-N-MAIN-ENT', 1, NodeType::BuildingEntrance, 'East Wing South Main Entrance', 636, 386, $f1),
            $this->n('EW1-N-LOBBY', 1, NodeType::Hallway, 'East Wing 1F Lobby', 636, 314, $f1),
            $this->n('EW1-N-WC-SE', 1, NodeType::RoomEntry, 'Restroom (1st Floor Southeast)', 690, 380, $f1),
            $this->n('EW1-N-STAIRS2', 1, NodeType::Stairs, 'Stairway 2 (East 1F)', 662, 326, $f1),
            $this->n('EW1-N-HALL', 1, NodeType::Hallway, 'East Wing 1F Office Corridor', 560, 306, $f1),
            $this->n('EW1-N-FACULTY', 1, NodeType::RoomEntry, 'FACULTY OFFICE Entry', 430, 306, $f1),
            $this->n('EW1-N-CONF', 1, NodeType::RoomEntry, 'CONFERENCE ROOM Entry', 358, 240, $f1),
            $this->n('EW1-N-LOUNGE', 1, NodeType::RoomEntry, 'FACULTY LOUNGE Entry', 326, 320, $f1),
            $this->n('EW1-N-SEC', 1, NodeType::RoomEntry, "PRINCIPAL SECRETARY'S OFFICE Entry", 584, 298, $f1),
            $this->n('EW1-N-VISITOR', 1, NodeType::RoomEntry, "VISITOR'S LOUNGE Entry", 542, 260, $f1),
            $this->n('EW1-N-PRINCIPAL', 1, NodeType::RoomEntry, "PRINCIPAL'S OFFICE Entry", 572, 226, $f1),
            $this->n('EW1-N-PR', 1, NodeType::RoomEntry, 'PR OFFICE Entry', 604, 298, $f1),
            $this->n('EW1-N-VEST-NE', 1, NodeType::Hallway, 'East Wing 1F NE Restroom / Stairway Vestibule', 724, 286, $f1),
            $this->n('EW1-N-WC-NE', 1, NodeType::RoomEntry, 'Restroom (1st Floor Northeast)', 724, 262, $f1),
            $this->n('EW1-N-STAIRS1', 1, NodeType::Stairs, 'Stairway 1 NE (1F — Staff & Emergency)', 776, 260, $f1),

            // Second Floor (15 nodes)
            $this->n('EW2-N-CZ-PORTAL', 2, NodeType::Door, 'Center Zone 2F Portal (East Wing)', 216, 265, $f2),
            $this->n('EW2-N-COR-W', 2, NodeType::Hallway, 'East 2F Corridor West', 280, 265, $f2),
            $this->n('EW2-N-206', 2, NodeType::RoomEntry, 'ROOM 206 Entry', 240, 252, $f2),
            $this->n('EW2-N-205', 2, NodeType::RoomEntry, 'ROOM 205 Entry', 316, 276, $f2),
            $this->n('EW2-N-COR-M', 2, NodeType::Hallway, 'East 2F Corridor Mid', 400, 265, $f2),
            $this->n('EW2-N-204', 2, NodeType::RoomEntry, 'ROOM 204 Entry', 355, 252, $f2),
            $this->n('EW2-N-203', 2, NodeType::RoomEntry, 'ROOM 203 Entry', 434, 276, $f2),
            $this->n('EW2-N-COR-E', 2, NodeType::Hallway, 'East 2F Corridor East', 552, 265, $f2),
            $this->n('EW2-N-202', 2, NodeType::RoomEntry, 'ROOM 202 Entry', 540, 252, $f2),
            $this->n('EW2-N-201', 2, NodeType::RoomEntry, 'ROOM 201 Entry', 552, 276, $f2),
            $this->n('EW2-N-LOBBY', 2, NodeType::Hallway, 'East 2F Stairway 2 Lobby', 594, 282, $f2),
            $this->n('EW2-N-WC', 2, NodeType::RoomEntry, 'Restroom (2nd Floor East)', 695, 344, $f2),
            $this->n('EW2-N-STAIRS2', 2, NodeType::Stairs, 'Stairway 2 (East 2F)', 636, 300, $f2),
            $this->n('EW2-N-ADMIN', 2, NodeType::RoomEntry, 'ADMIN OFFICE Entry', 582, 254, $f2),
            $this->n('EW2-N-STAIRS1', 2, NodeType::Stairs, 'Stairway 1 NE (2F — Staff & Emergency)', 750, 232, $f2),

            // Third Floor (16 nodes)
            $this->n('EW3-N-CZ-PORTAL', 3, NodeType::Door, 'Center Zone 3F Portal (East Wing)', 198, 285, $f3),
            $this->n('EW3-N-COR-W', 3, NodeType::Hallway, 'East 3F Corridor West', 296, 285, $f3),
            $this->n('EW3-N-306', 3, NodeType::RoomEntry, 'ROOM 306 Entry', 296, 274, $f3),
            $this->n('EW3-N-305', 3, NodeType::RoomEntry, 'ROOM 305 Entry', 296, 296, $f3),
            $this->n('EW3-N-304B', 3, NodeType::RoomEntry, 'ROOM 304B Entry', 322, 274, $f3),
            $this->n('EW3-N-COR-M', 3, NodeType::Hallway, 'East 3F Corridor Mid', 405, 285, $f3),
            $this->n('EW3-N-304A', 3, NodeType::RoomEntry, 'ROOM 304A Entry', 416, 274, $f3),
            $this->n('EW3-N-303', 3, NodeType::RoomEntry, 'ROOM 303 Entry', 395, 296, $f3),
            $this->n('EW3-N-COR-E', 3, NodeType::Hallway, 'East 3F Corridor East', 532, 285, $f3),
            $this->n('EW3-N-302', 3, NodeType::RoomEntry, 'ROOM 302 Entry', 532, 274, $f3),
            $this->n('EW3-N-301', 3, NodeType::RoomEntry, 'ROOM 301 Entry', 532, 296, $f3),
            $this->n('EW3-N-LOBBY', 3, NodeType::Hallway, 'East 3F Stairway 2 Lobby', 576, 300, $f3),
            $this->n('EW3-N-WC', 3, NodeType::RoomEntry, 'Restroom (3rd Floor East)', 676, 366, $f3),
            $this->n('EW3-N-STAIRS2', 3, NodeType::Stairs, 'Stairway 2 (East 3F)', 618, 326, $f3),
            $this->n('EW3-N-CAPS', 3, NodeType::RoomEntry, 'CAPS OFFICE (3F) Entry', 562, 276, $f3),
            $this->n('EW3-N-STAIRS1', 3, NodeType::Stairs, 'Stairway 1 NE (3F — Staff & Emergency)', 736, 240, $f3),
        ];
    }

    private function n(
        string $key,
        int $floor,
        NodeType $type,
        string $label,
        float $x,
        float $y,
        string $sourceReference,
    ): array {
        return [
            'key' => $key,
            'floor' => $floor,
            'node_type' => $type,
            'label' => $label,
            'x' => $x,
            'y' => $y,
            'source_reference' => $sourceReference,
        ];
    }

    /**
     * @return list<array{from: string, to: string, edge_type: EdgeType, is_accessible: bool, is_verified_accessible: bool, is_closed: bool, instruction: string, reverse_instruction: string, source_reference: string}>
     */
    private function edgeDefinitions(): array
    {
        $f1 = '[SRC: LAYOUT/EASTWINGGroundFloor.png]';
        $f2 = '[SRC: LAYOUT/EASTWING2ndFloor.png]';
        $f3 = '[SRC: LAYOUT/EASTWING3rdFloor.png]';

        return [
            // 1st Floor (14 verified accessible level edges)
            $this->e('EW1-N-MAIN-ENT', 'EW1-N-LOBBY', EdgeType::Door, true, true, false, 'Enter East Wing step-free south Main Entrance into lobby', 'Exit East Wing via south Main Entrance', $f1),
            $this->e('EW1-N-LOBBY', 'EW1-N-WC-SE', EdgeType::Door, true, true, false, 'Enter East Wing 1st Floor Southeast Restrooms', 'Exit Southeast Restrooms into lobby', $f1),
            $this->e('EW1-N-LOBBY', 'EW1-N-STAIRS2', EdgeType::Hallway, true, true, false, 'Approach 1F Stairway 2 landing', 'Return to 1F Main Entrance lobby', $f1),
            $this->e('EW1-N-LOBBY', 'EW1-N-HALL', EdgeType::Hallway, true, true, false, 'Walk west along East Wing 1F hallway', 'Walk east to 1F Main Entrance lobby', $f1),
            $this->e('EW1-N-HALL', 'EW1-N-FACULTY', EdgeType::Door, true, true, false, 'Enter Faculty Office via double doors', 'Exit Faculty Office into 1F hallway', $f1),
            $this->e('EW1-N-FACULTY', 'EW1-N-LOUNGE', EdgeType::Hallway, true, true, false, 'Enter Faculty Lounge from Faculty Office', 'Return into Faculty Office', $f1),
            $this->e('EW1-N-FACULTY', 'EW1-N-CONF', EdgeType::Door, true, true, false, 'Enter East Wing Conference Room', 'Exit Conference Room into Faculty Office', $f1),
            $this->e('EW1-N-HALL', 'EW1-N-SEC', EdgeType::Door, true, true, false, "Enter Principal Secretary's Office", "Exit Principal Secretary's Office into hallway", $f1),
            $this->e('EW1-N-SEC', 'EW1-N-VISITOR', EdgeType::Door, true, true, false, "Enter Visitor's Lounge", "Exit Visitor's Lounge into Secretary's Office", $f1),
            $this->e('EW1-N-SEC', 'EW1-N-PRINCIPAL', EdgeType::Door, true, true, false, "Enter Principal's Office", "Exit Principal's Office into Secretary's Office", $f1),
            $this->e('EW1-N-HALL', 'EW1-N-PR', EdgeType::Door, true, true, false, 'Enter PR Office', 'Exit PR Office into 1F hallway', $f1),
            $this->e('EW1-N-PR', 'EW1-N-VEST-NE', EdgeType::Door, true, true, false, 'Pass east from PR Office into northeast vestibule', 'Return west into PR Office', $f1),
            $this->e('EW1-N-VEST-NE', 'EW1-N-WC-NE', EdgeType::Door, true, true, false, 'Enter East Wing 1st Floor Northeast Restrooms', 'Exit Northeast Restrooms into vestibule', $f1),
            $this->e('EW1-N-VEST-NE', 'EW1-N-STAIRS1', EdgeType::Door, true, true, false, 'Approach 1F Northeast Stairway 1 (staff & emergency)', 'Return to northeast vestibule', $f1),

            // 2nd Floor (14 verified accessible level edges)
            $this->e('EW2-N-CZ-PORTAL', 'EW2-N-COR-W', EdgeType::Door, true, true, false, 'Enter East Wing 2F Corridor from Center Zone side', 'Walk west toward Center Zone 2F', $f2),
            $this->e('EW2-N-COR-W', 'EW2-N-206', EdgeType::Door, true, true, false, 'Enter Room 206', 'Exit Room 206 into 2F corridor', $f2),
            $this->e('EW2-N-COR-W', 'EW2-N-205', EdgeType::Door, true, true, false, 'Enter Room 205', 'Exit Room 205 into 2F corridor', $f2),
            $this->e('EW2-N-COR-W', 'EW2-N-COR-M', EdgeType::Hallway, true, true, false, 'Walk east along East Wing 2F corridor', 'Walk west along East Wing 2F corridor', $f2),
            $this->e('EW2-N-COR-M', 'EW2-N-204', EdgeType::Door, true, true, false, 'Enter Room 204', 'Exit Room 204 into 2F corridor', $f2),
            $this->e('EW2-N-COR-M', 'EW2-N-203', EdgeType::Door, true, true, false, 'Enter Room 203', 'Exit Room 203 into 2F corridor', $f2),
            $this->e('EW2-N-COR-M', 'EW2-N-COR-E', EdgeType::Hallway, true, true, false, 'Continue east along East Wing 2F corridor', 'Walk west toward middle 2F corridor', $f2),
            $this->e('EW2-N-COR-E', 'EW2-N-202', EdgeType::Door, true, true, false, 'Enter Room 202', 'Exit Room 202 into 2F corridor', $f2),
            $this->e('EW2-N-COR-E', 'EW2-N-201', EdgeType::Door, true, true, false, 'Enter Room 201', 'Exit Room 201 into 2F corridor', $f2),
            $this->e('EW2-N-COR-E', 'EW2-N-LOBBY', EdgeType::Hallway, true, true, false, 'Walk east into 2F Stairway 2 lobby', 'Walk west into 2F classroom corridor', $f2),
            $this->e('EW2-N-LOBBY', 'EW2-N-WC', EdgeType::Door, true, true, false, 'Enter 2nd Floor East Restrooms', 'Exit 2nd Floor East Restrooms into lobby', $f2),
            $this->e('EW2-N-LOBBY', 'EW2-N-STAIRS2', EdgeType::Hallway, true, true, false, 'Approach 2F Stairway 2 landing', 'Return to 2F Stairway 2 lobby', $f2),
            $this->e('EW2-N-LOBBY', 'EW2-N-ADMIN', EdgeType::Door, true, true, false, 'Enter 2F Admin Office', 'Exit 2F Admin Office into lobby', $f2),
            $this->e('EW2-N-ADMIN', 'EW2-N-STAIRS1', EdgeType::Door, true, true, false, 'Approach 2F Northeast Stairway 1 from Admin Office', 'Return into 2F Admin Office', $f2),

            // 3rd Floor (15 verified accessible level edges)
            $this->e('EW3-N-CZ-PORTAL', 'EW3-N-COR-W', EdgeType::Door, true, true, false, 'Enter East Wing 3F Corridor from Center Zone side', 'Walk west toward Center Zone 3F', $f3),
            $this->e('EW3-N-COR-W', 'EW3-N-306', EdgeType::Door, true, true, false, 'Enter Room 306', 'Exit Room 306 into 3F corridor', $f3),
            $this->e('EW3-N-COR-W', 'EW3-N-305', EdgeType::Door, true, true, false, 'Enter Room 305', 'Exit Room 305 into 3F corridor', $f3),
            $this->e('EW3-N-COR-W', 'EW3-N-304B', EdgeType::Door, true, true, false, 'Enter Room 304B', 'Exit Room 304B into 3F corridor', $f3),
            $this->e('EW3-N-COR-W', 'EW3-N-COR-M', EdgeType::Hallway, true, true, false, 'Walk east along East Wing 3F corridor', 'Walk west along East Wing 3F corridor', $f3),
            $this->e('EW3-N-COR-M', 'EW3-N-304A', EdgeType::Door, true, true, false, 'Enter Room 304A', 'Exit Room 304A into 3F corridor', $f3),
            $this->e('EW3-N-COR-M', 'EW3-N-303', EdgeType::Door, true, true, false, 'Enter Room 303', 'Exit Room 303 into 3F corridor', $f3),
            $this->e('EW3-N-COR-M', 'EW3-N-COR-E', EdgeType::Hallway, true, true, false, 'Continue east along East Wing 3F corridor', 'Walk west toward middle 3F corridor', $f3),
            $this->e('EW3-N-COR-E', 'EW3-N-302', EdgeType::Door, true, true, false, 'Enter Room 302', 'Exit Room 302 into 3F corridor', $f3),
            $this->e('EW3-N-COR-E', 'EW3-N-301', EdgeType::Door, true, true, false, 'Enter Room 301', 'Exit Room 301 into 3F corridor', $f3),
            $this->e('EW3-N-COR-E', 'EW3-N-LOBBY', EdgeType::Hallway, true, true, false, 'Walk east into 3F Stairway 2 lobby', 'Walk west into 3F classroom corridor', $f3),
            $this->e('EW3-N-LOBBY', 'EW3-N-WC', EdgeType::Door, true, true, false, 'Enter 3rd Floor East Restrooms', 'Exit 3rd Floor East Restrooms into lobby', $f3),
            $this->e('EW3-N-LOBBY', 'EW3-N-STAIRS2', EdgeType::Hallway, true, true, false, 'Approach 3F Stairway 2 landing', 'Return to 3F Stairway 2 lobby', $f3),
            $this->e('EW3-N-LOBBY', 'EW3-N-CAPS', EdgeType::Door, true, true, false, 'Enter 3F CAPS Office', 'Exit 3F CAPS Office into lobby', $f3),
            $this->e('EW3-N-CAPS', 'EW3-N-STAIRS1', EdgeType::Door, true, true, false, 'Approach 3F Northeast Stairway 1 from CAPS Office', 'Return into 3F CAPS Office', $f3),

            // Vertical Stairs: Stairway 2 (public stairs) & Stairway 1 NE (staff & emergency -> is_closed = true)
            $this->e('EW1-N-STAIRS2', 'EW2-N-STAIRS2', EdgeType::Stairs, false, false, false, 'Climb East Wing Stairway 2 up to 2nd Floor', 'Walk down East Wing Stairway 2 to 1st Floor', self::SOURCE_TAG_BUILDING),
            $this->e('EW2-N-STAIRS2', 'EW3-N-STAIRS2', EdgeType::Stairs, false, false, false, 'Climb East Wing Stairway 2 up to 3rd Floor', 'Walk down East Wing Stairway 2 to 2nd Floor', self::SOURCE_TAG_BUILDING),

            $this->e('EW1-N-STAIRS1', 'EW2-N-STAIRS1', EdgeType::Stairs, false, false, true, 'Staff & Emergency Stairway 1 up to 2F Admin Office (restricted)', 'Staff & Emergency Stairway 1 down to 1F PR Office (restricted)', self::SOURCE_TAG_BUILDING),
            $this->e('EW2-N-STAIRS1', 'EW3-N-STAIRS1', EdgeType::Stairs, false, false, true, 'Staff & Emergency Stairway 1 up to 3F CAPS Office (restricted)', 'Staff & Emergency Stairway 1 down to 2F Admin Office (restricted)', self::SOURCE_TAG_BUILDING),
        ];
    }

    /**
     * @return array{from: string, to: string, edge_type: EdgeType, is_accessible: bool, is_verified_accessible: bool, is_closed: bool, instruction: string, reverse_instruction: string, source_reference: string}
     */
    private function e(
        string $from,
        string $to,
        EdgeType $type,
        bool $accessible,
        bool $verifiedAccessible,
        bool $isClosed,
        string $instruction,
        string $reverseInstruction,
        string $sourceReference,
    ): array {
        return [
            'from' => $from,
            'to' => $to,
            'edge_type' => $type,
            'is_accessible' => $accessible,
            'is_verified_accessible' => $verifiedAccessible,
            'is_closed' => $isClosed,
            'instruction' => $instruction,
            'reverse_instruction' => $reverseInstruction,
            'source_reference' => $sourceReference,
        ];
    }

    /**
     * @return list<array{name: string, source_reference: string, stops: list<array{floor: int, node_key: string, up: bool, down: bool}>}>
     */
    private function connectorDefinitions(): array
    {
        return [
            [
                'name' => 'East Wing Stairway 2 (Main Public Stairs)',
                'source_reference' => self::SOURCE_TAG_BUILDING,
                'stops' => [
                    ['floor' => 1, 'node_key' => 'EW1-N-STAIRS2', 'up' => true, 'down' => false],
                    ['floor' => 2, 'node_key' => 'EW2-N-STAIRS2', 'up' => true, 'down' => true],
                    ['floor' => 3, 'node_key' => 'EW3-N-STAIRS2', 'up' => false, 'down' => true],
                ],
            ],
            [
                'name' => 'East Wing Stairway 1 (Northeast — Staff & Emergency Only)',
                'source_reference' => self::SOURCE_TAG_BUILDING,
                'stops' => [
                    ['floor' => 1, 'node_key' => 'EW1-N-STAIRS1', 'up' => true, 'down' => false],
                    ['floor' => 2, 'node_key' => 'EW2-N-STAIRS1', 'up' => true, 'down' => true],
                    ['floor' => 3, 'node_key' => 'EW3-N-STAIRS1', 'up' => false, 'down' => true],
                ],
            ],
        ];
    }
}

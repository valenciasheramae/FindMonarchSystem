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
 * Imports verified Phase 3 West Wing data and draft graph coordinates (CP-012) into a draft MapVersion.
 */
final class WestWingImporter
{
    private const SOURCE_TAG_BUILDING = '[SRC: LAYOUT/WESTWINGroundFloor.png–WESTWING6thFloor.png]';

    private const ESTIMATED_METERS_PER_PIXEL = 0.04;

    private const ESTIMATED_VERTICAL_FLIGHT_METERS = 4.50;

    /**
     * Import West Wing into either a specified draft version or a newly created draft MapVersion.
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

            $existingWest = Building::query()
                ->where('map_version_id', $version->id)
                ->where('code', 'WEST')
                ->first();

            if ($existingWest) {
                if (! $replace) {
                    throw new RuntimeException(
                        "Building WEST already exists in MapVersion #{$version->id}. Re-run with --replace or omit --map-version to create a new draft.",
                    );
                }

                $westNodeIds = NavNode::query()
                    ->where('building_id', $existingWest->id)
                    ->pluck('id');
                if ($westNodeIds->isNotEmpty()) {
                    Kiosk::query()->whereIn('assigned_node_id', $westNodeIds)->delete();
                }
                $existingWest->delete();
            }

            $building = DraftMapGuard::run(fn () => Building::query()->create([
                'map_version_id' => $version->id,
                'code' => 'WEST',
                'name' => 'West Wing',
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
                $isVertical = in_array($edgeDef['edge_type'], [EdgeType::Stairs, EdgeType::Elevator], true);
                $distance = $isVertical
                    ? self::ESTIMATED_VERTICAL_FLIGHT_METERS
                    : $this->estimatePlanDistance($fromNode, $toNode);

                DraftMapGuard::run(fn () => NavEdge::query()->create([
                    'map_version_id' => $version->id,
                    'from_node_id' => $fromNode->id,
                    'to_node_id' => $toNode->id,
                    'edge_type' => $edgeDef['edge_type'],
                    'is_accessible' => $edgeDef['is_accessible'],
                    'is_verified_accessible' => $edgeDef['is_verified_accessible'],
                    'one_way' => false,
                    'is_closed' => false,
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
                $primaryNodeId = $nodesByKey[$roomDef['node_key']]->id;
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
                $roomsWithNode++;
            }

            $connectorCount = 0;
            $stopCount = 0;
            foreach ($this->connectorDefinitions() as $connDef) {
                $connector = DraftMapGuard::run(fn () => FloorConnector::query()->create([
                    'map_version_id' => $version->id,
                    'building_id' => $building->id,
                    'name' => $connDef['name'],
                    'connector_type' => $connDef['connector_type'],
                    'is_accessible' => $connDef['is_accessible'],
                    'is_verified_accessible' => $connDef['is_verified_accessible'],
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
            'label' => 'West Wing Verified Draft (CP-012)',
            'status' => MapVersionStatus::Draft,
            'notes' => 'Phase 5 West Wing data imported under D-2 (coordinates require editor confirmation before publishing).',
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
            throw new RuntimeException("Required West Wing floor plan PNG '{$relativePath}' is missing from campus_maps disk.");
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
            ['level_order' => 1, 'display_name' => 'WEST WING GROUND FLOOR', 'image_path' => 'WESTWINGroundFloor.png', 'source_reference' => '[SRC: LAYOUT/WESTWINGroundFloor.png, WEST WING GROUND FLOOR]'],
            ['level_order' => 2, 'display_name' => 'WEST WING SECOND FLOOR', 'image_path' => 'WESTWING2ndFloor.png', 'source_reference' => '[SRC: LAYOUT/WESTWING2ndFloor.png, WEST WING SECOND FLOOR]'],
            ['level_order' => 3, 'display_name' => 'WEST WING THIRD FLOOR', 'image_path' => 'WESTWING3rdFloor.png', 'source_reference' => '[SRC: LAYOUT/WESTWING3rdFloor.png, WEST WING THIRD FLOOR]'],
            ['level_order' => 4, 'display_name' => 'WEST WING FOURTH FLOOR', 'image_path' => 'WESTWING4thFloor.png', 'source_reference' => '[SRC: LAYOUT/WESTWING4thFloor.png, WEST WING FOURTH FLOOR]'],
            ['level_order' => 5, 'display_name' => 'WEST WING FIFTH FLOOR', 'image_path' => 'WESTWING5thFloor.png', 'source_reference' => '[SRC: LAYOUT/WESTWING5thFloor.png, WEST WING FIFTH FLOOR]'],
            ['level_order' => 6, 'display_name' => 'WEST WING SIXTH FLOOR', 'image_path' => 'WESTWING6thFloor.png', 'source_reference' => '[SRC: LAYOUT/WESTWING6thFloor.png, WEST WING SIXTH FLOOR]'],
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
     *     node_key: string,
     *     polygon: list<array{0: float, 1: float}>,
     *     source_reference: string
     * }>
     */
    private function roomDefinitions(): array
    {
        return array_merge(
            $this->groundFloorRooms(),
            $this->typicalClassroomFloorRooms(2, 'LAYOUT/WESTWING2ndFloor.png', '2nd Floor', 'WW2', [
                ['217', 43.18], ['215', 44.15], ['213', 46.77], ['216', 41.66], ['214', 40.66],
            ]),
            $this->typicalClassroomFloorRooms(3, 'LAYOUT/WESTWING3rdFloor.png', '3rd Floor', 'WW3', [
                ['317', 43.18], ['315', 43.77], ['313', 47.08], ['316', 43.29], ['314', 41.12],
            ]),
            $this->typicalClassroomFloorRooms(4, 'LAYOUT/WESTWING4thFloor.png', '4th Floor', 'WW4', [
                ['411', 43.18], ['409', 43.70], ['407', 47.00], ['410', 43.04], ['408', 40.96],
            ]),
            $this->fifthFloorRooms(),
            $this->sixthFloorRooms(),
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
        string $nodeKey,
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

    private function groundFloorRooms(): array
    {
        $src = 'LAYOUT/WESTWINGroundFloor.png';

        return [
            $this->r(1, 'TECHNICAL ARTS ROOM', null, 98.60, 'classroom', false, ['Tech Arts', 'Technical Arts'], 'WW1-N-TECHART', [[312, 74], [544, 74], [544, 224], [312, 224]], "[SRC: {$src}, TECHNICAL ARTS ROOM 98.6 sqm]"),
            $this->r(1, 'CAPS OFFICE', null, 34.51, 'office', false, ['West Wing CAPS', 'CAPS'], 'WW1-N-CAPS', [[544, 114], [666, 114], [666, 224], [544, 224]], "[SRC: {$src}, CAPS OFFICE 34.51 sqm]"),
            $this->r(1, 'ELECTRONICS ROOM', null, 39.91, 'laboratory', false, ['Electronics Lab'], 'WW1-N-ELEC', [[258, 278], [386, 278], [386, 422], [258, 422]], "[SRC: {$src}, ELECTRONICS ROOM 39.91 sqm]"),
            $this->r(1, 'MIS OFFICE', null, 43.94, 'office', false, ['MIS', 'IT Support', 'Management Information Systems'], 'WW1-N-MIS', [[386, 268], [504, 268], [504, 422], [386, 422]], "[SRC: {$src}, MIS OFFICE 43.94 sqm]"),
            $this->r(1, 'OFFICE OF THE STUDENT AFFAIRS', null, 21.41, 'office', false, ['OSA', 'Student Affairs', 'West Wing Student Affairs'], 'WW1-N-OSA', [[504, 268], [544, 268], [544, 422], [504, 422]], "[SRC: {$src}, OFFICE OF THE STUDENT AFFAIRS 21.41 sqm]"),
        ];
    }

    /**
     * Floors 2, 3, and 4 share an identical 5-classroom + M/F restroom structural template.
     *
     * @param array<int, array{0: string, 1: float}> $specs Top-left, Top-mid, Top-right, Bottom-left, Bottom-right
     */
    private function typicalClassroomFloorRooms(
        int $floor,
        string $src,
        string $floorOrdinal,
        string $prefix,
        array $specs,
    ): array {
        [$topWest, $topMid, $topEast, $botWest, $botEast] = $specs;

        return [
            $this->r($floor, "ROOM {$topWest[0]}", $topWest[0], $topWest[1], 'classroom', false, ["West Wing {$topWest[0]}", "Rm {$topWest[0]}"], "{$prefix}-N-{$topWest[0]}", [[298, 78], [418, 78], [418, 224], [298, 224]], "[SRC: {$src}, ROOM {$topWest[0]} {$topWest[1]} sqm]"),
            $this->r($floor, "ROOM {$topMid[0]}", $topMid[0], $topMid[1], 'classroom', false, ["West Wing {$topMid[0]}", "Rm {$topMid[0]}"], "{$prefix}-N-{$topMid[0]}", [[418, 78], [536, 78], [536, 224], [418, 224]], "[SRC: {$src}, ROOM {$topMid[0]} {$topMid[1]} sqm]"),
            $this->r($floor, "ROOM {$topEast[0]}", $topEast[0], $topEast[1], 'classroom', false, ["West Wing {$topEast[0]}", "Rm {$topEast[0]}"], "{$prefix}-N-{$topEast[0]}", [[536, 78], [660, 78], [660, 224], [536, 224]], "[SRC: {$src}, ROOM {$topEast[0]} {$topEast[1]} sqm]"),
            $this->r($floor, "ROOM {$botWest[0]}", $botWest[0], $botWest[1], 'classroom', false, ["West Wing {$botWest[0]}", "Rm {$botWest[0]}"], "{$prefix}-N-{$botWest[0]}", [[298, 262], [418, 262], [418, 426], [298, 426]], "[SRC: {$src}, ROOM {$botWest[0]} {$botWest[1]} sqm]"),
            $this->r($floor, "ROOM {$botEast[0]}", $botEast[0], $botEast[1], 'classroom', false, ["West Wing {$botEast[0]}", "Rm {$botEast[0]}"], "{$prefix}-N-{$botEast[0]}", [[418, 262], [536, 262], [536, 426], [418, 426]], "[SRC: {$src}, ROOM {$botEast[0]} {$botEast[1]} sqm]"),
            $this->r($floor, "Men's Restroom ({$floorOrdinal})", null, null, 'restroom', false, ['M CR', 'Male Restroom', "Men's CR", 'Restroom'], "{$prefix}-N-WCM", [[536, 264], [592, 264], [592, 344], [536, 344]], "[SRC: {$src}, M]"),
            $this->r($floor, "Women's Restroom ({$floorOrdinal})", null, null, 'restroom', false, ['F CR', 'Female Restroom', "Women's CR", 'Restroom'], "{$prefix}-N-WCF", [[536, 346], [592, 346], [592, 426], [536, 426]], "[SRC: {$src}, F]"),
        ];
    }

    private function fifthFloorRooms(): array
    {
        $src = 'LAYOUT/WESTWING5thFloor.png';

        return [
            $this->r(5, 'DRAWING ROOM', null, 84.78, 'classroom', false, ['Drafting Room', 'Art/Drawing Room'], 'WW5-N-DRAW', [[294, 80], [530, 80], [530, 224], [294, 224]], "[SRC: {$src}, DRAWING ROOM 84.78 sqm]"),
            $this->r(5, 'FACULTY ROOM', null, 46.99, 'office', false, ['West Wing Faculty'], 'WW5-N-FACULTY', [[530, 80], [652, 80], [652, 224], [530, 224]], "[SRC: {$src}, FACULTY ROOM 46.99 sqm]"),
            $this->r(5, 'LECTURE ROOM', null, 51.92, 'classroom', false, ['West Wing Lecture Room'], 'WW5-N-LEC', [[294, 266], [434, 266], [434, 420], [294, 420]], "[SRC: {$src}, LECTURE ROOM 51.92 sqm]"),
            $this->r(5, "STUDENTS' LOUNGE", null, null, 'lounge', false, ['West Wing Lounge'], 'WW5-N-LOUNGE', [[434, 266], [530, 266], [530, 346], [434, 346]], "[SRC: {$src}, STUDENTS' LOUNGE]"),
            $this->r(5, 'ARCHIVE ROOM', null, 16.52, 'storage', true, [], 'WW5-N-ARCHIVE', [[434, 346], [530, 346], [530, 420], [434, 420]], "[SRC: {$src}, ARCHIVE ROOM 16.52 sqm]"),
            $this->r(5, "Men's Restroom (5th Floor)", null, null, 'restroom', false, ['M CR', 'Male Restroom', "Men's CR", 'Restroom'], 'WW5-N-WCM', [[530, 266], [588, 266], [588, 342], [530, 342]], "[SRC: {$src}, M]"),
            $this->r(5, "Women's Restroom (5th Floor)", null, null, 'restroom', false, ['F CR', 'Female Restroom', "Women's CR", 'Restroom'], 'WW5-N-WCF', [[530, 344], [588, 344], [588, 420], [530, 420]], "[SRC: {$src}, F]"),
        ];
    }

    private function sixthFloorRooms(): array
    {
        $src = 'LAYOUT/WESTWING6thFloor.png';

        return [
            $this->r(6, 'SCHOOL OF THE FUTURE', null, 103.85, 'classroom', false, ['SOTF'], 'WW6-N-SOTF', [[308, 84], [582, 84], [582, 224], [308, 224]], "[SRC: {$src}, SCHOOL OF THE FUTURE 103.85 sqm]"),
            $this->r(6, 'ROOF DECK', null, null, 'facility', true, [], 'WW6-N-ROOF', [[582, 84], [666, 84], [666, 224], [582, 224]], "[SRC: {$src}, ROOF DECK]"),
            $this->r(6, 'CONTROL BOOTH', null, 10.90, 'utility', true, [], 'WW6-N-BOOTH', [[360, 232], [478, 232], [478, 278], [360, 278]], "[SRC: {$src}, CONTROL BOOTH 10.9 sqm]"),
            $this->r(6, 'VIEWING HALL', null, 86.42, 'hall', false, ['West Wing Viewing Hall'], 'WW6-N-VIEW', [[308, 282], [546, 282], [546, 422], [308, 422]], "[SRC: {$src}, VIEWING HALL 86.42 sqm]"),
            $this->r(6, 'STORAGE ROOM', null, null, 'storage', true, [], 'WW6-N-STORAGE', [[546, 368], [606, 368], [606, 434], [546, 434]], "[SRC: {$src}, STORAGE ROOM]"),
            $this->r(6, 'MECHANICAL ROOM', null, null, 'utility', true, [], 'WW6-N-MECH', [[608, 226], [666, 226], [666, 368], [608, 368]], "[SRC: {$src}, MECHANICAL ROOM]"),
        ];
    }

    /**
     * @return list<array{key: string, floor: int, node_type: NodeType, label: string, x: float, y: float, source_reference: string}>
     */
    private function nodeDefinitions(): array
    {
        $g = '[SRC: LAYOUT/WESTWINGroundFloor.png]';
        $f5 = '[SRC: LAYOUT/WESTWING5thFloor.png]';
        $f6 = '[SRC: LAYOUT/WESTWING6thFloor.png]';

        $nodes = [
            // Ground Floor (11 nodes)
            $this->n('WW1-N-MAIN-ENT', 1, NodeType::BuildingEntrance, 'West Wing South Main Entrance', 578, 422, $g),
            $this->n('WW1-N-LOBBY', 1, NodeType::Hallway, 'West Wing Ground Lobby', 588, 300, $g),
            $this->n('WW1-N-ELEV', 1, NodeType::Elevator, 'Elevator (West Ground)', 644, 272, $g),
            $this->n('WW1-N-STAIRS1', 1, NodeType::Stairs, 'Stairway 1 (West Ground)', 634, 385, $g),
            $this->n('WW1-N-OSA', 1, NodeType::RoomEntry, 'OFFICE OF THE STUDENT AFFAIRS Entry', 554, 286, $g),
            $this->n('WW1-N-CAPS', 1, NodeType::RoomEntry, 'CAPS OFFICE Entry', 570, 226, $g),
            $this->n('WW1-N-COR-E', 1, NodeType::Hallway, 'West Wing Ground Corridor East', 450, 242, $g),
            $this->n('WW1-N-MIS', 1, NodeType::RoomEntry, 'MIS OFFICE Entry', 444, 264, $g),
            $this->n('WW1-N-COR-W', 1, NodeType::Hallway, 'West Wing Ground Corridor West', 366, 242, $g),
            $this->n('WW1-N-TECHART', 1, NodeType::RoomEntry, 'TECHNICAL ARTS ROOM Entry', 366, 226, $g),
            $this->n('WW1-N-ELEC', 1, NodeType::RoomEntry, 'ELECTRONICS ROOM Entry', 330, 262, $g),
        ];

        $typicalFloors = [
            [2, '[SRC: LAYOUT/WESTWING2ndFloor.png]', 'WW2', '2F', '217', '215', '213', '216', '214'],
            [3, '[SRC: LAYOUT/WESTWING3rdFloor.png]', 'WW3', '3F', '317', '315', '313', '316', '314'],
            [4, '[SRC: LAYOUT/WESTWING4thFloor.png]', 'WW4', '4F', '411', '409', '407', '410', '408'],
        ];

        foreach ($typicalFloors as [$fl, $src, $p, $tag, $tw, $tm, $te, $bw, $be]) {
            array_push(
                $nodes,
                $this->n("{$p}-N-LOBBY", $fl, NodeType::Hallway, "West Wing {$tag} Lobby", 606, 300, $src),
                $this->n("{$p}-N-ELEV", $fl, NodeType::Elevator, "Elevator (West {$tag})", 636, 272, $src),
                $this->n("{$p}-N-STAIRS1", $fl, NodeType::Stairs, "Stairway 1 (West {$tag})", 628, 390, $src),
                $this->n("{$p}-N-WCM", $fl, NodeType::RoomEntry, "Men's Restroom ({$tag})", 586, 336, $src),
                $this->n("{$p}-N-WCF", $fl, NodeType::RoomEntry, "Women's Restroom ({$tag})", 586, 358, $src),
                $this->n("{$p}-N-{$te}", $fl, NodeType::RoomEntry, "ROOM {$te} Entry", 570, 228, $src),
                $this->n("{$p}-N-COR-E", $fl, NodeType::Hallway, "{$tag} Corridor East", 490, 240, $src),
                $this->n("{$p}-N-{$be}", $fl, NodeType::RoomEntry, "ROOM {$be} Entry", 520, 256, $src),
                $this->n("{$p}-N-{$tm}", $fl, NodeType::RoomEntry, "ROOM {$tm} Entry", 520, 228, $src),
                $this->n("{$p}-N-COR-W", $fl, NodeType::Hallway, "{$tag} Corridor West", 380, 240, $src),
                $this->n("{$p}-N-{$bw}", $fl, NodeType::RoomEntry, "ROOM {$bw} Entry", 404, 256, $src),
                $this->n("{$p}-N-{$tw}", $fl, NodeType::RoomEntry, "ROOM {$tw} Entry", 402, 228, $src),
            );
        }

        // Floor 5 (12 nodes) & Floor 6 (9 nodes)
        array_push(
            $nodes,
            $this->n('WW5-N-LOBBY', 5, NodeType::Hallway, 'West Wing 5F Lobby', 596, 300, $f5),
            $this->n('WW5-N-ELEV', 5, NodeType::Elevator, 'Elevator (West 5F — Top Stop)', 626, 272, $f5),
            $this->n('WW5-N-STAIRS1', 5, NodeType::Stairs, 'Stairway 1 (West 5F)', 620, 384, $f5),
            $this->n('WW5-N-WCM', 5, NodeType::RoomEntry, "Men's Restroom (5F)", 578, 334, $f5),
            $this->n('WW5-N-WCF', 5, NodeType::RoomEntry, "Women's Restroom (5F)", 578, 356, $f5),
            $this->n('WW5-N-FACULTY', 5, NodeType::RoomEntry, 'FACULTY ROOM Entry', 562, 228, $f5),
            $this->n('WW5-N-COR-E', 5, NodeType::Hallway, '5F Corridor East', 485, 240, $f5),
            $this->n('WW5-N-DRAW', 5, NodeType::RoomEntry, 'DRAWING ROOM Entry', 516, 228, $f5),
            $this->n('WW5-N-COR-W', 5, NodeType::Hallway, '5F Corridor West', 395, 240, $f5),
            $this->n('WW5-N-LEC', 5, NodeType::RoomEntry, 'LECTURE ROOM Entry', 410, 262, $f5),
            $this->n('WW5-N-LOUNGE', 5, NodeType::RoomEntry, "5F STUDENTS' LOUNGE", 482, 286, $f5),
            $this->n('WW5-N-ARCHIVE', 5, NodeType::RoomEntry, 'ARCHIVE ROOM Entry', 448, 342, $f5),

            $this->n('WW6-N-STAIRS1', 6, NodeType::Stairs, 'Stairway 1 (West 6F — Top Floor)', 628, 390, $f6),
            $this->n('WW6-N-LOBBY', 6, NodeType::Hallway, 'West Wing 6F Lobby', 582, 290, $f6),
            $this->n('WW6-N-MECH', 6, NodeType::RoomEntry, 'MECHANICAL ROOM Entry', 620, 356, $f6),
            $this->n('WW6-N-STORAGE', 6, NodeType::RoomEntry, 'STORAGE ROOM Entry', 594, 364, $f6),
            $this->n('WW6-N-ROOF', 6, NodeType::RoomEntry, 'ROOF DECK Entry', 596, 228, $f6),
            $this->n('WW6-N-SOTF', 6, NodeType::RoomEntry, 'SCHOOL OF THE FUTURE Entry', 568, 228, $f6),
            $this->n('WW6-N-VIEW', 6, NodeType::RoomEntry, 'VIEWING HALL Entry', 542, 300, $f6),
            $this->n('WW6-N-COR-MID', 6, NodeType::Hallway, '6F Booth / Corridor Alcove', 512, 255, $f6),
            $this->n('WW6-N-BOOTH', 6, NodeType::RoomEntry, 'CONTROL BOOTH Entry', 476, 260, $f6),
        );

        return $nodes;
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
     * @return list<array{from: string, to: string, edge_type: EdgeType, is_accessible: bool, is_verified_accessible: bool, instruction: string, reverse_instruction: string, source_reference: string}>
     */
    private function edgeDefinitions(): array
    {
        $g = '[SRC: LAYOUT/WESTWINGroundFloor.png]';
        $f5 = '[SRC: LAYOUT/WESTWING5thFloor.png]';
        $f6 = '[SRC: LAYOUT/WESTWING6thFloor.png]';

        $edges = [
            // Ground Floor (10 verified wheelchair-accessible level edges)
            $this->e('WW1-N-MAIN-ENT', 'WW1-N-LOBBY', EdgeType::Door, true, true, 'Enter West Wing step-free south Main Entrance into lobby', 'Exit West Wing via south Main Entrance', $g),
            $this->e('WW1-N-LOBBY', 'WW1-N-ELEV', EdgeType::Hallway, true, true, 'Walk to West Wing Ground Floor Elevator', 'Walk back to Ground lobby', $g),
            $this->e('WW1-N-LOBBY', 'WW1-N-STAIRS1', EdgeType::Hallway, true, true, 'Walk to Ground Floor Stairway 1', 'Walk back to Ground lobby', $g),
            $this->e('WW1-N-LOBBY', 'WW1-N-OSA', EdgeType::Door, true, true, 'Enter Office of the Student Affairs', 'Exit Office of the Student Affairs into lobby', $g),
            $this->e('WW1-N-LOBBY', 'WW1-N-CAPS', EdgeType::Door, true, true, 'Enter CAPS Office', 'Exit CAPS Office into lobby', $g),
            $this->e('WW1-N-LOBBY', 'WW1-N-COR-E', EdgeType::Hallway, true, true, 'Walk west from lobby into Ground Corridor', 'Walk east into Ground lobby', $g),
            $this->e('WW1-N-COR-E', 'WW1-N-MIS', EdgeType::Door, true, true, 'Enter MIS Office', 'Exit MIS Office into Corridor', $g),
            $this->e('WW1-N-COR-E', 'WW1-N-COR-W', EdgeType::Hallway, true, true, 'Continue west along Ground Corridor', 'Walk east along Ground Corridor', $g),
            $this->e('WW1-N-COR-W', 'WW1-N-TECHART', EdgeType::Door, true, true, 'Enter Technical Arts Room', 'Exit Technical Arts Room into Corridor', $g),
            $this->e('WW1-N-COR-W', 'WW1-N-ELEC', EdgeType::Door, true, true, 'Enter Electronics Room', 'Exit Electronics Room into Corridor', $g),
        ];

        $typicalFloors = [
            ['[SRC: LAYOUT/WESTWING2ndFloor.png]', 'WW2', '2nd Floor', '217', '215', '213', '216', '214'],
            ['[SRC: LAYOUT/WESTWING3rdFloor.png]', 'WW3', '3rd Floor', '317', '315', '313', '316', '314'],
            ['[SRC: LAYOUT/WESTWING4thFloor.png]', 'WW4', '4th Floor', '411', '409', '407', '410', '408'],
        ];

        foreach ($typicalFloors as [$src, $p, $tag, $tw, $tm, $te, $bw, $be]) {
            array_push(
                $edges,
                $this->e("{$p}-N-ELEV", "{$p}-N-LOBBY", EdgeType::Door, true, true, "Exit {$tag} Elevator into lobby", "Enter {$tag} Elevator", $src),
                $this->e("{$p}-N-LOBBY", "{$p}-N-STAIRS1", EdgeType::Hallway, true, true, "Walk south to {$tag} Stairway 1", "Walk north to {$tag} lobby", $src),
                $this->e("{$p}-N-LOBBY", "{$p}-N-WCM", EdgeType::Door, true, true, "Enter Men's Restroom ({$tag})", "Exit Men's Restroom into lobby", $src),
                $this->e("{$p}-N-LOBBY", "{$p}-N-WCF", EdgeType::Door, true, true, "Enter Women's Restroom ({$tag})", "Exit Women's Restroom into lobby", $src),
                $this->e("{$p}-N-LOBBY", "{$p}-N-{$te}", EdgeType::Door, true, true, "Enter Room {$te}", "Exit Room {$te} into lobby", $src),
                $this->e("{$p}-N-LOBBY", "{$p}-N-COR-E", EdgeType::Hallway, true, true, "Walk west into {$tag} Corridor", "Walk east into {$tag} lobby", $src),
                $this->e("{$p}-N-COR-E", "{$p}-N-{$be}", EdgeType::Door, true, true, "Enter Room {$be}", "Exit Room {$be} into Corridor", $src),
                $this->e("{$p}-N-COR-E", "{$p}-N-{$tm}", EdgeType::Door, true, true, "Enter Room {$tm}", "Exit Room {$tm} into Corridor", $src),
                $this->e("{$p}-N-COR-E", "{$p}-N-COR-W", EdgeType::Hallway, true, true, "Continue west along {$tag} Corridor", "Walk east along {$tag} Corridor", $src),
                $this->e("{$p}-N-COR-W", "{$p}-N-{$bw}", EdgeType::Door, true, true, "Enter Room {$bw}", "Exit Room {$bw} into Corridor", $src),
                $this->e("{$p}-N-COR-W", "{$p}-N-{$tw}", EdgeType::Door, true, true, "Enter Room {$tw}", "Exit Room {$tw} into Corridor", $src),
            );
        }

        // Floor 5 level edges (11 verified accessible via Elevator)
        array_push(
            $edges,
            $this->e('WW5-N-ELEV', 'WW5-N-LOBBY', EdgeType::Door, true, true, 'Exit 5th Floor Elevator into lobby', 'Enter 5th Floor Elevator', $f5),
            $this->e('WW5-N-LOBBY', 'WW5-N-STAIRS1', EdgeType::Hallway, true, true, 'Walk south to 5th Floor Stairway 1', 'Walk north to 5th Floor lobby', $f5),
            $this->e('WW5-N-LOBBY', 'WW5-N-WCM', EdgeType::Door, true, true, "Enter Men's Restroom (5th Floor)", "Exit Men's Restroom", $f5),
            $this->e('WW5-N-LOBBY', 'WW5-N-WCF', EdgeType::Door, true, true, "Enter Women's Restroom (5th Floor)", "Exit Women's Restroom", $f5),
            $this->e('WW5-N-LOBBY', 'WW5-N-FACULTY', EdgeType::Door, true, true, 'Enter 5F Faculty Room', 'Exit 5F Faculty Room into lobby', $f5),
            $this->e('WW5-N-LOBBY', 'WW5-N-COR-E', EdgeType::Hallway, true, true, 'Walk west into 5F Corridor', 'Walk east into 5F lobby', $f5),
            $this->e('WW5-N-COR-E', 'WW5-N-DRAW', EdgeType::Door, true, true, 'Enter Drawing Room', 'Exit Drawing Room into Corridor', $f5),
            $this->e('WW5-N-COR-E', 'WW5-N-COR-W', EdgeType::Hallway, true, true, 'Continue west along 5F Corridor', 'Walk east along 5F Corridor', $f5),
            $this->e('WW5-N-COR-W', 'WW5-N-LEC', EdgeType::Door, true, true, 'Enter Lecture Room', 'Exit Lecture Room into Corridor', $f5),
            $this->e('WW5-N-COR-E', 'WW5-N-LOUNGE', EdgeType::Hallway, true, true, "Enter 5F Students' Lounge", "Return north from Students' Lounge to Corridor", $f5),
            $this->e('WW5-N-LOUNGE', 'WW5-N-ARCHIVE', EdgeType::Door, true, true, 'Enter Archive Room from Students Lounge', "Exit Archive Room into Students' Lounge", $f5),

            // Floor 6 level edges (8 level edges: stairs-only floor -> is_accessible = true, is_verified_accessible = false)
            $this->e('WW6-N-STAIRS1', 'WW6-N-LOBBY', EdgeType::Hallway, true, false, 'Exit 6th Floor Stairway 1 into lobby', 'Walk south to 6th Floor Stairway 1', $f6),
            $this->e('WW6-N-LOBBY', 'WW6-N-MECH', EdgeType::Door, true, false, 'Enter Mechanical Room', 'Exit Mechanical Room into lobby', $f6),
            $this->e('WW6-N-LOBBY', 'WW6-N-STORAGE', EdgeType::Door, true, false, 'Enter Storage Room', 'Exit Storage Room into lobby', $f6),
            $this->e('WW6-N-LOBBY', 'WW6-N-ROOF', EdgeType::Door, true, false, 'Enter Roof Deck door', 'Return inside from Roof Deck', $f6),
            $this->e('WW6-N-LOBBY', 'WW6-N-SOTF', EdgeType::Door, true, false, 'Enter School of the Future', 'Exit School of the Future into 6F lobby', $f6),
            $this->e('WW6-N-LOBBY', 'WW6-N-VIEW', EdgeType::Door, true, false, 'Enter Viewing Hall via east double doors', 'Exit Viewing Hall into 6F lobby', $f6),
            $this->e('WW6-N-LOBBY', 'WW6-N-COR-MID', EdgeType::Hallway, true, false, 'Walk west into booth corridor alcove', 'Walk east into 6F lobby', $f6),
            $this->e('WW6-N-COR-MID', 'WW6-N-BOOTH', EdgeType::Door, true, false, 'Enter Control Booth', 'Exit Control Booth into corridor', $f6),

            // Vertical Elevator edges: Ground -> 5th Floor ONLY (is_verified_accessible = true)
            $this->e('WW1-N-ELEV', 'WW2-N-ELEV', EdgeType::Elevator, true, true, 'Take West Wing Elevator up to 2nd Floor', 'Take West Wing Elevator down to Ground Floor', self::SOURCE_TAG_BUILDING),
            $this->e('WW2-N-ELEV', 'WW3-N-ELEV', EdgeType::Elevator, true, true, 'Take West Wing Elevator up to 3rd Floor', 'Take West Wing Elevator down to 2nd Floor', self::SOURCE_TAG_BUILDING),
            $this->e('WW3-N-ELEV', 'WW4-N-ELEV', EdgeType::Elevator, true, true, 'Take West Wing Elevator up to 4th Floor', 'Take West Wing Elevator down to 3rd Floor', self::SOURCE_TAG_BUILDING),
            $this->e('WW4-N-ELEV', 'WW5-N-ELEV', EdgeType::Elevator, true, true, 'Take West Wing Elevator up to 5th Floor (highest Elevator floor)', 'Take West Wing Elevator down to 4th Floor', self::SOURCE_TAG_BUILDING),

            // Vertical Stairway 1 edges: Ground -> 6th Floor (NEVER accessible)
            $this->e('WW1-N-STAIRS1', 'WW2-N-STAIRS1', EdgeType::Stairs, false, false, 'Climb West Stairway 1 up to 2nd Floor', 'Walk down West Stairway 1 to Ground Floor', self::SOURCE_TAG_BUILDING),
            $this->e('WW2-N-STAIRS1', 'WW3-N-STAIRS1', EdgeType::Stairs, false, false, 'Climb West Stairway 1 up to 3rd Floor', 'Walk down West Stairway 1 to 2nd Floor', self::SOURCE_TAG_BUILDING),
            $this->e('WW3-N-STAIRS1', 'WW4-N-STAIRS1', EdgeType::Stairs, false, false, 'Climb West Stairway 1 up to 4th Floor', 'Walk down West Stairway 1 to 3rd Floor', self::SOURCE_TAG_BUILDING),
            $this->e('WW4-N-STAIRS1', 'WW5-N-STAIRS1', EdgeType::Stairs, false, false, 'Climb West Stairway 1 up to 5th Floor', 'Walk down West Stairway 1 to 4th Floor', self::SOURCE_TAG_BUILDING),
            $this->e('WW5-N-STAIRS1', 'WW6-N-STAIRS1', EdgeType::Stairs, false, false, 'Climb West Stairway 1 up to 6th Floor (stairs-only floor)', 'Walk down West Stairway 1 to 5th Floor', self::SOURCE_TAG_BUILDING),
        );

        return $edges;
    }

    /**
     * @return array{from: string, to: string, edge_type: EdgeType, is_accessible: bool, is_verified_accessible: bool, instruction: string, reverse_instruction: string, source_reference: string}
     */
    private function e(
        string $from,
        string $to,
        EdgeType $type,
        bool $accessible,
        bool $verifiedAccessible,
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
            'instruction' => $instruction,
            'reverse_instruction' => $reverseInstruction,
            'source_reference' => $sourceReference,
        ];
    }

    /**
     * @return list<array{
     *     name: string,
     *     connector_type: ConnectorType,
     *     is_accessible: bool,
     *     is_verified_accessible: bool,
     *     source_reference: string,
     *     stops: list<array{floor: int, node_key: string, up: bool, down: bool}>
     * }>
     */
    private function connectorDefinitions(): array
    {
        return [
            [
                'name' => 'West Wing Elevator (Ground–5th Floor Only)',
                'connector_type' => ConnectorType::Elevator,
                'is_accessible' => true,
                'is_verified_accessible' => true,
                'source_reference' => '[SRC: LAYOUT/WESTWINGroundFloor.png–WESTWING5thFloor.png]',
                'stops' => [
                    ['floor' => 1, 'node_key' => 'WW1-N-ELEV', 'up' => true, 'down' => false],
                    ['floor' => 2, 'node_key' => 'WW2-N-ELEV', 'up' => true, 'down' => true],
                    ['floor' => 3, 'node_key' => 'WW3-N-ELEV', 'up' => true, 'down' => true],
                    ['floor' => 4, 'node_key' => 'WW4-N-ELEV', 'up' => true, 'down' => true],
                    ['floor' => 5, 'node_key' => 'WW5-N-ELEV', 'up' => false, 'down' => true],
                ],
            ],
            [
                'name' => 'West Wing Stairway 1 (Southeast)',
                'connector_type' => ConnectorType::Stairs,
                'is_accessible' => false,
                'is_verified_accessible' => false,
                'source_reference' => self::SOURCE_TAG_BUILDING,
                'stops' => [
                    ['floor' => 1, 'node_key' => 'WW1-N-STAIRS1', 'up' => true, 'down' => false],
                    ['floor' => 2, 'node_key' => 'WW2-N-STAIRS1', 'up' => true, 'down' => true],
                    ['floor' => 3, 'node_key' => 'WW3-N-STAIRS1', 'up' => true, 'down' => true],
                    ['floor' => 4, 'node_key' => 'WW4-N-STAIRS1', 'up' => true, 'down' => true],
                    ['floor' => 5, 'node_key' => 'WW5-N-STAIRS1', 'up' => true, 'down' => true],
                    ['floor' => 6, 'node_key' => 'WW6-N-STAIRS1', 'up' => false, 'down' => true],
                ],
            ],
        ];
    }
}

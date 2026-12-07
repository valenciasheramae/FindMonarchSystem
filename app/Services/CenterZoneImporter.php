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
 * Imports verified Phase 3 Center Zone data and draft graph coordinates (CP-013) into a draft MapVersion.
 */
final class CenterZoneImporter
{
    private const SOURCE_TAG_BUILDING = '[SRC: LAYOUT/CENTERZONEGroundFloor.png–CENTERZONE5thFloor.png]';

    private const ESTIMATED_METERS_PER_PIXEL = 0.04;

    private const ESTIMATED_STAIR_FLIGHT_METERS = 4.50;

    /**
     * Import Center Zone into either a specified draft version or a newly created draft MapVersion.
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

            $existingCenter = Building::query()
                ->where('map_version_id', $version->id)
                ->where('code', 'CENTER')
                ->first();

            if ($existingCenter) {
                if (! $replace) {
                    throw new RuntimeException(
                        "Building CENTER already exists in MapVersion #{$version->id}. Re-run with --replace or omit --map-version to create a new draft.",
                    );
                }

                $centerNodeIds = NavNode::query()
                    ->where('building_id', $existingCenter->id)
                    ->pluck('id');
                if ($centerNodeIds->isNotEmpty()) {
                    Kiosk::query()->whereIn('assigned_node_id', $centerNodeIds)->delete();
                }
                $existingCenter->delete();
            }

            $building = DraftMapGuard::run(fn () => Building::query()->create([
                'map_version_id' => $version->id,
                'code' => 'CENTER',
                'name' => 'Center Zone',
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
            'label' => 'Center Zone Verified Draft (CP-013)',
            'status' => MapVersionStatus::Draft,
            'notes' => 'Phase 5 Center Zone data imported under D-2 (coordinates require editor confirmation before publishing).',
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
            throw new RuntimeException("Required Center Zone floor plan PNG '{$relativePath}' is missing from campus_maps disk.");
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
            ['level_order' => 1, 'display_name' => 'CENTER ZONE GROUND FLOOR', 'image_path' => 'CENTERZONEGroundFloor.png', 'source_reference' => '[SRC: LAYOUT/CENTERZONEGroundFloor.png, CENTER ZONE GROUND FLOOR]'],
            ['level_order' => 2, 'display_name' => 'CENTER ZONE SECOND FLOOR', 'image_path' => 'CENTERZONE2ndFloor.png', 'source_reference' => '[SRC: LAYOUT/CENTERZONE2ndFloor.png, CENTER ZONE SECOND FLOOR]'],
            ['level_order' => 3, 'display_name' => 'CENTER ZONE THIRD FLOOR', 'image_path' => 'CENTERZONE3rdFloor.png', 'source_reference' => '[SRC: LAYOUT/CENTERZONE3rdFloor.png, CENTER ZONE THIRD FLOOR]'],
            ['level_order' => 4, 'display_name' => 'CENTER ZONE FOURTH FLOOR', 'image_path' => 'CENTERZONE4thFloor.png', 'source_reference' => '[SRC: LAYOUT/CENTERZONE4thFloor.png, CENTER ZONE FOURTH FLOOR]'],
            ['level_order' => 5, 'display_name' => 'CENTER ZONE FIFTH FLOOR', 'image_path' => 'CENTERZONE5thFloor.png', 'source_reference' => '[SRC: LAYOUT/CENTERZONE5thFloor.png, CENTER ZONE FIFTH FLOOR]'],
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
            $this->secondFloorRooms(),
            $this->thirdFloorRooms(),
            $this->fourthFloorRooms(),
            $this->fifthFloorRooms(),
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
        $src = 'LAYOUT/CENTERZONEGroundFloor.png';

        return [
            $this->r(1, 'COMPUTER LABORATORY 2', null, 55.98, 'laboratory', false, ['Comp Lab 2', 'Computer Lab 2'], 'CZ1-N-COMPLAB2', [[290, 112], [438, 112], [438, 252], [290, 252]], "[SRC: {$src}, COMPUTER LABORATORY 2 55.98 sqm]"),
            $this->r(1, 'COMPUTER LABORATORY 1', null, 57.47, 'laboratory', false, ['Comp Lab 1', 'Computer Lab 1'], 'CZ1-N-COMPLAB1', [[438, 112], [588, 112], [588, 252], [438, 252]], "[SRC: {$src}, COMPUTER LABORATORY 1 57.47 sqm]"),
            $this->r(1, 'SERVER ROOM', null, 22.90, 'utility', true, [], 'CZ1-N-SERVER', [[588, 112], [648, 112], [648, 252], [588, 252]], "[SRC: {$src}, SERVER ROOM 22.9 sqm]"),
            $this->r(1, 'CHROMEBOOK LABORATORY', null, 53.30, 'laboratory', false, ['Chromebook Lab'], 'CZ1-N-CHROME', [[290, 292], [438, 292], [438, 448], [290, 448]], "[SRC: {$src}, CHROMEBOOK LABORATORY 53.3 sqm]"),
            $this->r(1, 'ROBOTICS LABORATORY', null, 54.02, 'laboratory', false, ['Robotics Lab'], 'CZ1-N-ROBOTICS', [[438, 292], [588, 292], [588, 448], [438, 448]], "[SRC: {$src}, ROBOTICS LABORATORY 54.02 sqm]"),
            $this->r(1, 'ICT FACULTY', null, 23.26, 'office', false, ['ICT Office', 'IT Faculty'], 'CZ1-N-ICT', [[588, 292], [648, 292], [648, 448], [588, 448]], "[SRC: {$src}, ICT FACULTY 23.26 sqm]"),
            $this->r(1, 'STOCK ROOM', null, null, 'storage', true, [], 'CZ1-N-STOCK', [[650, 292], [692, 292], [692, 412], [650, 412]], "[SRC: {$src}, STOCK ROOM]"),
        ];
    }

    private function secondFloorRooms(): array
    {
        $src = 'LAYOUT/CENTERZONE2ndFloor.png';

        return [
            $this->r(2, 'ROOM 212', '212', 44.68, 'classroom', false, ['Center Zone 212', 'Rm 212'], 'CZ2-N-212', [[308, 108], [424, 108], [424, 252], [308, 252]], "[SRC: {$src}, ROOM 212 44.68 sqm]"),
            $this->r(2, 'ROOM 210', '210', 44.68, 'classroom', false, ['Center Zone 210', 'Rm 210'], 'CZ2-N-210', [[424, 108], [542, 108], [542, 252], [424, 252]], "[SRC: {$src}, ROOM 210 44.68 sqm]"),
            $this->r(2, 'ROOM 208', '208', 45.73, 'classroom', false, ['Center Zone 208', 'Rm 208'], 'CZ2-N-208', [[542, 108], [664, 108], [664, 252], [542, 252]], "[SRC: {$src}, ROOM 208 45.73 sqm]"),
            $this->r(2, 'ROOM 211', '211', 43.11, 'classroom', false, ['Center Zone 211', 'Rm 211'], 'CZ2-N-211', [[308, 292], [424, 292], [424, 456], [308, 456]], "[SRC: {$src}, ROOM 211 43.11 sqm]"),
            $this->r(2, 'ROOM 209', '209', 45.61, 'classroom', false, ['Center Zone 209', 'Rm 209'], 'CZ2-N-209', [[424, 292], [542, 292], [542, 456], [424, 456]], "[SRC: {$src}, ROOM 209 45.61 sqm]"),
            $this->r(2, 'ROOM 207', '207', 45.61, 'classroom', false, ['Center Zone 207', 'Rm 207'], 'CZ2-N-207', [[542, 292], [664, 292], [664, 456], [542, 456]], "[SRC: {$src}, ROOM 207 45.61 sqm]"),
        ];
    }

    private function thirdFloorRooms(): array
    {
        $src = 'LAYOUT/CENTERZONE3rdFloor.png';

        return [
            $this->r(3, 'ROOM 312', '312', 45.43, 'classroom', false, ['Center Zone 312', 'Rm 312'], 'CZ3-N-312', [[312, 108], [432, 108], [432, 252], [312, 252]], "[SRC: {$src}, ROOM 312 45.43 sqm]"),
            $this->r(3, 'ROOM 310', '310', 45.57, 'classroom', false, ['Center Zone 310', 'Rm 310'], 'CZ3-N-310', [[432, 108], [548, 108], [548, 252], [432, 252]], "[SRC: {$src}, ROOM 310 45.57 sqm]"),
            $this->r(3, 'ROOM 308', '308', 44.78, 'classroom', false, ['Center Zone 308', 'Rm 308'], 'CZ3-N-308', [[548, 108], [668, 108], [668, 252], [548, 252]], "[SRC: {$src}, ROOM 308 44.78 sqm]"),
            $this->r(3, 'ROOM 311', '311', 42.98, 'classroom', false, ['Center Zone 311', 'Rm 311'], 'CZ3-N-311', [[312, 292], [432, 292], [432, 456], [312, 456]], "[SRC: {$src}, ROOM 311 42.98 sqm]"),
            $this->r(3, 'ROOM 309', '309', 45.49, 'classroom', false, ['Center Zone 309', 'Rm 309'], 'CZ3-N-309', [[432, 292], [548, 292], [548, 456], [432, 456]], "[SRC: {$src}, ROOM 309 45.49 sqm]"),
            $this->r(3, 'ROOM 307', '307', 45.05, 'classroom', false, ['Center Zone 307', 'Rm 307'], 'CZ3-N-307', [[548, 292], [668, 292], [668, 456], [548, 456]], "[SRC: {$src}, ROOM 307 45.05 sqm]"),
        ];
    }

    private function fourthFloorRooms(): array
    {
        $src = 'LAYOUT/CENTERZONE4thFloor.png';

        return [
            $this->r(4, 'BAND ROOM', null, 45.78, 'classroom', false, ['Center Zone Band Room', 'Music Room'], 'CZ4-N-BAND', [[302, 100], [422, 100], [422, 248], [302, 248]], "[SRC: {$src}, BAND ROOM 45.78 sqm]"),
            $this->r(4, 'ROOM 404', '404', 45.77, 'classroom', false, ['Center Zone 404', 'Rm 404'], 'CZ4-N-404', [[422, 100], [542, 100], [542, 248], [422, 248]], "[SRC: {$src}, ROOM 404 45.77 sqm]"),
            $this->r(4, 'ROOM 402', '402', 45.40, 'classroom', false, ['Center Zone 402', 'Rm 402'], 'CZ4-N-402', [[542, 100], [662, 100], [662, 248], [542, 248]], "[SRC: {$src}, ROOM 402 45.40 sqm]"),
            $this->r(4, 'ROOM 405', '405', 43.51, 'classroom', false, ['Center Zone 405', 'Rm 405'], 'CZ4-N-405', [[302, 286], [422, 286], [422, 452], [302, 452]], "[SRC: {$src}, ROOM 405 43.51 sqm]"),
            $this->r(4, 'SCIENCE LABORATORY UPPER SCHOOL', null, 91.22, 'laboratory', false, ['Upper School Science Lab', 'Science Lab'], 'CZ4-N-SCILAB', [[422, 286], [662, 286], [662, 452], [422, 452]], "[SRC: {$src}, SCIENCE LABORATORY UPPER SCHOOL 91.22 sqm]"),
        ];
    }

    private function fifthFloorRooms(): array
    {
        $src = 'LAYOUT/CENTERZONE5thFloor.png';

        return [
            $this->r(5, 'COMPUTER LABORATORY', null, 61.70, 'laboratory', false, ['Center Zone Computer Lab'], 'CZ5-N-COMPLAB', [[290, 98], [446, 98], [446, 252], [290, 252]], "[SRC: {$src}, COMPUTER LABORATORY 61.7 sqm]"),
            $this->r(5, 'SERVER ROOM', null, 6.79, 'utility', true, [], 'CZ5-N-SERVER', [[446, 178], [496, 178], [496, 252], [446, 252]], "[SRC: {$src}, SERVER ROOM 6.79 sqm]"),
            $this->r(5, 'MAC LABORATORY', null, 62.30, 'laboratory', false, ['Mac Lab', 'Apple Lab'], 'CZ5-N-MACLAB', [[496, 98], [646, 98], [646, 252], [496, 252]], "[SRC: {$src}, MAC LABORATORY 62.3 sqm]"),
            $this->r(5, 'CONTROL BOOTH', null, 8.01, 'utility', true, [], 'CZ5-N-BOOTH', [[290, 290], [364, 290], [364, 326], [290, 326]], "[SRC: {$src}, CONTROL BOOTH 8.01 sqm]"),
            $this->r(5, 'AUDIO - VISUAL ROOM', null, 39.08, 'auditorium', false, ['AV Room', 'AVR', 'Center Zone AVR'], 'CZ5-N-AVR', [[290, 326], [404, 326], [404, 454], [290, 454]], "[SRC: {$src}, AUDIO - VISUAL ROOM 39.08 sqm]"),
            $this->r(5, 'EQUIPMENT ROOM', null, 13.06, 'storage', true, [], 'CZ5-N-EQUIP', [[404, 326], [462, 326], [462, 454], [404, 454]], "[SRC: {$src}, EQUIPMENT ROOM 13.06 sqm]"),
            $this->r(5, 'DRESSING/ FITTING ROOM', null, 13.06, 'facility', false, ['Dressing Room', 'Fitting Room'], 'CZ5-N-DRESS', [[462, 326], [522, 326], [522, 454], [462, 454]], "[SRC: {$src}, DRESSING/ FITTING ROOM 13.06 sqm]"),
            $this->r(5, 'ELECTRONIC NEWSROOM', null, 30.77, 'laboratory', false, ['Newsroom'], 'CZ5-N-NEWS', [[522, 290], [646, 290], [646, 398], [522, 398]], "[SRC: {$src}, ELECTRONIC NEWSROOM 30.77 sqm]"),
            $this->r(5, 'AUDIO BOOTH', null, 12.37, 'utility', true, [], 'CZ5-N-AUDIO', [[522, 398], [646, 398], [646, 454], [522, 454]], "[SRC: {$src}, AUDIO BOOTH 12.37 sqm]"),
        ];
    }

    /**
     * @return list<array{key: string, floor: int, node_type: NodeType, label: string, x: float, y: float, source_reference: string}>
     */
    private function nodeDefinitions(): array
    {
        $g = '[SRC: LAYOUT/CENTERZONEGroundFloor.png]';
        $f2 = '[SRC: LAYOUT/CENTERZONE2ndFloor.png]';
        $f3 = '[SRC: LAYOUT/CENTERZONE3rdFloor.png]';
        $f4 = '[SRC: LAYOUT/CENTERZONE4thFloor.png]';
        $f5 = '[SRC: LAYOUT/CENTERZONE5thFloor.png]';

        return [
            // Ground Floor (12 nodes)
            $this->n('CZ1-N-WEST-END', 1, NodeType::Door, 'West Wing Ground Portal (Center Zone)', 294, 272, $g),
            $this->n('CZ1-N-COR-W', 1, NodeType::Hallway, 'Center Ground Corridor West', 400, 272, $g),
            $this->n('CZ1-N-COMPLAB2', 1, NodeType::RoomEntry, 'COMPUTER LABORATORY 2 Entry', 400, 256, $g),
            $this->n('CZ1-N-CHROME', 1, NodeType::RoomEntry, 'CHROMEBOOK LABORATORY Entry', 398, 288, $g),
            $this->n('CZ1-N-COR-M', 1, NodeType::Hallway, 'Center Ground Corridor Mid', 515, 272, $g),
            $this->n('CZ1-N-COMPLAB1', 1, NodeType::RoomEntry, 'COMPUTER LABORATORY 1 Entry', 572, 256, $g),
            $this->n('CZ1-N-ROBOTICS', 1, NodeType::RoomEntry, 'ROBOTICS LABORATORY Entry', 454, 288, $g),
            $this->n('CZ1-N-COR-E', 1, NodeType::Hallway, 'Center Ground Corridor East', 602, 272, $g),
            $this->n('CZ1-N-SERVER', 1, NodeType::RoomEntry, 'SERVER ROOM (Ground) Entry', 602, 256, $g),
            $this->n('CZ1-N-ICT', 1, NodeType::RoomEntry, 'ICT FACULTY Entry', 600, 288, $g),
            $this->n('CZ1-N-VEST-E', 1, NodeType::Hallway, 'Center Ground East Passage', 672, 272, $g),
            $this->n('CZ1-N-STOCK', 1, NodeType::RoomEntry, 'STOCK ROOM Entry', 664, 288, $g),

            // 2nd Floor (14 nodes)
            $this->n('CZ2-N-WEST-END', 2, NodeType::Door, 'West Wing 2F Portal (Center Zone)', 312, 272, $f2),
            $this->n('CZ2-N-COR-W', 2, NodeType::Hallway, 'Center 2F Corridor West', 396, 272, $f2),
            $this->n('CZ2-N-212', 2, NodeType::RoomEntry, 'ROOM 212 Entry', 396, 256, $f2),
            $this->n('CZ2-N-211', 2, NodeType::RoomEntry, 'ROOM 211 Entry', 396, 288, $f2),
            $this->n('CZ2-N-COR-M', 2, NodeType::Hallway, 'Center 2F Corridor Mid', 490, 272, $f2),
            $this->n('CZ2-N-210', 2, NodeType::RoomEntry, 'ROOM 210 Entry', 490, 256, $f2),
            $this->n('CZ2-N-209', 2, NodeType::RoomEntry, 'ROOM 209 Entry', 490, 288, $f2),
            $this->n('CZ2-N-COR-E', 2, NodeType::Hallway, 'Center 2F Corridor East', 638, 272, $f2),
            $this->n('CZ2-N-208', 2, NodeType::RoomEntry, 'ROOM 208 Entry', 638, 256, $f2),
            $this->n('CZ2-N-207', 2, NodeType::RoomEntry, 'ROOM 207 Entry', 638, 288, $f2),
            $this->n('CZ2-N-STAIRS-NE', 2, NodeType::Stairs, 'Stairway 1 NE (UP to 3F)', 678, 240, $f2),
            $this->n('CZ2-N-STAIRS-SE', 2, NodeType::Stairs, 'Stairway 2 SE (DOWN to East Wing 2F)', 678, 355, $f2),
            $this->n('CZ2-N-RAMP-TOP', 2, NodeType::Ramp, '2F RAMP DOWN Top', 696, 292, $f2),
            $this->n('CZ2-N-RAMP-BTM', 2, NodeType::Ramp, '2F RAMP DOWN Landing (East Wing 2F)', 706, 442, $f2),

            // 3rd Floor (12 nodes)
            $this->n('CZ3-N-WEST-END', 3, NodeType::Door, 'West Wing 3F Portal (Center Zone)', 316, 272, $f3),
            $this->n('CZ3-N-COR-W', 3, NodeType::Hallway, 'Center 3F Corridor West', 402, 272, $f3),
            $this->n('CZ3-N-312', 3, NodeType::RoomEntry, 'ROOM 312 Entry', 402, 256, $f3),
            $this->n('CZ3-N-311', 3, NodeType::RoomEntry, 'ROOM 311 Entry', 402, 288, $f3),
            $this->n('CZ3-N-COR-M', 3, NodeType::Hallway, 'Center 3F Corridor Mid', 494, 272, $f3),
            $this->n('CZ3-N-310', 3, NodeType::RoomEntry, 'ROOM 310 Entry', 494, 256, $f3),
            $this->n('CZ3-N-309', 3, NodeType::RoomEntry, 'ROOM 309 Entry', 494, 288, $f3),
            $this->n('CZ3-N-COR-E', 3, NodeType::Hallway, 'Center 3F Corridor East', 642, 272, $f3),
            $this->n('CZ3-N-308', 3, NodeType::RoomEntry, 'ROOM 308 Entry', 642, 256, $f3),
            $this->n('CZ3-N-307', 3, NodeType::RoomEntry, 'ROOM 307 Entry', 642, 288, $f3),
            $this->n('CZ3-N-STAIRS-NE', 3, NodeType::Stairs, 'Stairway 1 NE (DOWN to 2F)', 682, 240, $f3),
            $this->n('CZ3-N-STAIRS-SE', 3, NodeType::Stairs, 'Stairway 2 SE (UP to 4F)', 682, 320, $f3),

            // 4th Floor (11 nodes)
            $this->n('CZ4-N-WEST-END', 4, NodeType::Door, 'West Wing 4F Portal (Center Zone)', 306, 268, $f4),
            $this->n('CZ4-N-COR-W', 4, NodeType::Hallway, 'Center 4F Corridor West', 402, 268, $f4),
            $this->n('CZ4-N-BAND', 4, NodeType::RoomEntry, 'BAND ROOM Entry', 402, 252, $f4),
            $this->n('CZ4-N-405', 4, NodeType::RoomEntry, 'ROOM 405 Entry', 402, 284, $f4),
            $this->n('CZ4-N-COR-M', 4, NodeType::Hallway, 'Center 4F Corridor Mid', 515, 268, $f4),
            $this->n('CZ4-N-404', 4, NodeType::RoomEntry, 'ROOM 404 Entry', 515, 252, $f4),
            $this->n('CZ4-N-COR-E', 4, NodeType::Hallway, 'Center 4F Corridor East', 638, 268, $f4),
            $this->n('CZ4-N-402', 4, NodeType::RoomEntry, 'ROOM 402 Entry', 638, 252, $f4),
            $this->n('CZ4-N-SCILAB', 4, NodeType::RoomEntry, 'SCIENCE LAB UPPER SCHOOL Entry', 628, 284, $f4),
            $this->n('CZ4-N-STAIRS-NE', 4, NodeType::Stairs, 'Stairway 1 NE (DOWN from 3F SE)', 676, 234, $f4),
            $this->n('CZ4-N-STAIRS-SE', 4, NodeType::Stairs, 'Stairway 2 SE (UP to 5F)', 676, 315, $f4),

            // 5th Floor (15 nodes)
            $this->n('CZ5-N-WEST-END', 5, NodeType::Door, 'West Wing 5F Portal (Center Zone)', 294, 270, $f5),
            $this->n('CZ5-N-COR-W', 5, NodeType::Hallway, 'Center 5F Upper Corridor West', 405, 270, $f5),
            $this->n('CZ5-N-COMPLAB', 5, NodeType::RoomEntry, 'COMPUTER LABORATORY (5F) Entry', 420, 256, $f5),
            $this->n('CZ5-N-COR-LOW', 5, NodeType::Hallway, 'Center 5F Lower Corridor (30.77 sqm)', 448, 308, $f5),
            $this->n('CZ5-N-BOOTH', 5, NodeType::RoomEntry, 'CONTROL BOOTH Entry', 368, 308, $f5),
            $this->n('CZ5-N-AVR', 5, NodeType::RoomEntry, 'AUDIO - VISUAL ROOM Entry', 388, 322, $f5),
            $this->n('CZ5-N-EQUIP', 5, NodeType::RoomEntry, 'EQUIPMENT ROOM Entry', 448, 322, $f5),
            $this->n('CZ5-N-DRESS', 5, NodeType::RoomEntry, 'DRESSING/ FITTING ROOM Entry', 474, 322, $f5),
            $this->n('CZ5-N-COR-M', 5, NodeType::Hallway, 'Center 5F Upper Corridor Mid', 512, 270, $f5),
            $this->n('CZ5-N-SERVER', 5, NodeType::RoomEntry, 'SERVER ROOM (5F) Entry', 482, 256, $f5),
            $this->n('CZ5-N-MACLAB', 5, NodeType::RoomEntry, 'MAC LABORATORY Entry', 512, 256, $f5),
            $this->n('CZ5-N-COR-E', 5, NodeType::Hallway, 'Center 5F Upper Corridor East', 626, 270, $f5),
            $this->n('CZ5-N-NEWS', 5, NodeType::RoomEntry, 'ELECTRONIC NEWSROOM Entry', 536, 286, $f5),
            $this->n('CZ5-N-AUDIO', 5, NodeType::RoomEntry, 'AUDIO BOOTH Entry', 626, 396, $f5),
            $this->n('CZ5-N-STAIRS-NE', 5, NodeType::Stairs, 'Stairway 1 NE (DOWN to 4F SE)', 662, 240, $f5),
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
     * @return list<array{from: string, to: string, edge_type: EdgeType, is_accessible: bool, is_verified_accessible: bool, instruction: string, reverse_instruction: string, source_reference: string}>
     */
    private function edgeDefinitions(): array
    {
        $g = '[SRC: LAYOUT/CENTERZONEGroundFloor.png]';
        $f2 = '[SRC: LAYOUT/CENTERZONE2ndFloor.png]';
        $f3 = '[SRC: LAYOUT/CENTERZONE3rdFloor.png]';
        $f4 = '[SRC: LAYOUT/CENTERZONE4thFloor.png]';
        $f5 = '[SRC: LAYOUT/CENTERZONE5thFloor.png]';

        return [
            // Ground Floor (11 verified accessible level edges)
            $this->e('CZ1-N-WEST-END', 'CZ1-N-COR-W', EdgeType::Door, true, true, 'Enter Center Zone Ground Corridor from West Wing side', 'Walk west toward West Wing Ground Floor', $g),
            $this->e('CZ1-N-COR-W', 'CZ1-N-COMPLAB2', EdgeType::Door, true, true, 'Enter Computer Laboratory 2', 'Exit Computer Laboratory 2 into corridor', $g),
            $this->e('CZ1-N-COR-W', 'CZ1-N-CHROME', EdgeType::Door, true, true, 'Enter Chromebook Laboratory', 'Exit Chromebook Laboratory into corridor', $g),
            $this->e('CZ1-N-COR-W', 'CZ1-N-COR-M', EdgeType::Hallway, true, true, 'Walk east along Center Ground Corridor', 'Walk west along Center Ground Corridor', $g),
            $this->e('CZ1-N-COR-M', 'CZ1-N-ROBOTICS', EdgeType::Door, true, true, 'Enter Robotics Laboratory', 'Exit Robotics Laboratory into corridor', $g),
            $this->e('CZ1-N-COR-M', 'CZ1-N-COMPLAB1', EdgeType::Door, true, true, 'Enter Computer Laboratory 1', 'Exit Computer Laboratory 1 into corridor', $g),
            $this->e('CZ1-N-COR-M', 'CZ1-N-COR-E', EdgeType::Hallway, true, true, 'Continue east along Center Ground Corridor', 'Walk west toward middle corridor', $g),
            $this->e('CZ1-N-COR-E', 'CZ1-N-SERVER', EdgeType::Door, true, true, 'Enter Ground Server Room', 'Exit Ground Server Room into corridor', $g),
            $this->e('CZ1-N-COR-E', 'CZ1-N-ICT', EdgeType::Door, true, true, 'Enter ICT Faculty Office', 'Exit ICT Faculty Office into corridor', $g),
            $this->e('CZ1-N-COR-E', 'CZ1-N-VEST-E', EdgeType::Door, true, true, 'Pass through east corridor door into east passage', 'Return west into Center Ground Corridor', $g),
            $this->e('CZ1-N-VEST-E', 'CZ1-N-STOCK', EdgeType::Door, true, true, 'Enter Stock Room', 'Exit Stock Room into east passage', $g),

            // 2nd Floor (13 verified accessible level + RAMP DOWN edges)
            $this->e('CZ2-N-WEST-END', 'CZ2-N-COR-W', EdgeType::Door, true, true, 'Enter Center Zone 2F Corridor from West Wing side', 'Walk west toward West Wing 2F', $f2),
            $this->e('CZ2-N-COR-W', 'CZ2-N-212', EdgeType::Door, true, true, 'Enter Room 212', 'Exit Room 212 into corridor', $f2),
            $this->e('CZ2-N-COR-W', 'CZ2-N-211', EdgeType::Door, true, true, 'Enter Room 211', 'Exit Room 211 into corridor', $f2),
            $this->e('CZ2-N-COR-W', 'CZ2-N-COR-M', EdgeType::Hallway, true, true, 'Walk east along Center 2F Corridor', 'Walk west along Center 2F Corridor', $f2),
            $this->e('CZ2-N-COR-M', 'CZ2-N-210', EdgeType::Door, true, true, 'Enter Room 210', 'Exit Room 210 into corridor', $f2),
            $this->e('CZ2-N-COR-M', 'CZ2-N-209', EdgeType::Door, true, true, 'Enter Room 209', 'Exit Room 209 into corridor', $f2),
            $this->e('CZ2-N-COR-M', 'CZ2-N-COR-E', EdgeType::Hallway, true, true, 'Continue east along Center 2F Corridor', 'Walk west toward middle 2F corridor', $f2),
            $this->e('CZ2-N-COR-E', 'CZ2-N-208', EdgeType::Door, true, true, 'Enter Room 208', 'Exit Room 208 into corridor', $f2),
            $this->e('CZ2-N-COR-E', 'CZ2-N-207', EdgeType::Door, true, true, 'Enter Room 207', 'Exit Room 207 into corridor', $f2),
            $this->e('CZ2-N-COR-E', 'CZ2-N-STAIRS-NE', EdgeType::Hallway, true, true, 'Walk to 2F Northeast Stairway UP', 'Return to Center 2F east corridor', $f2),
            $this->e('CZ2-N-COR-E', 'CZ2-N-STAIRS-SE', EdgeType::Hallway, true, true, 'Walk to 2F Southeast Stairway DOWN', 'Return to Center 2F east corridor', $f2),
            $this->e('CZ2-N-COR-E', 'CZ2-N-RAMP-TOP', EdgeType::Hallway, true, true, 'Approach wheelchair-accessible 2F RAMP DOWN', 'Return to Center 2F east corridor', $f2),
            $this->e('CZ2-N-RAMP-TOP', 'CZ2-N-RAMP-BTM', EdgeType::Ramp, true, true, 'Go down wheelchair-accessible RAMP DOWN toward East Wing 2F', 'Go up RAMP toward Center Zone 2F Corridor', $f2),

            // 3rd Floor (11 verified accessible level edges)
            $this->e('CZ3-N-WEST-END', 'CZ3-N-COR-W', EdgeType::Door, true, true, 'Enter Center Zone 3F Corridor from West Wing side', 'Walk west toward West Wing 3F', $f3),
            $this->e('CZ3-N-COR-W', 'CZ3-N-312', EdgeType::Door, true, true, 'Enter Room 312', 'Exit Room 312 into corridor', $f3),
            $this->e('CZ3-N-COR-W', 'CZ3-N-311', EdgeType::Door, true, true, 'Enter Room 311', 'Exit Room 311 into corridor', $f3),
            $this->e('CZ3-N-COR-W', 'CZ3-N-COR-M', EdgeType::Hallway, true, true, 'Walk east along Center 3F Corridor', 'Walk west along Center 3F Corridor', $f3),
            $this->e('CZ3-N-COR-M', 'CZ3-N-310', EdgeType::Door, true, true, 'Enter Room 310', 'Exit Room 310 into corridor', $f3),
            $this->e('CZ3-N-COR-M', 'CZ3-N-309', EdgeType::Door, true, true, 'Enter Room 309', 'Exit Room 309 into corridor', $f3),
            $this->e('CZ3-N-COR-M', 'CZ3-N-COR-E', EdgeType::Hallway, true, true, 'Continue east along Center 3F Corridor', 'Walk west toward middle 3F corridor', $f3),
            $this->e('CZ3-N-COR-E', 'CZ3-N-308', EdgeType::Door, true, true, 'Enter Room 308', 'Exit Room 308 into corridor', $f3),
            $this->e('CZ3-N-COR-E', 'CZ3-N-307', EdgeType::Door, true, true, 'Enter Room 307', 'Exit Room 307 into corridor', $f3),
            $this->e('CZ3-N-COR-E', 'CZ3-N-STAIRS-NE', EdgeType::Hallway, true, true, 'Walk to 3F Northeast Stairway DOWN', 'Return to Center 3F east corridor', $f3),
            $this->e('CZ3-N-COR-E', 'CZ3-N-STAIRS-SE', EdgeType::Hallway, true, true, 'Walk to 3F Southeast Stairway UP', 'Return to Center 3F east corridor', $f3),

            // 4th Floor (10 verified accessible level edges)
            $this->e('CZ4-N-WEST-END', 'CZ4-N-COR-W', EdgeType::Door, true, true, 'Enter Center Zone 4F Corridor from West Wing side', 'Walk west toward West Wing 4F', $f4),
            $this->e('CZ4-N-COR-W', 'CZ4-N-BAND', EdgeType::Door, true, true, 'Enter Band Room', 'Exit Band Room into corridor', $f4),
            $this->e('CZ4-N-COR-W', 'CZ4-N-405', EdgeType::Door, true, true, 'Enter Room 405', 'Exit Room 405 into corridor', $f4),
            $this->e('CZ4-N-COR-W', 'CZ4-N-COR-M', EdgeType::Hallway, true, true, 'Walk east along Center 4F Corridor', 'Walk west along Center 4F Corridor', $f4),
            $this->e('CZ4-N-COR-M', 'CZ4-N-404', EdgeType::Door, true, true, 'Enter Room 404', 'Exit Room 404 into corridor', $f4),
            $this->e('CZ4-N-COR-M', 'CZ4-N-COR-E', EdgeType::Hallway, true, true, 'Continue east along Center 4F Corridor', 'Walk west toward middle 4F corridor', $f4),
            $this->e('CZ4-N-COR-E', 'CZ4-N-402', EdgeType::Door, true, true, 'Enter Room 402', 'Exit Room 402 into corridor', $f4),
            $this->e('CZ4-N-COR-E', 'CZ4-N-SCILAB', EdgeType::Door, true, true, 'Enter Science Laboratory Upper School', 'Exit Science Laboratory into corridor', $f4),
            $this->e('CZ4-N-COR-E', 'CZ4-N-STAIRS-NE', EdgeType::Hallway, true, true, 'Walk to 4F Northeast Stairway DOWN', 'Return to Center 4F east corridor', $f4),
            $this->e('CZ4-N-COR-E', 'CZ4-N-STAIRS-SE', EdgeType::Hallway, true, true, 'Walk to 4F Southeast Stairway UP', 'Return to Center 4F east corridor', $f4),

            // 5th Floor (15 verified accessible level edges)
            $this->e('CZ5-N-WEST-END', 'CZ5-N-COR-W', EdgeType::Door, true, true, 'Enter Center Zone 5F Corridor from West Wing side', 'Walk west toward West Wing 5F', $f5),
            $this->e('CZ5-N-COR-W', 'CZ5-N-COMPLAB', EdgeType::Door, true, true, 'Enter 5F Computer Laboratory', 'Exit 5F Computer Laboratory into corridor', $f5),
            $this->e('CZ5-N-COR-W', 'CZ5-N-COR-LOW', EdgeType::Hallway, true, true, 'Step south into 5F lower Corridor (AV / Equipment)', 'Return north into 5F upper Corridor', $f5),
            $this->e('CZ5-N-COR-LOW', 'CZ5-N-BOOTH', EdgeType::Door, true, true, 'Enter Control Booth', 'Exit Control Booth into lower Corridor', $f5),
            $this->e('CZ5-N-COR-LOW', 'CZ5-N-AVR', EdgeType::Door, true, true, 'Enter Audio - Visual Room', 'Exit Audio - Visual Room into lower Corridor', $f5),
            $this->e('CZ5-N-COR-LOW', 'CZ5-N-EQUIP', EdgeType::Door, true, true, 'Enter Equipment Room', 'Exit Equipment Room into lower Corridor', $f5),
            $this->e('CZ5-N-COR-LOW', 'CZ5-N-DRESS', EdgeType::Door, true, true, 'Enter Dressing / Fitting Room', 'Exit Dressing / Fitting Room into lower Corridor', $f5),
            $this->e('CZ5-N-COR-W', 'CZ5-N-COR-M', EdgeType::Hallway, true, true, 'Walk east along 5F upper Corridor', 'Walk west along 5F upper Corridor', $f5),
            $this->e('CZ5-N-COR-M', 'CZ5-N-COR-LOW', EdgeType::Hallway, true, true, 'Step south into east end of 5F lower Corridor', 'Return north to 5F upper Corridor', $f5),
            $this->e('CZ5-N-COR-M', 'CZ5-N-SERVER', EdgeType::Door, true, true, 'Enter 5F Server Room', 'Exit 5F Server Room into corridor', $f5),
            $this->e('CZ5-N-COR-M', 'CZ5-N-MACLAB', EdgeType::Door, true, true, 'Enter Mac Laboratory', 'Exit Mac Laboratory into corridor', $f5),
            $this->e('CZ5-N-COR-M', 'CZ5-N-COR-E', EdgeType::Hallway, true, true, 'Continue east along 5F upper Corridor', 'Walk west toward Mac Lab', $f5),
            $this->e('CZ5-N-COR-E', 'CZ5-N-NEWS', EdgeType::Door, true, true, 'Enter Electronic Newsroom', 'Exit Electronic Newsroom into corridor', $f5),
            $this->e('CZ5-N-NEWS', 'CZ5-N-AUDIO', EdgeType::Door, true, true, 'Enter Audio Booth from Electronic Newsroom', 'Exit Audio Booth into Electronic Newsroom', $f5),
            $this->e('CZ5-N-COR-E', 'CZ5-N-STAIRS-NE', EdgeType::Hallway, true, true, 'Walk to 5F Northeast Stairway DOWN', 'Return to Center 5F east corridor', $f5),

            // Vertical stair flights (2F <-> 3F <-> 4F <-> 5F; NEVER accessible)
            $this->e('CZ2-N-STAIRS-NE', 'CZ3-N-STAIRS-NE', EdgeType::Stairs, false, false, 'Climb Center Zone NE stairs up to 3rd Floor', 'Walk down Center Zone NE stairs to 2nd Floor', self::SOURCE_TAG_BUILDING),
            $this->e('CZ3-N-STAIRS-SE', 'CZ4-N-STAIRS-NE', EdgeType::Stairs, false, false, 'Climb Center Zone SE stairs up to 4th Floor', 'Walk down Center Zone NE stairs to 3rd Floor', self::SOURCE_TAG_BUILDING),
            $this->e('CZ4-N-STAIRS-SE', 'CZ5-N-STAIRS-NE', EdgeType::Stairs, false, false, 'Climb Center Zone SE stairs up to 5th Floor', 'Walk down Center Zone NE stairs to 4th Floor', self::SOURCE_TAG_BUILDING),
        ];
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
                'name' => 'Center Zone Stairway 1 (2F–3F Northeast)',
                'connector_type' => ConnectorType::Stairs,
                'is_accessible' => false,
                'is_verified_accessible' => false,
                'source_reference' => '[SRC: LAYOUT/CENTERZONE2ndFloor.png, CENTERZONE3rdFloor.png]',
                'stops' => [
                    ['floor' => 2, 'node_key' => 'CZ2-N-STAIRS-NE', 'up' => true, 'down' => false],
                    ['floor' => 3, 'node_key' => 'CZ3-N-STAIRS-NE', 'up' => false, 'down' => true],
                ],
            ],
            [
                'name' => 'Center Zone Upper Stairs (3F–5F East)',
                'connector_type' => ConnectorType::Stairs,
                'is_accessible' => false,
                'is_verified_accessible' => false,
                'source_reference' => '[SRC: LAYOUT/CENTERZONE3rdFloor.png–CENTERZONE5thFloor.png]',
                'stops' => [
                    ['floor' => 3, 'node_key' => 'CZ3-N-STAIRS-SE', 'up' => true, 'down' => false],
                    ['floor' => 4, 'node_key' => 'CZ4-N-STAIRS-SE', 'up' => true, 'down' => true],
                    ['floor' => 5, 'node_key' => 'CZ5-N-STAIRS-NE', 'up' => false, 'down' => true],
                ],
            ],
            [
                'name' => 'Center Zone 2nd Floor Southeast Stairs (DOWN)',
                'connector_type' => ConnectorType::Stairs,
                'is_accessible' => false,
                'is_verified_accessible' => false,
                'source_reference' => '[SRC: LAYOUT/CENTERZONE2ndFloor.png, DOWN]',
                'stops' => [
                    ['floor' => 2, 'node_key' => 'CZ2-N-STAIRS-SE', 'up' => false, 'down' => true],
                ],
            ],
            [
                'name' => 'Center Zone 2nd Floor RAMP DOWN',
                'connector_type' => ConnectorType::Ramp,
                'is_accessible' => true,
                'is_verified_accessible' => true,
                'source_reference' => '[SRC: LAYOUT/CENTERZONE2ndFloor.png, RAMP DOWN]',
                'stops' => [
                    ['floor' => 2, 'node_key' => 'CZ2-N-RAMP-BTM', 'up' => true, 'down' => true],
                ],
            ],
        ];
    }
}

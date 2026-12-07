<?php

namespace App\Services;

use App\Enums\EdgeType;
use App\Enums\NodeType;
use App\Models\Building;
use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\Room;
use App\Support\DomainGuards;
use App\Support\DraftMapGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Populates CP-016 Campus Overview geometry, cross-building bridges, outdoor landmarks, and walkways in a draft MapVersion.
 */
final class CampusOverviewImporter
{
    private const SOURCE_OVERVIEW = '[SRC: LAYOUT/map visualization.png]';

    private const SOURCE_WC_BRIDGE = '[SRC: LAYOUT/WESTWINGroundFloor.png–WESTWING5thFloor.png & CENTERZONEGroundFloor.png–5thFloor.png]';

    private const SOURCE_CE_BRIDGE = '[SRC: LAYOUT/CENTERZONE2ndFloor.png–3rdFloor.png & EASTWING2ndFloor.png–3rdFloor.png]';

    private const ESTIMATED_OUTDOOR_METERS_PER_PIXEL = 0.18;

    private const ESTIMATED_BRIDGE_METERS = 3.00;

    private const ESTIMATED_STAIR_BRIDGE_METERS = 4.00;

    private const ESTIMATED_THRESHOLD_METERS = 1.50;

    /**
     * Import Campus Overview geometry, cross-building bridges, landmarks, and walkways into a draft MapVersion.
     *
     * @return array{
     *     map_version_id: int,
     *     version_number: int,
     *     label: string,
     *     buildings_updated: int,
     *     landmarks_created: int,
     *     landmark_rooms: int,
     *     outdoor_nodes: int,
     *     cross_building_bridges: int,
     *     entrance_thresholds: int,
     *     outdoor_walkways: int,
     *     total_edges_created: int
     * }
     */
    public function import(MapVersion $targetVersion, bool $replace = false): array
    {
        return DB::transaction(function () use ($targetVersion, $replace): array {
            DraftMapGuard::assertEditableVersion($targetVersion);

            $this->assertOverviewImageReadable();

            /** @var array<string, Building> $buildings */
            $buildings = [];
            foreach (['ADMIN', 'COLLEGE', 'WEST', 'CENTER', 'EAST', 'LUX'] as $code) {
                $b = Building::query()
                    ->where('map_version_id', $targetVersion->id)
                    ->where('code', $code)
                    ->first();

                if (! $b) {
                    throw new RuntimeException(
                        "Required building '{$code}' is missing from MapVersion #{$targetVersion->id}. Import all 6 indoor buildings before running campus overview.",
                    );
                }

                $buildings[$code] = $b;
            }

            $existingLandmarkIds = Building::query()
                ->where('map_version_id', $targetVersion->id)
                ->whereIn('code', ['CLINIC', 'PARK'])
                ->pluck('id');

            $existingOutdoorNodeIds = NavNode::query()
                ->where('map_version_id', $targetVersion->id)
                ->where('is_outdoor', true)
                ->pluck('id');

            $existingCrossEdges = NavEdge::query()
                ->where('map_version_id', $targetVersion->id)
                ->get(['id', 'from_node_id', 'to_node_id']);

            $nodeBuildingMap = NavNode::query()
                ->where('map_version_id', $targetVersion->id)
                ->pluck('building_id', 'id')
                ->all();

            $outdoorOrCrossEdgeIds = [];
            $outdoorSet = array_flip($existingOutdoorNodeIds->all());
            foreach ($existingCrossEdges as $edge) {
                $fromOutdoor = isset($outdoorSet[$edge->from_node_id]);
                $toOutdoor = isset($outdoorSet[$edge->to_node_id]);
                $fromBldg = $nodeBuildingMap[$edge->from_node_id] ?? null;
                $toBldg = $nodeBuildingMap[$edge->to_node_id] ?? null;

                if ($fromOutdoor || $toOutdoor || ($fromBldg !== null && $toBldg !== null && $fromBldg !== $toBldg)) {
                    $outdoorOrCrossEdgeIds[] = $edge->id;
                }
            }

            $hasExistingOverviewData = $existingLandmarkIds->isNotEmpty()
                || $existingOutdoorNodeIds->isNotEmpty()
                || $outdoorOrCrossEdgeIds !== [];

            if ($hasExistingOverviewData) {
                if (! $replace) {
                    throw new RuntimeException(
                        "Campus overview, outdoor landmarks, or cross-building bridges already exist in MapVersion #{$targetVersion->id}. Re-run with --replace to refresh them.",
                    );
                }

                if ($existingOutdoorNodeIds->isNotEmpty()) {
                    Kiosk::query()->whereIn('assigned_node_id', $existingOutdoorNodeIds)->delete();
                }
                if ($outdoorOrCrossEdgeIds !== []) {
                    NavEdge::query()->whereIn('id', $outdoorOrCrossEdgeIds)->delete();
                }
                if ($existingOutdoorNodeIds->isNotEmpty()) {
                    NavNode::query()->whereIn('id', $existingOutdoorNodeIds)->delete();
                }
                if ($existingLandmarkIds->isNotEmpty()) {
                    Building::query()->whereIn('id', $existingLandmarkIds)->delete();
                }
            }

            // 1. Update overview boxes on all 6 existing indoor buildings
            $buildingsUpdated = 0;
            foreach ($this->indoorOverviewDefinitions() as $code => $meta) {
                $building = $buildings[$code];
                DraftMapGuard::run(fn () => $building->update([
                    'overview_x' => $meta['x'],
                    'overview_y' => $meta['y'],
                    'overview_box_json' => $meta['box'],
                    'is_verified' => false,
                ]));
                $buildingsUpdated++;
            }

            // 2. Resolve all required indoor bridge & entrance anchor nodes inside targetVersion
            $indoorNodes = $this->resolveIndoorAnchorNodes($targetVersion, $buildings);

            // 3. Create CLINIC and MONARCHS PARK standalone landmark buildings (has_indoor_plans = false)
            $landmarksCreated = 0;
            foreach ($this->landmarkBuildingDefinitions() as $def) {
                $buildings[$def['code']] = DraftMapGuard::run(fn () => Building::query()->create([
                    'map_version_id' => $targetVersion->id,
                    'code' => $def['code'],
                    'name' => $def['name'],
                    'has_indoor_plans' => false,
                    'overview_x' => $def['x'],
                    'overview_y' => $def['y'],
                    'overview_box_json' => $def['box'],
                    'source_reference' => $def['source_reference'],
                    'is_verified' => false,
                ]));
                $landmarksCreated++;
            }

            // 4. Create all 20 outdoor nodes (2 Landmark pins + 5 Building outdoor portals + 13 Courtyard walkway junctions)
            /** @var array<string, NavNode> $outdoorNodes */
            $outdoorNodes = [];
            foreach ($this->outdoorNodeDefinitions() as $nodeDef) {
                $bldgId = $nodeDef['building_code'] !== null ? $buildings[$nodeDef['building_code']]->id : null;

                $outdoorNodes[$nodeDef['key']] = DraftMapGuard::run(fn () => NavNode::query()->create([
                    'map_version_id' => $targetVersion->id,
                    'building_id' => $bldgId,
                    'floor_id' => null,
                    'is_outdoor' => true,
                    'node_type' => $nodeDef['node_type'],
                    'label' => $nodeDef['label'],
                    'x' => $nodeDef['x'],
                    'y' => $nodeDef['y'],
                    'source_reference' => $nodeDef['source_reference'],
                    'is_verified' => false,
                ]));
            }

            // 5. Create searchable Room records (floor_id = null) for CLINIC and MONARCHS PARK
            $landmarkRoomsCreated = 0;
            foreach ($this->landmarkBuildingDefinitions() as $def) {
                $pinNode = $outdoorNodes[$def['node_key']];
                $landmarkBldg = $buildings[$def['code']];

                DraftMapGuard::run(fn () => Room::query()->create([
                    'map_version_id' => $targetVersion->id,
                    'building_id' => $landmarkBldg->id,
                    'floor_id' => null,
                    'primary_node_id' => $pinNode->id,
                    'name' => $def['room_name'],
                    'room_number' => null,
                    'category' => $def['category'],
                    'aliases_json' => $def['aliases'],
                    'area_sqm' => null,
                    'staff_only' => false,
                    'is_searchable' => true,
                    'hotspot_x' => $def['x'],
                    'hotspot_y' => $def['y'],
                    'hotspot_polygon_json' => $def['box'],
                    'source_reference' => $def['source_reference'],
                    'is_verified' => false,
                ]));
                $landmarkRoomsCreated++;
            }

            /** @var array<string, NavNode> $allNodes */
            $allNodes = $indoorNodes + $outdoorNodes;

            // 6. Create cross-building bridges (8), entrance threshold links (5), and outdoor walkways (25)
            $crossBridgesCount = $this->insertEdges($targetVersion, $allNodes, $this->crossBuildingBridgeDefinitions(), 'bridge');
            $thresholdsCount = $this->insertEdges($targetVersion, $allNodes, $this->entranceThresholdDefinitions(), 'threshold');
            $walkwaysCount = $this->insertEdges($targetVersion, $allNodes, $this->outdoorWalkwayDefinitions(), 'outdoor');

            return [
                'map_version_id' => $targetVersion->id,
                'version_number' => $targetVersion->version_number,
                'label' => $targetVersion->label,
                'buildings_updated' => $buildingsUpdated,
                'landmarks_created' => $landmarksCreated,
                'landmark_rooms' => $landmarkRoomsCreated,
                'outdoor_nodes' => count($outdoorNodes),
                'cross_building_bridges' => $crossBridgesCount,
                'entrance_thresholds' => $thresholdsCount,
                'outdoor_walkways' => $walkwaysCount,
                'total_edges_created' => $crossBridgesCount + $thresholdsCount + $walkwaysCount,
            ];
        });
    }

    private function assertOverviewImageReadable(): void
    {
        $disk = Storage::disk('campus_maps');
        if (! $disk->exists('map visualization.png')) {
            throw new RuntimeException("Required Campus Overview image 'map visualization.png' is missing from campus_maps disk.");
        }

        $dimensions = @getimagesize($disk->path('map visualization.png'));
        if (! is_array($dimensions) || $dimensions[0] < 1 || $dimensions[1] < 1) {
            throw new RuntimeException("Could not read pixel dimensions for 'map visualization.png'.");
        }
    }

    /**
     * @param array<string, Building> $buildings
     * @return array<string, NavNode>
     */
    private function resolveIndoorAnchorNodes(MapVersion $version, array $buildings): array
    {
        $required = [
            'WW1-N-MAIN-ENT' => ['WEST', 'West Wing South Main Entrance'],
            'WW1-N-LOBBY' => ['WEST', 'West Wing Ground Lobby'],
            'WW2-N-LOBBY' => ['WEST', 'West Wing 2F Lobby'],
            'WW3-N-LOBBY' => ['WEST', 'West Wing 3F Lobby'],
            'WW4-N-LOBBY' => ['WEST', 'West Wing 4F Lobby'],
            'WW5-N-LOBBY' => ['WEST', 'West Wing 5F Lobby'],
            'CZ1-N-WEST-END' => ['CENTER', 'West Wing Ground Portal (Center Zone)'],
            'CZ2-N-WEST-END' => ['CENTER', 'West Wing 2F Portal (Center Zone)'],
            'CZ2-N-STAIRS-SE' => ['CENTER', 'Stairway 2 SE (DOWN to East Wing 2F)'],
            'CZ2-N-RAMP-BTM' => ['CENTER', '2F RAMP DOWN Landing (East Wing 2F)'],
            'CZ3-N-WEST-END' => ['CENTER', 'West Wing 3F Portal (Center Zone)'],
            'CZ3-N-COR-E' => ['CENTER', 'Center 3F Corridor East'],
            'CZ4-N-WEST-END' => ['CENTER', 'West Wing 4F Portal (Center Zone)'],
            'CZ5-N-WEST-END' => ['CENTER', 'West Wing 5F Portal (Center Zone)'],
            'EW1-N-MAIN-ENT' => ['EAST', 'East Wing South Main Entrance'],
            'EW2-N-CZ-PORTAL' => ['EAST', 'Center Zone 2F Portal (East Wing)'],
            'EW3-N-CZ-PORTAL' => ['EAST', 'Center Zone 3F Portal (East Wing)'],
            'AG-N-MAIN-ENT' => ['ADMIN', 'MAIN ENTRANCE'],
            'C1-N-RAMP-ENT' => ['COLLEGE', 'MAIN ENTRANCE (RAMP UP Foot)'],
            'LUX-N-MAIN-ENT' => ['LUX', 'Luxembourg Hall South Main Entrance'],
        ];

        $resolved = [];
        foreach ($required as $key => [$bldgCode, $label]) {
            $node = NavNode::query()
                ->where('map_version_id', $version->id)
                ->where('building_id', $buildings[$bldgCode]->id)
                ->where('is_outdoor', false)
                ->where('label', $label)
                ->first();

            if (! $node) {
                throw new RuntimeException(
                    "Required indoor anchor node '{$label}' ({$bldgCode}) was not found in MapVersion #{$version->id}.",
                );
            }

            $resolved[$key] = $node;
        }

        return $resolved;
    }

    /**
     * @param array<string, NavNode> $nodesByKey
     * @param list<array{from: string, to: string, edge_type: EdgeType, is_accessible: bool, is_verified_accessible: bool, instruction: string, reverse_instruction: string, source_reference: string}> $definitions
     */
    private function insertEdges(MapVersion $version, array $nodesByKey, array $definitions, string $mode): int
    {
        $count = 0;

        foreach ($definitions as $edgeDef) {
            $from = $nodesByKey[$edgeDef['from']];
            $to = $nodesByKey[$edgeDef['to']];
            $isStairs = $edgeDef['edge_type'] === EdgeType::Stairs;

            DomainGuards::assertAccessibilityFlags(
                $edgeDef['is_accessible'],
                $edgeDef['is_verified_accessible'],
                $isStairs,
                "Campus overview edge {$edgeDef['from']} -> {$edgeDef['to']}",
            );

            $distance = match ($mode) {
                'bridge' => $isStairs ? self::ESTIMATED_STAIR_BRIDGE_METERS : self::ESTIMATED_BRIDGE_METERS,
                'threshold' => self::ESTIMATED_THRESHOLD_METERS,
                default => max(
                    2.0,
                    round(hypot((float) $to->x - (float) $from->x, (float) $to->y - (float) $from->y) * self::ESTIMATED_OUTDOOR_METERS_PER_PIXEL, 2),
                ),
            };

            DraftMapGuard::run(fn () => NavEdge::query()->create([
                'map_version_id' => $version->id,
                'from_node_id' => $from->id,
                'to_node_id' => $to->id,
                'edge_type' => $edgeDef['edge_type'],
                'distance' => $distance,
                'distance_is_verified' => false,
                'is_accessible' => $edgeDef['is_accessible'],
                'is_verified_accessible' => $edgeDef['is_verified_accessible'],
                'one_way' => false,
                'is_closed' => false,
                'instruction_text' => $edgeDef['instruction'],
                'reverse_instruction_text' => $edgeDef['reverse_instruction'],
                'source_reference' => $edgeDef['source_reference'],
                'is_verified' => false,
            ]));
            $count++;
        }

        return $count;
    }

    /**
     * @return array<string, array{x: float, y: float, box: list<array{0: float, 1: float}>}>
     */
    private function indoorOverviewDefinitions(): array
    {
        return [
            'WEST' => ['x' => 210, 'y' => 220, 'box' => [[128, 174], [292, 174], [292, 266], [128, 266]]],
            'CENTER' => ['x' => 350, 'y' => 225, 'box' => [[294, 184], [405, 184], [405, 266], [294, 266]]],
            'EAST' => ['x' => 454, 'y' => 227, 'box' => [[407, 188], [501, 188], [501, 266], [407, 266]]],
            'ADMIN' => ['x' => 550, 'y' => 324, 'box' => [[504, 184], [596, 184], [596, 464], [504, 464]]],
            'COLLEGE' => ['x' => 278, 'y' => 535, 'box' => [[216, 476], [341, 476], [341, 594], [216, 594]]],
            'LUX' => ['x' => 485, 'y' => 536, 'box' => [[428, 464], [541, 464], [541, 608], [428, 608]]],
        ];
    }

    /**
     * @return list<array{
     *     code: string,
     *     name: string,
     *     room_name: string,
     *     category: string,
     *     aliases: list<string>,
     *     node_key: string,
     *     x: float,
     *     y: float,
     *     box: list<array{0: float, 1: float}>,
     *     source_reference: string
     * }>
     */
    private function landmarkBuildingDefinitions(): array
    {
        return [
            [
                'code' => 'CLINIC',
                'name' => 'Clinic',
                'room_name' => 'CLINIC',
                'category' => 'clinic',
                'aliases' => ['School Clinic', 'Infirmary', 'Medical Clinic'],
                'node_key' => 'OUT-CLINIC-PIN',
                'x' => 204,
                'y' => 371,
                'box' => [[162, 314], [246, 314], [246, 428], [162, 428]],
                'source_reference' => '[SRC: LAYOUT/map visualization.png, CLINIC]',
            ],
            [
                'code' => 'PARK',
                'name' => 'Monarchs Park',
                'room_name' => 'MONARCHS PARK',
                'category' => 'landmark',
                'aliases' => ['Monarch Park', 'Campus Park', 'Courtyard', 'Quad'],
                'node_key' => 'OUT-PARK-PIN',
                'x' => 365,
                'y' => 365,
                'box' => [[278, 308], [451, 308], [451, 422], [278, 422]],
                'source_reference' => '[SRC: LAYOUT/map visualization.png, MONARCHS PARK]',
            ],
        ];
    }

    /**
     * @return list<array{key: string, building_code: string|null, node_type: NodeType, label: string, x: float, y: float, source_reference: string}>
     */
    private function outdoorNodeDefinitions(): array
    {
        $src = self::SOURCE_OVERVIEW;

        return [
            // Landmark Pins (2)
            $this->on('OUT-CLINIC-PIN', 'CLINIC', NodeType::Landmark, 'CLINIC', 204, 371, '[SRC: LAYOUT/map visualization.png, CLINIC]'),
            $this->on('OUT-PARK-PIN', 'PARK', NodeType::Landmark, 'MONARCHS PARK', 365, 365, '[SRC: LAYOUT/map visualization.png, MONARCHS PARK]'),

            // Building Outdoor Entrance Portals (5)
            $this->on('OUT-WEST-ENT', 'WEST', NodeType::OutdoorWalkway, 'West Wing Outdoor Entrance', 245, 272, $src),
            $this->on('OUT-EAST-ENT', 'EAST', NodeType::OutdoorWalkway, 'East Wing Outdoor Entrance', 472, 272, $src),
            $this->on('OUT-ADMIN-ENT', 'ADMIN', NodeType::OutdoorWalkway, 'Admin Building Outdoor Entrance (SW Courtyard)', 504, 435, $src),
            $this->on('OUT-COLLEGE-ENT', 'COLLEGE', NodeType::OutdoorWalkway, 'College Building Outdoor Entrance (Ramp Foot)', 342, 476, $src),
            $this->on('OUT-LUX-ENT', 'LUX', NodeType::OutdoorWalkway, 'Luxembourg Hall Outdoor Entrance (South)', 485, 608, $src),

            // Courtyard Walkway Junctions (13)
            $this->on('OUT-W-PLAZA', null, NodeType::OutdoorWalkway, 'North-West Courtyard Walkway', 245, 286, $src),
            $this->on('OUT-N-MID', null, NodeType::OutdoorWalkway, 'North Center Courtyard Walkway', 365, 286, $src),
            $this->on('OUT-NE-CORNER', null, NodeType::OutdoorWalkway, 'North-East Courtyard Walkway', 472, 286, $src),
            $this->on('OUT-NW-WALK', null, NodeType::OutdoorWalkway, 'West Courtyard Path (Clinic / Park)', 262, 371, $src),
            $this->on('OUT-E-COURTYARD', null, NodeType::OutdoorWalkway, 'East Courtyard Path (Park / Admin)', 472, 365, $src),
            $this->on('OUT-SW-CORNER', null, NodeType::OutdoorWalkway, 'South-West Courtyard Perimeter', 200, 444, $src),
            $this->on('OUT-SW-WALK', null, NodeType::OutdoorWalkway, 'South-West Plaza Junction', 262, 444, $src),
            $this->on('OUT-S-PLAZA', null, NodeType::OutdoorWalkway, 'South Central Plaza (Park / College)', 365, 444, $src),
            $this->on('OUT-SE-JUNCT', null, NodeType::OutdoorWalkway, 'South-East Courtyard Junction (Admin / Lux)', 472, 444, $src),
            $this->on('OUT-COLLEGE-SW', null, NodeType::OutdoorWalkway, 'Campus South-West Perimeter Walk', 200, 616, $src),
            $this->on('OUT-LUX-SOUTH', null, NodeType::OutdoorWalkway, 'Luxembourg Hall South Apron Walkway', 485, 616, $src),
            $this->on('OUT-LUX-SE', null, NodeType::OutdoorWalkway, 'Campus South-East Corner Walk', 556, 616, $src),
            $this->on('OUT-LUX-NE', null, NodeType::OutdoorWalkway, 'East Courtyard Apron (Admin / Lux)', 556, 476, $src),
        ];
    }

    private function on(
        string $key,
        ?string $buildingCode,
        NodeType $type,
        string $label,
        float $x,
        float $y,
        string $sourceReference,
    ): array {
        return [
            'key' => $key,
            'building_code' => $buildingCode,
            'node_type' => $type,
            'label' => $label,
            'x' => $x,
            'y' => $y,
            'source_reference' => $sourceReference,
        ];
    }

    /**
     * Cross-building indoor bridges: 5 West<->Center (1F-5F) + 3 Center<->East (2F ramp/stairs & 3F hallway) = 8 edges.
     *
     * @return list<array{from: string, to: string, edge_type: EdgeType, is_accessible: bool, is_verified_accessible: bool, instruction: string, reverse_instruction: string, source_reference: string}>
     */
    private function crossBuildingBridgeDefinitions(): array
    {
        return [
            // West Wing <-> Center Zone (1F - 5F)
            $this->e('WW1-N-LOBBY', 'CZ1-N-WEST-END', EdgeType::Hallway, true, true, 'Cross east from West Wing Ground Lobby into Center Zone Ground Floor', 'Cross west from Center Zone Ground Floor into West Wing Ground Lobby', self::SOURCE_WC_BRIDGE),
            $this->e('WW2-N-LOBBY', 'CZ2-N-WEST-END', EdgeType::Hallway, true, true, 'Cross east from West Wing 2F Lobby into Center Zone 2nd Floor', 'Cross west from Center Zone 2nd Floor into West Wing 2F Lobby', self::SOURCE_WC_BRIDGE),
            $this->e('WW3-N-LOBBY', 'CZ3-N-WEST-END', EdgeType::Hallway, true, true, 'Cross east from West Wing 3F Lobby into Center Zone 3rd Floor', 'Cross west from Center Zone 3rd Floor into West Wing 3F Lobby', self::SOURCE_WC_BRIDGE),
            $this->e('WW4-N-LOBBY', 'CZ4-N-WEST-END', EdgeType::Hallway, true, true, 'Cross east from West Wing 4F Lobby into Center Zone 4th Floor', 'Cross west from Center Zone 4th Floor into West Wing 4F Lobby', self::SOURCE_WC_BRIDGE),
            $this->e('WW5-N-LOBBY', 'CZ5-N-WEST-END', EdgeType::Hallway, true, true, 'Cross east from West Wing 5F Lobby into Center Zone 5th Floor', 'Cross west from Center Zone 5th Floor into West Wing 5F Lobby', self::SOURCE_WC_BRIDGE),

            // Center Zone <-> East Wing (2F accessible ramp landing + parallel stairs, and 3F direct hallway)
            $this->e('CZ2-N-RAMP-BTM', 'EW2-N-CZ-PORTAL', EdgeType::Hallway, true, true, 'Continue east from Center Zone 2F RAMP DOWN onto East Wing 2nd Floor', 'Walk west from East Wing 2nd Floor to bottom of Center Zone 2F RAMP', self::SOURCE_CE_BRIDGE),
            $this->e('CZ2-N-STAIRS-SE', 'EW2-N-CZ-PORTAL', EdgeType::Stairs, false, false, 'Walk down Center Zone 2F SE stairs onto East Wing 2nd Floor', 'Walk up Center Zone 2F SE stairs from East Wing 2nd Floor', self::SOURCE_CE_BRIDGE),
            $this->e('CZ3-N-COR-E', 'EW3-N-CZ-PORTAL', EdgeType::Hallway, true, true, 'Cross east from Center Zone 3F Corridor directly onto East Wing 3rd Floor', 'Cross west from East Wing 3rd Floor directly into Center Zone 3F Corridor', self::SOURCE_CE_BRIDGE),
        ];
    }

    /**
     * Building entrance threshold links connecting outdoor courtyard portals to indoor main entrances (5 edges).
     *
     * @return list<array{from: string, to: string, edge_type: EdgeType, is_accessible: bool, is_verified_accessible: bool, instruction: string, reverse_instruction: string, source_reference: string}>
     */
    private function entranceThresholdDefinitions(): array
    {
        $src = self::SOURCE_OVERVIEW;

        return [
            $this->e('OUT-WEST-ENT', 'WW1-N-MAIN-ENT', EdgeType::Door, true, true, 'Enter West Wing via south double doors', 'Step outside West Wing south main entrance', $src),
            $this->e('OUT-EAST-ENT', 'EW1-N-MAIN-ENT', EdgeType::Door, true, true, 'Enter East Wing via south main entrance', 'Step outside East Wing south main entrance', $src),
            $this->e('OUT-ADMIN-ENT', 'AG-N-MAIN-ENT', EdgeType::Door, true, true, 'Enter Admin Building via step-free Main Entrance', 'Step outside Admin Building Main Entrance to courtyard', $src),
            $this->e('OUT-COLLEGE-ENT', 'C1-N-RAMP-ENT', EdgeType::Door, true, true, 'Enter College Building via wheelchair-accessible RAMP UP entrance', 'Step outside College Building to campus courtyard plaza', $src),
            $this->e('OUT-LUX-ENT', 'LUX-N-MAIN-ENT', EdgeType::Door, true, true, 'Enter Luxembourg Hall via step-free 9.650 m south Main Entrance', 'Step outside Luxembourg Hall south Main Entrance', $src),
        ];
    }

    /**
     * Outdoor courtyard walkway edges (25 accessible segments connecting buildings, CLINIC, and MONARCHS PARK).
     *
     * @return list<array{from: string, to: string, edge_type: EdgeType, is_accessible: bool, is_verified_accessible: bool, instruction: string, reverse_instruction: string, source_reference: string}>
     */
    private function outdoorWalkwayDefinitions(): array
    {
        $src = self::SOURCE_OVERVIEW;

        return [
            $this->e('OUT-W-PLAZA', 'OUT-WEST-ENT', EdgeType::Outdoor, true, true, 'Walk north to West Wing Main Entrance', 'Step south onto north-west courtyard walkway', $src),
            $this->e('OUT-W-PLAZA', 'OUT-N-MID', EdgeType::Outdoor, true, true, 'Walk east along north courtyard past Center Zone', 'Walk west along north courtyard toward West Wing', $src),
            $this->e('OUT-N-MID', 'OUT-NE-CORNER', EdgeType::Outdoor, true, true, 'Continue east along north courtyard toward East Wing', 'Walk west along north courtyard toward Center Zone', $src),
            $this->e('OUT-NE-CORNER', 'OUT-EAST-ENT', EdgeType::Outdoor, true, true, 'Walk north to East Wing Main Entrance', 'Step south onto north-east courtyard walkway', $src),
            $this->e('OUT-N-MID', 'OUT-PARK-PIN', EdgeType::Outdoor, true, true, 'Enter Monarchs Park from the north walkway', 'Walk north out of Monarchs Park toward Center Zone', $src),

            $this->e('OUT-W-PLAZA', 'OUT-NW-WALK', EdgeType::Outdoor, true, true, 'Walk south along west courtyard path between Clinic and Monarchs Park', 'Walk north toward West Wing courtyard', $src),
            $this->e('OUT-NW-WALK', 'OUT-CLINIC-PIN', EdgeType::Outdoor, true, true, 'Follow step-free path west to the Clinic', 'Return east from the Clinic to west courtyard path', '[SRC: LAYOUT/map visualization.png, CLINIC]'),
            $this->e('OUT-NW-WALK', 'OUT-PARK-PIN', EdgeType::Outdoor, true, true, 'Enter Monarchs Park from the west walkway', 'Exit Monarchs Park west toward the Clinic path', '[SRC: LAYOUT/map visualization.png, MONARCHS PARK]'),
            $this->e('OUT-NW-WALK', 'OUT-SW-WALK', EdgeType::Outdoor, true, true, 'Continue south along west courtyard path', 'Walk north along west courtyard path toward Clinic', $src),

            $this->e('OUT-NE-CORNER', 'OUT-E-COURTYARD', EdgeType::Outdoor, true, true, 'Walk south along east courtyard between Monarchs Park and Admin Building', 'Walk north toward East Wing entrance', $src),
            $this->e('OUT-E-COURTYARD', 'OUT-PARK-PIN', EdgeType::Outdoor, true, true, 'Enter Monarchs Park from the east courtyard', 'Exit Monarchs Park east toward Admin courtyard path', '[SRC: LAYOUT/map visualization.png, MONARCHS PARK]'),
            $this->e('OUT-E-COURTYARD', 'OUT-SE-JUNCT', EdgeType::Outdoor, true, true, 'Continue south along east courtyard toward Admin and Lux Hall', 'Walk north along east courtyard past Monarchs Park', $src),

            $this->e('OUT-SW-WALK', 'OUT-SW-CORNER', EdgeType::Outdoor, true, true, 'Walk west along south plaza perimeter', 'Walk east to south-west plaza junction', $src),
            $this->e('OUT-SW-WALK', 'OUT-S-PLAZA', EdgeType::Outdoor, true, true, 'Walk east across south plaza in front of Monarchs Park', 'Walk west across south plaza toward Clinic path', $src),
            $this->e('OUT-S-PLAZA', 'OUT-PARK-PIN', EdgeType::Outdoor, true, true, 'Enter Monarchs Park from the south plaza', 'Step south out of Monarchs Park onto central plaza', '[SRC: LAYOUT/map visualization.png, MONARCHS PARK]'),
            $this->e('OUT-S-PLAZA', 'OUT-SE-JUNCT', EdgeType::Outdoor, true, true, 'Walk east across south plaza toward Admin Building', 'Walk west across south plaza toward College and Monarchs Park', $src),
            $this->e('OUT-SE-JUNCT', 'OUT-ADMIN-ENT', EdgeType::Outdoor, true, true, 'Walk northeast to Admin Building Main Entrance courtyard apron', 'Step southwest from Admin Main Entrance into courtyard junction', $src),

            $this->e('OUT-SW-WALK', 'OUT-COLLEGE-ENT', EdgeType::Outdoor, true, true, 'Walk southeast to College Building RAMP UP Main Entrance', 'Walk northwest from College Main Entrance to plaza', $src),
            $this->e('OUT-S-PLAZA', 'OUT-COLLEGE-ENT', EdgeType::Outdoor, true, true, 'Walk southwest from central plaza to College Main Entrance', 'Walk northeast from College Main Entrance onto central plaza', $src),

            $this->e('OUT-SE-JUNCT', 'OUT-LUX-NE', EdgeType::Outdoor, true, true, 'Walk east along north-east side of Luxembourg Hall courtyard', 'Walk west toward south-east courtyard junction', $src),
            $this->e('OUT-LUX-NE', 'OUT-LUX-SE', EdgeType::Outdoor, true, true, 'Walk south along east perimeter walkway beside Luxembourg Hall', 'Walk north along east perimeter toward Admin Building', $src),
            $this->e('OUT-LUX-SE', 'OUT-LUX-SOUTH', EdgeType::Outdoor, true, true, 'Turn west onto Luxembourg Hall south entrance apron', 'Walk east toward campus south-east corner walkway', $src),
            $this->e('OUT-LUX-SOUTH', 'OUT-LUX-ENT', EdgeType::Outdoor, true, true, 'Approach Luxembourg Hall 9.650 m south Main Entrance', 'Step south onto Luxembourg Hall entrance apron', $src),

            $this->e('OUT-SW-CORNER', 'OUT-COLLEGE-SW', EdgeType::Outdoor, true, true, 'Walk south along west campus perimeter past College Building', 'Walk north along west campus perimeter toward Clinic and Park', $src),
            $this->e('OUT-COLLEGE-SW', 'OUT-LUX-SOUTH', EdgeType::Outdoor, true, true, 'Walk east along south campus perimeter to Luxembourg Hall apron', 'Walk west along south perimeter past College Building', $src),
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
}

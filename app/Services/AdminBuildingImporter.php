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
 * Imports verified Phase 3 Admin Building data and draft graph coordinates (CP-010) into a draft MapVersion.
 */
final class AdminBuildingImporter
{
    private const SOURCE_TAG_BUILDING = '[SRC: LAYOUT/ADMINGroundFloor.png–ADMIN5thFloor.png]';

    private const ESTIMATED_METERS_PER_PIXEL = 0.04;

    private const ESTIMATED_STAIR_FLIGHT_METERS = 4.50;

    /**
     * Import Admin Building into either a specified draft version or a newly created draft MapVersion.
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

            $existingAdmin = Building::query()
                ->where('map_version_id', $version->id)
                ->where('code', 'ADMIN')
                ->first();

            if ($existingAdmin) {
                if (! $replace) {
                    throw new RuntimeException(
                        "Building ADMIN already exists in MapVersion #{$version->id}. Re-run with --replace or omit --map-version to create a new draft.",
                    );
                }

                $adminNodeIds = NavNode::query()
                    ->where('building_id', $existingAdmin->id)
                    ->pluck('id');
                if ($adminNodeIds->isNotEmpty()) {
                    Kiosk::query()->whereIn('assigned_node_id', $adminNodeIds)->delete();
                }
                $existingAdmin->delete();
            }

            $building = DraftMapGuard::run(fn () => Building::query()->create([
                'map_version_id' => $version->id,
                'code' => 'ADMIN',
                'name' => 'Admin Building',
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
            'label' => 'Admin Building Verified Draft (CP-010)',
            'status' => MapVersionStatus::Draft,
            'notes' => 'Phase 5 Admin Building data imported under D-2 (coordinates require editor confirmation before publishing).',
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
            throw new RuntimeException("Required Admin floor plan PNG '{$relativePath}' is missing from campus_maps disk.");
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
            ['level_order' => 1, 'display_name' => 'ADMIN GROUND FLOOR', 'image_path' => 'ADMINGroundFloor.png', 'source_reference' => '[SRC: LAYOUT/ADMINGroundFloor.png, ADMIN GROUND FLOOR]'],
            ['level_order' => 2, 'display_name' => 'ADMIN SECOND FLOOR', 'image_path' => 'ADMIN2ndFloor.png', 'source_reference' => '[SRC: LAYOUT/ADMIN2ndFloor.png, ADMIN SECOND FLOOR]'],
            ['level_order' => 3, 'display_name' => 'ADMIN THIRD FLOOR', 'image_path' => 'ADMIN3rdFloor.png', 'source_reference' => '[SRC: LAYOUT/ADMIN3rdFloor.png, ADMIN THIRD FLOOR]'],
            ['level_order' => 4, 'display_name' => 'ADMIN FOURTH FLOOR', 'image_path' => 'ADMIN4thFloor.png', 'source_reference' => '[SRC: LAYOUT/ADMIN4thFloor.png, ADMIN FOURTH FLOOR]'],
            ['level_order' => 5, 'display_name' => 'ADMIN FIFTH FLOOR', 'image_path' => 'ADMIN5thFloor.png', 'source_reference' => '[SRC: LAYOUT/ADMIN5thFloor.png, ADMIN FIFTH FLOOR]'],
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
            $this->groundRooms(),
            $this->secondFloorRooms(),
            $this->thirdFloorRooms(),
            $this->fourthFloorRooms(),
            $this->fifthFloorRooms(),
        );
    }

    /**
     * Ground Floor: 8 named rooms/areas + 2 Restrooms = 10 rooms.
     */
    private function groundRooms(): array
    {
        $src = 'LAYOUT/ADMINGroundFloor.png';

        return [
            [
                'floor' => 1, 'name' => 'STUFF SHOP', 'room_number' => null, 'area_sqm' => 49.42,
                'category' => 'facility', 'staff_only' => false,
                'aliases' => ['Stuff Shop', 'Staff Shop', 'School Store', 'Bookstore'],
                'node_key' => 'AG-N-STUFF-COR',
                'polygon' => [[50, 268], [195, 268], [195, 356], [50, 356]],
                'source_reference' => "[SRC: {$src}, STUFF SHOP 49.42 sqm]",
            ],
            [
                'floor' => 1, 'name' => 'STORAGE RM', 'room_number' => null, 'area_sqm' => null,
                'category' => 'storage', 'staff_only' => true, 'aliases' => [],
                'node_key' => null, // No visible doorway on drawing; confirmed skipped
                'polygon' => [[165, 390], [194, 390], [194, 450], [165, 450]],
                'source_reference' => "[SRC: {$src}, STORAGE RM]",
            ],
            [
                'floor' => 1, 'name' => 'ACCOUNTING / FINANCE', 'room_number' => null, 'area_sqm' => 12.10,
                'category' => 'office', 'staff_only' => false, 'aliases' => ['Accounting', 'Finance', 'Cashier'],
                'node_key' => null, // No visible doorway on drawing; confirmed skipped
                'polygon' => [[278, 268], [382, 268], [382, 334], [278, 334]],
                'source_reference' => "[SRC: {$src}, ACCOUNTING / FINANCE 12.1 sqm]",
            ],
            [
                'floor' => 1, 'name' => 'ACCOUNTING / FINANCE', 'room_number' => null, 'area_sqm' => 5.78,
                'category' => 'office', 'staff_only' => false, 'aliases' => ['Accounting', 'Finance'],
                'node_key' => 'AG-N-ACCFIN2',
                'polygon' => [[384, 268], [492, 268], [492, 334], [384, 334]],
                'source_reference' => "[SRC: {$src}, ACCOUNTING / FINANCE 5.78 sqm]",
            ],
            [
                'floor' => 1, 'name' => 'ACCOUNTING / FINANCE', 'room_number' => null, 'area_sqm' => 23.28,
                'category' => 'office', 'staff_only' => false, 'aliases' => ['Accounting', 'Finance', 'Cashier'],
                'node_key' => 'AG-N-ACCFIN3',
                'polygon' => [[270, 390], [416, 390], [416, 450], [270, 450]],
                'source_reference' => "[SRC: {$src}, ACCOUNTING / FINANCE 23.28 sqm]",
            ],
            [
                'floor' => 1, 'name' => 'PUBLIC RELATIONS OFFICE', 'room_number' => null, 'area_sqm' => 29.78,
                'category' => 'office', 'staff_only' => false, 'aliases' => ['PR Office', 'Public Relations'],
                'node_key' => 'AG-N-PR',
                'polygon' => [[598, 272], [730, 272], [730, 354], [598, 354]],
                'source_reference' => "[SRC: {$src}, PUBLIC RELATIONS OFFICE 29.78 sqm]",
            ],
            [
                'floor' => 1, 'name' => 'STORAGE AREA', 'room_number' => null, 'area_sqm' => 18.66,
                'category' => 'storage', 'staff_only' => true, 'aliases' => [],
                'node_key' => 'AG-N-STORAGE2',
                'polygon' => [[662, 166], [730, 166], [730, 270], [662, 270]],
                'source_reference' => "[SRC: {$src}, STORAGE AREA 18.66 sqm]",
            ],
            [
                'floor' => 1, 'name' => 'OFFICE OF THE REGISTRAR', 'room_number' => null, 'area_sqm' => 46.99,
                'category' => 'office', 'staff_only' => false, 'aliases' => ['Registrar', "Registrar's Office"],
                'node_key' => 'AG-N-REG-S',
                'polygon' => [[762, 202], [885, 202], [885, 354], [762, 354]],
                'source_reference' => "[SRC: {$src}, OFFICE OF THE REGISTRAR 46.99 sqm]",
            ],
            [
                'floor' => 1, 'name' => 'Restroom (Ground West)', 'room_number' => null, 'area_sqm' => null,
                'category' => 'restroom', 'staff_only' => false, 'aliases' => ['CR', 'Comfort Room', 'Restroom'],
                'node_key' => 'AG-N-WC-W',
                'polygon' => [[196, 390], [268, 390], [268, 450], [196, 450]],
                'source_reference' => "[SRC: {$src}, Restroom fixtures west of ACCOUNTING / FINANCE 23.28 sqm]",
            ],
            [
                'floor' => 1, 'name' => 'Restroom (Ground Northeast)', 'room_number' => null, 'area_sqm' => null,
                'category' => 'restroom', 'staff_only' => false, 'aliases' => ['CR', 'Comfort Room', 'Restroom'],
                'node_key' => 'AG-N-WC-NE',
                'polygon' => [[762, 48], [842, 48], [842, 110], [762, 110]],
                'source_reference' => "[SRC: {$src}, Restroom fixtures north of Stairway 3]",
            ],
        ];
    }

    /**
     * 2nd Floor: 19 named rooms (2 unreadable omitted per user instruction).
     */
    private function secondFloorRooms(): array
    {
        $src = 'LAYOUT/ADMIN2ndFloor.png';

        return [
            [
                'floor' => 2, 'name' => 'HE ROOM', 'room_number' => null, 'area_sqm' => 68.89,
                'category' => 'classroom', 'staff_only' => false, 'aliases' => ['Home Economics', 'HE Lab'],
                'node_key' => 'A2-N-HE-E',
                'polygon' => [[72, 222], [326, 222], [326, 315], [72, 315]],
                'source_reference' => "[SRC: {$src}, HE ROOM 68.89 sqm]",
            ],
            [
                'floor' => 2, 'name' => 'LUX CONFERENCE', 'room_number' => null, 'area_sqm' => null,
                'category' => 'conference', 'staff_only' => false, 'aliases' => ['Luxembourg Conference Room'],
                'node_key' => null, // Doorway not clearly visible on ADMIN2ndFloor.png
                'polygon' => [[216, 374], [334, 374], [334, 454], [216, 454]],
                'source_reference' => "[SRC: {$src}, LUX CONFERENCE]",
            ],
            [
                'floor' => 2, 'name' => 'INNOVE ROOM 1', 'room_number' => null, 'area_sqm' => null,
                'category' => 'office', 'staff_only' => true, 'aliases' => ['Innove 1'],
                'node_key' => 'A2-N-INN1',
                'polygon' => [[376, 265], [422, 265], [422, 314], [376, 314]],
                'source_reference' => "[SRC: {$src}, INNOVE ROOM 1]",
            ],
            [
                'floor' => 2, 'name' => 'INNOVE ROOM 2', 'room_number' => null, 'area_sqm' => null,
                'category' => 'office', 'staff_only' => true, 'aliases' => ['Innove 2'],
                'node_key' => 'A2-N-INN2',
                'polygon' => [[376, 316], [422, 316], [422, 362], [376, 362]],
                'source_reference' => "[SRC: {$src}, INNOVE ROOM 2]",
            ],
            [
                'floor' => 2, 'name' => 'INNOVE ROOM 3', 'room_number' => null, 'area_sqm' => null,
                'category' => 'office', 'staff_only' => true, 'aliases' => ['Innove 3'],
                'node_key' => 'A2-N-INN3',
                'polygon' => [[444, 265], [476, 265], [476, 320], [444, 320]],
                'source_reference' => "[SRC: {$src}, INNOVE ROOM 3]",
            ],
            [
                'floor' => 2, 'name' => 'INNOVE ROOM 4', 'room_number' => null, 'area_sqm' => null,
                'category' => 'office', 'staff_only' => true, 'aliases' => ['Innove 4'],
                'node_key' => 'A2-N-INN4',
                'polygon' => [[444, 322], [476, 322], [476, 374], [444, 374]],
                'source_reference' => "[SRC: {$src}, INNOVE ROOM 4]",
            ],
            [
                'floor' => 2, 'name' => 'INNOVE ROOM 5', 'room_number' => null, 'area_sqm' => null,
                'category' => 'office', 'staff_only' => true, 'aliases' => ['Innove 5'],
                'node_key' => 'A2-N-INN5',
                'polygon' => [[370, 398], [422, 398], [422, 454], [370, 454]],
                'source_reference' => "[SRC: {$src}, INNOVE ROOM 5]",
            ],
            [
                'floor' => 2, 'name' => 'CAPS', 'room_number' => null, 'area_sqm' => null,
                'category' => 'office', 'staff_only' => false, 'aliases' => ['CAPS Office', 'Center for Academic and Psychological Services'],
                'node_key' => 'A2-N-CAPS',
                'polygon' => [[478, 265], [522, 265], [522, 374], [478, 374]],
                'source_reference' => "[SRC: {$src}, CAPS]",
            ],
            [
                'floor' => 2, 'name' => 'FLEX', 'room_number' => null, 'area_sqm' => null,
                'category' => 'facility', 'staff_only' => false, 'aliases' => [],
                'node_key' => 'A2-N-FLEX',
                'polygon' => [[444, 376], [476, 376], [476, 454], [444, 454]],
                'source_reference' => "[SRC: {$src}, FLEX]",
            ],
            [
                'floor' => 2, 'name' => 'VOLT 1', 'room_number' => null, 'area_sqm' => null,
                'category' => 'facility', 'staff_only' => true, 'aliases' => [],
                'node_key' => 'A2-N-VOLT1',
                'polygon' => [[478, 392], [502, 392], [502, 454], [478, 454]],
                'source_reference' => "[SRC: {$src}, VOLT 1]",
            ],
            [
                'floor' => 2, 'name' => 'VOLT 2', 'room_number' => null, 'area_sqm' => null,
                'category' => 'facility', 'staff_only' => true, 'aliases' => [],
                'node_key' => 'A2-N-VOLT2',
                'polygon' => [[504, 392], [526, 392], [526, 454], [504, 454]],
                'source_reference' => "[SRC: {$src}, VOLT 2]",
            ],
            [
                'floor' => 2, 'name' => 'VOLT 3', 'room_number' => null, 'area_sqm' => null,
                'category' => 'facility', 'staff_only' => true, 'aliases' => [],
                'node_key' => 'A2-N-VOLT3',
                'polygon' => [[528, 392], [550, 392], [550, 454], [528, 454]],
                'source_reference' => "[SRC: {$src}, VOLT 3]",
            ],
            [
                'floor' => 2, 'name' => 'VOLT 4', 'room_number' => null, 'area_sqm' => null,
                'category' => 'facility', 'staff_only' => true, 'aliases' => [],
                'node_key' => 'A2-N-VOLT4',
                'polygon' => [[552, 392], [576, 392], [576, 454], [552, 454]],
                'source_reference' => "[SRC: {$src}, VOLT 4]",
            ],
            [
                'floor' => 2, 'name' => 'ART ROOM', 'room_number' => null, 'area_sqm' => 54.90,
                'category' => 'classroom', 'staff_only' => false, 'aliases' => ['Art Studio'],
                'node_key' => 'A2-N-ART',
                'polygon' => [[588, 268], [728, 268], [728, 454], [588, 454]],
                'source_reference' => "[SRC: {$src}, ART ROOM 54.9 sqm]",
            ],
            [
                'floor' => 2, 'name' => 'PANTRY', 'room_number' => null, 'area_sqm' => null,
                'category' => 'facility', 'staff_only' => true, 'aliases' => [],
                'node_key' => 'A2-N-PANTRY',
                'polygon' => [[730, 268], [778, 268], [778, 330], [730, 330]],
                'source_reference' => "[SRC: {$src}, PANTRY]",
            ],
            [
                'floor' => 2, 'name' => 'TCPD', 'room_number' => null, 'area_sqm' => 20.90,
                'category' => 'office', 'staff_only' => false, 'aliases' => ['TCPD Office'],
                'node_key' => 'A2-N-TCPD',
                'polygon' => [[730, 372], [816, 372], [816, 454], [730, 454]],
                'source_reference' => "[SRC: {$src}, TCPD 20.9 sqm]",
            ],
            [
                'floor' => 2, 'name' => 'HR OFFICE', 'room_number' => null, 'area_sqm' => null,
                'category' => 'office', 'staff_only' => false, 'aliases' => ['Human Resources', 'HR'],
                'node_key' => 'A2-N-HR',
                'polygon' => [[752, 166], [854, 166], [854, 266], [752, 266]],
                'source_reference' => "[SRC: {$src}, HR OFFICE]",
            ],
            [
                'floor' => 2, 'name' => 'HR HEAD OFFICE', 'room_number' => null, 'area_sqm' => null,
                'category' => 'office', 'staff_only' => false, 'aliases' => ['HR Head'],
                'node_key' => 'A2-N-HRHEAD',
                'polygon' => [[840, 204], [904, 204], [904, 266], [840, 266]],
                'source_reference' => "[SRC: {$src}, HR HEAD OFFICE]",
            ],
            [
                'floor' => 2, 'name' => 'CONFERENCE ROOM', 'room_number' => null, 'area_sqm' => null,
                'category' => 'conference', 'staff_only' => false, 'aliases' => ['HR Conference Room'],
                'node_key' => 'A2-N-CONF',
                'polygon' => [[840, 268], [904, 268], [904, 354], [840, 354]],
                'source_reference' => "[SRC: {$src}, CONFERENCE ROOM]",
            ],
        ];
    }

    /**
     * 3rd Floor: 9 named rooms (1 unreadable stairwell corner omitted per user instruction).
     */
    private function thirdFloorRooms(): array
    {
        $src = 'LAYOUT/ADMIN3rdFloor.png';

        return [
            [
                'floor' => 3, 'name' => '1B QUIET TIME STUDY AREA', 'room_number' => null, 'area_sqm' => 46.40,
                'category' => 'library', 'staff_only' => false, 'aliases' => ['IB Quiet Time', 'Quiet Study Area'],
                'node_key' => 'A3-N-1BQT',
                'polygon' => [[64, 225], [180, 225], [180, 356], [64, 356]],
                'source_reference' => "[SRC: {$src}, 1B QUIET TIME STUDY AREA 46.4 sqm]",
            ],
            [
                'floor' => 3, 'name' => 'BASIC ED LIBRARY', 'room_number' => null, 'area_sqm' => 290.76,
                'category' => 'library', 'staff_only' => false, 'aliases' => ['Basic Education Library', 'High School Library', 'Grade School Library'],
                'node_key' => 'A3-N-LIB',
                'polygon' => [[182, 225], [612, 225], [612, 445], [182, 445]],
                'source_reference' => "[SRC: {$src}, BASIC ED LIBRARY 290.76 sqm]",
            ],
            [
                'floor' => 3, 'name' => 'TECHNICAL ROOM', 'room_number' => null, 'area_sqm' => 14.02,
                'category' => 'utility', 'staff_only' => true, 'aliases' => [],
                'node_key' => 'A3-N-TECH',
                'polygon' => [[538, 374], [610, 374], [610, 445], [538, 445]],
                'source_reference' => "[SRC: {$src}, TECHNICAL ROOM 14.02 sqm]",
            ],
            [
                'floor' => 3, 'name' => 'PASS SECTION', 'room_number' => null, 'area_sqm' => null,
                'category' => 'library', 'staff_only' => false, 'aliases' => [],
                'node_key' => 'A3-N-PASS',
                'polygon' => [[612, 264], [806, 264], [806, 346], [612, 346]],
                'source_reference' => "[SRC: {$src}, PASS SECTION]",
            ],
            [
                'floor' => 3, 'name' => 'INTERNET AREA', 'room_number' => null, 'area_sqm' => null,
                'category' => 'library', 'staff_only' => false, 'aliases' => ['Library Internet', 'Computer Area'],
                'node_key' => 'A3-N-INET',
                'polygon' => [[612, 346], [742, 346], [742, 445], [612, 445]],
                'source_reference' => "[SRC: {$src}, INTERNET AREA]",
            ],
            [
                'floor' => 3, 'name' => 'PHOTOCOPY AREA', 'room_number' => null, 'area_sqm' => null,
                'category' => 'facility', 'staff_only' => false, 'aliases' => ['Photocopier', 'Printing'],
                'node_key' => null, // No doorway drawn on partition strip
                'polygon' => [[744, 372], [774, 372], [774, 445], [744, 445]],
                'source_reference' => "[SRC: {$src}, PHOTOCOPY AREA]",
            ],
            [
                'floor' => 3, 'name' => 'VIEWING ROOM / SCHOLASTIC READING CENTER', 'room_number' => null, 'area_sqm' => 38.46,
                'category' => 'library', 'staff_only' => false, 'aliases' => ['Viewing Room', 'Scholastic Reading Center'],
                'node_key' => 'A3-N-VIEW',
                'polygon' => [[742, 166], [898, 166], [898, 264], [742, 264]],
                'source_reference' => "[SRC: {$src}, VIEWING ROOM / SCHOLASTIC READING CENTER 38.46 sqm]",
            ],
            [
                'floor' => 3, 'name' => 'INTERNATIONAL LIBRARY COLLECTION', 'room_number' => null, 'area_sqm' => 17.73,
                'category' => 'library', 'staff_only' => false, 'aliases' => ['International Collection'],
                'node_key' => 'A3-N-INTL',
                'polygon' => [[808, 264], [898, 264], [898, 332], [808, 332]],
                'source_reference' => "[SRC: {$src}, INTERNATIONAL LIBRARY COLLECTION 17.73 sqm]",
            ],
            [
                'floor' => 3, 'name' => 'TEACHERS AREA', 'room_number' => null, 'area_sqm' => 28.46,
                'category' => 'office', 'staff_only' => false, 'aliases' => ['Teachers Lounge'],
                'node_key' => 'A3-N-TEACH',
                'polygon' => [[776, 334], [898, 334], [898, 445], [776, 445]],
                'source_reference' => "[SRC: {$src}, TEACHERS AREA 28.46 sqm]",
            ],
        ];
    }

    /**
     * 4th Floor: 9 named rooms + 1 Restroom = 10 rooms (1 unreadable stairwell corner omitted).
     */
    private function fourthFloorRooms(): array
    {
        $src = 'LAYOUT/ADMIN4thFloor.png';

        return [
            [
                'floor' => 4, 'name' => 'STORAGE AREA / STOCKROOM FOR ARCHIVES', 'room_number' => null, 'area_sqm' => 15.68,
                'category' => 'storage', 'staff_only' => true, 'aliases' => ['Archives', 'Stockroom'],
                'node_key' => 'A4-N-ARCH',
                'polygon' => [[64, 222], [176, 222], [176, 278], [64, 278]],
                'source_reference' => "[SRC: {$src}, STORAGE AREA STOCKROOM FOR ARCHIVES 15.68 sqm]",
            ],
            [
                'floor' => 4, 'name' => 'COLLEGE LIBRARY', 'room_number' => null, 'area_sqm' => 325.10,
                'category' => 'library', 'staff_only' => false, 'aliases' => ['Library'],
                'node_key' => 'A4-N-LIB',
                'polygon' => [[64, 222], [610, 222], [610, 450], [64, 450]],
                'source_reference' => "[SRC: {$src}, COLLEGE LIBRARY 325.10 sqm]",
            ],
            [
                'floor' => 4, 'name' => 'TEACHERS NOOK', 'room_number' => null, 'area_sqm' => null,
                'category' => 'office', 'staff_only' => false, 'aliases' => [],
                'node_key' => 'A4-N-NOOK',
                'polygon' => [[500, 365], [608, 365], [608, 450], [500, 450]],
                'source_reference' => "[SRC: {$src}, TEACHERS NOOK]",
            ],
            [
                'floor' => 4, 'name' => 'GRADUATE DISCUSSION ROOM', 'room_number' => null, 'area_sqm' => 11.35,
                'category' => 'study', 'staff_only' => false, 'aliases' => ['Discussion Room', 'Graduate Room'],
                'node_key' => 'A4-N-GRAD',
                'polygon' => [[612, 268], [680, 268], [680, 340], [612, 340]],
                'source_reference' => "[SRC: {$src}, GRADUATE DISCUSSION ROOM 11.35 sqm]",
            ],
            [
                'floor' => 4, 'name' => 'INTERNET AREA', 'room_number' => null, 'area_sqm' => 10.66,
                'category' => 'library', 'staff_only' => false, 'aliases' => ['College Library Internet'],
                'node_key' => 'A4-N-INET',
                'polygon' => [[682, 268], [748, 268], [748, 340], [682, 340]],
                'source_reference' => "[SRC: {$src}, INTERNET AREA 10.66 sqm]",
            ],
            [
                'floor' => 4, 'name' => 'RESERVE SECTION', 'room_number' => null, 'area_sqm' => null,
                'category' => 'library', 'staff_only' => false, 'aliases' => [],
                'node_key' => 'A4-N-RES',
                'polygon' => [[612, 342], [748, 342], [748, 450], [612, 450]],
                'source_reference' => "[SRC: {$src}, RESERVE SECTION]",
            ],
            [
                'floor' => 4, 'name' => 'JOURNAL SECTION', 'room_number' => null, 'area_sqm' => null,
                'category' => 'library', 'staff_only' => false, 'aliases' => ['Journals', 'Periodicals'],
                'node_key' => 'A4-N-JOUR',
                'polygon' => [[748, 166], [808, 166], [808, 266], [748, 266]],
                'source_reference' => "[SRC: {$src}, JOURNAL SECTION]",
            ],
            [
                'floor' => 4, 'name' => 'TECHNICAL SECTION', 'room_number' => null, 'area_sqm' => 15.07,
                'category' => 'utility', 'staff_only' => true, 'aliases' => [],
                'node_key' => 'A4-N-TECH',
                'polygon' => [[810, 268], [898, 268], [898, 334], [810, 334]],
                'source_reference' => "[SRC: {$src}, TECHNICAL SECTION 15.07 sqm]",
            ],
            [
                'floor' => 4, 'name' => 'THESES SECTION', 'room_number' => null, 'area_sqm' => 26.98,
                'category' => 'library', 'staff_only' => false, 'aliases' => ['Thesis Section', 'Theses'],
                'node_key' => 'A4-N-THES',
                'polygon' => [[754, 336], [898, 336], [898, 450], [754, 450]],
                'source_reference' => "[SRC: {$src}, THESES SECTION 26.98 sqm]",
            ],
            [
                'floor' => 4, 'name' => 'Restroom (4th Floor Northeast)', 'room_number' => null, 'area_sqm' => null,
                'category' => 'restroom', 'staff_only' => false, 'aliases' => ['CR', 'Comfort Room', 'Restroom'],
                'node_key' => 'A4-N-WC',
                'polygon' => [[810, 166], [898, 166], [898, 266], [810, 266]],
                'source_reference' => "[SRC: {$src}, Northeast restroom fixtures north of TECHNICAL SECTION]",
            ],
        ];
    }

    /**
     * 5th Floor: 5 named rooms + 1 Restroom = 6 rooms (1 unreadable stairwell corner omitted).
     */
    private function fifthFloorRooms(): array
    {
        $src = 'LAYOUT/ADMIN5thFloor.png';

        return [
            [
                'floor' => 5, 'name' => 'ROOM 502', 'room_number' => '502', 'area_sqm' => 63.84,
                'category' => 'classroom', 'staff_only' => false, 'aliases' => ['Admin 502', 'Rm 502'],
                'node_key' => 'A5-N-502',
                'polygon' => [[92, 222], [252, 222], [252, 374], [92, 374]],
                'source_reference' => "[SRC: {$src}, ROOM 502 63.84 sqm]",
            ],
            [
                'floor' => 5, 'name' => 'ROOM 501', 'room_number' => '501', 'area_sqm' => 63.27,
                'category' => 'classroom', 'staff_only' => false, 'aliases' => ['Admin 501', 'Rm 501'],
                'node_key' => 'A5-N-501',
                'polygon' => [[252, 278], [408, 278], [408, 446], [252, 446]],
                'source_reference' => "[SRC: {$src}, ROOM 501 63.27 sqm]",
            ],
            [
                'floor' => 5, 'name' => 'SOUTHVILLE FINANCIAL LAB', 'room_number' => null, 'area_sqm' => 71.24,
                'category' => 'laboratory', 'staff_only' => false, 'aliases' => ['Financial Lab', 'Finance Lab'],
                'node_key' => 'A5-N-FINLAB',
                'polygon' => [[408, 278], [572, 278], [572, 446], [408, 446]],
                'source_reference' => "[SRC: {$src}, SOUTHVILLE FINANCIAL LAB 71.24 sqm]",
            ],
            [
                'floor' => 5, 'name' => 'MINI THEATER', 'room_number' => null, 'area_sqm' => 101.95,
                'category' => 'auditorium', 'staff_only' => false, 'aliases' => ['Theater', 'Admin Mini Theater'],
                'node_key' => 'A5-N-THEATER',
                'polygon' => [[640, 280], [876, 280], [876, 405], [640, 405]],
                'source_reference' => "[SRC: {$src}, MINI THEATER 101.95 sqm]",
            ],
            [
                'floor' => 5, 'name' => 'CONTROL BOOTH', 'room_number' => null, 'area_sqm' => 8.84,
                'category' => 'utility', 'staff_only' => true, 'aliases' => [],
                'node_key' => 'A5-N-BOOTH',
                'polygon' => [[890, 200], [920, 200], [920, 270], [890, 270]],
                'source_reference' => "[SRC: {$src}, far-right narrow vertical room CONTROL BOOTH 8.84 sqm]",
            ],
            [
                'floor' => 5, 'name' => 'Restroom (5th Floor East)', 'room_number' => null, 'area_sqm' => null,
                'category' => 'restroom', 'staff_only' => false, 'aliases' => ['CR', 'Comfort Room', 'Restroom'],
                'node_key' => 'A5-N-WC',
                'polygon' => [[876, 280], [920, 280], [920, 340], [876, 340]],
                'source_reference' => "[SRC: {$src}, East restroom fixtures south of CONTROL BOOTH]",
            ],
        ];
    }

    /**
     * @return list<array{key: string, floor: int, node_type: NodeType, label: string, x: float, y: float, source_reference: string}>
     */
    private function nodeDefinitions(): array
    {
        $g = '[SRC: LAYOUT/ADMINGroundFloor.png]';
        $f2 = '[SRC: LAYOUT/ADMIN2ndFloor.png]';
        $f3 = '[SRC: LAYOUT/ADMIN3rdFloor.png]';
        $f4 = '[SRC: LAYOUT/ADMIN4thFloor.png]';
        $f5 = '[SRC: LAYOUT/ADMIN5thFloor.png]';

        return [
            // Ground Floor (19 nodes)
            ['key' => 'AG-N-MAIN-ENT', 'floor' => 1, 'node_type' => NodeType::BuildingEntrance, 'label' => 'MAIN ENTRANCE', 'x' => 540, 'y' => 446, 'source_reference' => $g],
            ['key' => 'AG-N-LOBBY-C', 'floor' => 1, 'node_type' => NodeType::Hallway, 'label' => 'Ground Lobby Center', 'x' => 540, 'y' => 418, 'source_reference' => $g],
            ['key' => 'AG-N-LOBBY-N', 'floor' => 1, 'node_type' => NodeType::Hallway, 'label' => 'North Lobby', 'x' => 540, 'y' => 210, 'source_reference' => $g],
            ['key' => 'AG-N-STAIRS2', 'floor' => 1, 'node_type' => NodeType::Stairs, 'label' => 'Stairway 2 (Ground)', 'x' => 608, 'y' => 195, 'source_reference' => $g],
            ['key' => 'AG-N-HALLL-E', 'floor' => 1, 'node_type' => NodeType::Hallway, 'label' => 'West Corridor East End', 'x' => 435, 'y' => 372, 'source_reference' => $g],
            ['key' => 'AG-N-ACCFIN2', 'floor' => 1, 'node_type' => NodeType::RoomEntry, 'label' => 'Accounting/Finance (5.78)', 'x' => 400, 'y' => 338, 'source_reference' => $g],
            ['key' => 'AG-N-ACCFIN3', 'floor' => 1, 'node_type' => NodeType::RoomEntry, 'label' => 'Accounting/Finance (23.28)', 'x' => 402, 'y' => 388, 'source_reference' => $g],
            ['key' => 'AG-N-HALL-SW', 'floor' => 1, 'node_type' => NodeType::Hallway, 'label' => 'South Stuff Shop Corridor', 'x' => 255, 'y' => 368, 'source_reference' => $g],
            ['key' => 'AG-N-STUFF-COR', 'floor' => 1, 'node_type' => NodeType::RoomEntry, 'label' => 'STUFF SHOP Entry', 'x' => 88, 'y' => 362, 'source_reference' => $g],
            ['key' => 'AG-N-WC-W', 'floor' => 1, 'node_type' => NodeType::RoomEntry, 'label' => 'Restroom (Ground West)', 'x' => 206, 'y' => 372, 'source_reference' => $g],
            ['key' => 'AG-N-STAIRS1', 'floor' => 1, 'node_type' => NodeType::Stairs, 'label' => 'Stairway 1 (Ground)', 'x' => 110, 'y' => 420, 'source_reference' => $g],
            ['key' => 'AG-N-HALLR-S', 'floor' => 1, 'node_type' => NodeType::Hallway, 'label' => 'Southeast Hallway', 'x' => 745, 'y' => 410, 'source_reference' => $g],
            ['key' => 'AG-N-PR', 'floor' => 1, 'node_type' => NodeType::RoomEntry, 'label' => 'PR Office Entry', 'x' => 665, 'y' => 360, 'source_reference' => $g],
            ['key' => 'AG-N-REG-S', 'floor' => 1, 'node_type' => NodeType::RoomEntry, 'label' => 'Registrar South Entry', 'x' => 842, 'y' => 360, 'source_reference' => $g],
            ['key' => 'AG-N-COR-NE', 'floor' => 1, 'node_type' => NodeType::Hallway, 'label' => 'Northeast Corridor', 'x' => 745, 'y' => 250, 'source_reference' => $g],
            ['key' => 'AG-N-STORAGE2', 'floor' => 1, 'node_type' => NodeType::RoomEntry, 'label' => 'Storage Area Entry', 'x' => 728, 'y' => 250, 'source_reference' => $g],
            ['key' => 'AG-N-REG-N', 'floor' => 1, 'node_type' => NodeType::RoomEntry, 'label' => 'Registrar North Door', 'x' => 828, 'y' => 195, 'source_reference' => $g],
            ['key' => 'AG-N-STAIRS3-V', 'floor' => 1, 'node_type' => NodeType::Stairs, 'label' => 'Stairway 3 (Ground)', 'x' => 775, 'y' => 152, 'source_reference' => $g],
            ['key' => 'AG-N-WC-NE', 'floor' => 1, 'node_type' => NodeType::RoomEntry, 'label' => 'Restroom (Ground Northeast)', 'x' => 775, 'y' => 92, 'source_reference' => $g],

            // 2nd Floor (24 nodes)
            ['key' => 'A2-N-STAIRS1', 'floor' => 2, 'node_type' => NodeType::Stairs, 'label' => 'Stairway 1 (2nd)', 'x' => 144, 'y' => 412, 'source_reference' => $f2],
            ['key' => 'A2-N-HALLL', 'floor' => 2, 'node_type' => NodeType::Hallway, 'label' => '2F West Hallway', 'x' => 106, 'y' => 344, 'source_reference' => $f2],
            ['key' => 'A2-N-HE-W', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'HE Room SW Door', 'x' => 106, 'y' => 315, 'source_reference' => $f2],
            ['key' => 'A2-N-HE-E', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'HE Room NE Door', 'x' => 305, 'y' => 250, 'source_reference' => $f2],
            ['key' => 'A2-N-HALL-MID1', 'floor' => 2, 'node_type' => NodeType::Hallway, 'label' => '2F Central Corridor West', 'x' => 390, 'y' => 248, 'source_reference' => $f2],
            ['key' => 'A2-N-INN-SUB', 'floor' => 2, 'node_type' => NodeType::Hallway, 'label' => 'Innove Sub-Corridor', 'x' => 432, 'y' => 320, 'source_reference' => $f2],
            ['key' => 'A2-N-INN1', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'INNOVE ROOM 1 Entry', 'x' => 424, 'y' => 306, 'source_reference' => $f2],
            ['key' => 'A2-N-INN2', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'INNOVE ROOM 2 Entry', 'x' => 424, 'y' => 326, 'source_reference' => $f2],
            ['key' => 'A2-N-INN3', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'INNOVE ROOM 3 Entry', 'x' => 442, 'y' => 312, 'source_reference' => $f2],
            ['key' => 'A2-N-INN4', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'INNOVE ROOM 4 Entry', 'x' => 442, 'y' => 366, 'source_reference' => $f2],
            ['key' => 'A2-N-FLEX', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'FLEX Entry', 'x' => 442, 'y' => 388, 'source_reference' => $f2],
            ['key' => 'A2-N-INN5', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'INNOVE ROOM 5 Entry', 'x' => 388, 'y' => 394, 'source_reference' => $f2],
            ['key' => 'A2-N-CAPS', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'CAPS Entry', 'x' => 524, 'y' => 336, 'source_reference' => $f2],
            ['key' => 'A2-N-HALL-VOLT', 'floor' => 2, 'node_type' => NodeType::Hallway, 'label' => '2F Central Corridor (VOLT)', 'x' => 538, 'y' => 378, 'source_reference' => $f2],
            ['key' => 'A2-N-VOLT1', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'VOLT 1 Entry', 'x' => 490, 'y' => 388, 'source_reference' => $f2],
            ['key' => 'A2-N-VOLT2', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'VOLT 2 Entry', 'x' => 515, 'y' => 388, 'source_reference' => $f2],
            ['key' => 'A2-N-VOLT3', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'VOLT 3 Entry', 'x' => 539, 'y' => 388, 'source_reference' => $f2],
            ['key' => 'A2-N-VOLT4', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'VOLT 4 Entry', 'x' => 564, 'y' => 388, 'source_reference' => $f2],
            ['key' => 'A2-N-ART', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'ART ROOM Entry', 'x' => 584, 'y' => 396, 'source_reference' => $f2],
            ['key' => 'A2-N-HALL-E', 'floor' => 2, 'node_type' => NodeType::Hallway, 'label' => '2F Central East Junction', 'x' => 580, 'y' => 248, 'source_reference' => $f2],
            ['key' => 'A2-N-STAIRS2', 'floor' => 2, 'node_type' => NodeType::Stairs, 'label' => 'Stairway 2 (2nd)', 'x' => 635, 'y' => 195, 'source_reference' => $f2],
            ['key' => 'A2-N-HR-COR', 'floor' => 2, 'node_type' => NodeType::Stairs, 'label' => 'Stairway 3 Landing / 2F East Hallway', 'x' => 744, 'y' => 176, 'source_reference' => $f2],
            ['key' => 'A2-N-HR', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'HR OFFICE Entry', 'x' => 768, 'y' => 186, 'source_reference' => $f2],
            ['key' => 'A2-N-HRHEAD', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'HR HEAD OFFICE Entry', 'x' => 848, 'y' => 254, 'source_reference' => $f2],
            ['key' => 'A2-N-SUB-E', 'floor' => 2, 'node_type' => NodeType::Hallway, 'label' => '2F East Suite Sub-Corridor', 'x' => 812, 'y' => 315, 'source_reference' => $f2],
            ['key' => 'A2-N-PANTRY', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'PANTRY Entry', 'x' => 744, 'y' => 332, 'source_reference' => $f2],
            ['key' => 'A2-N-TCPD', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'TCPD Entry', 'x' => 806, 'y' => 368, 'source_reference' => $f2],
            ['key' => 'A2-N-CONF', 'floor' => 2, 'node_type' => NodeType::RoomEntry, 'label' => 'CONFERENCE ROOM Entry', 'x' => 836, 'y' => 290, 'source_reference' => $f2],

            // 3rd Floor (11 nodes)
            ['key' => 'A3-N-STAIRS1', 'floor' => 3, 'node_type' => NodeType::Stairs, 'label' => 'Stairway 1 (3rd)', 'x' => 146, 'y' => 405, 'source_reference' => $f3],
            ['key' => 'A3-N-LIB-W', 'floor' => 3, 'node_type' => NodeType::Hallway, 'label' => 'Library West Landing', 'x' => 185, 'y' => 360, 'source_reference' => $f3],
            ['key' => 'A3-N-1BQT', 'floor' => 3, 'node_type' => NodeType::RoomEntry, 'label' => '1B QUIET TIME Entry', 'x' => 174, 'y' => 338, 'source_reference' => $f3],
            ['key' => 'A3-N-LIB', 'floor' => 3, 'node_type' => NodeType::RoomEntry, 'label' => 'BASIC ED LIBRARY', 'x' => 410, 'y' => 335, 'source_reference' => $f3],
            ['key' => 'A3-N-TECH', 'floor' => 3, 'node_type' => NodeType::RoomEntry, 'label' => 'TECHNICAL ROOM Entry', 'x' => 532, 'y' => 408, 'source_reference' => $f3],
            ['key' => 'A3-N-PASS', 'floor' => 3, 'node_type' => NodeType::RoomEntry, 'label' => 'PASS SECTION', 'x' => 660, 'y' => 298, 'source_reference' => $f3],
            ['key' => 'A3-N-STAIRS2', 'floor' => 3, 'node_type' => NodeType::Stairs, 'label' => 'Stairway 2 (3rd)', 'x' => 640, 'y' => 200, 'source_reference' => $f3],
            ['key' => 'A3-N-VIEW', 'floor' => 3, 'node_type' => NodeType::RoomEntry, 'label' => 'VIEWING ROOM Entry', 'x' => 776, 'y' => 268, 'source_reference' => $f3],
            ['key' => 'A3-N-INET', 'floor' => 3, 'node_type' => NodeType::RoomEntry, 'label' => 'INTERNET AREA (3F)', 'x' => 675, 'y' => 385, 'source_reference' => $f3],
            ['key' => 'A3-N-INTL', 'floor' => 3, 'node_type' => NodeType::RoomEntry, 'label' => 'INTERNATIONAL COLLECTION Entry', 'x' => 798, 'y' => 326, 'source_reference' => $f3],
            ['key' => 'A3-N-TEACH', 'floor' => 3, 'node_type' => NodeType::RoomEntry, 'label' => 'TEACHERS AREA Entry', 'x' => 788, 'y' => 358, 'source_reference' => $f3],

            // 4th Floor (13 nodes)
            ['key' => 'A4-N-STAIRS1', 'floor' => 4, 'node_type' => NodeType::Stairs, 'label' => 'Stairway 1 (4th)', 'x' => 146, 'y' => 410, 'source_reference' => $f4],
            ['key' => 'A4-N-ARCH', 'floor' => 4, 'node_type' => NodeType::RoomEntry, 'label' => 'ARCHIVES Stockroom Entry', 'x' => 176, 'y' => 286, 'source_reference' => $f4],
            ['key' => 'A4-N-LIB', 'floor' => 4, 'node_type' => NodeType::RoomEntry, 'label' => 'COLLEGE LIBRARY', 'x' => 390, 'y' => 345, 'source_reference' => $f4],
            ['key' => 'A4-N-STAIRS2', 'floor' => 4, 'node_type' => NodeType::Stairs, 'label' => 'Stairway 2 (4th)', 'x' => 640, 'y' => 200, 'source_reference' => $f4],
            ['key' => 'A4-N-NOOK', 'floor' => 4, 'node_type' => NodeType::RoomEntry, 'label' => 'TEACHERS NOOK', 'x' => 565, 'y' => 418, 'source_reference' => $f4],
            ['key' => 'A4-N-RES', 'floor' => 4, 'node_type' => NodeType::RoomEntry, 'label' => 'RESERVE SECTION', 'x' => 665, 'y' => 400, 'source_reference' => $f4],
            ['key' => 'A4-N-GRAD', 'floor' => 4, 'node_type' => NodeType::RoomEntry, 'label' => 'GRADUATE DISCUSSION Entry', 'x' => 668, 'y' => 344, 'source_reference' => $f4],
            ['key' => 'A4-N-INET', 'floor' => 4, 'node_type' => NodeType::RoomEntry, 'label' => 'INTERNET AREA (4F) Entry', 'x' => 694, 'y' => 344, 'source_reference' => $f4],
            ['key' => 'A4-N-COR-NE', 'floor' => 4, 'node_type' => NodeType::Hallway, 'label' => '4F Northeast Passage', 'x' => 778, 'y' => 295, 'source_reference' => $f4],
            ['key' => 'A4-N-JOUR', 'floor' => 4, 'node_type' => NodeType::RoomEntry, 'label' => 'JOURNAL SECTION', 'x' => 778, 'y' => 232, 'source_reference' => $f4],
            ['key' => 'A4-N-WC', 'floor' => 4, 'node_type' => NodeType::RoomEntry, 'label' => 'Restroom (4th Floor Northeast)', 'x' => 862, 'y' => 256, 'source_reference' => $f4],
            ['key' => 'A4-N-TECH', 'floor' => 4, 'node_type' => NodeType::RoomEntry, 'label' => 'TECHNICAL SECTION Entry', 'x' => 805, 'y' => 324, 'source_reference' => $f4],
            ['key' => 'A4-N-THES', 'floor' => 4, 'node_type' => NodeType::RoomEntry, 'label' => 'THESES SECTION Entry', 'x' => 760, 'y' => 396, 'source_reference' => $f4],

            // 5th Floor (10 nodes)
            ['key' => 'A5-N-STAIRS1', 'floor' => 5, 'node_type' => NodeType::Stairs, 'label' => 'Stairway 1 (5th)', 'x' => 155, 'y' => 412, 'source_reference' => $f5],
            ['key' => 'A5-N-502-SW', 'floor' => 5, 'node_type' => NodeType::Door, 'label' => 'ROOM 502 Stairwell Door', 'x' => 112, 'y' => 378, 'source_reference' => $f5],
            ['key' => 'A5-N-502', 'floor' => 5, 'node_type' => NodeType::RoomEntry, 'label' => 'ROOM 502 Corridor Door', 'x' => 258, 'y' => 250, 'source_reference' => $f5],
            ['key' => 'A5-N-501', 'floor' => 5, 'node_type' => NodeType::RoomEntry, 'label' => 'ROOM 501 Entry', 'x' => 385, 'y' => 254, 'source_reference' => $f5],
            ['key' => 'A5-N-FINLAB', 'floor' => 5, 'node_type' => NodeType::RoomEntry, 'label' => 'SOUTHVILLE FINANCIAL LAB Entry', 'x' => 480, 'y' => 254, 'source_reference' => $f5],
            ['key' => 'A5-N-COR-W', 'floor' => 5, 'node_type' => NodeType::Hallway, 'label' => '5F Stairway 2 Landing Corridor', 'x' => 600, 'y' => 252, 'source_reference' => $f5],
            ['key' => 'A5-N-STAIRS2', 'floor' => 5, 'node_type' => NodeType::Stairs, 'label' => 'Stairway 2 (5th)', 'x' => 668, 'y' => 200, 'source_reference' => $f5],
            ['key' => 'A5-N-THEATER', 'floor' => 5, 'node_type' => NodeType::RoomEntry, 'label' => 'MINI THEATER Entry', 'x' => 740, 'y' => 286, 'source_reference' => $f5],
            ['key' => 'A5-N-VEST-E', 'floor' => 5, 'node_type' => NodeType::Hallway, 'label' => '5F East Booth/Restroom Vestibule', 'x' => 876, 'y' => 272, 'source_reference' => $f5],
            ['key' => 'A5-N-BOOTH', 'floor' => 5, 'node_type' => NodeType::RoomEntry, 'label' => 'CONTROL BOOTH Entry', 'x' => 888, 'y' => 258, 'source_reference' => $f5],
            ['key' => 'A5-N-WC', 'floor' => 5, 'node_type' => NodeType::RoomEntry, 'label' => 'Restroom (5th Floor East)', 'x' => 888, 'y' => 284, 'source_reference' => $f5],
        ];
    }

    /**
     * @return list<array{from: string, to: string, edge_type: EdgeType, is_accessible: bool, is_verified_accessible: bool, instruction: string, reverse_instruction: string, source_reference: string}>
     */
    private function edgeDefinitions(): array
    {
        $g = '[SRC: LAYOUT/ADMINGroundFloor.png]';
        $f2 = '[SRC: LAYOUT/ADMIN2ndFloor.png]';
        $f3 = '[SRC: LAYOUT/ADMIN3rdFloor.png]';
        $f4 = '[SRC: LAYOUT/ADMIN4thFloor.png]';
        $f5 = '[SRC: LAYOUT/ADMIN5thFloor.png]';

        // Ground Floor: level hallway/doorway edges marked is_verified_accessible = true per user confirmation
        $groundEdges = [
            $this->e('AG-N-MAIN-ENT', 'AG-N-LOBBY-C', EdgeType::Door, true, true, 'Enter Admin Building Main Entrance into lobby', 'Exit Admin Building via Main Entrance', $g),
            $this->e('AG-N-LOBBY-C', 'AG-N-LOBBY-N', EdgeType::Hallway, true, true, 'Walk north up the main entrance lobby', 'Walk south to Main Entrance lobby', $g),
            $this->e('AG-N-LOBBY-N', 'AG-N-STAIRS2', EdgeType::Hallway, true, true, 'Continue northeast to Stairway 2', 'Walk back to Ground Floor north lobby', $g),
            $this->e('AG-N-LOBBY-C', 'AG-N-HALLL-E', EdgeType::Door, true, true, 'Go through the west lobby doorway into the left corridor', 'Walk back into the Ground lobby', $g),
            $this->e('AG-N-HALLL-E', 'AG-N-ACCFIN2', EdgeType::Door, true, true, 'Enter upper-right Accounting / Finance office', 'Exit Accounting / Finance into left corridor', $g),
            $this->e('AG-N-HALLL-E', 'AG-N-ACCFIN3', EdgeType::Door, true, true, 'Enter lower Accounting / Finance office', 'Exit Accounting / Finance into left corridor', $g),
            $this->e('AG-N-HALLL-E', 'AG-N-HALL-SW', EdgeType::Hallway, true, true, 'Walk west along the corridor south of Stuff Shop', 'Walk east along the corridor toward Main Lobby', $g),
            $this->e('AG-N-HALL-SW', 'AG-N-WC-W', EdgeType::Door, true, true, 'Enter Ground West Restrooms', 'Exit Ground West Restrooms into corridor', $g),
            $this->e('AG-N-HALL-SW', 'AG-N-STUFF-COR', EdgeType::Door, true, true, 'Enter Stuff Shop via south corridor door', 'Exit Stuff Shop into south corridor', $g),
            $this->e('AG-N-STUFF-COR', 'AG-N-STAIRS1', EdgeType::Door, true, true, 'Enter southwest Stairway 1 vestibule', 'Exit Stairway 1 vestibule to Stuff Shop corridor', $g),
            $this->e('AG-N-LOBBY-C', 'AG-N-HALLR-S', EdgeType::Door, true, true, 'Go through the east lobby doorway into southeast hallway', 'Walk back west into Main Lobby', $g),
            $this->e('AG-N-HALLR-S', 'AG-N-PR', EdgeType::Door, true, true, 'Walk to Public Relations Office front entry', 'Return to southeast hallway', $g),
            $this->e('AG-N-HALLR-S', 'AG-N-REG-S', EdgeType::Door, true, true, 'Enter Office of the Registrar (south vestibule)', 'Exit Office of the Registrar to southeast hallway', $g),
            $this->e('AG-N-HALLR-S', 'AG-N-COR-NE', EdgeType::Hallway, true, true, 'Walk north up corridor between PR Office and Registrar', 'Walk south toward Main Lobby', $g),
            $this->e('AG-N-COR-NE', 'AG-N-PR', EdgeType::Door, true, true, 'Enter Public Relations Office from northeast corridor', 'Exit PR Office into northeast corridor', $g),
            $this->e('AG-N-COR-NE', 'AG-N-STORAGE2', EdgeType::Door, true, true, 'Enter Ground Storage Area', 'Exit Storage Area into northeast corridor', $g),
            $this->e('AG-N-COR-NE', 'AG-N-REG-N', EdgeType::Door, true, true, 'Enter Office of the Registrar (north door)', 'Exit Registrar north door to northeast corridor', $g),
            $this->e('AG-N-COR-NE', 'AG-N-STAIRS3-V', EdgeType::Door, true, true, 'Enter northeast Stairway 3 vestibule', 'Exit Stairway 3 vestibule into northeast corridor', $g),
            $this->e('AG-N-STAIRS3-V', 'AG-N-WC-NE', EdgeType::Door, true, true, 'Enter Ground Northeast Restrooms', 'Exit Northeast Restrooms toward Stairway 3', $g),
        ];

        // 2nd Floor level edges (no wheelchair access from ground because Admin uses stairs only -> is_verified_accessible = false)
        $floor2Edges = [
            $this->e('A2-N-STAIRS1', 'A2-N-HALLL', EdgeType::Door, true, false, 'Exit 2F Stairway 1 into west corridor', 'Enter 2F Stairway 1 from west corridor', $f2),
            $this->e('A2-N-HALLL', 'A2-N-HE-W', EdgeType::Door, true, false, 'Enter HE Room via southwest double doors', 'Exit HE Room to west corridor', $f2),
            $this->e('A2-N-HALLL', 'A2-N-HALL-MID1', EdgeType::Hallway, true, false, 'Walk around HE Room into 2F central corridor', 'Walk west along 2F central corridor', $f2),
            $this->e('A2-N-HALL-MID1', 'A2-N-HE-E', EdgeType::Door, true, false, 'Enter HE Room via northeast door', 'Exit HE Room into 2F central corridor', $f2),
            $this->e('A2-N-HALL-MID1', 'A2-N-INN-SUB', EdgeType::Hallway, true, false, 'Turn south into Innove sub-corridor', 'Return north to 2F central corridor', $f2),
            $this->e('A2-N-INN-SUB', 'A2-N-INN1', EdgeType::Door, true, false, 'Enter INNOVE ROOM 1', 'Exit INNOVE ROOM 1 into sub-corridor', $f2),
            $this->e('A2-N-INN-SUB', 'A2-N-INN2', EdgeType::Door, true, false, 'Enter INNOVE ROOM 2', 'Exit INNOVE ROOM 2 into sub-corridor', $f2),
            $this->e('A2-N-INN-SUB', 'A2-N-INN3', EdgeType::Door, true, false, 'Enter INNOVE ROOM 3', 'Exit INNOVE ROOM 3 into sub-corridor', $f2),
            $this->e('A2-N-INN-SUB', 'A2-N-INN4', EdgeType::Door, true, false, 'Enter INNOVE ROOM 4', 'Exit INNOVE ROOM 4 into sub-corridor', $f2),
            $this->e('A2-N-INN-SUB', 'A2-N-FLEX', EdgeType::Door, true, false, 'Enter FLEX', 'Exit FLEX into sub-corridor', $f2),
            $this->e('A2-N-INN-SUB', 'A2-N-INN5', EdgeType::Door, true, false, 'Enter INNOVE ROOM 5', 'Exit INNOVE ROOM 5 into sub-corridor', $f2),
            $this->e('A2-N-HALL-MID1', 'A2-N-HALL-VOLT', EdgeType::Hallway, true, false, 'Walk east along 2F central corridor past CAPS and VOLT', 'Walk west toward Innove corridor', $f2),
            $this->e('A2-N-HALL-VOLT', 'A2-N-CAPS', EdgeType::Door, true, false, 'Enter CAPS Office', 'Exit CAPS Office into central corridor', $f2),
            $this->e('A2-N-HALL-VOLT', 'A2-N-VOLT1', EdgeType::Door, true, false, 'Enter VOLT 1', 'Exit VOLT 1 into central corridor', $f2),
            $this->e('A2-N-HALL-VOLT', 'A2-N-VOLT2', EdgeType::Door, true, false, 'Enter VOLT 2', 'Exit VOLT 2 into central corridor', $f2),
            $this->e('A2-N-HALL-VOLT', 'A2-N-VOLT3', EdgeType::Door, true, false, 'Enter VOLT 3', 'Exit VOLT 3 into central corridor', $f2),
            $this->e('A2-N-HALL-VOLT', 'A2-N-VOLT4', EdgeType::Door, true, false, 'Enter VOLT 4', 'Exit VOLT 4 into central corridor', $f2),
            $this->e('A2-N-HALL-VOLT', 'A2-N-ART', EdgeType::Door, true, false, 'Enter ART ROOM', 'Exit ART ROOM into central corridor', $f2),
            $this->e('A2-N-HALL-VOLT', 'A2-N-HALL-E', EdgeType::Hallway, true, false, 'Walk north to Stairway 2 junction', 'Walk south along Art Room / VOLT corridor', $f2),
            $this->e('A2-N-HALL-E', 'A2-N-STAIRS2', EdgeType::Door, true, false, 'Enter 2F Stairway 2 landing', 'Exit 2F Stairway 2 into central corridor', $f2),
            $this->e('A2-N-HALL-E', 'A2-N-HR-COR', EdgeType::Hallway, true, false, 'Walk east around Stairway 2 toward HR Office and Stairway 3', 'Walk west toward 2F Stairway 2', $f2),
            $this->e('A2-N-HR-COR', 'A2-N-HR', EdgeType::Door, true, false, 'Enter HR OFFICE', 'Exit HR OFFICE to 2F east hallway', $f2),
            $this->e('A2-N-HR', 'A2-N-HRHEAD', EdgeType::Door, true, false, 'Enter HR HEAD OFFICE from HR Office', 'Exit HR HEAD OFFICE into HR Office', $f2),
            $this->e('A2-N-HR', 'A2-N-SUB-E', EdgeType::Door, true, false, 'Go south from HR Office into east suite corridor', 'Walk north into HR Office', $f2),
            $this->e('A2-N-SUB-E', 'A2-N-PANTRY', EdgeType::Door, true, false, 'Enter Pantry', 'Exit Pantry into east sub-corridor', $f2),
            $this->e('A2-N-SUB-E', 'A2-N-TCPD', EdgeType::Door, true, false, 'Enter TCPD', 'Exit TCPD into east sub-corridor', $f2),
            $this->e('A2-N-SUB-E', 'A2-N-CONF', EdgeType::Door, true, false, 'Enter Conference Room', 'Exit Conference Room into east sub-corridor', $f2),
        ];

        // 3rd Floor level edges
        $floor3Edges = [
            $this->e('A3-N-STAIRS1', 'A3-N-LIB-W', EdgeType::Door, true, false, 'Exit 3F Stairway 1 into Basic Ed Library', 'Enter 3F Stairway 1 from Basic Ed Library', $f3),
            $this->e('A3-N-LIB-W', 'A3-N-1BQT', EdgeType::Door, true, false, 'Enter 1B Quiet Time Study Area', 'Exit 1B Quiet Time Study Area', $f3),
            $this->e('A3-N-LIB-W', 'A3-N-LIB', EdgeType::Hallway, true, false, 'Walk east through Basic Ed Library', 'Walk west toward 1B Quiet Time / Stairway 1', $f3),
            $this->e('A3-N-LIB', 'A3-N-TECH', EdgeType::Door, true, false, 'Enter 3F Technical Room', 'Exit 3F Technical Room into Basic Ed Library', $f3),
            $this->e('A3-N-LIB', 'A3-N-PASS', EdgeType::Hallway, true, false, 'Walk east into Pass Section', 'Walk west into Basic Ed Library', $f3),
            $this->e('A3-N-PASS', 'A3-N-STAIRS2', EdgeType::Door, true, false, 'Enter 3F Stairway 2 via double doors', 'Exit 3F Stairway 2 into Pass Section', $f3),
            $this->e('A3-N-PASS', 'A3-N-VIEW', EdgeType::Door, true, false, 'Enter Viewing Room / Scholastic Reading Center', 'Exit Viewing Room into Pass Section', $f3),
            $this->e('A3-N-PASS', 'A3-N-INET', EdgeType::Hallway, true, false, 'Walk south into 3F Internet Area', 'Walk north into Pass Section', $f3),
            $this->e('A3-N-PASS', 'A3-N-INTL', EdgeType::Door, true, false, 'Enter International Library Collection', 'Exit International Library Collection', $f3),
            $this->e('A3-N-PASS', 'A3-N-TEACH', EdgeType::Door, true, false, 'Enter Teachers Area', 'Exit Teachers Area', $f3),
        ];

        // 4th Floor level edges
        $floor4Edges = [
            $this->e('A4-N-STAIRS1', 'A4-N-LIB', EdgeType::Door, true, false, 'Exit 4F Stairway 1 into College Library', 'Enter 4F Stairway 1 from College Library', $f4),
            $this->e('A4-N-LIB', 'A4-N-ARCH', EdgeType::Door, true, false, 'Enter Storage Area / Stockroom for Archives', 'Exit Archives Stockroom into College Library', $f4),
            $this->e('A4-N-LIB', 'A4-N-STAIRS2', EdgeType::Door, true, false, 'Enter 4F Stairway 2 via double doors', 'Exit 4F Stairway 2 into College Library', $f4),
            $this->e('A4-N-LIB', 'A4-N-NOOK', EdgeType::Hallway, true, false, 'Walk southeast into Teachers Nook', 'Walk back into College Library', $f4),
            $this->e('A4-N-NOOK', 'A4-N-RES', EdgeType::Door, true, false, 'Pass doorway east into Reserve Section', 'Pass doorway west into Teachers Nook', $f4),
            $this->e('A4-N-RES', 'A4-N-GRAD', EdgeType::Door, true, false, 'Enter Graduate Discussion Room', 'Exit Graduate Discussion Room into Reserve Section', $f4),
            $this->e('A4-N-RES', 'A4-N-INET', EdgeType::Door, true, false, 'Enter 4F Internet Area', 'Exit 4F Internet Area into Reserve Section', $f4),
            $this->e('A4-N-RES', 'A4-N-THES', EdgeType::Door, true, false, 'Enter Theses Section', 'Exit Theses Section into Reserve Section', $f4),
            $this->e('A4-N-RES', 'A4-N-COR-NE', EdgeType::Hallway, true, false, 'Walk north into 4F northeast passage', 'Walk south back into Reserve Section', $f4),
            $this->e('A4-N-COR-NE', 'A4-N-JOUR', EdgeType::Hallway, true, false, 'Walk north into Journal Section', 'Walk south into northeast passage', $f4),
            $this->e('A4-N-COR-NE', 'A4-N-WC', EdgeType::Door, true, false, 'Enter 4th Floor Northeast Restrooms', 'Exit 4th Floor Restrooms', $f4),
            $this->e('A4-N-COR-NE', 'A4-N-TECH', EdgeType::Door, true, false, 'Enter 4F Technical Section', 'Exit 4F Technical Section', $f4),
        ];

        // 5th Floor level edges (Stairway 1 connected via Room 502 per user confirmation)
        $floor5Edges = [
            $this->e('A5-N-STAIRS1', 'A5-N-502-SW', EdgeType::Door, true, false, 'Exit 5F Stairway 1 into Room 502 southwest door', 'Enter 5F Stairway 1 from Room 502', $f5),
            $this->e('A5-N-502-SW', 'A5-N-502', EdgeType::Hallway, true, false, 'Walk across Room 502 to northeast corridor door', 'Walk across Room 502 toward Stairway 1', $f5),
            $this->e('A5-N-502', 'A5-N-501', EdgeType::Hallway, true, false, 'Walk east along 5F corridor to Room 501', 'Walk west along 5F corridor to Room 502', $f5),
            $this->e('A5-N-501', 'A5-N-FINLAB', EdgeType::Hallway, true, false, 'Walk east along 5F corridor to Southville Financial Lab', 'Walk west along 5F corridor to Room 501', $f5),
            $this->e('A5-N-FINLAB', 'A5-N-COR-W', EdgeType::Hallway, true, false, 'Walk east to 5F Stairway 2 corridor', 'Walk west toward Southville Financial Lab', $f5),
            $this->e('A5-N-COR-W', 'A5-N-STAIRS2', EdgeType::Door, true, false, 'Enter 5F Stairway 2 landing', 'Exit 5F Stairway 2 to 5F corridor', $f5),
            $this->e('A5-N-COR-W', 'A5-N-THEATER', EdgeType::Door, true, false, 'Enter Mini Theater via north doors', 'Exit Mini Theater north to 5F corridor', $f5),
            $this->e('A5-N-THEATER', 'A5-N-VEST-E', EdgeType::Door, true, false, 'Exit northeast Mini Theater door to booth/restroom vestibule', 'Enter Mini Theater from east vestibule', $f5),
            $this->e('A5-N-VEST-E', 'A5-N-BOOTH', EdgeType::Door, true, false, 'Enter Control Booth', 'Exit Control Booth to east vestibule', $f5),
            $this->e('A5-N-VEST-E', 'A5-N-WC', EdgeType::Door, true, false, 'Enter 5th Floor East Restrooms', 'Exit 5th Floor Restrooms to east vestibule', $f5),
        ];

        // Vertical stair flight edges (NEVER accessible per D-9 / Phase 5 rule)
        $verticalStairEdges = [
            $this->e('AG-N-STAIRS1', 'A2-N-STAIRS1', EdgeType::Stairs, false, false, 'Climb Southwest Stairway 1 up to 2nd Floor', 'Walk down Southwest Stairway 1 to Ground Floor', self::SOURCE_TAG_BUILDING),
            $this->e('A2-N-STAIRS1', 'A3-N-STAIRS1', EdgeType::Stairs, false, false, 'Climb Southwest Stairway 1 up to 3rd Floor', 'Walk down Southwest Stairway 1 to 2nd Floor', self::SOURCE_TAG_BUILDING),
            $this->e('A3-N-STAIRS1', 'A4-N-STAIRS1', EdgeType::Stairs, false, false, 'Climb Southwest Stairway 1 up to 4th Floor', 'Walk down Southwest Stairway 1 to 3rd Floor', self::SOURCE_TAG_BUILDING),
            $this->e('A4-N-STAIRS1', 'A5-N-STAIRS1', EdgeType::Stairs, false, false, 'Climb Southwest Stairway 1 up to 5th Floor (enters via Room 502)', 'Walk down Southwest Stairway 1 to 4th Floor', self::SOURCE_TAG_BUILDING),

            $this->e('AG-N-STAIRS2', 'A2-N-STAIRS2', EdgeType::Stairs, false, false, 'Climb Center Stairway 2 up to 2nd Floor', 'Walk down Center Stairway 2 to Ground Floor', self::SOURCE_TAG_BUILDING),
            $this->e('A2-N-STAIRS2', 'A3-N-STAIRS2', EdgeType::Stairs, false, false, 'Climb Center Stairway 2 up to 3rd Floor', 'Walk down Center Stairway 2 to 2nd Floor', self::SOURCE_TAG_BUILDING),
            $this->e('A3-N-STAIRS2', 'A4-N-STAIRS2', EdgeType::Stairs, false, false, 'Climb Center Stairway 2 up to 4th Floor', 'Walk down Center Stairway 2 to 3rd Floor', self::SOURCE_TAG_BUILDING),
            $this->e('A4-N-STAIRS2', 'A5-N-STAIRS2', EdgeType::Stairs, false, false, 'Climb Center Stairway 2 up to 5th Floor', 'Walk down Center Stairway 2 to 4th Floor', self::SOURCE_TAG_BUILDING),

            $this->e('AG-N-STAIRS3-V', 'A2-N-HR-COR', EdgeType::Stairs, false, false, 'Climb Northeast Stairway 3 up to 2nd Floor hallway', 'Walk down Northeast Stairway 3 to Ground Floor northeast hallway', self::SOURCE_TAG_BUILDING),
        ];

        return array_merge($groundEdges, $floor2Edges, $floor3Edges, $floor4Edges, $floor5Edges, $verticalStairEdges);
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
     * @return list<array{name: string, source_reference: string, stops: list<array{floor: int, node_key: string, up: bool, down: bool}>}>
     */
    private function connectorDefinitions(): array
    {
        return [
            [
                'name' => 'Stairway 1 (Southwest)',
                'source_reference' => self::SOURCE_TAG_BUILDING,
                'stops' => [
                    ['floor' => 1, 'node_key' => 'AG-N-STAIRS1', 'up' => true, 'down' => false],
                    ['floor' => 2, 'node_key' => 'A2-N-STAIRS1', 'up' => true, 'down' => true],
                    ['floor' => 3, 'node_key' => 'A3-N-STAIRS1', 'up' => true, 'down' => true],
                    ['floor' => 4, 'node_key' => 'A4-N-STAIRS1', 'up' => true, 'down' => true],
                    ['floor' => 5, 'node_key' => 'A5-N-STAIRS1', 'up' => false, 'down' => true],
                ],
            ],
            [
                'name' => 'Stairway 2 (Center-Right)',
                'source_reference' => self::SOURCE_TAG_BUILDING,
                'stops' => [
                    ['floor' => 1, 'node_key' => 'AG-N-STAIRS2', 'up' => true, 'down' => false],
                    ['floor' => 2, 'node_key' => 'A2-N-STAIRS2', 'up' => true, 'down' => true],
                    ['floor' => 3, 'node_key' => 'A3-N-STAIRS2', 'up' => true, 'down' => true],
                    ['floor' => 4, 'node_key' => 'A4-N-STAIRS2', 'up' => true, 'down' => true],
                    ['floor' => 5, 'node_key' => 'A5-N-STAIRS2', 'up' => false, 'down' => true],
                ],
            ],
            [
                'name' => 'Stairway 3 (Northeast)',
                'source_reference' => '[SRC: LAYOUT/ADMINGroundFloor.png, ADMIN2ndFloor.png]',
                'stops' => [
                    ['floor' => 1, 'node_key' => 'AG-N-STAIRS3-V', 'up' => true, 'down' => false],
                    ['floor' => 2, 'node_key' => 'A2-N-HR-COR', 'up' => false, 'down' => true],
                ],
            ],
        ];
    }
}

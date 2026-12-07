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
 * Imports verified Phase 3 College Building data and draft graph coordinates (CP-011) into a draft MapVersion.
 */
final class CollegeBuildingImporter
{
    private const SOURCE_TAG_BUILDING = '[SRC: LAYOUT/COLLEGELOWEGROUNDFLOOR.png–COLLEGE5thFloor.png]';

    private const ESTIMATED_METERS_PER_PIXEL = 0.04;

    private const ESTIMATED_VERTICAL_FLIGHT_METERS = 4.50;

    /**
     * Import College Building into either a specified draft version or a newly created draft MapVersion.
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

            $existingCollege = Building::query()
                ->where('map_version_id', $version->id)
                ->where('code', 'COLLEGE')
                ->first();

            if ($existingCollege) {
                if (! $replace) {
                    throw new RuntimeException(
                        "Building COLLEGE already exists in MapVersion #{$version->id}. Re-run with --replace or omit --map-version to create a new draft.",
                    );
                }

                $collegeNodeIds = NavNode::query()
                    ->where('building_id', $existingCollege->id)
                    ->pluck('id');
                if ($collegeNodeIds->isNotEmpty()) {
                    Kiosk::query()->whereIn('assigned_node_id', $collegeNodeIds)->delete();
                }
                $existingCollege->delete();
            }

            $building = DraftMapGuard::run(fn () => Building::query()->create([
                'map_version_id' => $version->id,
                'code' => 'COLLEGE',
                'name' => 'College Building',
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
                    'area_sqm' => null, // Phase 3 confirmation: leave all missing/unreadable College sqm blank
                    'staff_only' => $roomDef['staff_only'],
                    'is_searchable' => $roomDef['is_searchable'],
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
            'label' => 'College Building Verified Draft (CP-011)',
            'status' => MapVersionStatus::Draft,
            'notes' => 'Phase 5 College Building data imported under D-2 (coordinates require editor confirmation before publishing).',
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
            throw new RuntimeException("Required College floor plan PNG '{$relativePath}' is missing from campus_maps disk.");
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
            ['level_order' => 0, 'display_name' => 'COLLEGE BUILDING LOWER GROUND', 'image_path' => 'COLLEGELOWEGROUNDFLOOR.png', 'source_reference' => '[SRC: LAYOUT/COLLEGELOWEGROUNDFLOOR.png, COLLEGE BUILDING LOWER GROUND]'],
            ['level_order' => 1, 'display_name' => 'COLLEGE BUILDING FIRST FLOOR', 'image_path' => 'COLLEGEGroundFloor.png', 'source_reference' => '[SRC: LAYOUT/COLLEGEGroundFloor.png, COLLEGE BUILDING FIRST FLOOR]'],
            ['level_order' => 2, 'display_name' => 'COLLEGE BUILDING SECOND FLOOR', 'image_path' => 'COLLEGE2ncFloor.png', 'source_reference' => '[SRC: LAYOUT/COLLEGE2ncFloor.png, COLLEGE BUILDING SECOND FLOOR]'],
            ['level_order' => 3, 'display_name' => 'COLLEGE BUILDING THIRD FLOOR', 'image_path' => 'COLLEGE3rdFloor.png', 'source_reference' => '[SRC: LAYOUT/COLLEGE3rdFloor.png, COLLEGE BUILDING THIRD FLOOR]'],
            ['level_order' => 4, 'display_name' => 'COLLEGE BUILDING FOURTH FLOOR', 'image_path' => 'COLLEGE4thFloor.png', 'source_reference' => '[SRC: LAYOUT/COLLEGE4thFloor.png, COLLEGE BUILDING FOURTH FLOOR]'],
            ['level_order' => 5, 'display_name' => 'COLLEGE BUILDING FIFTH FLOOR', 'image_path' => 'COLLEGE5thFloor.png', 'source_reference' => '[SRC: LAYOUT/COLLEGE5thFloor.png, COLLEGE BUILDING FIFTH FLOOR]'],
        ];
    }

    /**
     * @return list<array{
     *     floor: int,
     *     name: string,
     *     room_number: string|null,
     *     category: string,
     *     staff_only: bool,
     *     is_searchable: bool,
     *     aliases: list<string>,
     *     node_key: string|null,
     *     polygon: list<array{0: float, 1: float}>,
     *     source_reference: string
     * }>
     */
    private function roomDefinitions(): array
    {
        return array_merge(
            $this->lowerGroundRooms(),
            $this->firstFloorRooms(),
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
        string $category,
        bool $staffOnly,
        bool $isSearchable,
        array $aliases,
        ?string $nodeKey,
        array $polygon,
        string $sourceReference,
    ): array {
        return [
            'floor' => $floor,
            'name' => $name,
            'room_number' => $roomNumber,
            'category' => $category,
            'staff_only' => $staffOnly,
            'is_searchable' => $isSearchable,
            'aliases' => $aliases,
            'node_key' => $nodeKey,
            'polygon' => $polygon,
            'source_reference' => $sourceReference,
        ];
    }

    /**
     * Floor 0 (Lower Ground): 5 named rooms (1 unlabeled north box omitted).
     */
    private function lowerGroundRooms(): array
    {
        $src = 'LAYOUT/COLLEGELOWEGROUNDFLOOR.png';

        return [
            $this->r(0, 'DIGITAL LABORATORY FOR IT INNOVATION', null, 'laboratory', false, true, ['Digital Lab', 'IT Innovation Lab', 'DLITI'], 'CLG-N-DIGILAB', [[300, 110], [475, 110], [475, 205], [300, 205]], "[SRC: {$src}, DIGITAL LABORATORY FOR IT INNOVATION]"),
            $this->r(0, "STUDENTS' LOUNGE", null, 'lounge', false, true, ['College Lower Ground Lounge'], 'CLG-N-LOUNGE-UP', [[475, 195], [630, 195], [630, 290], [475, 290]], "[SRC: {$src}, STUDENTS' LOUNGE (upper-right)]"),
            $this->r(0, "STUDENTS' LOUNGE", null, 'lounge', false, true, ['College Lower Ground Lounge'], null, [[388, 285], [468, 285], [468, 378], [388, 378]], "[SRC: {$src}, STUDENTS' LOUNGE (middle-left)]"),
            $this->r(0, 'STORAGE AREA', null, 'storage', true, true, [], 'CLG-N-STORAGE', [[475, 295], [758, 295], [758, 420], [475, 495]], "[SRC: {$src}, STORAGE AREA]"),
            $this->r(0, 'GENERATOR ROOM', null, 'utility', true, true, [], null, [[300, 460], [386, 460], [386, 520], [300, 545]], "[SRC: {$src}, GENERATOR ROOM]"),
        ];
    }

    /**
     * Floor 1 (First Floor): 4 named rooms + 2 Restrooms = 6 rooms (3 unlabeled rooms omitted).
     */
    private function firstFloorRooms(): array
    {
        $src = 'LAYOUT/COLLEGEGroundFloor.png';

        return [
            $this->r(1, 'GENERAL EDUCATION FACULTY', null, 'office', false, true, ['Gen Ed Faculty', 'General Education'], 'C1-N-GENED', [[365, 138], [542, 138], [542, 298], [410, 298], [410, 234], [365, 234]], "[SRC: {$src}, GENERAL EDUCATION FACULTY]"),
            $this->r(1, 'OFFICE OF THE STUDENT AFFAIRS & DISCIPLINE', null, 'office', false, true, ['OSAD', 'Student Affairs', 'Discipline Office'], 'C1-N-OSAD', [[384, 300], [462, 300], [462, 360], [384, 360]], "[SRC: {$src}, OFFICE OF THE STUDENT AFFAIRS & DISCIPLINE]"),
            $this->r(1, 'CHAIR PERSON OFFICE', null, 'office', false, true, ['Chairperson Office', 'Department Chair'], 'C1-N-CHAIR', [[544, 234], [668, 234], [668, 330], [544, 330]], "[SRC: {$src}, CHAIR PERSON OFFICE]"),
            $this->r(1, "STUDENTS' LOUNGE", null, 'lounge', false, true, ['College First Floor Lounge'], 'C1-N-LOUNGE', [[384, 362], [462, 362], [462, 422], [384, 422]], "[SRC: {$src}, STUDENTS' LOUNGE]"),
            $this->r(1, 'Restroom (1st Floor West)', null, 'restroom', false, true, ['CR', 'Comfort Room', 'Restroom'], 'C1-N-WC-W', [[292, 235], [338, 235], [338, 296], [292, 296]], "[SRC: {$src}, upper-left outer restroom block]"),
            $this->r(1, 'Restroom (1st Floor Northwest)', null, 'restroom', false, true, ['CR', 'Comfort Room', 'Restroom'], 'C1-N-WC-NW', [[365, 235], [408, 235], [408, 296], [365, 296]], "[SRC: {$src}, upper-left inner restroom block]"),
        ];
    }

    /**
     * Floor 2 (Second Floor): 11 named rooms + 2 Restrooms + 1 Elevator utility box = 14 rooms.
     */
    private function secondFloorRooms(): array
    {
        $src = 'LAYOUT/COLLEGE2ncFloor.png';

        return [
            $this->r(2, 'CITE LABORATORY 3', null, 'laboratory', false, true, ['CITE Lab 3'], 'C2-N-LAB3', [[336, 152], [462, 152], [462, 238], [336, 238]], "[SRC: {$src}, CITE LABORATORY 3]"),
            $this->r(2, 'CITE CONSULTATION ROOM', null, 'office', false, true, ['CITE Consultation'], 'C2-N-CONSULT', [[285, 316], [330, 316], [330, 366], [285, 366]], "[SRC: {$src}, CITE CONSULTATION ROOM]"),
            $this->r(2, 'Utility Box (West of Elevator)', null, 'utility', true, false, [], null, [[332, 326], [346, 326], [346, 366], [332, 366]], "[SRC: {$src}, vertical utility sliver west of ELEVATOR]"),
            $this->r(2, "STUDENTS' LOUNGE", null, 'lounge', false, true, ['College 2nd Floor Lounge'], 'C2-N-LOUNGE', [[384, 240], [462, 240], [462, 422], [384, 422]], "[SRC: {$src}, STUDENTS' LOUNGE]"),
            $this->r(2, 'CITE LABORATORY 2', null, 'laboratory', false, true, ['CITE Lab 2'], 'C2-N-LAB2-E', [[462, 278], [540, 278], [540, 422], [462, 422]], "[SRC: {$src}, CITE LABORATORY 2]"),
            $this->r(2, 'ROOM 205', '205', 'classroom', false, true, ['College 205', 'Rm 205'], 'C2-N-205', [[582, 240], [724, 240], [724, 330], [582, 330]], "[SRC: {$src}, ROOM 205]"),
            $this->r(2, 'ROOM 206', '206', 'classroom', false, true, ['College 206', 'Rm 206'], 'C2-N-206', [[582, 332], [724, 332], [724, 422], [582, 422]], "[SRC: {$src}, ROOM 206]"),
            $this->r(2, 'OFFICE OF THE CITE DEAN / CITE FACULTY ROOM', null, 'office', false, true, ['CITE Dean', 'CITE Faculty', 'IT Dean'], 'C2-N-DEAN', [[566, 434], [718, 434], [718, 492], [566, 492]], "[SRC: {$src}, OFFICE OF THE CITE DEAN / CITE FACULTY ROOM]"),
            $this->r(2, 'CITE LABORATORY 1', null, 'laboratory', false, true, ['CITE Lab 1'], 'C2-N-LAB1', [[406, 434], [564, 434], [564, 515], [406, 540]], "[SRC: {$src}, CITE LABORATORY 1]"),
            $this->r(2, 'CAPS OFFICE', null, 'office', false, true, ['College CAPS', 'CAPS'], 'C2-N-CAPS', [[346, 434], [404, 434], [404, 480], [346, 480]], "[SRC: {$src}, CAPS OFFICE]"),
            $this->r(2, 'CAPS TESTING ROOM', null, 'office', false, true, ['CAPS Testing'], 'C2-N-CAPSTEST', [[286, 468], [344, 468], [344, 526], [286, 540]], "[SRC: {$src}, CAPS TESTING ROOM]"),
            $this->r(2, 'SERVER CONTROL ROOM', null, 'utility', true, true, [], 'C2-N-SERVER', [[346, 482], [404, 482], [404, 542], [346, 560]], "[SRC: {$src}, SERVER CONTROL ROOM]"),
            $this->r(2, 'Restroom (2nd Floor West)', null, 'restroom', false, true, ['CR', 'Comfort Room', 'Restroom'], 'C2-N-WC-W', [[285, 240], [340, 240], [340, 304], [285, 304]], "[SRC: {$src}, upper-left outer restroom block]"),
            $this->r(2, 'Restroom (2nd Floor Northwest)', null, 'restroom', false, true, ['CR', 'Comfort Room', 'Restroom'], 'C2-N-WC-NW', [[362, 240], [398, 240], [398, 304], [362, 304]], "[SRC: {$src}, upper-left inner restroom block]"),
        ];
    }

    /**
     * Floor 3 (Third Floor): 12 named rooms + 2 public Restrooms + 1 Elevator utility box = 15 rooms.
     */
    private function thirdFloorRooms(): array
    {
        $src = 'LAYOUT/COLLEGE3rdFloor.png';

        return [
            $this->r(3, 'PHYSICAL SCIENCE LABORATORY', null, 'laboratory', false, true, ['Physics Lab', 'Physical Science Lab'], 'C3-N-PHYSLAB', [[346, 138], [472, 138], [472, 260], [346, 260]], "[SRC: {$src}, PHYSICAL SCIENCE LABORATORY]"),
            $this->r(3, 'ANATOMY ROOM / MICROBIOLOGY LABORATORY', null, 'laboratory', false, true, ['Anatomy Lab', 'Microbiology Lab'], 'C3-N-ANAT', [[474, 224], [566, 224], [566, 348], [474, 348]], "[SRC: {$src}, ANATOMY ROOM/ MICROBIOLOGY LABORATORY]"),
            $this->r(3, 'NURSING SKILLS LABORATORY', null, 'laboratory', false, true, ['Nursing Lab', 'Skills Lab'], 'C3-N-NURSLAB', [[600, 224], [744, 224], [744, 300], [600, 300]], "[SRC: {$src}, NURSING SKILLS LABORATORY]"),
            $this->r(3, 'NURSING SKILLS LECTURE ROOM', null, 'classroom', false, true, ['Nursing Lecture Room'], 'C3-N-NURSLEC', [[600, 300], [744, 300], [744, 376], [600, 376]], "[SRC: {$src}, NURSING SKILLS LECTURE ROOM]"),
            $this->r(3, 'CENTRAL SUPPLY ROOM 1', null, 'storage', true, true, [], 'C3-N-CSUP1', [[434, 262], [472, 262], [472, 306], [434, 306]], "[SRC: {$src}, CENTRAL SUPPLY ROOM 1]"),
            $this->r(3, 'INFORMATION', null, 'facility', false, true, ['Nursing Information', 'Info Desk'], 'C3-N-INFO', [[434, 308], [472, 308], [472, 348], [434, 348]], "[SRC: {$src}, INFORMATION]"),
            $this->r(3, 'Utility Box (West of Elevator)', null, 'utility', true, false, [], null, [[346, 304], [362, 304], [362, 348], [346, 348]], "[SRC: {$src}, narrow utility box west of ELEVATOR]"),
            $this->r(3, 'BIOLOGICAL SCIENCE LABORATORY', null, 'laboratory', false, true, ['Biology Lab', 'Bio Lab'], 'C3-N-BIOLAB', [[300, 398], [472, 398], [472, 520], [392, 540], [300, 480]], "[SRC: {$src}, BIOLOGICAL SCIENCE LABORATORY]"),
            $this->r(3, 'OPERATING ROOM / DELIVERY ROOM', null, 'laboratory', false, true, ['Operating Room', 'Delivery Room', 'OR/DR'], 'C3-N-ORDR', [[474, 398], [566, 398], [566, 488], [474, 512]], "[SRC: {$src}, OPERATING ROOM/ DELIVERY ROOM (includes internal WC)]"),
            $this->r(3, 'CENTRAL SUPPLY ROOM 2', null, 'storage', true, true, [], 'C3-N-CSUP2', [[532, 398], [566, 398], [566, 428], [532, 428]], "[SRC: {$src}, CENTRAL SUPPLY ROOM 2]"),
            $this->r(3, 'NURSERY', null, 'laboratory', false, true, [], 'C3-N-NURSERY', [[566, 412], [608, 412], [608, 470], [566, 470]], "[SRC: {$src}, NURSERY]"),
            $this->r(3, 'HEALTH CENTER', null, 'clinic', false, true, ['Clinic', 'Student Clinic', 'Infirmary'], 'C3-N-HEALTH', [[610, 412], [650, 412], [650, 470], [610, 470]], "[SRC: {$src}, HEALTH CENTER]"),
            $this->r(3, 'CHEMICAL STORAGE', null, 'storage', true, true, [], 'C3-N-CHEM', [[652, 412], [692, 412], [692, 470], [652, 456]], "[SRC: {$src}, CHEMICAL STORAGE]"),
            $this->r(3, 'Restroom (3rd Floor Northwest)', null, 'restroom', false, true, ['CR', 'Comfort Room', 'Restroom'], 'C3-N-WC-NW', [[300, 224], [358, 224], [358, 286], [300, 286]], "[SRC: {$src}, upper-left restroom block]"),
            $this->r(3, 'Restroom (3rd Floor West)', null, 'restroom', false, true, ['CR', 'Comfort Room', 'Restroom'], 'C3-N-WC-W', [[300, 304], [344, 304], [344, 348], [300, 348]], "[SRC: {$src}, restroom block west of ELEVATOR]"),
        ];
    }

    /**
     * Floor 4 (Fourth Floor): 12 named rooms + 1 Restroom = 13 rooms.
     */
    private function fourthFloorRooms(): array
    {
        $src = 'LAYOUT/COLLEGE4thFloor.png';

        return [
            $this->r(4, 'ROOM 402', '402', 'classroom', false, true, ['College 402', 'Rm 402'], 'C4-N-402', [[368, 128], [496, 128], [496, 224], [368, 224]], "[SRC: {$src}, ROOM 402]"),
            $this->r(4, 'ASIAN SEED ACADEMY OF TECHNOLOGY OFFICE', null, 'office', false, true, ['ASAT', 'ASAT Office', 'Asian Seed Academy'], 'C4-N-ASAT', [[322, 288], [380, 288], [380, 328], [322, 328]], "[SRC: {$src}, ASIAN SEED ACADEMY OF TECHNOLOGY OFFICE]"),
            $this->r(4, 'STORAGE', null, 'storage', true, true, [], 'C4-N-STORAGE', [[380, 288], [418, 288], [418, 316], [380, 316]], "[SRC: {$src}, STORAGE]"),
            $this->r(4, 'PSYCH LABORATORY', null, 'laboratory', false, true, ['Psychology Lab', 'Psych Lab'], 'C4-N-PSYCHLAB', [[456, 224], [584, 224], [584, 314], [456, 314]], "[SRC: {$src}, PSYCH LABORATORY]"),
            $this->r(4, 'ROOM 404', '404', 'classroom', false, true, ['College 404', 'Rm 404'], 'C4-N-404', [[456, 316], [584, 316], [584, 400], [456, 400]], "[SRC: {$src}, ROOM 404]"),
            $this->r(4, "STUDENTS' LOUNGE", null, 'lounge', false, true, ['College 4th Floor Lounge'], 'C4-N-LOUNGE', [[586, 224], [622, 224], [622, 460], [586, 460]], "[SRC: {$src}, STUDENTS' LOUNGE]"),
            $this->r(4, 'ROOM 406', '406', 'classroom', false, true, ['College 406', 'Rm 406'], 'C4-N-406', [[624, 224], [764, 224], [764, 314], [624, 314]], "[SRC: {$src}, ROOM 406]"),
            $this->r(4, 'ROOM 407', '407', 'classroom', false, true, ['College 407', 'Rm 407'], 'C4-N-407', [[624, 314], [764, 314], [764, 398], [624, 398]], "[SRC: {$src}, ROOM 407]"),
            $this->r(4, 'ROOM 408', '408', 'classroom', false, true, ['College 408', 'Rm 408'], 'C4-N-408', [[624, 398], [752, 398], [752, 468], [624, 468]], "[SRC: {$src}, ROOM 408]"),
            $this->r(4, 'FACULTY', null, 'office', false, true, ['College 4th Faculty'], 'C4-N-FACULTY', [[322, 434], [408, 434], [408, 535], [322, 488]], "[SRC: {$src}, FACULTY]"),
            $this->r(4, "NURSING DEAN'S OFFICE", null, 'office', false, true, ['Nursing Dean', 'Dean of Nursing'], 'C4-N-NURSDEAN', [[410, 445], [456, 445], [456, 535], [410, 545]], "[SRC: {$src}, NURSING DEAN'S OFFICE]"),
            $this->r(4, 'ROOM 405', '405', 'classroom', false, true, ['College 405', 'Rm 405'], 'C4-N-405', [[456, 430], [584, 430], [584, 495], [456, 520]], "[SRC: {$src}, ROOM 405]"),
            $this->r(4, 'Restroom (4th Floor Northwest)', null, 'restroom', false, true, ['CR', 'Comfort Room', 'Restroom'], 'C4-N-WC', [[322, 224], [434, 224], [434, 286], [322, 286]], "[SRC: {$src}, upper-left restroom block]"),
        ];
    }

    /**
     * Floor 5 (Fifth Floor): 14 named rooms + 1 Restroom + 1 Elevator utility box = 16 rooms.
     */
    private function fifthFloorRooms(): array
    {
        $src = 'LAYOUT/COLLEGE5thFloor.png';

        return [
            $this->r(5, 'ROOM 501', '501', 'classroom', false, true, ['College 501', 'Rm 501'], 'C5-N-501', [[354, 134], [468, 134], [468, 218], [354, 218]], "[SRC: {$src}, ROOM 501]"),
            $this->r(5, 'ROOM 502', '502', 'classroom', false, true, ['College 502', 'Rm 502'], 'C5-N-502', [[428, 218], [492, 218], [492, 316], [428, 316]], "[SRC: {$src}, ROOM 502]"),
            $this->r(5, 'ROOM 503', '503', 'classroom', false, true, ['College 503', 'Rm 503'], 'C5-N-503', [[492, 218], [556, 218], [556, 316], [492, 316]], "[SRC: {$src}, ROOM 503]"),
            $this->r(5, 'ROOM 504', '504', 'classroom', false, true, ['College 504', 'Rm 504'], 'C5-N-504', [[584, 218], [730, 218], [730, 312], [584, 312]], "[SRC: {$src}, ROOM 504]"),
            $this->r(5, 'ROOM 505', '505', 'classroom', false, true, ['College 505', 'Rm 505'], 'C5-N-505', [[584, 312], [730, 312], [730, 394], [584, 394]], "[SRC: {$src}, ROOM 505]"),
            $this->r(5, 'ROOM 506', '506', 'classroom', false, true, ['College 506', 'Rm 506'], 'C5-N-506', [[584, 394], [722, 394], [722, 470], [584, 470]], "[SRC: {$src}, ROOM 506]"),
            $this->r(5, "STUDENTS' LOUNGE", null, 'lounge', false, true, ['College 5th Floor Lounge'], 'C5-N-LOUNGE', [[384, 318], [582, 318], [582, 412], [384, 412]], "[SRC: {$src}, STUDENTS' LOUNGE]"),
            $this->r(5, 'MENTAL WELLNESS HUB', null, 'facility', false, true, ['Wellness Hub', 'Mental Health Hub'], 'C5-N-WELLNESS', [[292, 278], [332, 278], [332, 316], [292, 316]], "[SRC: {$src}, MENTAL WELLNESS HUB]"),
            $this->r(5, 'INTER-FAITH MEDITATION ROOM', null, 'facility', false, true, ['Meditation Room', 'Prayer Room', 'Interfaith Room'], 'C5-N-MEDITATE', [[292, 318], [332, 318], [332, 376], [292, 376]], "[SRC: {$src}, INTER-FAITH MEDITATION ROOM]"),
            $this->r(5, 'Utility Box (West of Elevator)', null, 'utility', true, false, [], null, [[334, 306], [350, 306], [350, 344], [334, 344]], "[SRC: {$src}, narrow utility sliver west of ELEVATOR]"),
            $this->r(5, 'OFFICE OF THE DEAN, PSYCHOLOGY', null, 'office', false, true, ['Psychology Dean', 'Dean of Psychology'], 'C5-N-PSYCHDEAN', [[292, 456], [380, 456], [380, 520], [292, 488]], "[SRC: {$src}, OFFICE OF THE DEAN, PSYCHOLOGY]"),
            $this->r(5, 'PSYCHOLOGY FACULTY ROOM', null, 'office', false, true, ['Psych Faculty'], 'C5-N-PSYCHFAC', [[382, 414], [438, 414], [438, 540], [382, 558]], "[SRC: {$src}, PSYCHOLOGY FACULTY ROOM]"),
            $this->r(5, 'ACCREDITATION ROOM', null, 'office', false, true, ['Accreditation'], 'C5-N-ACCRED', [[440, 414], [494, 414], [494, 492], [440, 492]], "[SRC: {$src}, ACCREDITATION ROOM]"),
            $this->r(5, 'SPED LABORATORY', null, 'laboratory', false, true, ['SPED Lab', 'Special Education Lab'], 'C5-N-SPED', [[496, 414], [554, 414], [554, 492], [496, 492]], "[SRC: {$src}, SPED LABORATORY]"),
            $this->r(5, 'QUALITY ACCREDITATION ROOM', null, 'office', false, true, ['Quality Accreditation'], 'C5-N-QUAL', [[440, 494], [494, 494], [494, 535], [440, 535]], "[SRC: {$src}, QUALITY ACCREDITATION ROOM]"),
            $this->r(5, 'Restroom (5th Floor Northwest)', null, 'restroom', false, true, ['CR', 'Comfort Room', 'Restroom'], 'C5-N-WC', [[292, 218], [402, 218], [402, 276], [292, 276]], "[SRC: {$src}, upper-left restroom block]"),
        ];
    }

    /**
     * @return list<array{key: string, floor: int, node_type: NodeType, label: string, x: float, y: float, source_reference: string}>
     */
    private function nodeDefinitions(): array
    {
        $f0 = '[SRC: LAYOUT/COLLEGELOWEGROUNDFLOOR.png]';
        $f1 = '[SRC: LAYOUT/COLLEGEGroundFloor.png]';
        $f2 = '[SRC: LAYOUT/COLLEGE2ncFloor.png]';
        $f3 = '[SRC: LAYOUT/COLLEGE3rdFloor.png]';
        $f4 = '[SRC: LAYOUT/COLLEGE4thFloor.png]';
        $f5 = '[SRC: LAYOUT/COLLEGE5thFloor.png]';

        return [
            // Floor 0: Lower Ground (10 nodes)
            $this->n('CLG-N-ELEV', 0, NodeType::Elevator, 'Elevator (Lower Ground)', 360, 312, $f0),
            $this->n('CLG-N-LOBBY', 0, NodeType::Hallway, 'Lower Ground Elevator Lobby', 340, 328, $f0),
            $this->n('CLG-N-STAIRS1', 0, NodeType::Stairs, 'Stairway 1 (Lower Ground)', 358, 360, $f0),
            $this->n('CLG-N-HALL-N', 0, NodeType::Hallway, 'Digital Lab North Corridor', 340, 240, $f0),
            $this->n('CLG-N-DIGILAB', 0, NodeType::RoomEntry, 'DIGITAL LAB Entry', 316, 212, $f0),
            $this->n('CLG-N-LOUNGE-UP', 0, NodeType::RoomEntry, "STUDENTS' LOUNGE (LG Upper)", 540, 240, $f0),
            $this->n('CLG-N-STAIRS3', 0, NodeType::Stairs, 'Stairway 3 (LG Northeast)', 690, 240, $f0),
            $this->n('CLG-N-HALL-S', 0, NodeType::Hallway, 'Lower Ground South Bay', 342, 415, $f0),
            $this->n('CLG-N-STORAGE', 0, NodeType::RoomEntry, 'STORAGE AREA (LG)', 650, 385, $f0),
            $this->n('CLG-N-STAIRS2', 0, NodeType::Stairs, 'Stairway 2 (LG Center — no link)', 516, 320, $f0),

            // Floor 1: First Floor (14 nodes)
            $this->n('C1-N-RAMP-FOOT', 1, NodeType::BuildingEntrance, 'MAIN ENTRANCE (RAMP UP Foot)', 695, 360, $f1),
            $this->n('C1-N-RAMP-TOP', 1, NodeType::Ramp, 'RAMP UP Top Landing', 590, 360, $f1),
            $this->n('C1-N-HALLE', 1, NodeType::Hallway, '1F East Corridor', 556, 360, $f1),
            $this->n('C1-N-CHAIR', 1, NodeType::RoomEntry, 'CHAIR PERSON OFFICE Entry', 540, 290, $f1),
            $this->n('C1-N-STAIRS6', 1, NodeType::Stairs, 'Basement Steps (ENTRY/EXIT TO BASEMENT)', 680, 272, $f1),
            $this->n('C1-N-HALL-M', 1, NodeType::Hallway, '1F Central Vestibule', 524, 306, $f1),
            $this->n('C1-N-GENED', 1, NodeType::RoomEntry, 'GENERAL EDUCATION FACULTY Entry', 498, 286, $f1),
            $this->n('C1-N-LOUNGE', 1, NodeType::RoomEntry, "1F STUDENTS' LOUNGE", 422, 386, $f1),
            $this->n('C1-N-OSAD', 1, NodeType::RoomEntry, 'OSAD Entry', 422, 362, $f1),
            $this->n('C1-N-ELEV', 1, NodeType::Elevator, 'Elevator (1st Floor)', 344, 336, $f1),
            $this->n('C1-N-STAIRS1', 1, NodeType::Stairs, 'Stairway 1 (1st Floor)', 314, 345, $f1),
            $this->n('C1-N-HALL-NW', 1, NodeType::Hallway, '1F Northwest Restroom Vestibule', 350, 304, $f1),
            $this->n('C1-N-WC-W', 1, NodeType::RoomEntry, 'Restroom (1st Floor West)', 326, 296, $f1),
            $this->n('C1-N-WC-NW', 1, NodeType::RoomEntry, 'Restroom (1st Floor Northwest)', 366, 296, $f1),

            // Floor 2: Second Floor (20 nodes)
            $this->n('C2-N-ELEV', 2, NodeType::Elevator, 'Elevator (2nd Floor)', 380, 345, $f2),
            $this->n('C2-N-LOBBY', 2, NodeType::Hallway, '2F Elevator Lobby', 392, 345, $f2),
            $this->n('C2-N-STAIRS1', 2, NodeType::Stairs, 'Stairway 1 (2nd Floor)', 378, 392, $f2),
            $this->n('C2-N-HALL-NW', 2, NodeType::Hallway, '2F Northwest Corridor', 356, 308, $f2),
            $this->n('C2-N-WC-W', 2, NodeType::RoomEntry, 'Restroom (2nd Floor West)', 326, 304, $f2),
            $this->n('C2-N-WC-NW', 2, NodeType::RoomEntry, 'Restroom (2nd Floor Northwest)', 364, 304, $f2),
            $this->n('C2-N-CONSULT', 2, NodeType::RoomEntry, 'CITE CONSULTATION ROOM Entry', 332, 358, $f2),
            $this->n('C2-N-LOUNGE', 2, NodeType::RoomEntry, "2F STUDENTS' LOUNGE", 422, 330, $f2),
            $this->n('C2-N-LAB3', 2, NodeType::RoomEntry, 'CITE LAB 3 Entry', 416, 246, $f2),
            $this->n('C2-N-COR-E', 2, NodeType::Hallway, '2F East Corridor', 562, 330, $f2),
            $this->n('C2-N-LAB2-E', 2, NodeType::RoomEntry, 'CITE LAB 2 East Door', 544, 300, $f2),
            $this->n('C2-N-205', 2, NodeType::RoomEntry, 'ROOM 205 Entry', 576, 316, $f2),
            $this->n('C2-N-206', 2, NodeType::RoomEntry, 'ROOM 206 Entry', 576, 344, $f2),
            $this->n('C2-N-HALL-S', 2, NodeType::Hallway, '2F South Corridor', 520, 426, $f2),
            $this->n('C2-N-DEAN', 2, NodeType::RoomEntry, 'CITE DEAN / FACULTY Entry', 576, 428, $f2),
            $this->n('C2-N-LAB1', 2, NodeType::RoomEntry, 'CITE LAB 1 Entry', 485, 428, $f2),
            $this->n('C2-N-HALL-SW', 2, NodeType::Hallway, '2F CAPS Corridor', 344, 434, $f2),
            $this->n('C2-N-CAPS', 2, NodeType::RoomEntry, 'CAPS OFFICE Entry', 388, 426, $f2),
            $this->n('C2-N-CAPSTEST', 2, NodeType::RoomEntry, 'CAPS TESTING Entry', 334, 464, $f2),
            $this->n('C2-N-SERVER', 2, NodeType::RoomEntry, 'SERVER CONTROL ROOM Entry', 348, 495, $f2),

            // Floor 3: Third Floor (22 nodes)
            $this->n('C3-N-ELEV', 3, NodeType::Elevator, 'Elevator (3rd Floor)', 394, 326, $f3),
            $this->n('C3-N-LOBBY', 3, NodeType::Hallway, '3F Elevator Lobby', 408, 326, $f3),
            $this->n('C3-N-STAIRS1', 3, NodeType::Stairs, 'Stairway 1 (3rd Floor)', 392, 376, $f3),
            $this->n('C3-N-HALL-NW', 3, NodeType::Hallway, '3F Northwest Hall', 384, 286, $f3),
            $this->n('C3-N-WC-NW', 3, NodeType::RoomEntry, 'Restroom (3rd Floor Northwest)', 358, 272, $f3),
            $this->n('C3-N-WC-W', 3, NodeType::RoomEntry, 'Restroom (3rd Floor West)', 340, 298, $f3),
            $this->n('C3-N-PHYSLAB', 3, NodeType::RoomEntry, 'PHYSICAL SCIENCE LAB Entry', 406, 266, $f3),
            $this->n('C3-N-CSUP1', 3, NodeType::RoomEntry, 'CENTRAL SUPPLY ROOM 1 Entry', 428, 284, $f3),
            $this->n('C3-N-INFO', 3, NodeType::RoomEntry, 'INFORMATION Desk', 428, 328, $f3),
            $this->n('C3-N-ANAT', 3, NodeType::RoomEntry, 'ANATOMY / MICROBIOLOGY LAB Entry', 490, 354, $f3),
            $this->n('C3-N-COR-E', 3, NodeType::Hallway, '3F Nursing Corridor', 584, 320, $f3),
            $this->n('C3-N-NURSLAB', 3, NodeType::RoomEntry, 'NURSING SKILLS LAB Entry', 596, 272, $f3),
            $this->n('C3-N-NURSLEC', 3, NodeType::RoomEntry, 'NURSING LECTURE ROOM Entry', 596, 326, $f3),
            $this->n('C3-N-HALL-S', 3, NodeType::Hallway, '3F South Corridor', 485, 384, $f3),
            $this->n('C3-N-BIOLAB', 3, NodeType::RoomEntry, 'BIOLOGICAL SCIENCE LAB Entry', 434, 394, $f3),
            $this->n('C3-N-ORDR', 3, NodeType::RoomEntry, 'OR / DR Entry', 516, 394, $f3),
            $this->n('C3-N-CSUP2', 3, NodeType::RoomEntry, 'CENTRAL SUPPLY ROOM 2 Entry', 548, 394, $f3),
            $this->n('C3-N-HALL-SE', 3, NodeType::Hallway, '3F Southeast Clinic Corridor', 596, 394, $f3),
            $this->n('C3-N-NURSERY', 3, NodeType::RoomEntry, 'NURSERY Entry', 578, 408, $f3),
            $this->n('C3-N-HEALTH', 3, NodeType::RoomEntry, 'HEALTH CENTER (Student Clinic)', 620, 408, $f3),
            $this->n('C3-N-CHEM', 3, NodeType::RoomEntry, 'CHEMICAL STORAGE Entry', 662, 408, $f3),

            // Floor 4: Fourth Floor (18 nodes)
            $this->n('C4-N-ELEV', 4, NodeType::Elevator, 'Elevator (4th Floor)', 412, 338, $f4),
            $this->n('C4-N-LOBBY', 4, NodeType::Hallway, '4F Elevator Lobby', 426, 338, $f4),
            $this->n('C4-N-STAIRS1', 4, NodeType::Stairs, 'Stairway 1 (4th Floor)', 412, 386, $f4),
            $this->n('C4-N-WC', 4, NodeType::RoomEntry, 'Restroom (4th Floor Northwest)', 428, 272, $f4),
            $this->n('C4-N-ASAT', 4, NodeType::RoomEntry, 'ASIAN SEED ACADEMY Entry', 384, 304, $f4),
            $this->n('C4-N-STORAGE', 4, NodeType::RoomEntry, '4F STORAGE Entry', 418, 302, $f4),
            $this->n('C4-N-402', 4, NodeType::RoomEntry, 'ROOM 402 Entry', 448, 232, $f4),
            $this->n('C4-N-PSYCHLAB', 4, NodeType::RoomEntry, 'PSYCH LABORATORY Entry', 452, 250, $f4),
            $this->n('C4-N-404', 4, NodeType::RoomEntry, 'ROOM 404 Entry', 452, 382, $f4),
            $this->n('C4-N-LOUNGE', 4, NodeType::RoomEntry, "4F STUDENTS' LOUNGE", 604, 360, $f4),
            $this->n('C4-N-406', 4, NodeType::RoomEntry, 'ROOM 406 Entry', 618, 285, $f4),
            $this->n('C4-N-407', 4, NodeType::RoomEntry, 'ROOM 407 Entry', 618, 360, $f4),
            $this->n('C4-N-408', 4, NodeType::RoomEntry, 'ROOM 408 Entry', 618, 420, $f4),
            $this->n('C4-N-HALL-S', 4, NodeType::Hallway, '4F South Corridor', 446, 422, $f4),
            $this->n('C4-N-405', 4, NodeType::RoomEntry, 'ROOM 405 Entry', 470, 424, $f4),
            $this->n('C4-N-FACULTY', 4, NodeType::RoomEntry, '4F FACULTY Entry', 406, 434, $f4),
            $this->n('C4-N-NURSDEAN', 4, NodeType::RoomEntry, "NURSING DEAN'S OFFICE Entry", 424, 436, $f4),

            // Floor 5: Fifth Floor (20 nodes)
            $this->n('C5-N-ELEV', 5, NodeType::Elevator, 'Elevator (5th Floor)', 382, 330, $f5),
            $this->n('C5-N-LOBBY', 5, NodeType::Hallway, '5F Elevator Lobby', 394, 330, $f5),
            $this->n('C5-N-STAIRS1', 5, NodeType::Stairs, 'Stairway 1 (5th Floor)', 384, 384, $f5),
            $this->n('C5-N-WELLNESS', 5, NodeType::RoomEntry, 'MENTAL WELLNESS HUB Entry', 336, 306, $f5),
            $this->n('C5-N-MEDITATE', 5, NodeType::RoomEntry, 'INTER-FAITH MEDITATION Entry', 336, 350, $f5),
            $this->n('C5-N-HALL-NW', 5, NodeType::Hallway, '5F Northwest Corridor', 406, 260, $f5),
            $this->n('C5-N-WC', 5, NodeType::RoomEntry, 'Restroom (5th Floor Northwest)', 352, 276, $f5),
            $this->n('C5-N-501', 5, NodeType::RoomEntry, 'ROOM 501 Entry', 444, 224, $f5),
            $this->n('C5-N-502', 5, NodeType::RoomEntry, 'ROOM 502 Entry', 436, 314, $f5),
            $this->n('C5-N-LOUNGE', 5, NodeType::RoomEntry, "5F STUDENTS' LOUNGE", 485, 355, $f5),
            $this->n('C5-N-503', 5, NodeType::RoomEntry, 'ROOM 503 Entry', 542, 314, $f5),
            $this->n('C5-N-COR-E', 5, NodeType::Hallway, '5F East Lounge Corridor', 568, 355, $f5),
            $this->n('C5-N-504', 5, NodeType::RoomEntry, 'ROOM 504 Entry', 578, 276, $f5),
            $this->n('C5-N-505', 5, NodeType::RoomEntry, 'ROOM 505 Entry', 578, 382, $f5),
            $this->n('C5-N-506', 5, NodeType::RoomEntry, 'ROOM 506 Entry', 578, 444, $f5),
            $this->n('C5-N-PSYCHFAC', 5, NodeType::RoomEntry, 'PSYCHOLOGY FACULTY Entry', 396, 418, $f5),
            $this->n('C5-N-PSYCHDEAN', 5, NodeType::RoomEntry, 'DEAN OF PSYCHOLOGY Entry', 376, 464, $f5),
            $this->n('C5-N-ACCRED', 5, NodeType::RoomEntry, 'ACCREDITATION ROOM Entry', 452, 418, $f5),
            $this->n('C5-N-SPED', 5, NodeType::RoomEntry, 'SPED LABORATORY Entry', 506, 418, $f5),
            $this->n('C5-N-QUAL', 5, NodeType::RoomEntry, 'QUALITY ACCREDITATION Entry', 444, 514, $f5),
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
        $f0 = '[SRC: LAYOUT/COLLEGELOWEGROUNDFLOOR.png]';
        $f1 = '[SRC: LAYOUT/COLLEGEGroundFloor.png]';
        $f2 = '[SRC: LAYOUT/COLLEGE2ncFloor.png]';
        $f3 = '[SRC: LAYOUT/COLLEGE3rdFloor.png]';
        $f4 = '[SRC: LAYOUT/COLLEGE4thFloor.png]';
        $f5 = '[SRC: LAYOUT/COLLEGE5thFloor.png]';

        // Floor 0: Lower Ground level edges (accessible via verified 6-floor Elevator)
        $lgEdges = [
            $this->e('CLG-N-ELEV', 'CLG-N-LOBBY', EdgeType::Door, true, true, 'Exit Elevator into Lower Ground lobby', 'Enter Lower Ground Elevator', $f0),
            $this->e('CLG-N-LOBBY', 'CLG-N-STAIRS1', EdgeType::Hallway, true, true, 'Walk to Lower Ground Stairway 1', 'Walk back to Elevator lobby', $f0),
            $this->e('CLG-N-LOBBY', 'CLG-N-HALL-N', EdgeType::Door, true, true, 'Go through north double doors to Digital Lab corridor', 'Return through double doors to Elevator lobby', $f0),
            $this->e('CLG-N-HALL-N', 'CLG-N-DIGILAB', EdgeType::Door, true, true, 'Enter Digital Laboratory for IT Innovation', 'Exit Digital Laboratory', $f0),
            $this->e('CLG-N-HALL-N', 'CLG-N-LOUNGE-UP', EdgeType::Hallway, true, true, "Walk east to Lower Ground upper Students' Lounge", "Walk west toward Digital Lab", $f0),
            $this->e('CLG-N-LOUNGE-UP', 'CLG-N-STAIRS3', EdgeType::Hallway, true, true, 'Walk east to northeast Stairway 3', "Walk west into upper Students' Lounge", $f0),
            $this->e('CLG-N-LOBBY', 'CLG-N-HALL-S', EdgeType::Door, true, true, 'Go through south double doors to Lower Ground south bay', 'Return north through double doors to Elevator lobby', $f0),
            $this->e('CLG-N-HALL-S', 'CLG-N-STORAGE', EdgeType::Hallway, true, true, 'Walk east into Lower Ground Storage Area', 'Walk west toward south lobby doors', $f0),
        ];

        // Floor 1: First Floor level edges + verified RAMP UP entrance
        $f1Edges = [
            $this->e('C1-N-RAMP-FOOT', 'C1-N-RAMP-TOP', EdgeType::Ramp, true, true, 'Go up wheelchair-accessible RAMP UP main student entrance', 'Go down RAMP UP exit toward exterior', $f1),
            $this->e('C1-N-RAMP-TOP', 'C1-N-HALLE', EdgeType::Door, true, true, 'Enter College Building First Floor east hallway', 'Exit First Floor toward RAMP UP', $f1),
            $this->e('C1-N-HALLE', 'C1-N-STAIRS6', EdgeType::Hallway, true, true, 'Walk north to northeast basement steps (ENTRY/EXIT TO BASEMENT)', 'Walk south to First Floor east hallway', $f1),
            $this->e('C1-N-HALLE', 'C1-N-HALL-M', EdgeType::Hallway, true, true, 'Walk northwest into First Floor central vestibule', 'Walk southeast to RAMP UP hallway', $f1),
            $this->e('C1-N-HALL-M', 'C1-N-CHAIR', EdgeType::Door, true, true, 'Enter Chair Person Office', 'Exit Chair Person Office into central vestibule', $f1),
            $this->e('C1-N-HALL-M', 'C1-N-GENED', EdgeType::Door, true, true, 'Enter General Education Faculty', 'Exit General Education Faculty', $f1),
            $this->e('C1-N-HALL-M', 'C1-N-LOUNGE', EdgeType::Hallway, true, true, "Walk west into First Floor Students' Lounge", 'Walk east around central vestibule', $f1),
            $this->e('C1-N-LOUNGE', 'C1-N-OSAD', EdgeType::Door, true, true, 'Enter Office of the Student Affairs & Discipline (OSAD)', "Exit OSAD into Students' Lounge", $f1),
            $this->e('C1-N-LOUNGE', 'C1-N-ELEV', EdgeType::Hallway, true, true, 'Walk west from Students Lounge to First Floor Elevator', 'Walk east into Students Lounge', $f1),
            $this->e('C1-N-ELEV', 'C1-N-STAIRS1', EdgeType::Hallway, true, true, 'Walk west beside Elevator to Stairway 1', 'Walk east to First Floor Elevator', $f1),
            $this->e('C1-N-ELEV', 'C1-N-HALL-NW', EdgeType::Hallway, true, true, 'Walk north from Elevator into northwest restroom vestibule', 'Walk south to First Floor Elevator', $f1),
            $this->e('C1-N-HALL-NW', 'C1-N-WC-W', EdgeType::Door, true, true, 'Enter 1st Floor West Restrooms', 'Exit 1st Floor West Restrooms', $f1),
            $this->e('C1-N-HALL-NW', 'C1-N-WC-NW', EdgeType::Door, true, true, 'Enter 1st Floor Northwest Restrooms', 'Exit 1st Floor Northwest Restrooms', $f1),
        ];

        // Floor 2: Second Floor level edges
        $f2Edges = [
            $this->e('C2-N-ELEV', 'C2-N-LOBBY', EdgeType::Door, true, true, 'Exit 2F Elevator into lobby', 'Enter 2F Elevator', $f2),
            $this->e('C2-N-LOBBY', 'C2-N-STAIRS1', EdgeType::Hallway, true, true, 'Walk south to 2F Stairway 1', 'Walk north to 2F Elevator lobby', $f2),
            $this->e('C2-N-LOBBY', 'C2-N-HALL-NW', EdgeType::Hallway, true, true, 'Walk northwest past Elevator toward Restrooms & Consultation Room', 'Walk south to 2F Elevator lobby', $f2),
            $this->e('C2-N-HALL-NW', 'C2-N-WC-W', EdgeType::Door, true, true, 'Enter 2nd Floor West Restrooms', 'Exit 2nd Floor West Restrooms', $f2),
            $this->e('C2-N-HALL-NW', 'C2-N-WC-NW', EdgeType::Door, true, true, 'Enter 2nd Floor Northwest Restrooms', 'Exit 2nd Floor Northwest Restrooms', $f2),
            $this->e('C2-N-HALL-NW', 'C2-N-CONSULT', EdgeType::Door, true, true, 'Enter CITE Consultation Room', 'Exit CITE Consultation Room', $f2),
            $this->e('C2-N-LOBBY', 'C2-N-LOUNGE', EdgeType::Hallway, true, true, "Walk east into 2F Students' Lounge", 'Walk west into 2F Elevator lobby', $f2),
            $this->e('C2-N-LOUNGE', 'C2-N-LAB3', EdgeType::Door, true, true, 'Walk north into CITE Laboratory 3', "Exit CITE Laboratory 3 to Students' Lounge", $f2),
            $this->e('C2-N-LOUNGE', 'C2-N-HALL-S', EdgeType::Hallway, true, true, 'Walk south toward CITE Lab 1 and CITE Dean corridor', "Walk north into 2F Students' Lounge", $f2),
            $this->e('C2-N-HALL-S', 'C2-N-LAB1', EdgeType::Door, true, true, 'Enter CITE Laboratory 1', 'Exit CITE Laboratory 1', $f2),
            $this->e('C2-N-HALL-S', 'C2-N-DEAN', EdgeType::Door, true, true, 'Enter Office of the CITE Dean / CITE Faculty Room', 'Exit CITE Dean / Faculty Office', $f2),
            $this->e('C2-N-HALL-S', 'C2-N-COR-E', EdgeType::Hallway, true, true, 'Turn north up the 2F east classroom corridor', 'Walk south to 2F south corridor', $f2),
            $this->e('C2-N-COR-E', 'C2-N-LAB2-E', EdgeType::Door, true, true, 'Enter CITE Laboratory 2', 'Exit CITE Laboratory 2 into east corridor', $f2),
            $this->e('C2-N-COR-E', 'C2-N-205', EdgeType::Door, true, true, 'Enter Room 205', 'Exit Room 205 into east corridor', $f2),
            $this->e('C2-N-COR-E', 'C2-N-206', EdgeType::Door, true, true, 'Enter Room 206', 'Exit Room 206 into east corridor', $f2),
            $this->e('C2-N-LOBBY', 'C2-N-HALL-SW', EdgeType::Hallway, true, true, 'Walk south-west toward CAPS corridor', 'Walk north to 2F Elevator lobby', $f2),
            $this->e('C2-N-HALL-SW', 'C2-N-CAPS', EdgeType::Door, true, true, 'Enter CAPS Office', 'Exit CAPS Office', $f2),
            $this->e('C2-N-HALL-SW', 'C2-N-CAPSTEST', EdgeType::Door, true, true, 'Enter CAPS Testing Room', 'Exit CAPS Testing Room', $f2),
            $this->e('C2-N-HALL-SW', 'C2-N-SERVER', EdgeType::Door, true, true, 'Enter Server Control Room', 'Exit Server Control Room', $f2),
        ];

        // Floor 3: Third Floor level edges
        $f3Edges = [
            $this->e('C3-N-ELEV', 'C3-N-LOBBY', EdgeType::Door, true, true, 'Exit 3F Elevator into lobby', 'Enter 3F Elevator', $f3),
            $this->e('C3-N-LOBBY', 'C3-N-STAIRS1', EdgeType::Hallway, true, true, 'Walk south to 3F Stairway 1', 'Walk north to 3F Elevator lobby', $f3),
            $this->e('C3-N-LOBBY', 'C3-N-HALL-NW', EdgeType::Hallway, true, true, 'Walk northwest toward 3F Restrooms & Physical Science Lab', 'Walk south to 3F Elevator lobby', $f3),
            $this->e('C3-N-HALL-NW', 'C3-N-WC-NW', EdgeType::Door, true, true, 'Enter 3rd Floor Northwest Restrooms', 'Exit 3rd Floor Northwest Restrooms', $f3),
            $this->e('C3-N-HALL-NW', 'C3-N-WC-W', EdgeType::Door, true, true, 'Enter 3rd Floor West Restrooms', 'Exit 3rd Floor West Restrooms', $f3),
            $this->e('C3-N-HALL-NW', 'C3-N-PHYSLAB', EdgeType::Door, true, true, 'Enter Physical Science Laboratory', 'Exit Physical Science Laboratory', $f3),
            $this->e('C3-N-LOBBY', 'C3-N-CSUP1', EdgeType::Door, true, true, 'Enter Central Supply Room 1', 'Exit Central Supply Room 1', $f3),
            $this->e('C3-N-LOBBY', 'C3-N-INFO', EdgeType::Hallway, true, true, 'Walk to 3F Information alcove', 'Walk back to 3F Elevator lobby', $f3),
            $this->e('C3-N-LOBBY', 'C3-N-ANAT', EdgeType::Door, true, true, 'Walk east to Anatomy Room / Microbiology Laboratory', 'Walk west toward 3F Elevator lobby', $f3),
            $this->e('C3-N-ANAT', 'C3-N-COR-E', EdgeType::Door, true, true, 'Pass east into Nursing Skills corridor', 'Walk west toward Anatomy Lab', $f3),
            $this->e('C3-N-COR-E', 'C3-N-NURSLAB', EdgeType::Door, true, true, 'Enter Nursing Skills Laboratory', 'Exit Nursing Skills Laboratory', $f3),
            $this->e('C3-N-COR-E', 'C3-N-NURSLEC', EdgeType::Door, true, true, 'Enter Nursing Skills Lecture Room', 'Exit Nursing Skills Lecture Room', $f3),
            $this->e('C3-N-LOBBY', 'C3-N-HALL-S', EdgeType::Hallway, true, true, 'Walk south-east into 3F Biology / OR-DR corridor', 'Walk north to 3F Elevator lobby', $f3),
            $this->e('C3-N-HALL-S', 'C3-N-BIOLAB', EdgeType::Door, true, true, 'Enter Biological Science Laboratory', 'Exit Biological Science Laboratory', $f3),
            $this->e('C3-N-HALL-S', 'C3-N-ORDR', EdgeType::Door, true, true, 'Enter Operating Room / Delivery Room', 'Exit Operating Room / Delivery Room', $f3),
            $this->e('C3-N-HALL-S', 'C3-N-HALL-SE', EdgeType::Hallway, true, true, 'Walk east along southeast clinic corridor', 'Walk west along south corridor', $f3),
            $this->e('C3-N-HALL-SE', 'C3-N-CSUP2', EdgeType::Door, true, true, 'Enter Central Supply Room 2', 'Exit Central Supply Room 2', $f3),
            $this->e('C3-N-HALL-SE', 'C3-N-NURSERY', EdgeType::Door, true, true, 'Enter Nursery', 'Exit Nursery into corridor', $f3),
            $this->e('C3-N-HALL-SE', 'C3-N-HEALTH', EdgeType::Door, true, true, 'Enter Health Center (Student Clinic)', 'Exit Health Center into corridor', $f3),
            $this->e('C3-N-HALL-SE', 'C3-N-CHEM', EdgeType::Door, true, true, 'Enter Chemical Storage', 'Exit Chemical Storage into corridor', $f3),
        ];

        // Floor 4: Fourth Floor level edges
        $f4Edges = [
            $this->e('C4-N-ELEV', 'C4-N-LOBBY', EdgeType::Door, true, true, 'Exit 4F Elevator into lobby', 'Enter 4F Elevator', $f4),
            $this->e('C4-N-LOBBY', 'C4-N-STAIRS1', EdgeType::Hallway, true, true, 'Walk south to 4F Stairway 1', 'Walk north to 4F Elevator lobby', $f4),
            $this->e('C4-N-LOBBY', 'C4-N-WC', EdgeType::Door, true, true, 'Walk north to 4th Floor Northwest Restrooms', 'Exit 4th Floor Restrooms to Elevator lobby', $f4),
            $this->e('C4-N-LOBBY', 'C4-N-ASAT', EdgeType::Door, true, true, 'Enter Asian Seed Academy of Technology Office', 'Exit ASAT Office into Elevator lobby', $f4),
            $this->e('C4-N-LOBBY', 'C4-N-STORAGE', EdgeType::Door, true, true, 'Enter 4F Storage room', 'Exit 4F Storage room', $f4),
            $this->e('C4-N-LOBBY', 'C4-N-402', EdgeType::Door, true, true, 'Walk north to Room 402', 'Exit Room 402 toward Elevator lobby', $f4),
            $this->e('C4-N-LOBBY', 'C4-N-PSYCHLAB', EdgeType::Door, true, true, 'Enter Psych Laboratory', 'Exit Psych Laboratory into lobby', $f4),
            $this->e('C4-N-LOBBY', 'C4-N-404', EdgeType::Door, true, true, 'Enter Room 404 (west door)', 'Exit Room 404 to Elevator lobby', $f4),
            $this->e('C4-N-404', 'C4-N-LOUNGE', EdgeType::Door, true, true, "Walk east from Room 404 / corridor into 4F Students' Lounge", 'Walk west toward 4F Elevator lobby', $f4),
            $this->e('C4-N-LOUNGE', 'C4-N-406', EdgeType::Door, true, true, 'Enter Room 406', "Exit Room 406 into Students' Lounge", $f4),
            $this->e('C4-N-LOUNGE', 'C4-N-407', EdgeType::Door, true, true, 'Enter Room 407', "Exit Room 407 into Students' Lounge", $f4),
            $this->e('C4-N-LOUNGE', 'C4-N-408', EdgeType::Door, true, true, 'Enter Room 408', "Exit Room 408 into Students' Lounge", $f4),
            $this->e('C4-N-LOBBY', 'C4-N-HALL-S', EdgeType::Hallway, true, true, 'Walk south past Stairway 1 to 4F south corridor', 'Walk north to 4F Elevator lobby', $f4),
            $this->e('C4-N-HALL-S', 'C4-N-LOUNGE', EdgeType::Hallway, true, true, "Walk east along 4F south corridor into Students' Lounge", 'Walk west into 4F south corridor', $f4),
            $this->e('C4-N-HALL-S', 'C4-N-405', EdgeType::Door, true, true, 'Enter Room 405', 'Exit Room 405', $f4),
            $this->e('C4-N-HALL-S', 'C4-N-FACULTY', EdgeType::Door, true, true, 'Enter 4F Faculty Office', 'Exit 4F Faculty Office', $f4),
            $this->e('C4-N-HALL-S', 'C4-N-NURSDEAN', EdgeType::Door, true, true, "Enter Nursing Dean's Office", "Exit Nursing Dean's Office", $f4),
        ];

        // Floor 5: Fifth Floor level edges
        $f5Edges = [
            $this->e('C5-N-ELEV', 'C5-N-LOBBY', EdgeType::Door, true, true, 'Exit 5F Elevator into lobby', 'Enter 5F Elevator', $f5),
            $this->e('C5-N-LOBBY', 'C5-N-STAIRS1', EdgeType::Hallway, true, true, 'Walk south to 5F Stairway 1', 'Walk north to 5F Elevator lobby', $f5),
            $this->e('C5-N-LOBBY', 'C5-N-HALL-NW', EdgeType::Hallway, true, true, 'Walk northwest into 5F north vestibule', 'Walk south to 5F Elevator lobby', $f5),
            $this->e('C5-N-HALL-NW', 'C5-N-WC', EdgeType::Door, true, true, 'Enter 5th Floor Northwest Restrooms', 'Exit 5th Floor Restrooms', $f5),
            $this->e('C5-N-HALL-NW', 'C5-N-WELLNESS', EdgeType::Door, true, true, 'Enter Mental Wellness Hub', 'Exit Mental Wellness Hub', $f5),
            $this->e('C5-N-LOBBY', 'C5-N-MEDITATE', EdgeType::Door, true, true, 'Enter Inter-Faith Meditation Room', 'Exit Inter-Faith Meditation Room', $f5),
            $this->e('C5-N-HALL-NW', 'C5-N-501', EdgeType::Door, true, true, 'Walk north to Room 501', 'Exit Room 501 toward northwest vestibule', $f5),
            $this->e('C5-N-HALL-NW', 'C5-N-502', EdgeType::Door, true, true, 'Walk east to Room 502', 'Exit Room 502 toward northwest vestibule', $f5),
            $this->e('C5-N-LOBBY', 'C5-N-LOUNGE', EdgeType::Door, true, true, "Walk east into 5F Students' Lounge", 'Walk west to 5F Elevator lobby', $f5),
            $this->e('C5-N-LOUNGE', 'C5-N-502', EdgeType::Door, true, true, 'Enter Room 502 from Students Lounge', "Exit Room 502 into Students' Lounge", $f5),
            $this->e('C5-N-LOUNGE', 'C5-N-503', EdgeType::Door, true, true, 'Enter Room 503', "Exit Room 503 into Students' Lounge", $f5),
            $this->e('C5-N-LOUNGE', 'C5-N-COR-E', EdgeType::Hallway, true, true, 'Walk east across Students Lounge to 5F east corridor', 'Walk west into Students Lounge', $f5),
            $this->e('C5-N-COR-E', 'C5-N-504', EdgeType::Door, true, true, 'Enter Room 504', 'Exit Room 504 into east corridor', $f5),
            $this->e('C5-N-COR-E', 'C5-N-505', EdgeType::Door, true, true, 'Enter Room 505', 'Exit Room 505 into east corridor', $f5),
            $this->e('C5-N-COR-E', 'C5-N-506', EdgeType::Door, true, true, 'Enter Room 506', 'Exit Room 506 into east corridor', $f5),
            $this->e('C5-N-LOUNGE', 'C5-N-PSYCHFAC', EdgeType::Door, true, true, 'Enter Psychology Faculty Room', "Exit Psychology Faculty Room to Students' Lounge", $f5),
            $this->e('C5-N-PSYCHFAC', 'C5-N-PSYCHDEAN', EdgeType::Door, true, true, 'Enter Office of the Dean, Psychology', 'Exit Office of the Dean into Psychology Faculty Room', $f5),
            $this->e('C5-N-PSYCHFAC', 'C5-N-QUAL', EdgeType::Door, true, true, 'Enter Quality Accreditation Room', 'Exit Quality Accreditation Room into Psychology Faculty Room', $f5),
            $this->e('C5-N-LOUNGE', 'C5-N-ACCRED', EdgeType::Door, true, true, 'Enter Accreditation Room', "Exit Accreditation Room to Students' Lounge", $f5),
            $this->e('C5-N-LOUNGE', 'C5-N-SPED', EdgeType::Door, true, true, 'Enter SPED Laboratory', "Exit SPED Laboratory to Students' Lounge", $f5),
        ];

        // Vertical Main Elevator edges (verified wheelchair-accessible across all 6 floors)
        $elevatorEdges = [
            $this->e('CLG-N-ELEV', 'C1-N-ELEV', EdgeType::Elevator, true, true, 'Take Elevator up to College First Floor', 'Take Elevator down to College Lower Ground', self::SOURCE_TAG_BUILDING),
            $this->e('C1-N-ELEV', 'C2-N-ELEV', EdgeType::Elevator, true, true, 'Take Elevator up to College Second Floor', 'Take Elevator down to College First Floor', self::SOURCE_TAG_BUILDING),
            $this->e('C2-N-ELEV', 'C3-N-ELEV', EdgeType::Elevator, true, true, 'Take Elevator up to College Third Floor', 'Take Elevator down to College Second Floor', self::SOURCE_TAG_BUILDING),
            $this->e('C3-N-ELEV', 'C4-N-ELEV', EdgeType::Elevator, true, true, 'Take Elevator up to College Fourth Floor', 'Take Elevator down to College Third Floor', self::SOURCE_TAG_BUILDING),
            $this->e('C4-N-ELEV', 'C5-N-ELEV', EdgeType::Elevator, true, true, 'Take Elevator up to College Fifth Floor', 'Take Elevator down to College Fourth Floor', self::SOURCE_TAG_BUILDING),
        ];

        // Vertical Stair edges (NEVER accessible: is_accessible = false, is_verified_accessible = false)
        $stairEdges = [
            $this->e('CLG-N-STAIRS1', 'C1-N-STAIRS1', EdgeType::Stairs, false, false, 'Climb Stairway 1 up to First Floor', 'Walk down Stairway 1 to Lower Ground', self::SOURCE_TAG_BUILDING),
            $this->e('C1-N-STAIRS1', 'C2-N-STAIRS1', EdgeType::Stairs, false, false, 'Climb Stairway 1 up to Second Floor', 'Walk down Stairway 1 to First Floor', self::SOURCE_TAG_BUILDING),
            $this->e('C2-N-STAIRS1', 'C3-N-STAIRS1', EdgeType::Stairs, false, false, 'Climb Stairway 1 up to Third Floor', 'Walk down Stairway 1 to Second Floor', self::SOURCE_TAG_BUILDING),
            $this->e('C3-N-STAIRS1', 'C4-N-STAIRS1', EdgeType::Stairs, false, false, 'Climb Stairway 1 up to Fourth Floor', 'Walk down Stairway 1 to Third Floor', self::SOURCE_TAG_BUILDING),
            $this->e('C4-N-STAIRS1', 'C5-N-STAIRS1', EdgeType::Stairs, false, false, 'Climb Stairway 1 up to Fifth Floor', 'Walk down Stairway 1 to Fourth Floor', self::SOURCE_TAG_BUILDING),
            $this->e('CLG-N-STAIRS3', 'C1-N-STAIRS6', EdgeType::Stairs, false, false, 'Climb northeast basement stairs up to First Floor', 'Walk down ENTRY/EXIT TO BASEMENT stairs to Lower Ground', '[SRC: LAYOUT/COLLEGELOWEGROUNDFLOOR.png, COLLEGEGroundFloor.png]'),
        ];

        return array_merge($lgEdges, $f1Edges, $f2Edges, $f3Edges, $f4Edges, $f5Edges, $elevatorEdges, $stairEdges);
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
                'name' => 'Main Elevator',
                'connector_type' => ConnectorType::Elevator,
                'is_accessible' => true,
                'is_verified_accessible' => true,
                'source_reference' => self::SOURCE_TAG_BUILDING,
                'stops' => [
                    ['floor' => 0, 'node_key' => 'CLG-N-ELEV', 'up' => true, 'down' => false],
                    ['floor' => 1, 'node_key' => 'C1-N-ELEV', 'up' => true, 'down' => true],
                    ['floor' => 2, 'node_key' => 'C2-N-ELEV', 'up' => true, 'down' => true],
                    ['floor' => 3, 'node_key' => 'C3-N-ELEV', 'up' => true, 'down' => true],
                    ['floor' => 4, 'node_key' => 'C4-N-ELEV', 'up' => true, 'down' => true],
                    ['floor' => 5, 'node_key' => 'C5-N-ELEV', 'up' => false, 'down' => true],
                ],
            ],
            [
                'name' => 'Stairway 1 (West / Elevator Lobby)',
                'connector_type' => ConnectorType::Stairs,
                'is_accessible' => false,
                'is_verified_accessible' => false,
                'source_reference' => self::SOURCE_TAG_BUILDING,
                'stops' => [
                    ['floor' => 0, 'node_key' => 'CLG-N-STAIRS1', 'up' => true, 'down' => false],
                    ['floor' => 1, 'node_key' => 'C1-N-STAIRS1', 'up' => true, 'down' => true],
                    ['floor' => 2, 'node_key' => 'C2-N-STAIRS1', 'up' => true, 'down' => true],
                    ['floor' => 3, 'node_key' => 'C3-N-STAIRS1', 'up' => true, 'down' => true],
                    ['floor' => 4, 'node_key' => 'C4-N-STAIRS1', 'up' => true, 'down' => true],
                    ['floor' => 5, 'node_key' => 'C5-N-STAIRS1', 'up' => false, 'down' => true],
                ],
            ],
            [
                'name' => 'Stairway 3 / Basement Steps (Northeast)',
                'connector_type' => ConnectorType::Stairs,
                'is_accessible' => false,
                'is_verified_accessible' => false,
                'source_reference' => '[SRC: LAYOUT/COLLEGELOWEGROUNDFLOOR.png, COLLEGEGroundFloor.png]',
                'stops' => [
                    ['floor' => 0, 'node_key' => 'CLG-N-STAIRS3', 'up' => true, 'down' => false],
                    ['floor' => 1, 'node_key' => 'C1-N-STAIRS6', 'up' => false, 'down' => true],
                ],
            ],
        ];
    }
}

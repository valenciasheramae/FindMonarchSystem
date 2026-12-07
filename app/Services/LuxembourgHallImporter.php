<?php

namespace App\Services;

use App\Enums\EdgeType;
use App\Enums\MapVersionStatus;
use App\Enums\NodeType;
use App\Models\Building;
use App\Models\Floor;
use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\Room;
use App\Models\User;
use App\Support\DomainGuards;
use App\Support\DraftMapGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Imports verified Phase 3 Luxembourg Hall data and draft graph coordinates (CP-015) into a draft MapVersion.
 */
final class LuxembourgHallImporter
{
    private const SOURCE_TAG_BUILDING = '[SRC: LAYOUT/LUXEMBOURGHALL.png]';

    private const ESTIMATED_METERS_PER_PIXEL = 0.04;

    private const ESTIMATED_STAGE_STEP_METERS = 2.00;

    /**
     * Import Luxembourg Hall into either a specified draft version or a newly created draft MapVersion.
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

            $existingLux = Building::query()
                ->where('map_version_id', $version->id)
                ->where('code', 'LUX')
                ->first();

            if ($existingLux) {
                if (! $replace) {
                    throw new RuntimeException(
                        "Building LUX already exists in MapVersion #{$version->id}. Re-run with --replace or omit --map-version to create a new draft.",
                    );
                }

                $luxNodeIds = NavNode::query()
                    ->where('building_id', $existingLux->id)
                    ->pluck('id');
                if ($luxNodeIds->isNotEmpty()) {
                    Kiosk::query()->whereIn('assigned_node_id', $luxNodeIds)->delete();
                }
                $existingLux->delete();
            }

            $building = DraftMapGuard::run(fn () => Building::query()->create([
                'map_version_id' => $version->id,
                'code' => 'LUX',
                'name' => 'Luxembourg Hall',
                'has_indoor_plans' => true,
                'source_reference' => self::SOURCE_TAG_BUILDING,
                'is_verified' => false,
            ]));

            [$widthPx, $heightPx] = $this->resolvePrivateImageSize('LUXEMBOURGHALL.png');
            $floor = DraftMapGuard::run(fn () => Floor::query()->create([
                'map_version_id' => $version->id,
                'building_id' => $building->id,
                'display_name' => 'LUXEMBOURG HALL',
                'level_order' => 1,
                'image_disk' => 'campus_maps',
                'image_path' => 'LUXEMBOURGHALL.png',
                'image_width_px' => $widthPx,
                'image_height_px' => $heightPx,
                'is_not_to_scale' => true,
                'scale_verified' => false,
                'scale_note' => 'NOT TO SCALE (ESTIMATED)',
                'source_reference' => '[SRC: LAYOUT/LUXEMBOURGHALL.png, LUXEMBOURG HALL]',
                'is_verified' => false,
            ]));

            /** @var array<string, NavNode> $nodesByKey */
            $nodesByKey = [];
            foreach ($this->nodeDefinitions() as $nodeDef) {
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
                $from = $nodesByKey[$edgeDef['from']];
                $to = $nodesByKey[$edgeDef['to']];
                $isStairs = $edgeDef['edge_type'] === EdgeType::Stairs;

                DomainGuards::assertAccessibilityFlags(
                    $edgeDef['is_accessible'],
                    $edgeDef['is_verified_accessible'],
                    $isStairs,
                    "Luxembourg Hall edge {$edgeDef['from']} -> {$edgeDef['to']}",
                );

                $distance = $isStairs
                    ? self::ESTIMATED_STAGE_STEP_METERS
                    : $this->estimatePlanDistance($from, $to);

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
                    'is_closed' => $edgeDef['is_closed'],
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

            return [
                'map_version_id' => $version->id,
                'version_number' => $version->version_number,
                'label' => $version->label,
                'building_id' => $building->id,
                'floors' => 1,
                'rooms' => $roomsCount,
                'rooms_with_node' => $roomsWithNode,
                'rooms_without_node' => $roomsWithoutNode,
                'nav_nodes' => count($nodesByKey),
                'nav_edges' => $edgeCount,
                'floor_connectors' => 0,
                'floor_connector_stops' => 0,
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
            'label' => 'Luxembourg Hall Verified Draft (CP-015)',
            'status' => MapVersionStatus::Draft,
            'notes' => 'Phase 5 Luxembourg Hall data imported under D-2 (coordinates require editor confirmation before publishing).',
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
            throw new RuntimeException("Required Luxembourg Hall floor plan PNG '{$relativePath}' is missing from campus_maps disk.");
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
     * Single-floor Luxembourg Hall rooms: 2 public areas + 5 staff-only unlabeled corner rooms = 7 rooms (0 restrooms).
     *
     * @return list<array{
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
        $src = 'LAYOUT/LUXEMBOURGHALL.png';

        return [
            $this->r(
                'HALL AREA',
                null,
                531.35,
                'auditorium',
                false,
                ['Lux Hall', 'Luxembourg Hall', 'Main Hall', 'Auditorium'],
                'LUX-N-HALL-C',
                [[357, 171], [428, 171], [428, 238], [547, 238], [547, 171], [633, 171], [633, 536], [368, 536], [368, 504], [357, 504]],
                "[SRC: {$src}, HALL AREA 531.35 sqm]",
            ),
            $this->r(
                'STAGE AREA',
                null,
                null,
                'facility',
                false,
                ['Lux Hall Stage', 'Stage'],
                'LUX-N-STAGE',
                [[428, 123], [547, 123], [547, 238], [428, 238]],
                "[SRC: {$src}, STAGE AREA]",
            ),
            $this->r(
                'Corner Room (Southwest)',
                null,
                null,
                'utility',
                true,
                [],
                'LUX-N-SW-BOOTH',
                [[357, 504], [368, 504], [368, 536], [357, 536]],
                "[SRC: {$src}, SW corner 1.100 m x 2.400 m booth]",
            ),
            $this->r(
                'Corner Room (Northwest Outer)',
                null,
                null,
                'utility',
                true,
                [],
                null,
                [[357, 123], [386, 123], [386, 155], [357, 155]],
                "[SRC: {$src}, NW 2.200 m corner bay]",
            ),
            $this->r(
                'Corner Room (Northwest Inner)',
                null,
                null,
                'utility',
                true,
                [],
                null,
                [[386, 123], [420, 123], [420, 155], [386, 155]],
                "[SRC: {$src}, NW 0.800 m / 2.350 m backstage corner bay]",
            ),
            $this->r(
                'Corner Room (Northeast Inner)',
                null,
                null,
                'utility',
                true,
                [],
                null,
                [[572, 135], [598, 135], [598, 155], [572, 155]],
                "[SRC: {$src}, NE 0.970 m backstage corner bay]",
            ),
            $this->r(
                'Corner Room (Northeast Outer)',
                null,
                null,
                'utility',
                true,
                [],
                null,
                [[598, 123], [633, 123], [633, 155], [598, 155]],
                "[SRC: {$src}, NE 2.700 m corner bay]",
            ),
        ];
    }

    /**
     * @param list<array{0: float, 1: float}> $polygon
     */
    private function r(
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
     * @return list<array{key: string, node_type: NodeType, label: string, x: float, y: float, source_reference: string}>
     */
    private function nodeDefinitions(): array
    {
        $src = self::SOURCE_TAG_BUILDING;

        return [
            $this->n('LUX-N-MAIN-ENT', NodeType::BuildingEntrance, 'Luxembourg Hall South Main Entrance', 496, 536, $src),
            $this->n('LUX-N-HALL-S', NodeType::Hallway, 'Luxembourg Hall South Foyer', 496, 485, $src),
            $this->n('LUX-N-HALL-SW', NodeType::Hallway, 'Luxembourg Hall Southwest Aisle', 392, 518, $src),
            $this->n('LUX-N-SW-BOOTH', NodeType::RoomEntry, 'Corner Room (Southwest) Entry', 363, 520, $src),
            $this->n('LUX-N-HALL-SE', NodeType::Hallway, 'Luxembourg Hall Southeast Aisle', 605, 515, $src),
            $this->n('LUX-N-EXIT-SE', NodeType::Door, 'Luxembourg Hall Southeast Emergency Exit', 633, 528, $src),
            $this->n('LUX-N-HALL-C', NodeType::RoomEntry, 'HALL AREA Center', 496, 390, $src),
            $this->n('LUX-N-HALL-N', NodeType::Hallway, 'Luxembourg Hall Stage Apron', 487, 265, $src),
            $this->n('LUX-N-STAGE-STEPS', NodeType::Stairs, 'Stage Area Front Steps', 487, 244, $src),
            $this->n('LUX-N-STAGE', NodeType::RoomEntry, 'STAGE AREA Center', 487, 195, $src),
            $this->n('LUX-N-HALL-NW', NodeType::Hallway, 'Luxembourg Hall Northwest Side Aisle', 392, 185, $src),
            $this->n('LUX-N-STAGE-W', NodeType::Stairs, 'West Side Stage Stairs', 414, 163, $src),
            $this->n('LUX-N-HALL-NE', NodeType::Hallway, 'Luxembourg Hall Northeast Side Aisle', 590, 185, $src),
            $this->n('LUX-N-STAGE-E', NodeType::Stairs, 'East Side Stage Stairs', 566, 163, $src),
        ];
    }

    private function n(
        string $key,
        NodeType $type,
        string $label,
        float $x,
        float $y,
        string $sourceReference,
    ): array {
        return [
            'key' => $key,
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
        $src = self::SOURCE_TAG_BUILDING;

        return [
            // Level floor & doorways (9 open + 1 closed emergency exit = 10 verified-accessible edges)
            $this->e('LUX-N-MAIN-ENT', 'LUX-N-HALL-S', EdgeType::Door, true, true, false, 'Enter Luxembourg Hall via step-free 9.650 m south Main Entrance', 'Exit Luxembourg Hall via south Main Entrance', $src),
            $this->e('LUX-N-HALL-S', 'LUX-N-HALL-SW', EdgeType::Hallway, true, true, false, 'Walk west toward Southwest corner aisle', 'Walk east to south foyer', $src),
            $this->e('LUX-N-HALL-SW', 'LUX-N-SW-BOOTH', EdgeType::Door, true, true, false, 'Enter Southwest Corner Room (staff only)', 'Exit Southwest Corner Room into Hall Area', $src),
            $this->e('LUX-N-HALL-S', 'LUX-N-HALL-SE', EdgeType::Hallway, true, true, false, 'Walk east toward Southeast corner aisle', 'Walk west to south foyer', $src),
            $this->e('LUX-N-HALL-SE', 'LUX-N-EXIT-SE', EdgeType::Door, true, true, true, 'Exit via Southeast Emergency Exit (emergency use only)', 'Re-enter Hall Area from Southeast Emergency Exit', $src),
            $this->e('LUX-N-HALL-S', 'LUX-N-HALL-C', EdgeType::Hallway, true, true, false, 'Walk north into main Hall Area', 'Walk south toward Main Entrance foyer', $src),
            $this->e('LUX-N-HALL-C', 'LUX-N-HALL-N', EdgeType::Hallway, true, true, false, 'Walk north toward front of Stage Area', 'Walk south back into central Hall Area', $src),
            $this->e('LUX-N-HALL-N', 'LUX-N-STAGE-STEPS', EdgeType::Hallway, true, true, false, 'Approach base of Stage Area front center steps', 'Step back from front center stage steps onto Hall floor', $src),
            $this->e('LUX-N-HALL-N', 'LUX-N-HALL-NW', EdgeType::Hallway, true, true, false, 'Walk northwest along left aisle toward West stage wing', 'Walk back to front center stage apron', $src),
            $this->e('LUX-N-HALL-N', 'LUX-N-HALL-NE', EdgeType::Hallway, true, true, false, 'Walk northeast along right aisle toward East stage wing', 'Walk back to front center stage apron', $src),

            // Front center steps onto Stage Area (open for walking, non-accessible for wheelchairs)
            $this->e('LUX-N-STAGE-STEPS', 'LUX-N-STAGE', EdgeType::Stairs, false, false, false, 'Climb Stage Area front center steps onto Stage Area', 'Walk down Stage Area front center steps to Hall floor', $src),

            // West & East side stage stairs (closed for public routing; performer / backstage use only)
            $this->e('LUX-N-HALL-NW', 'LUX-N-STAGE-W', EdgeType::Stairs, false, false, true, 'Climb West backstage side stairs toward Stage (performer/staff only)', 'Walk down West backstage side stairs to Hall aisle', $src),
            $this->e('LUX-N-STAGE-W', 'LUX-N-STAGE', EdgeType::Hallway, false, false, true, 'Step onto Stage Area from West backstage wing (performer/staff only)', 'Exit Stage Area onto West backstage stairs', $src),
            $this->e('LUX-N-HALL-NE', 'LUX-N-STAGE-E', EdgeType::Stairs, false, false, true, 'Climb East backstage side stairs toward Stage (performer/staff only)', 'Walk down East backstage side stairs to Hall aisle', $src),
            $this->e('LUX-N-STAGE-E', 'LUX-N-STAGE', EdgeType::Hallway, false, false, true, 'Step onto Stage Area from East backstage wing (performer/staff only)', 'Exit Stage Area onto East backstage stairs', $src),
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
}

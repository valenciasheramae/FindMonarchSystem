<?php

namespace App\Services;

use App\Enums\EdgeType;
use App\Enums\NodeType;
use App\Models\Floor;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\Room;
use App\Support\DraftMapGuard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Links clean public floor-plan drawings with calibrated viewport transforms and snaps misaligned Draft graph geometry.
 */
final class FloorAlignmentService
{
    private const DEFAULT_METERS_PER_PX = 0.04;

    private const MAX_CORRIDOR_SEARCH_RADIUS_PX = 108;

    /**
     * Align clean public floor-plan images and/or graph geometry inside an editable Draft MapVersion.
     *
     * @return array{
     *     map_version_id: int,
     *     dry_run: bool,
     *     public_images_linked: int,
     *     rooms_recentered: int,
     *     nodes_shifted: int,
     *     hallway_nodes_shifted: int,
     *     doorway_nodes_shifted: int,
     *     edges_updated: int,
     *     floors_processed: int,
     *     per_floor: list<array<string, mixed>>
     * }
     */
    public function alignDraftVersion(
        MapVersion $version,
        ?string $manifestPath = null,
        bool $applyPublicImages = true,
        bool $applyGeometry = true,
        bool $dryRun = false,
    ): array {
        DraftMapGuard::assertEditableVersion($version);

        $manifest = $this->loadManifest($manifestPath);

        $execute = function () use ($version, $manifest, $applyPublicImages, $applyGeometry, $dryRun): array {
            $floors = Floor::query()
                ->where('map_version_id', $version->id)
                ->orderBy('building_id')
                ->orderBy('level_order')
                ->orderBy('id')
                ->get();

            $nodes = NavNode::query()
                ->where('map_version_id', $version->id)
                ->orderBy('id')
                ->get()
                ->keyBy('id');

            $edges = NavEdge::query()
                ->where('map_version_id', $version->id)
                ->orderBy('id')
                ->get();

            $rooms = Room::query()
                ->where('map_version_id', $version->id)
                ->orderBy('id')
                ->get();

            $nodesByFloor = $nodes->where('is_outdoor', false)->groupBy('floor_id');
            $roomsByFloor = $rooms->groupBy('floor_id');
            $roomsByPrimaryNode = $rooms->whereNotNull('primary_node_id')->groupBy('primary_node_id');
            $edgesByNode = $this->indexEdgesByNode($edges);

            $stats = [
                'map_version_id' => (int) $version->id,
                'dry_run' => $dryRun,
                'public_images_linked' => 0,
                'rooms_recentered' => 0,
                'nodes_shifted' => 0,
                'hallway_nodes_shifted' => 0,
                'doorway_nodes_shifted' => 0,
                'edges_updated' => 0,
                'floors_processed' => $floors->count(),
                'per_floor' => [],
            ];

            /** @var array<int, array{0: float, 1: float}> $finalCoords */
            $finalCoords = [];
            /** @var array<int, bool> $movedNodeIds */
            $movedNodeIds = [];

            foreach ($floors as $floor) {
                $entry = $floor->image_path ? ($manifest[$floor->image_path] ?? null) : null;
                $floorReport = [
                    'floor_id' => (int) $floor->id,
                    'display_name' => $floor->display_name,
                    'image_path' => $floor->image_path,
                    'public_image_path' => $floor->public_image_path,
                    'overlap_score' => is_array($entry) ? ($entry['overlap_score'] ?? null) : null,
                    'rooms_recentered' => 0,
                    'hallway_nodes_shifted' => 0,
                    'doorway_nodes_shifted' => 0,
                    'other_nodes_shifted' => 0,
                    'edges_updated' => 0,
                ];

                if ($applyPublicImages && is_array($entry) && $this->linkPublicImage($floor, $entry, $dryRun)) {
                    $stats['public_images_linked']++;
                    $floorReport['public_image_path'] = $entry['clean_file'];
                }

                if ($applyGeometry) {
                    /** @var Collection<int, Room> $floorRooms */
                    $floorRooms = $roomsByFloor->get($floor->id, collect());
                    /** @var Collection<int, NavNode> $floorNodes */
                    $floorNodes = $nodesByFloor->get($floor->id, collect());

                    $roomPolys = $this->collectRoomPolygons($floorRooms);
                    $wallGrid = is_array($entry) ? $this->decodeWallGrid($entry['wall_grid'] ?? null) : null;
                    $bounds = $this->resolveFloorBounds($floor, $entry);

                    // 1. Re-center Room label/hotspot anchors inside polygons
                    foreach ($floorRooms as $room) {
                        if ($this->recenterRoomHotspot($room, $dryRun)) {
                            $stats['rooms_recentered']++;
                            $floorReport['rooms_recentered']++;
                        }
                    }

                    // Initialize working coordinates for all nodes on this floor
                    $workingCoords = [];
                    foreach ($floorNodes as $node) {
                        $workingCoords[(int) $node->id] = [(float) $node->x, (float) $node->y];
                    }

                    // 2. Align non-doorway nodes (two passes stabilize connected corridor straightening)
                    for ($pass = 0; $pass < 2; $pass++) {
                        foreach ($floorNodes as $node) {
                            if ($node->node_type === NodeType::RoomEntry) {
                                continue;
                            }

                            $nid = (int) $node->id;
                            [$curX, $curY] = $workingCoords[$nid];
                            $neighborCoords = $this->sameFloorNeighborCoords(
                                $nid,
                                $edgesByNode,
                                $nodes,
                                $workingCoords,
                                (int) $floor->id,
                            );

                            $target = $this->findAlignedCorridorCoordinate(
                                $node->node_type,
                                $curX,
                                $curY,
                                $roomPolys,
                                $wallGrid,
                                $bounds,
                                $neighborCoords,
                                $pass === 0,
                            );

                            if ($target !== null) {
                                $workingCoords[$nid] = $target;
                            }
                        }
                    }

                    // Persist shifted non-doorway nodes
                    foreach ($floorNodes as $node) {
                        if ($node->node_type === NodeType::RoomEntry) {
                            continue;
                        }
                        $nid = (int) $node->id;
                        [$nx, $ny] = $workingCoords[$nid];
                        if (hypot($nx - (float) $node->x, $ny - (float) $node->y) >= 2.5) {
                            $movedNodeIds[$nid] = true;
                            $finalCoords[$nid] = [round($nx, 2), round($ny, 2)];
                            $stats['nodes_shifted']++;
                            if ($node->node_type === NodeType::Hallway) {
                                $stats['hallway_nodes_shifted']++;
                                $floorReport['hallway_nodes_shifted']++;
                            } else {
                                $floorReport['other_nodes_shifted']++;
                            }
                            if (! $dryRun) {
                                $node->x = round($nx, 2);
                                $node->y = round($ny, 2);
                                $node->is_verified = false;
                                $node->save();
                            }
                        }
                    }

                    // 3. Snap RoomEntry doorway nodes onto room polygon boundaries facing their corridor neighbors
                    foreach ($floorNodes as $node) {
                        if ($node->node_type !== NodeType::RoomEntry) {
                            continue;
                        }
                        $nid = (int) $node->id;
                        $linkedRoom = $this->resolveRoomForDoorway(
                            $node,
                            $roomsByPrimaryNode->get($nid, collect()),
                            $roomPolys,
                        );
                        if (! $linkedRoom || ($linkedRoom['is_open_hall'] ?? false) || count($linkedRoom['pts']) < 3) {
                            continue;
                        }

                        $neighborCoords = $this->sameFloorNeighborCoords(
                            $nid,
                            $edgesByNode,
                            $nodes,
                            $workingCoords,
                            (int) $floor->id,
                            true,
                        );

                        $target = $this->findAlignedDoorwayCoordinate(
                            (float) $node->x,
                            (float) $node->y,
                            $linkedRoom['pts'],
                            $neighborCoords,
                            $bounds,
                        );

                        if ($target !== null && hypot($target[0] - (float) $node->x, $target[1] - (float) $node->y) >= 2.5) {
                            $nx = round($target[0], 2);
                            $ny = round($target[1], 2);
                            $workingCoords[$nid] = [$nx, $ny];
                            $finalCoords[$nid] = [$nx, $ny];
                            $movedNodeIds[$nid] = true;
                            $stats['nodes_shifted']++;
                            $stats['doorway_nodes_shifted']++;
                            $floorReport['doorway_nodes_shifted']++;

                            if (! $dryRun) {
                                $node->x = $nx;
                                $node->y = $ny;
                                $node->is_verified = false;
                                $node->save();
                            }
                        }
                    }
                }

                $stats['per_floor'][] = $floorReport;
            }

            // 4. Flag all edges attached to shifted nodes as unverified and update unverified horizontal distances
            if ($applyGeometry && $movedNodeIds !== []) {
                $floorById = $floors->keyBy('id');
                $perFloorIndex = [];
                foreach ($stats['per_floor'] as $idx => $rep) {
                    $perFloorIndex[(int) $rep['floor_id']] = $idx;
                }

                foreach ($edges as $edge) {
                    $fromId = (int) $edge->from_node_id;
                    $toId = (int) $edge->to_node_id;
                    if (! isset($movedNodeIds[$fromId]) && ! isset($movedNodeIds[$toId])) {
                        continue;
                    }

                    /** @var NavNode|null $fromNode */
                    $fromNode = $nodes->get($fromId);
                    /** @var NavNode|null $toNode */
                    $toNode = $nodes->get($toId);
                    if (! $fromNode || ! $toNode) {
                        continue;
                    }

                    [$fx, $fy] = $finalCoords[$fromId] ?? [(float) $fromNode->x, (float) $fromNode->y];
                    [$tx, $ty] = $finalCoords[$toId] ?? [(float) $toNode->x, (float) $toNode->y];

                    $newDistance = (float) $edge->distance;
                    if (
                        ! $edge->distance_is_verified
                        && $edge->edge_type !== EdgeType::Stairs
                        && $fromNode->floor_id !== null
                        && (int) $fromNode->floor_id === (int) $toNode->floor_id
                    ) {
                        $floorModel = $floorById->get((int) $fromNode->floor_id);
                        $metersPerPx = ($floorModel && $floorModel->scale_meters_per_px > 0)
                            ? (float) $floorModel->scale_meters_per_px
                            : self::DEFAULT_METERS_PER_PX;
                        $newDistance = max(0.5, round(hypot($tx - $fx, $ty - $fy) * $metersPerPx, 2));
                    }

                    $stats['edges_updated']++;
                    if ($fromNode->floor_id !== null && isset($perFloorIndex[(int) $fromNode->floor_id])) {
                        $stats['per_floor'][$perFloorIndex[(int) $fromNode->floor_id]]['edges_updated']++;
                    }

                    if (! $dryRun) {
                        $edge->distance = $newDistance;
                        $edge->is_verified = false;
                        $edge->save();
                    }
                }
            }

            return $stats;
        };

        return $dryRun ? $execute() : DB::transaction($execute);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadManifest(?string $manifestPath): array
    {
        $resolved = $manifestPath
            ?? Storage::disk('campus_maps')->path('alignment-cache/floor_alignment_manifest.json');

        if (! is_file($resolved)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($resolved), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function linkPublicImage(Floor $floor, array $entry, bool $dryRun): bool
    {
        $cleanFile = $entry['clean_file'] ?? null;
        if (! is_string($cleanFile) || trim($cleanFile) === '') {
            return false;
        }

        $disk = 'campus_maps';
        if (! Storage::disk($disk)->exists($cleanFile)) {
            return false;
        }

        $vt = is_array($entry['viewport_transform'] ?? null) ? $entry['viewport_transform'] : null;
        if (! $vt || ! isset($vt['scale_x'], $vt['scale_y'], $vt['offset_x'], $vt['offset_y'])) {
            return false;
        }

        $floor->public_image_disk = $disk;
        $floor->public_image_path = $cleanFile;
        $floor->public_image_width_px = (int) ($entry['clean_width_px'] ?? 0) ?: null;
        $floor->public_image_height_px = (int) ($entry['clean_height_px'] ?? 0) ?: null;
        $floor->public_viewport_transform_json = [
            'scale_x' => (float) $vt['scale_x'],
            'scale_y' => (float) $vt['scale_y'],
            'offset_x' => (float) $vt['offset_x'],
            'offset_y' => (float) $vt['offset_y'],
        ];

        $changed = $floor->isDirty([
            'public_image_disk',
            'public_image_path',
            'public_image_width_px',
            'public_image_height_px',
            'public_viewport_transform_json',
        ]);

        if ($changed && ! $dryRun) {
            $floor->save();
        }

        return $changed || (bool) $floor->public_image_path;
    }

    /**
     * @param  Collection<int, NavEdge>  $edges
     * @return array<int, list<int>>
     */
    private function indexEdgesByNode(Collection $edges): array
    {
        $map = [];
        foreach ($edges as $edge) {
            $u = (int) $edge->from_node_id;
            $v = (int) $edge->to_node_id;
            $map[$u][] = $v;
            $map[$v][] = $u;
        }

        return $map;
    }

    /**
     * @param  Collection<int, Room>  $floorRooms
     * @return list<array{room_id: int, is_open_hall: bool, pts: list<array{0: float, 1: float}>}>
     */
    private function collectRoomPolygons(Collection $floorRooms): array
    {
        $polys = [];
        foreach ($floorRooms as $room) {
            $raw = $room->hotspot_polygon_json;
            if (! is_array($raw) || count($raw) < 3) {
                continue;
            }
            $pts = [];
            foreach ($raw as $pt) {
                if (is_array($pt) && count($pt) >= 2) {
                    $pts[] = [(float) $pt[0], (float) $pt[1]];
                }
            }
            if (count($pts) >= 3) {
                $polys[] = [
                    'room_id' => (int) $room->id,
                    'is_open_hall' => $this->isOpenPlanRoom($room, $pts),
                    'pts' => $pts,
                ];
            }
        }

        return $polys;
    }

    /**
     * Identify open-plan halls, libraries, auditoriums, and large lounges that paths may traverse naturally.
     *
     * @param  list<array{0: float, 1: float}>  $pts
     */
    private function isOpenPlanRoom(Room $room, array $pts): bool
    {
        $xs = array_column($pts, 0);
        $ys = array_column($pts, 1);
        $bboxArea = (max($xs) - min($xs)) * (max($ys) - min($ys));
        $haystack = strtolower(trim(($room->name ?? '').' '.($room->category ?? '')));

        if (preg_match('/\b(library|hall area|auditorium|stage area|lobby|atrium|canteen|gym|chapel|storage area)\b/', $haystack) === 1) {
            return true;
        }

        return str_contains($haystack, 'lounge') && $bboxArea >= 12000.0;
    }

    /**
     * @param  array<string, mixed>|null  $wallGridConfig
     * @return array{step_px: int, grid_w: int, grid_h: int, bytes: string}|null
     */
    private function decodeWallGrid(?array $wallGridConfig): ?array
    {
        if (! is_array($wallGridConfig) || empty($wallGridConfig['clearance_base64'])) {
            return null;
        }

        $bytes = base64_decode((string) $wallGridConfig['clearance_base64'], true);
        $gw = (int) ($wallGridConfig['grid_w'] ?? 0);
        $gh = (int) ($wallGridConfig['grid_h'] ?? 0);
        $step = max(1, (int) ($wallGridConfig['step_px'] ?? 2));

        if ($bytes === false || $gw <= 0 || $gh <= 0 || strlen($bytes) < ($gw * $gh)) {
            return null;
        }

        return [
            'step_px' => $step,
            'grid_w' => $gw,
            'grid_h' => $gh,
            'bytes' => $bytes,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $entry
     * @return array{max_x: int, max_y: int}
     */
    private function resolveFloorBounds(Floor $floor, ?array $entry): array
    {
        $width = (int) ($floor->image_width_px ?: 1000);
        $height = (int) ($floor->image_height_px ?: 700);
        $cropRight = is_array($entry) && isset($entry['crop_right_x'])
            ? (int) $entry['crop_right_x']
            : $width;

        return [
            'max_x' => max(80, min($width - 6, $cropRight - 6)),
            'max_y' => max(80, $height - 6),
        ];
    }

    private function recenterRoomHotspot(Room $room, bool $dryRun): bool
    {
        $raw = $room->hotspot_polygon_json;
        if (! is_array($raw) || count($raw) < 3) {
            return false;
        }

        $pts = [];
        foreach ($raw as $pt) {
            if (is_array($pt) && count($pt) >= 2) {
                $pts[] = [(float) $pt[0], (float) $pt[1]];
            }
        }
        if (count($pts) < 3) {
            return false;
        }

        [$cx, $cy] = $this->computeInteriorCentroid($pts);
        $curX = (float) ($room->hotspot_x ?? 0);
        $curY = (float) ($room->hotspot_y ?? 0);

        $curInside = $this->pointInPolygon($curX, $curY, $pts);
        $distMoved = hypot($cx - $curX, $cy - $curY);

        if ($curInside && $distMoved <= 4.0) {
            return false;
        }

        if (! $dryRun) {
            $room->hotspot_x = round($cx, 2);
            $room->hotspot_y = round($cy, 2);
            $room->is_verified = false;
            $room->save();
        }

        return true;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $pts
     * @return array{0: float, 1: float}
     */
    private function computeInteriorCentroid(array $pts): array
    {
        $n = count($pts);
        $signedArea = 0.0;
        $cx = 0.0;
        $cy = 0.0;

        for ($i = 0; $i < $n; $i++) {
            [$x0, $y0] = $pts[$i];
            [$x1, $y1] = $pts[($i + 1) % $n];
            $cross = ($x0 * $y1) - ($x1 * $y0);
            $signedArea += $cross;
            $cx += ($x0 + $x1) * $cross;
            $cy += ($y0 + $y1) * $cross;
        }

        if (abs($signedArea) > 1e-3) {
            $cx /= (3.0 * $signedArea);
            $cy /= (3.0 * $signedArea);
            if ($this->pointInPolygon($cx, $cy, $pts) && $this->distanceToPolygonBoundary($cx, $cy, $pts) >= 4.0) {
                return [$cx, $cy];
            }
        }

        // Concave or sliver polygon fallback: pick interior sample farthest from walls
        $xs = array_column($pts, 0);
        $ys = array_column($pts, 1);
        $minX = min($xs);
        $maxX = max($xs);
        $minY = min($ys);
        $maxY = max($ys);

        $bestPt = [($minX + $maxX) / 2.0, ($minY + $maxY) / 2.0];
        $bestClear = -1.0;

        for ($gy = 1; $gy <= 7; $gy++) {
            $py = $minY + ($maxY - $minY) * ($gy / 8.0);
            for ($gx = 1; $gx <= 7; $gx++) {
                $px = $minX + ($maxX - $minX) * ($gx / 8.0);
                if (! $this->pointInPolygon($px, $py, $pts)) {
                    continue;
                }
                $d = $this->distanceToPolygonBoundary($px, $py, $pts);
                if ($d > $bestClear) {
                    $bestClear = $d;
                    $bestPt = [$px, $py];
                }
            }
        }

        return $bestPt;
    }

    /**
     * @param  array<int, list<int>>  $edgesByNode
     * @param  Collection<int, NavNode>  $nodes
     * @param  array<int, array{0: float, 1: float}>  $workingCoords
     * @return list<array{0: float, 1: float}>
     */
    private function sameFloorNeighborCoords(
        int $nodeId,
        array $edgesByNode,
        Collection $nodes,
        array $workingCoords,
        int $floorId,
        bool $preferNonRoomEntry = false,
    ): array {
        $preferred = [];
        $fallback = [];
        foreach ($edgesByNode[$nodeId] ?? [] as $nid) {
            /** @var NavNode|null $neighbor */
            $neighbor = $nodes->get($nid);
            if (! $neighbor || (int) $neighbor->floor_id !== $floorId) {
                continue;
            }
            $pt = $workingCoords[$nid] ?? [(float) $neighbor->x, (float) $neighbor->y];
            $fallback[] = $pt;
            if (! $preferNonRoomEntry || $neighbor->node_type !== NodeType::RoomEntry) {
                $preferred[] = $pt;
            }
        }

        return ($preferNonRoomEntry && $preferred !== []) ? $preferred : $fallback;
    }

    /**
     * @param  list<array{room_id: int, is_open_hall: bool, pts: list<array{0: float, 1: float}>}>  $roomPolys
     * @param  array{step_px: int, grid_w: int, grid_h: int, bytes: string}|null  $wallGrid
     * @param  array{max_x: int, max_y: int}  $bounds
     * @param  list<array{0: float, 1: float}>  $neighborCoords
     * @return array{0: float, 1: float}|null
     */
    private function findAlignedCorridorCoordinate(
        NodeType $nodeType,
        float $curX,
        float $curY,
        array $roomPolys,
        ?array $wallGrid,
        array $bounds,
        array $neighborCoords,
        bool $isPrimaryPass,
    ): ?array {
        $closedPolys = array_values(array_filter(
            $roomPolys,
            static fn (array $poly): bool => ! ($poly['is_open_hall'] ?? false),
        ));

        $inClosedRoom = $this->isPointInsideAnyRoom($curX, $curY, $closedPolys, 2.5);
        $isHallway = $nodeType === NodeType::Hallway;
        $curClearance = $this->wallClearance($wallGrid, $curX, $curY);

        // Narrow corridors can be ~10-14px wide; only nudge locally when dead ON solid wall ink (clearance == 0)
        $onWallInk = $isHallway && $wallGrid !== null && $curClearance < 1.0 && $isPrimaryPass;

        if (! $inClosedRoom && ! $onWallInk) {
            return null;
        }

        $maxRadius = $inClosedRoom ? 54 : 8;
        $baseCrossings = $this->countNeighborRoomCrossings($curX, $curY, $neighborCoords, $closedPolys);

        $bestPt = null;
        $bestScore = INF;
        $bestClearance = -1.0;
        $bestCrossings = PHP_INT_MAX;

        for ($r = 2; $r <= $maxRadius; $r += ($r <= 24 ? 2 : 4)) {
            $steps = max(8, (int) round(2 * M_PI * $r / ($r <= 16 ? 2.5 : 4.5)));
            for ($s = 0; $s < $steps; $s++) {
                $angle = (2.0 * M_PI * $s) / $steps;
                $cx = $curX + cos($angle) * $r;
                $cy = $curY + sin($angle) * $r;

                if ($cx < 6 || $cx > $bounds['max_x'] || $cy < 6 || $cy > $bounds['max_y']) {
                    continue;
                }

                if ($this->isPointInsideAnyRoom($cx, $cy, $closedPolys, 2.5)) {
                    continue;
                }

                $clr = $this->wallClearance($wallGrid, $cx, $cy);
                if ($isHallway && $wallGrid !== null && $clr < 3.2) {
                    continue;
                }

                $crossings = $this->countNeighborRoomCrossings($cx, $cy, $neighborCoords, $closedPolys);
                if (! $inClosedRoom && $crossings > $baseCrossings) {
                    continue;
                }

                $neighborSpanPenalty = 0.0;
                foreach ($neighborCoords as [$nx, $ny]) {
                    $neighborSpanPenalty += hypot($cx - $nx, $cy - $ny) * 0.12;
                }

                $score = $r * 1.0
                    - ($isHallway ? min(16.0, $clr) * 1.5 : 0.0)
                    + ($crossings * 260.0)
                    + $neighborSpanPenalty;

                if ($score < $bestScore) {
                    $bestScore = $score;
                    $bestPt = [$cx, $cy];
                    $bestClearance = $clr;
                    $bestCrossings = $crossings;
                }
            }

            if ($inClosedRoom && $bestPt !== null && $r >= 16 && $bestClearance >= 5.0 && $bestCrossings === 0) {
                break;
            }
        }

        if ($bestPt === null) {
            return null;
        }

        if (! $inClosedRoom && $bestClearance < max(4.5, $curClearance + 2.5)) {
            return null;
        }

        return $bestPt;
    }

    /**
     * @param  Collection<int, Room>  $primaryRooms
     * @param  list<array{room_id: int, pts: list<array{0: float, 1: float}>}>  $roomPolys
     * @return array{room_id: int, pts: list<array{0: float, 1: float}>}|null
     */
    private function resolveRoomForDoorway(NavNode $node, Collection $primaryRooms, array $roomPolys): ?array
    {
        $roomIds = $primaryRooms
            ->where('floor_id', $node->floor_id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($roomPolys as $poly) {
            if (in_array($poly['room_id'], $roomIds, true)) {
                return $poly;
            }
        }

        $closest = null;
        $closestDist = 38.0;
        foreach ($roomPolys as $poly) {
            $d = $this->pointInPolygon((float) $node->x, (float) $node->y, $poly['pts'])
                ? 0.0
                : $this->distanceToPolygonBoundary((float) $node->x, (float) $node->y, $poly['pts']);
            if ($d < $closestDist) {
                $closestDist = $d;
                $closest = $poly;
            }
        }

        return $closest;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $pts
     * @param  list<array{0: float, 1: float}>  $neighborCoords
     * @param  array{max_x: int, max_y: int}  $bounds
     * @return array{0: float, 1: float}|null
     */
    private function findAlignedDoorwayCoordinate(
        float $curX,
        float $curY,
        array $pts,
        array $neighborCoords,
        array $bounds,
    ): ?array {
        $inside = $this->pointInPolygon($curX, $curY, $pts);
        $distToEdge = $this->distanceToPolygonBoundary($curX, $curY, $pts);

        // Preserve accurate doorways already sitting neatly along the room wall
        if (! $inside && $distToEdge <= 15.0) {
            return null;
        }
        if ($inside && $distToEdge <= 5.5) {
            return null;
        }

        $refX = $curX;
        $refY = $curY;
        if ($neighborCoords !== []) {
            $refX = array_sum(array_column($neighborCoords, 0)) / count($neighborCoords);
            $refY = array_sum(array_column($neighborCoords, 1)) / count($neighborCoords);
        }

        $n = count($pts);
        $bestProj = null;
        $bestCost = INF;

        for ($i = 0; $i < $n; $i++) {
            [$ax, $ay] = $pts[$i];
            [$bx, $by] = $pts[($i + 1) % $n];

            // Sample candidates along each polygon wall segment (12 steps) for cleanest doorway placement facing neighbor
            for ($k = 0; $k <= 12; $k++) {
                $t = $k / 12.0;
                $px = $ax + ($bx - $ax) * $t;
                $py = $ay + ($by - $ay) * $t;

                $cost = hypot($px - $curX, $py - $curY) * 0.85 + hypot($px - $refX, $py - $refY) * 0.15;
                if ($cost < $bestCost) {
                    $bestCost = $cost;
                    $bestProj = [$px, $py];
                }
            }
        }

        if ($bestProj === null) {
            return null;
        }

        // Nudge 2px toward connected hallway neighbor so doorway sits on exterior threshold
        $dx = $refX - $bestProj[0];
        $dy = $refY - $bestProj[1];
        $len = hypot($dx, $dy);
        if ($len > 1e-3) {
            $nudgedX = $bestProj[0] + ($dx / $len) * 2.0;
            $nudgedY = $bestProj[1] + ($dy / $len) * 2.0;
            if (! $this->pointInPolygon($nudgedX, $nudgedY, $pts)) {
                $bestProj = [
                    max(6.0, min((float) $bounds['max_x'], $nudgedX)),
                    max(6.0, min((float) $bounds['max_y'], $nudgedY)),
                ];
            }
        }

        return $bestProj;
    }

    /**
     * @param  array{step_px: int, grid_w: int, grid_h: int, bytes: string}|null  $wallGrid
     */
    private function wallClearance(?array $wallGrid, float $x, float $y): float
    {
        if ($wallGrid === null) {
            return 20.0;
        }

        $gx = max(0, min($wallGrid['grid_w'] - 1, (int) round($x / $wallGrid['step_px'])));
        $gy = max(0, min($wallGrid['grid_h'] - 1, (int) round($y / $wallGrid['step_px'])));

        return (float) ord($wallGrid['bytes'][($gy * $wallGrid['grid_w']) + $gx]);
    }

    /**
     * @param  list<array{room_id: int, pts: list<array{0: float, 1: float}>}>  $roomPolys
     */
    private function isPointInsideAnyRoom(float $x, float $y, array $roomPolys, float $margin = 0.0): bool
    {
        foreach ($roomPolys as $poly) {
            if ($this->pointInPolygon($x, $y, $poly['pts'])) {
                return true;
            }
            if ($margin > 0.0 && $this->distanceToPolygonBoundary($x, $y, $poly['pts']) < $margin) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $neighborCoords
     * @param  list<array{room_id: int, pts: list<array{0: float, 1: float}>}>  $roomPolys
     */
    private function countNeighborRoomCrossings(float $x, float $y, array $neighborCoords, array $roomPolys): int
    {
        $crossings = 0;
        foreach ($neighborCoords as [$nx, $ny]) {
            for ($k = 1; $k <= 5; $k++) {
                $t = $k / 6.0;
                $sx = $x + ($nx - $x) * $t;
                $sy = $y + ($ny - $y) * $t;
                foreach ($roomPolys as $poly) {
                    if ($this->pointInPolygon($sx, $sy, $poly['pts'])) {
                        $crossings++;
                        break;
                    }
                }
            }
        }

        return $crossings;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $pts
     */
    private function pointInPolygon(float $x, float $y, array $pts): bool
    {
        $inside = false;
        $n = count($pts);
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            [$xi, $yi] = $pts[$i];
            [$xj, $yj] = $pts[$j];

            if (($yi > $y) !== ($yj > $y)) {
                $intersectX = ($xj - $xi) * ($y - $yi) / (($yj - $yi) ?: 1e-9) + $xi;
                if ($x < $intersectX) {
                    $inside = ! $inside;
                }
            }
        }

        return $inside;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $pts
     */
    private function distanceToPolygonBoundary(float $px, float $py, array $pts): float
    {
        $minDist = INF;
        $n = count($pts);
        for ($i = 0; $i < $n; $i++) {
            [$ax, $ay] = $pts[$i];
            [$bx, $by] = $pts[($i + 1) % $n];
            $d = $this->pointToSegmentDistance($px, $py, $ax, $ay, $bx, $by);
            if ($d < $minDist) {
                $minDist = $d;
            }
        }

        return $minDist;
    }

    private function pointToSegmentDistance(
        float $px,
        float $py,
        float $ax,
        float $ay,
        float $bx,
        float $by,
    ): float {
        $abx = $bx - $ax;
        $aby = $by - $ay;
        $abLenSq = ($abx * $abx) + ($aby * $aby);

        if ($abLenSq <= 1e-6) {
            return hypot($px - $ax, $py - $ay);
        }

        $t = max(0.0, min(1.0, (($px - $ax) * $abx + ($py - $ay) * $aby) / $abLenSq));

        return hypot($px - ($ax + $t * $abx), $py - ($ay + $t * $aby));
    }
}

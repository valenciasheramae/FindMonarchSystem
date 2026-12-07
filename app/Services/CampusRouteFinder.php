<?php

namespace App\Services;

use App\Enums\EdgeType;
use App\Models\Building;
use App\Models\Floor;
use App\Models\FloorConnector;
use App\Models\FloorConnectorStop;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\Room;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use SplPriorityQueue;

/**
 * Multi-floor & cross-building Dijkstra shortest-path router with honest diagnostics,
 * typed/merged step generation, connector collapsing, and nearest-first multi-stop suggestions.
 */
final class CampusRouteFinder
{
    private const STAIRS_WEIGHT_PENALTY = 8.0;

    private const ELEVATOR_WEIGHT_PENALTY = 3.0;

    private const DIAGNOSTIC_PENALTY = 10000.0;

    /**
     * Compute a full multi-stop step-by-step route inside the given MapVersion.
     *
     * @param list<int> $destinationRoomIds
     * @return array<string, mixed>
     */
    public function findMultiStopRoute(
        MapVersion $version,
        int $originNodeId,
        array $destinationRoomIds,
        string $routeMode = 'standard',
        ?string $sessionToken = null,
        bool $isPreview = false,
        bool $omitUnverifiedDistances = false,
    ): array {
        if (! in_array($routeMode, ['standard', 'accessible'], true)) {
            throw new InvalidArgumentException("Invalid route_mode '{$routeMode}'.");
        }

        if ($destinationRoomIds === []) {
            throw new InvalidArgumentException('Select at least one destination room or landmark.');
        }

        $buildings = Building::query()
            ->where('map_version_id', $version->id)
            ->get()
            ->keyBy('id');

        $floors = Floor::query()
            ->where('map_version_id', $version->id)
            ->get()
            ->keyBy('id');

        $nodes = NavNode::query()
            ->where('map_version_id', $version->id)
            ->get()
            ->keyBy('id');

        $edges = NavEdge::query()
            ->where('map_version_id', $version->id)
            ->get();

        $connectors = FloorConnector::query()
            ->where('map_version_id', $version->id)
            ->with('stops')
            ->get();

        $allPublicRooms = Room::query()
            ->where('map_version_id', $version->id)
            ->where('staff_only', false)
            ->get()
            ->keyBy('id');

        $originNode = $nodes->get($originNodeId);
        if (! $originNode) {
            throw new InvalidArgumentException("Starting location node #{$originNodeId} does not belong to MapVersion #{$version->id}.");
        }

        /** @var list<Room> $targetRooms */
        $targetRooms = [];
        foreach ($destinationRoomIds as $roomId) {
            $room = Room::query()
                ->where('map_version_id', $version->id)
                ->find($roomId);

            if (! $room || $room->staff_only) {
                throw new InvalidArgumentException("Destination #{$roomId} is unavailable for public navigation.");
            }

            if ($room->primary_node_id === null || ! $nodes->has($room->primary_node_id)) {
                $bldgName = $buildings->get($room->building_id)?->name ?? 'Campus';
                $floorTitle = $room->floor_id ? ($floors->get($room->floor_id)?->display_name ?? '') : 'Campus Outdoors';

                return [
                    'route_found' => false,
                    'error_code' => 'NO_ROUTE',
                    'route_mode' => $routeMode,
                    'map_version_id' => (int) $version->id,
                    'version_number' => (int) $version->version_number,
                    'version_label' => $version->label,
                    'error_reason' => "NO ROUTE: No doorway routing node is recorded on the plan for {$room->name} ({$bldgName} — {$floorTitle}).",
                    'accessible_alternative_hint' => false,
                    'blocking_links' => [],
                ];
            }

            $targetRooms[] = $room;
        }

        $nodeConnectorIndex = $this->buildConnectorNodeIndex($connectors);
        $activeAdj = $this->buildAdjacency($edges, $floors, $nodeConnectorIndex, $routeMode);

        $currentStartId = (int) $originNode->id;
        /** @var list<array{leg_index: int, target_room: Room, hops: list<array<string, mixed>>, leg_weight: float}> $allLegs */
        $allLegs = [];
        $totalWeight = 0.0;
        $pathNodeIds = [(int) $originNode->id];

        foreach (array_values($targetRooms) as $legIdx => $targetRoom) {
            $targetNodeId = (int) $targetRoom->primary_node_id;
            $result = $this->shortestPath($activeAdj, $nodes, $currentStartId, $targetNodeId);

            if ($result === null) {
                return $this->diagnoseFailure(
                    version: $version,
                    routeMode: $routeMode,
                    originId: $currentStartId,
                    targetRoom: $targetRoom,
                    edges: $edges,
                    nodes: $nodes,
                    floors: $floors,
                    buildings: $buildings,
                    nodeConnectorIndex: $nodeConnectorIndex,
                );
            }

            foreach ($result['hops'] as $hop) {
                $pathNodeIds[] = (int) $hop['to']->id;
            }

            $totalWeight += $result['total_weight'];
            $allLegs[] = [
                'leg_index' => $legIdx,
                'target_room' => $targetRoom,
                'hops' => $result['hops'],
                'leg_weight' => $result['total_weight'],
            ];
            $currentStartId = $targetNodeId;
        }

        $assetSuffix = $this->buildAssetQueryString($sessionToken, $isPreview, (int) $version->id);

        /** @var list<array<string, mixed>> $steps */
        $steps = [];
        $stepIndex = 0;

        $originCanvas = $this->describeCanvasForNode($originNode, $version, $buildings, $floors, $assetSuffix);
        $originPlace = $originCanvas['is_outdoor']
            ? $originCanvas['floor_name']
            : "{$originCanvas['building_name']} — {$originCanvas['floor_name']}";
        $originLabel = $originNode->label ?: 'Starting Point';

        $steps[] = [
            'step_index' => $stepIndex++,
            'leg_index' => 0,
            'step_type' => 'START',
            'edge_id' => null,
            'edge_ids' => [],
            'from_node_id' => (int) $originNode->id,
            'to_node_id' => (int) $originNode->id,
            'node_ids' => [(int) $originNode->id],
            'edge_type' => 'start',
            'is_accessible' => true,
            'is_verified_accessible' => true,
            'distance' => 0.0,
            'distance_is_verified' => true,
            'distance_status' => 'VERIFIED',
            'shown_distance' => 0.0,
            'display_distance' => '0.0 m (VERIFIED)',
            'instruction' => "Start at {$originLabel} ({$originPlace}).",
            'from_floor_name' => $originCanvas['floor_name'],
            'to_floor_name' => $originCanvas['floor_name'],
            'connector_id' => null,
            'connector_name' => null,
            'is_connector_transition' => false,
            'highlight_room_id' => null,
            ...$originCanvas,
        ];

        $totalMeters = 0.0;
        $totalVerifiedMeters = 0.0;
        $anyEstimated = false;

        foreach ($allLegs as $leg) {
            $legIdx = $leg['leg_index'];
            /** @var Room $targetRoom */
            $targetRoom = $leg['target_room'];
            $hops = $leg['hops'];

            $groups = $this->groupLegHops($hops);

            foreach ($groups as $group) {
                $materialized = $this->materializeStepGroup(
                    group: $group,
                    stepIndex: $stepIndex++,
                    legIndex: $legIdx,
                    version: $version,
                    buildings: $buildings,
                    floors: $floors,
                    assetSuffix: $assetSuffix,
                    omitUnverifiedDistances: $omitUnverifiedDistances,
                );

                $totalMeters += (float) $materialized['distance'];
                if ($materialized['distance_is_verified']) {
                    $totalVerifiedMeters += (float) $materialized['distance'];
                } else {
                    $anyEstimated = true;
                }

                $steps[] = $materialized;
            }

            /** @var NavNode $destNode */
            $destNode = $nodes->get((int) $targetRoom->primary_node_id);
            $destCanvas = $this->describeCanvasForNode($destNode, $version, $buildings, $floors, $assetSuffix);
            $destRoomLabel = $targetRoom->room_number
                ? "{$targetRoom->name} ({$targetRoom->room_number})"
                : $targetRoom->name;
            $destPlace = $destCanvas['is_outdoor']
                ? $destCanvas['floor_name']
                : "{$destCanvas['building_name']} — {$destCanvas['floor_name']}";

            $steps[] = [
                'step_index' => $stepIndex++,
                'leg_index' => $legIdx,
                'step_type' => 'ARRIVE',
                'edge_id' => null,
                'edge_ids' => [],
                'from_node_id' => (int) $destNode->id,
                'to_node_id' => (int) $destNode->id,
                'node_ids' => [(int) $destNode->id],
                'edge_type' => 'arrive',
                'is_accessible' => true,
                'is_verified_accessible' => true,
                'distance' => 0.0,
                'distance_is_verified' => true,
                'distance_status' => 'VERIFIED',
                'shown_distance' => 0.0,
                'display_distance' => '0.0 m (VERIFIED)',
                'instruction' => "Arrive at {$destRoomLabel} ({$destPlace}).",
                'from_floor_name' => $destCanvas['floor_name'],
                'to_floor_name' => $destCanvas['floor_name'],
                'connector_id' => null,
                'connector_name' => null,
                'is_connector_transition' => false,
                'highlight_room_id' => (int) $targetRoom->id,
                ...$destCanvas,
            ];
        }

        $roundedTotal = round($totalMeters, 2);
        $roundedVerified = round($totalVerifiedMeters, 2);
        $totalStatus = $this->resolveDistanceStatus(! $anyEstimated, $omitUnverifiedDistances);

        $segments = $this->buildCanvasSegments(
            $steps,
            $allPublicRooms,
            $nodes,
            $edges,
            $floors,
            $buildings,
            $version,
            $targetRooms,
        );

        $multiDestination = $this->buildMultiDestinationSummary(
            originNodeId: (int) $originNode->id,
            targetRooms: $targetRooms,
            userTotalMeters: $roundedTotal,
            userTotalWeight: round($totalWeight, 2),
            userDistanceStatus: $totalStatus,
            activeAdj: $activeAdj,
            nodes: $nodes,
            omitUnverifiedDistances: $omitUnverifiedDistances,
            anyEstimatedUserOrder: $anyEstimated,
        );

        return [
            'route_found' => true,
            'map_version_id' => (int) $version->id,
            'version_number' => (int) $version->version_number,
            'version_label' => $version->label,
            'route_mode' => $routeMode,
            'origin' => [
                'id' => (int) $originNode->id,
                'label' => $originLabel,
                'building_code' => $originCanvas['building_code'],
                'building_name' => $originCanvas['building_name'],
                'floor_id' => $originNode->floor_id !== null ? (int) $originNode->floor_id : null,
                'floor_name' => $originCanvas['floor_name'],
                'is_outdoor' => (bool) $originNode->is_outdoor,
            ],
            'destinations' => array_map(function (Room $room) use ($buildings, $floors): array {
                $bldg = $buildings->get($room->building_id);
                $floor = $room->floor_id ? $floors->get($room->floor_id) : null;

                return [
                    'id' => (int) $room->id,
                    'name' => $room->name,
                    'room_number' => $room->room_number,
                    'category' => $room->category,
                    'building_code' => $bldg?->code ?? '',
                    'building_name' => $bldg?->name ?? 'Campus',
                    'floor_id' => $room->floor_id !== null ? (int) $room->floor_id : null,
                    'floor_name' => $floor?->display_name ?? 'Campus Outdoors',
                    'primary_node_id' => (int) $room->primary_node_id,
                ];
            }, $targetRooms),
            'path_node_ids' => $pathNodeIds,
            'total_weight' => round($totalWeight, 2),
            'total_estimated_meters' => $roundedTotal,
            'total_verified_meters' => $roundedVerified,
            'all_distances_estimated' => $anyEstimated,
            'all_distances_verified' => ! $anyEstimated,
            'distance_status' => $totalStatus,
            'display_total_distance' => $this->formatDistanceDisplay($roundedTotal, $totalStatus),
            'multi_destination' => $multiDestination,
            'step_count' => count($steps),
            'steps' => $steps,
            'segments' => $segments,
        ];
    }

    /**
     * @param Collection<int, FloorConnector> $connectors
     * @return array<int, list<array{connector: FloorConnector, stop: FloorConnectorStop}>>
     */
    private function buildConnectorNodeIndex(Collection $connectors): array
    {
        $index = [];
        foreach ($connectors as $connector) {
            foreach ($connector->stops as $stop) {
                $index[(int) $stop->nav_node_id][] = [
                    'connector' => $connector,
                    'stop' => $stop,
                ];
            }
        }

        return $index;
    }

    /**
     * Resolve shared FloorConnector and validate stop direction (can_go_up / can_go_down) if endpoints share a connector.
     *
     * @param Collection<int, Floor> $floors
     * @param array<int, list<array{connector: FloorConnector, stop: FloorConnectorStop}>> $nodeConnectorIndex
     * @return array{allowed: bool, connector_id: ?int, connector_name: ?string}
     */
    private function checkConnectorDirection(
        int $fromNodeId,
        int $toNodeId,
        Collection $floors,
        array $nodeConnectorIndex,
    ): array {
        $fromEntries = $nodeConnectorIndex[$fromNodeId] ?? [];
        $toEntries = $nodeConnectorIndex[$toNodeId] ?? [];

        if ($fromEntries === [] || $toEntries === []) {
            return ['allowed' => true, 'connector_id' => null, 'connector_name' => null];
        }

        $matchedConnector = null;
        $anyAllowed = false;

        foreach ($fromEntries as $fe) {
            foreach ($toEntries as $te) {
                if ((int) $fe['connector']->id !== (int) $te['connector']->id) {
                    continue;
                }

                $matchedConnector = $fe['connector'];
                $fromLevel = $floors->get($fe['stop']->floor_id)?->level_order;
                $toLevel = $floors->get($te['stop']->floor_id)?->level_order;

                if ($fromLevel === null || $toLevel === null || $fromLevel === $toLevel) {
                    $anyAllowed = true;
                    break 2;
                }

                $dirOk = $toLevel > $fromLevel
                    ? (bool) $fe['stop']->can_go_up
                    : (bool) $fe['stop']->can_go_down;

                if ($dirOk) {
                    $anyAllowed = true;
                    break 2;
                }
            }
        }

        if ($matchedConnector === null) {
            return ['allowed' => true, 'connector_id' => null, 'connector_name' => null];
        }

        return [
            'allowed' => $anyAllowed,
            'connector_id' => (int) $matchedConnector->id,
            'connector_name' => $matchedConnector->name,
        ];
    }

    /**
     * Build directed weighted adjacency list according to routing/diagnostic policy.
     *
     * @param Collection<int, NavEdge> $edges
     * @param Collection<int, Floor> $floors
     * @param array<int, list<array{connector: FloorConnector, stop: FloorConnectorStop}>> $nodeConnectorIndex
     * @return array<int, list<array<string, mixed>>>
     */
    private function buildAdjacency(
        Collection $edges,
        Collection $floors,
        array $nodeConnectorIndex,
        string $policy,
    ): array {
        $adj = [];

        foreach ($edges as $edge) {
            $penalty = 0.0;
            $blockingReason = null;

            if ($edge->is_closed) {
                if ($policy !== 'diag_with_closed') {
                    continue;
                }
                $penalty += self::DIAGNOSTIC_PENALTY;
                $blockingReason = 'closed';
            }

            $isStairs = $edge->edge_type === EdgeType::Stairs;
            $isUnverifiedAcc = ! $edge->is_accessible || ! $edge->is_verified_accessible;

            if ($policy === 'accessible') {
                if ($isStairs || $isUnverifiedAcc) {
                    continue;
                }
            } elseif ($policy === 'diag_unverified_acc') {
                if ($isStairs) {
                    continue;
                }
                if ($isUnverifiedAcc) {
                    $penalty += self::DIAGNOSTIC_PENALTY;
                    $blockingReason = 'unverified_accessible';
                }
            } elseif ($policy === 'diag_with_stairs') {
                if ($isStairs) {
                    $penalty += self::DIAGNOSTIC_PENALTY;
                    $blockingReason = 'stairs_not_accessible';
                } elseif ($isUnverifiedAcc) {
                    $penalty += self::DIAGNOSTIC_PENALTY;
                    $blockingReason = 'unverified_accessible';
                }
            }

            $baseWeight = max(0.01, (float) $edge->distance);
            if ($isStairs) {
                $baseWeight += self::STAIRS_WEIGHT_PENALTY;
            } elseif ($edge->edge_type === EdgeType::Elevator) {
                $baseWeight += self::ELEVATOR_WEIGHT_PENALTY;
            }

            $fromId = (int) $edge->from_node_id;
            $toId = (int) $edge->to_node_id;

            $fwdConn = $this->checkConnectorDirection($fromId, $toId, $floors, $nodeConnectorIndex);
            if ($fwdConn['allowed']) {
                $adj[$fromId][] = [
                    'to_id' => $toId,
                    'weight' => $baseWeight + $penalty,
                    'edge' => $edge,
                    'reverse' => false,
                    'connector_id' => $fwdConn['connector_id'],
                    'connector_name' => $fwdConn['connector_name'],
                    'blocking_reason' => $blockingReason,
                ];
            }

            if (! $edge->one_way) {
                $revConn = $this->checkConnectorDirection($toId, $fromId, $floors, $nodeConnectorIndex);
                if ($revConn['allowed']) {
                    $adj[$toId][] = [
                        'to_id' => $fromId,
                        'weight' => $baseWeight + $penalty,
                        'edge' => $edge,
                        'reverse' => true,
                        'connector_id' => $revConn['connector_id'],
                        'connector_name' => $revConn['connector_name'],
                        'blocking_reason' => $blockingReason,
                    ];
                }
            }
        }

        return $adj;
    }

    /**
     * @param array<int, list<array<string, mixed>>> $adj
     * @param Collection<int, NavNode> $nodes
     * @return array{hops: list<array<string, mixed>>, total_weight: float}|null
     */
    private function shortestPath(array $adj, Collection $nodes, int $startId, int $goalId): ?array
    {
        if ($startId === $goalId) {
            return ['hops' => [], 'total_weight' => 0.0];
        }

        $dist = [$startId => 0.0];
        /** @var array<int, array<string, mixed>> $prev */
        $prev = [];

        $pq = new SplPriorityQueue;
        $pq->setExtractFlags(SplPriorityQueue::EXTR_BOTH);
        $pq->insert($startId, 0.0);

        while (! $pq->isEmpty()) {
            $top = $pq->extract();
            $u = (int) $top['data'];
            $d = -(float) $top['priority'];

            if ($d > ($dist[$u] ?? INF) + 1e-9) {
                continue;
            }

            if ($u === $goalId) {
                break;
            }

            foreach ($adj[$u] ?? [] as $neighbor) {
                $v = $neighbor['to_id'];
                $alt = $dist[$u] + $neighbor['weight'];
                if ($alt + 1e-9 < ($dist[$v] ?? INF)) {
                    $dist[$v] = $alt;
                    $prev[$v] = [
                        'prev_id' => $u,
                        'edge' => $neighbor['edge'],
                        'reverse' => $neighbor['reverse'],
                        'connector_id' => $neighbor['connector_id'],
                        'connector_name' => $neighbor['connector_name'],
                        'blocking_reason' => $neighbor['blocking_reason'],
                    ];
                    $pq->insert($v, -$alt);
                }
            }
        }

        if (! isset($prev[$goalId])) {
            return null;
        }

        $path = [];
        $cur = $goalId;
        while ($cur !== $startId) {
            $step = $prev[$cur];
            $path[] = [
                'edge' => $step['edge'],
                'from' => $nodes->get($step['prev_id']),
                'to' => $nodes->get($cur),
                'reverse' => $step['reverse'],
                'connector_id' => $step['connector_id'],
                'connector_name' => $step['connector_name'],
                'blocking_reason' => $step['blocking_reason'],
            ];
            $cur = $step['prev_id'];
        }

        return [
            'hops' => array_reverse($path),
            'total_weight' => round((float) $dist[$goalId], 4),
        ];
    }

    /**
     * Identify exact unverified-accessible, stairs-only, or closed links responsible when routing fails.
     *
     * @param Collection<int, NavEdge> $edges
     * @param Collection<int, NavNode> $nodes
     * @param Collection<int, Floor> $floors
     * @param Collection<int, Building> $buildings
     * @param array<int, list<array{connector: FloorConnector, stop: FloorConnectorStop}>> $nodeConnectorIndex
     * @return array<string, mixed>
     */
    private function diagnoseFailure(
        MapVersion $version,
        string $routeMode,
        int $originId,
        Room $targetRoom,
        Collection $edges,
        Collection $nodes,
        Collection $floors,
        Collection $buildings,
        array $nodeConnectorIndex,
    ): array {
        $targetNodeId = (int) $targetRoom->primary_node_id;
        $bldgName = $buildings->get($targetRoom->building_id)?->name ?? 'Campus';
        $floorTitle = $targetRoom->floor_id ? ($floors->get($targetRoom->floor_id)?->display_name ?? '') : 'Campus Outdoors';

        $blockingLinks = [];
        $errorCode = 'NO_ROUTE';
        $accessibleHint = false;

        if ($routeMode === 'accessible') {
            $stepFreeDiag = $this->shortestPath(
                $this->buildAdjacency($edges, $floors, $nodeConnectorIndex, 'diag_unverified_acc'),
                $nodes,
                $originId,
                $targetNodeId,
            );

            if ($stepFreeDiag !== null) {
                $errorCode = 'NO_VERIFIED_ACCESSIBLE_ROUTE';
                $accessibleHint = true;
                $blockingLinks = $this->extractBlockingLinks($stepFreeDiag['hops']);
            } else {
                $withStairsDiag = $this->shortestPath(
                    $this->buildAdjacency($edges, $floors, $nodeConnectorIndex, 'diag_with_stairs'),
                    $nodes,
                    $originId,
                    $targetNodeId,
                );

                if ($withStairsDiag !== null) {
                    $errorCode = 'NO_VERIFIED_ACCESSIBLE_ROUTE';
                    $accessibleHint = true;
                    $blockingLinks = $this->extractBlockingLinks($withStairsDiag['hops']);
                }
            }
        }

        if ($blockingLinks === []) {
            $closedDiag = $this->shortestPath(
                $this->buildAdjacency($edges, $floors, $nodeConnectorIndex, 'diag_with_closed'),
                $nodes,
                $originId,
                $targetNodeId,
            );
            if ($closedDiag !== null) {
                $blockingLinks = $this->extractBlockingLinks($closedDiag['hops']);
            }
        }

        $linkSummary = collect($blockingLinks)
            ->map(fn (array $b): string => "{$b['from_label']} -> {$b['to_label']} [{$b['blocking_reason']}]")
            ->implode('; ');

        if ($errorCode === 'NO_VERIFIED_ACCESSIBLE_ROUTE') {
            $hasUnverifiedOnly = collect($blockingLinks)->every(
                fn (array $b): bool => $b['blocking_reason'] === 'unverified_accessible',
            );
            $cause = $hasUnverifiedOnly
                ? 'unverified accessible link(s)'
                : 'stairs-only or unverified access';
            $message = "NO VERIFIED ACCESSIBLE ROUTE to {$targetRoom->name} ({$bldgName} — {$floorTitle}) due to {$cause}"
                .($linkSummary !== '' ? ": {$linkSummary}." : '.');
        } else {
            $message = "NO ROUTE connects the selected origin to {$targetRoom->name} ({$bldgName} — {$floorTitle})"
                .($linkSummary !== '' ? " because required link(s) are closed: {$linkSummary}." : '.');
        }

        return [
            'route_found' => false,
            'error_code' => $errorCode,
            'route_mode' => $routeMode,
            'map_version_id' => (int) $version->id,
            'version_number' => (int) $version->version_number,
            'version_label' => $version->label,
            'error_reason' => $message,
            'accessible_alternative_hint' => $accessibleHint,
            'blocking_links' => $blockingLinks,
        ];
    }

    /**
     * @param list<array<string, mixed>> $hops
     * @return list<array<string, mixed>>
     */
    private function extractBlockingLinks(array $hops): array
    {
        $links = [];
        foreach ($hops as $hop) {
            if ($hop['blocking_reason'] === null) {
                continue;
            }
            /** @var NavEdge $edge */
            $edge = $hop['edge'];
            /** @var NavNode $from */
            $from = $hop['from'];
            /** @var NavNode $to */
            $to = $hop['to'];

            $links[] = [
                'edge_id' => (int) $edge->id,
                'from_node_id' => (int) $from->id,
                'from_label' => $from->label ?: "Node #{$from->id}",
                'to_node_id' => (int) $to->id,
                'to_label' => $to->label ?: "Node #{$to->id}",
                'edge_type' => $edge->edge_type->value,
                'is_accessible' => (bool) $edge->is_accessible,
                'is_verified_accessible' => (bool) $edge->is_verified_accessible,
                'is_closed' => (bool) $edge->is_closed,
                'one_way' => (bool) $edge->one_way,
                'blocking_reason' => $hop['blocking_reason'],
                'source_reference' => $edge->source_reference,
            ];
        }

        return $links;
    }

    /**
     * Classify each hop and collapse consecutive corridor (`hallway`) hops on the same floor
     * and consecutive multi-floor hops on the same FloorConnector.
     *
     * @param list<array<string, mixed>> $hops
     * @return list<array{step_type: string, hops: list<array<string, mixed>>}>
     */
    private function groupLegHops(array $hops): array
    {
        $groups = [];

        foreach ($hops as $hop) {
            $stepType = $this->classifyHopStepType($hop['edge'], $hop['from'], $hop['to']);
            $lastIdx = count($groups) - 1;

            if ($lastIdx >= 0 && $this->shouldMergeWithPreviousGroup($groups[$lastIdx], $stepType, $hop)) {
                $groups[$lastIdx]['hops'][] = $hop;
                continue;
            }

            $groups[] = [
                'step_type' => $stepType,
                'hops' => [$hop],
            ];
        }

        return $groups;
    }

    private function classifyHopStepType(NavEdge $edge, NavNode $fromNode, NavNode $toNode): string
    {
        if (! $fromNode->is_outdoor && $toNode->is_outdoor) {
            return 'EXIT_BUILDING';
        }

        if (($fromNode->is_outdoor && ! $toNode->is_outdoor)
            || (! $fromNode->is_outdoor && ! $toNode->is_outdoor && $fromNode->building_id !== $toNode->building_id)) {
            return 'ENTER_BUILDING';
        }

        if (in_array($edge->edge_type, [EdgeType::Stairs, EdgeType::Elevator, EdgeType::Ramp], true)
            || $fromNode->floor_id !== $toNode->floor_id) {
            return 'CHANGE_FLOOR';
        }

        if ($fromNode->is_outdoor && $toNode->is_outdoor) {
            return 'OUTDOOR_WALK';
        }

        return 'WALK';
    }

    /**
     * @param array{step_type: string, hops: list<array<string, mixed>>} $prevGroup
     * @param array<string, mixed> $nextHop
     */
    private function shouldMergeWithPreviousGroup(array $prevGroup, string $nextStepType, array $nextHop): bool
    {
        if ($prevGroup['step_type'] !== $nextStepType) {
            return false;
        }

        $prevHop = $prevGroup['hops'][count($prevGroup['hops']) - 1];
        /** @var NavEdge $prevEdge */
        $prevEdge = $prevHop['edge'];
        /** @var NavEdge $nextEdge */
        $nextEdge = $nextHop['edge'];

        if ($nextStepType === 'WALK') {
            return $prevEdge->edge_type === EdgeType::Hallway
                && $nextEdge->edge_type === EdgeType::Hallway
                && $prevHop['from']->building_id === $nextHop['from']->building_id
                && $prevHop['from']->floor_id === $nextHop['from']->floor_id;
        }

        if ($nextStepType === 'CHANGE_FLOOR') {
            return $prevHop['connector_id'] !== null
                && $prevHop['connector_id'] === $nextHop['connector_id']
                && $prevEdge->edge_type === $nextEdge->edge_type;
        }

        return false;
    }

    /**
     * @param array{step_type: string, hops: list<array<string, mixed>>} $group
     * @param Collection<int, Building> $buildings
     * @param Collection<int, Floor> $floors
     * @return array<string, mixed>
     */
    private function materializeStepGroup(
        array $group,
        int $stepIndex,
        int $legIndex,
        MapVersion $version,
        Collection $buildings,
        Collection $floors,
        string $assetSuffix,
        bool $omitUnverifiedDistances,
    ): array {
        $stepType = $group['step_type'];
        $hops = $group['hops'];
        $firstHop = $hops[0];
        $lastHop = $hops[count($hops) - 1];

        /** @var NavEdge $firstEdge */
        $firstEdge = $firstHop['edge'];
        /** @var NavNode $fromNode */
        $fromNode = $firstHop['from'];
        /** @var NavNode $toNode */
        $toNode = $lastHop['to'];

        $displayNode = $this->chooseDisplayNodeForStep($fromNode, $toNode);
        $canvas = $this->describeCanvasForNode($displayNode, $version, $buildings, $floors, $assetSuffix);
        $fromCanvas = $this->describeCanvasForNode($fromNode, $version, $buildings, $floors, $assetSuffix);
        $toCanvas = $this->describeCanvasForNode($toNode, $version, $buildings, $floors, $assetSuffix);

        $edgeIds = [];
        $nodeIds = [(int) $fromNode->id];
        $rawTexts = [];
        $sumMeters = 0.0;
        $allDistVerified = true;
        $allAccessible = true;
        $allVerifiedAcc = true;

        foreach ($hops as $hop) {
            /** @var NavEdge $edge */
            $edge = $hop['edge'];
            $edgeIds[] = (int) $edge->id;
            $nodeIds[] = (int) $hop['to']->id;
            $sumMeters += (float) $edge->distance;

            $hopCanvas = $this->describeCanvasForNode(
                $this->chooseDisplayNodeForStep($hop['from'], $hop['to']),
                $version,
                $buildings,
                $floors,
                $assetSuffix,
            );
            if (! $edge->distance_is_verified || $hopCanvas['is_not_to_scale']) {
                $allDistVerified = false;
            }
            if (! $edge->is_accessible) {
                $allAccessible = false;
            }
            if (! $edge->is_verified_accessible) {
                $allVerifiedAcc = false;
            }

            $text = $hop['reverse']
                ? ($edge->reverse_instruction_text ?: $edge->instruction_text)
                : $edge->instruction_text;
            if ($rawTexts === [] || $rawTexts[count($rawTexts) - 1] !== $text) {
                $rawTexts[] = $text;
            }
        }

        $connectorId = $firstHop['connector_id'];
        $connectorName = $firstHop['connector_name'];

        if ($stepType === 'CHANGE_FLOOR' && count($hops) > 1 && $connectorName !== null) {
            $instruction = "{$connectorName}: {$fromCanvas['floor_name']} to {$toCanvas['floor_name']}";
        } else {
            $instruction = implode('; ', $rawTexts);
        }

        $dist = round($sumMeters, 2);
        $distanceStatus = $this->resolveDistanceStatus($allDistVerified, $omitUnverifiedDistances);

        return [
            'step_index' => $stepIndex,
            'leg_index' => $legIndex,
            'step_type' => $stepType,
            'edge_id' => $edgeIds[0],
            'edge_ids' => $edgeIds,
            'from_node_id' => (int) $fromNode->id,
            'to_node_id' => (int) $toNode->id,
            'node_ids' => $nodeIds,
            'edge_type' => $firstEdge->edge_type->value,
            'is_accessible' => $allAccessible,
            'is_verified_accessible' => $allVerifiedAcc,
            'distance' => $dist,
            'distance_is_verified' => $allDistVerified,
            'distance_status' => $distanceStatus,
            'shown_distance' => $distanceStatus === 'OMITTED' ? null : $dist,
            'display_distance' => $this->formatDistanceDisplay($dist, $distanceStatus),
            'instruction' => $instruction,
            'from_floor_name' => $fromCanvas['floor_name'],
            'to_floor_name' => $toCanvas['floor_name'],
            'connector_id' => $connectorId,
            'connector_name' => $connectorName,
            'is_connector_transition' => in_array($stepType, ['CHANGE_FLOOR', 'ENTER_BUILDING', 'EXIT_BUILDING'], true),
            'highlight_room_id' => null,
            ...$canvas,
        ];
    }

    private function resolveDistanceStatus(bool $allVerified, bool $omitUnverified): string
    {
        if ($allVerified) {
            return 'VERIFIED';
        }

        return $omitUnverified ? 'OMITTED' : 'ESTIMATED';
    }

    private function formatDistanceDisplay(float $meters, string $status): ?string
    {
        return match ($status) {
            'VERIFIED' => number_format($meters, 1, '.', '').' m (VERIFIED)',
            'ESTIMATED' => '~'.number_format($meters, 1, '.', '').' m (ESTIMATED)',
            default => null,
        };
    }

    /**
     * @param list<Room> $targetRooms
     * @param array<int, list<array<string, mixed>>> $activeAdj
     * @param Collection<int, NavNode> $nodes
     * @return array<string, mixed>
     */
    private function buildMultiDestinationSummary(
        int $originNodeId,
        array $targetRooms,
        float $userTotalMeters,
        float $userTotalWeight,
        string $userDistanceStatus,
        array $activeAdj,
        Collection $nodes,
        bool $omitUnverifiedDistances,
        bool $anyEstimatedUserOrder,
    ): array {
        $userRoomIds = array_map(fn (Room $r): int => (int) $r->id, $targetRooms);
        $userRoomNames = array_map(fn (Room $r): string => $r->name, $targetRooms);

        $remaining = array_values($targetRooms);
        $cursor = $originNodeId;
        $recRoomIds = [];
        $recRoomNames = [];
        $recTotalMeters = 0.0;
        $recTotalWeight = 0.0;
        $recAnyEstimated = false;

        while ($remaining !== []) {
            $bestIdx = null;
            $bestResult = null;

            foreach ($remaining as $idx => $candidate) {
                $res = $this->shortestPath($activeAdj, $nodes, $cursor, (int) $candidate->primary_node_id);
                if ($res === null) {
                    continue;
                }
                if ($bestResult === null || $res['total_weight'] + 1e-9 < $bestResult['total_weight']) {
                    $bestIdx = $idx;
                    $bestResult = $res;
                }
            }

            if ($bestIdx === null || $bestResult === null) {
                break;
            }

            $picked = $remaining[$bestIdx];
            array_splice($remaining, $bestIdx, 1);

            $recRoomIds[] = (int) $picked->id;
            $recRoomNames[] = $picked->name;
            $recTotalWeight += $bestResult['total_weight'];

            foreach ($bestResult['hops'] as $hop) {
                $recTotalMeters += (float) $hop['edge']->distance;
                if (! $hop['edge']->distance_is_verified) {
                    $recAnyEstimated = true;
                }
            }
            if ($anyEstimatedUserOrder) {
                $recAnyEstimated = true;
            }

            $cursor = (int) $picked->primary_node_id;
        }

        $roundedRecMeters = round($recTotalMeters, 2);
        $recStatus = $this->resolveDistanceStatus(! $recAnyEstimated, $omitUnverifiedDistances);

        return [
            'stop_count' => count($targetRooms),
            'user_order' => [
                'room_ids' => $userRoomIds,
                'room_names' => $userRoomNames,
                'total_meters' => $userTotalMeters,
                'total_weight' => $userTotalWeight,
                'distance_status' => $userDistanceStatus,
            ],
            'nearest_first_recommendation' => [
                'room_ids' => $recRoomIds,
                'room_names' => $recRoomNames,
                'total_meters' => $roundedRecMeters,
                'total_weight' => round($recTotalWeight, 2),
                'distance_status' => $recStatus,
                'differs_from_user_order' => $recRoomIds !== $userRoomIds,
                'estimated_savings_meters' => max(0.0, round($userTotalMeters - $roundedRecMeters, 2)),
                'note' => 'Nearest-first greedy recommendation from starting point (no claim of mathematically optimal multi-stop order).',
            ],
        ];
    }

    private function chooseDisplayNodeForStep(NavNode $fromNode, NavNode $toNode): NavNode
    {
        if ($fromNode->is_outdoor && $toNode->is_outdoor) {
            return $fromNode;
        }

        if ($fromNode->is_outdoor && ! $toNode->is_outdoor) {
            return $toNode;
        }

        if (! $fromNode->is_outdoor && $toNode->is_outdoor) {
            return $fromNode;
        }

        return $toNode;
    }

    /**
     * @param Collection<int, Building> $buildings
     * @param Collection<int, Floor> $floors
     * @return array<string, mixed>
     */
    private function describeCanvasForNode(
        NavNode $node,
        MapVersion $version,
        Collection $buildings,
        Collection $floors,
        string $assetSuffix,
    ): array {
        $building = $node->building_id ? $buildings->get($node->building_id) : null;

        if ($node->is_outdoor || $node->floor_id === null) {
            return [
                'canvas_key' => 'overview',
                'canvas_title' => 'Campus Overview (Outdoor)',
                'building_code' => $building?->code ?? 'CAMPUS',
                'building_name' => $building?->name ?? 'Campus Courtyard',
                'floor_id' => null,
                'floor_name' => 'Campus Outdoors',
                'is_outdoor' => true,
                'is_not_to_scale' => true,
                'image_url' => "/map-assets/overview/{$version->id}{$assetSuffix}",
                'image_width_px' => 733,
                'image_height_px' => 721,
            ];
        }

        $floor = $floors->get($node->floor_id);

        return [
            'canvas_key' => 'floor-'.$node->floor_id,
            'canvas_title' => ($building?->name ?? '').' — '.($floor?->display_name ?? ''),
            'building_code' => $building?->code ?? '',
            'building_name' => $building?->name ?? '',
            'floor_id' => (int) $node->floor_id,
            'floor_name' => $floor?->display_name ?? '',
            'is_outdoor' => false,
            'is_not_to_scale' => $floor ? (bool) $floor->is_not_to_scale : true,
            'image_url' => "/map-assets/floors/{$node->floor_id}{$assetSuffix}",
            'image_width_px' => $floor?->image_width_px ?: 1000,
            'image_height_px' => $floor?->image_height_px ?: 700,
        ];
    }

    /**
     * @param list<array<string, mixed>> $steps
     * @param Collection<int, Room> $allPublicRooms
     * @param Collection<int, NavNode> $nodes
     * @param Collection<int, NavEdge> $edges
     * @param Collection<int, Floor> $floors
     * @param Collection<int, Building> $buildings
     * @param list<Room> $targetRooms
     * @return list<array<string, mixed>>
     */
    private function buildCanvasSegments(
        array $steps,
        Collection $allPublicRooms,
        Collection $nodes,
        Collection $edges,
        Collection $floors,
        Collection $buildings,
        MapVersion $version,
        array $targetRooms,
    ): array {
        $targetRoomIds = array_fill_keys(array_map(fn (Room $r): int => (int) $r->id, $targetRooms), true);
        $edgesById = $edges->keyBy('id');

        $runs = [];
        $currentRunKey = null;
        $currentRunIndex = -1;
        foreach ($steps as $step) {
            $key = $step['canvas_key'];
            if ($key !== $currentRunKey) {
                $currentRunKey = $key;
                $currentRunIndex++;
                $runs[$currentRunIndex] = [
                    'key' => $key,
                    'steps' => [],
                ];
            }
            $runs[$currentRunIndex]['steps'][] = $step;
        }

        $segments = [];
        foreach ($runs as $segmentIdx => $run) {
            $key = $run['key'];
            $segSteps = $run['steps'];
            $first = $segSteps[0];
            $isOverview = $key === 'overview';
            $floorId = $first['floor_id'];

            $canvasNodes = $isOverview
                ? $nodes->where('is_outdoor', true)->values()
                : $nodes->where('floor_id', $floorId)->values();

            $canvasNodeIds = array_flip($canvasNodes->pluck('id')->all());

            $canvasEdges = $edges->filter(
                fn (NavEdge $e): bool => isset($canvasNodeIds[$e->from_node_id]) && isset($canvasNodeIds[$e->to_node_id]),
            )->values();

            $canvasRooms = $isOverview
                ? $allPublicRooms->whereNull('floor_id')->values()
                : $allPublicRooms->where('floor_id', $floorId)->values();

            $highlightEdgeIds = [];
            $highlightNodeIds = [];
            $stepIndices = [];
            foreach ($segSteps as $s) {
                $stepIndices[] = $s['step_index'];
                foreach (($s['edge_ids'] ?? ($s['edge_id'] !== null ? [$s['edge_id']] : [])) as $eid) {
                    $e = $edgesById->get($eid);
                    if ($e && isset($canvasNodeIds[$e->from_node_id]) && isset($canvasNodeIds[$e->to_node_id])) {
                        $highlightEdgeIds[] = (int) $eid;
                    }
                }
                foreach (($s['node_ids'] ?? [$s['from_node_id'], $s['to_node_id']]) as $nid) {
                    if (isset($canvasNodeIds[$nid])) {
                        $highlightNodeIds[] = (int) $nid;
                    }
                }
            }

            $highlightRoomIds = $canvasRooms
                ->filter(fn (Room $r): bool => isset($targetRoomIds[$r->id]))
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all();

            $floorModel = $floorId ? $floors->get($floorId) : null;
            $bldgId = $floorModel?->building_id ?? ($buildings->first()?->id ?? 0);

            $segments[] = [
                'segment_index' => $segmentIdx,
                'canvas_key' => $key,
                'canvas_title' => $first['canvas_title'],
                'building_name' => $first['building_name'],
                'floor_name' => $first['floor_name'],
                'is_outdoor' => $isOverview,
                'image_url' => $first['image_url'],
                'floor_record' => [
                    'id' => $floorId ?? 0,
                    'map_version_id' => (int) $version->id,
                    'building_id' => (int) $bldgId,
                    'display_name' => $isOverview ? 'CAMPUS OVERVIEW' : ($floorModel?->display_name ?? ''),
                    'level_order' => $floorModel?->level_order ?? 0,
                    'image_disk' => 'campus_maps',
                    'image_path' => $isOverview ? 'map visualization.png' : $floorModel?->image_path,
                    'image_width_px' => $first['image_width_px'],
                    'image_height_px' => $first['image_height_px'],
                    'public_image_disk' => $isOverview ? null : $floorModel?->public_image_disk,
                    'public_image_path' => $isOverview ? null : $floorModel?->public_image_path,
                    'public_image_width_px' => $isOverview ? null : $floorModel?->public_image_width_px,
                    'public_image_height_px' => $isOverview ? null : $floorModel?->public_image_height_px,
                    'public_viewport_transform_json' => $isOverview ? null : $floorModel?->public_viewport_transform_json,
                    'scale_meters_per_px' => $floorModel?->scale_meters_per_px,
                    'is_not_to_scale' => $first['is_not_to_scale'],
                    'scale_verified' => $floorModel ? (bool) $floorModel->scale_verified : false,
                    'scale_note' => $floorModel?->scale_note ?? 'NOT TO SCALE (ESTIMATED)',
                    'calibration_json' => null,
                    'source_reference' => $isOverview ? '[SRC: LAYOUT/map visualization.png]' : ($floorModel?->source_reference ?? ''),
                    'is_verified' => true,
                ],
                'step_indices' => $stepIndices,
                'highlighted_edge_ids' => array_values(array_unique($highlightEdgeIds)),
                'highlighted_node_ids' => array_values(array_unique($highlightNodeIds)),
                'highlighted_room_ids' => $highlightRoomIds,
                'nodes' => $canvasNodes->map(fn (NavNode $n): array => [
                    'id' => (int) $n->id,
                    'map_version_id' => (int) $n->map_version_id,
                    'building_id' => $n->building_id !== null ? (int) $n->building_id : null,
                    'floor_id' => $n->floor_id !== null ? (int) $n->floor_id : null,
                    'is_outdoor' => (bool) $n->is_outdoor,
                    'node_type' => $n->node_type->value,
                    'label' => $n->label,
                    'x' => (float) $n->x,
                    'y' => (float) $n->y,
                    'source_reference' => $n->source_reference,
                    'is_verified' => true,
                ])->all(),
                'edges' => $canvasEdges->map(fn (NavEdge $e): array => [
                    'id' => (int) $e->id,
                    'map_version_id' => (int) $e->map_version_id,
                    'from_node_id' => (int) $e->from_node_id,
                    'to_node_id' => (int) $e->to_node_id,
                    'edge_type' => $e->edge_type->value,
                    'is_accessible' => (bool) $e->is_accessible,
                    'is_verified_accessible' => (bool) $e->is_verified_accessible,
                    'one_way' => (bool) $e->one_way,
                    'is_closed' => (bool) $e->is_closed,
                    'distance' => (float) $e->distance,
                    'distance_is_verified' => (bool) $e->distance_is_verified,
                    'instruction_text' => $e->instruction_text,
                    'reverse_instruction_text' => $e->reverse_instruction_text,
                    'source_reference' => $e->source_reference,
                    'is_verified' => true,
                ])->all(),
                'rooms' => $canvasRooms->map(fn (Room $r): array => [
                    'id' => (int) $r->id,
                    'map_version_id' => (int) $r->map_version_id,
                    'building_id' => (int) $r->building_id,
                    'floor_id' => $r->floor_id !== null ? (int) $r->floor_id : null,
                    'primary_node_id' => $r->primary_node_id !== null ? (int) $r->primary_node_id : null,
                    'name' => $r->name,
                    'room_number' => $r->room_number,
                    'category' => $r->category,
                    'aliases_json' => $r->aliases_json,
                    'keywords_text' => $r->keywords_text,
                    'area_sqm' => $r->area_sqm,
                    'staff_only' => false,
                    'is_searchable' => (bool) $r->is_searchable,
                    'hotspot_x' => $r->hotspot_x,
                    'hotspot_y' => $r->hotspot_y,
                    'hotspot_polygon_json' => $r->hotspot_polygon_json,
                    'source_reference' => $r->source_reference,
                    'is_verified' => true,
                ])->all(),
            ];
        }

        return $segments;
    }

    private function buildAssetQueryString(?string $sessionToken, bool $isPreview, int $versionId): string
    {
        $params = [];
        if ($sessionToken !== null && $sessionToken !== '') {
            $params['session'] = $sessionToken;
        }
        if ($isPreview) {
            $params['preview_draft'] = '1';
            $params['draft_version_id'] = (string) $versionId;
        }

        return $params !== [] ? '?'.http_build_query($params) : '';
    }
}

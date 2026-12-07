<?php

namespace App\Services;

use App\Enums\NodeType;
use App\Models\Building;
use App\Models\Floor;
use App\Models\FloorConnector;
use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\Room;
use Illuminate\Support\Collection;

/**
 * Performs comprehensive connectivity, missing-data, and publish-gate checks for a MapVersion.
 */
final class MapVersionValidationService
{
    public function __construct(
        private readonly MapVersionReadinessService $readinessService,
    ) {
    }

    /**
     * Evaluate graph connectivity, missing-data items, warnings, and publish-blocking critical errors.
     *
     * @return array<string, mixed>
     */
    public function validate(MapVersion $version): array
    {
        $readiness = $this->readinessService->summarize($version);

        $buildings = Building::query()->where('map_version_id', $version->id)->get()->keyBy('id');
        $floors = Floor::query()->where('map_version_id', $version->id)->get()->keyBy('id');
        $nodes = NavNode::query()->where('map_version_id', $version->id)->get()->keyBy('id');
        $edges = NavEdge::query()->where('map_version_id', $version->id)->get();
        $rooms = Room::query()->where('map_version_id', $version->id)->get();
        $connectors = FloorConnector::query()->where('map_version_id', $version->id)->with('stops')->get();
        $kiosks = Kiosk::query()->where('map_version_id', $version->id)->get();

        // Build adjacency indexes (open-only for reachability + all-edges for degree inspection)
        $openAdj = [];
        $openEdgeIdsByNode = [];
        $allEdgeIdsByNode = [];
        $openBridgeFloorIds = [];
        $openExternalConnectedBuildingIds = [];

        foreach ($edges as $edge) {
            $u = (int) $edge->from_node_id;
            $v = (int) $edge->to_node_id;
            $eid = (int) $edge->id;

            $allEdgeIdsByNode[$u][] = $eid;
            $allEdgeIdsByNode[$v][] = $eid;

            if ($edge->is_closed) {
                continue;
            }

            $openEdgeIdsByNode[$u][] = $eid;
            $openEdgeIdsByNode[$v][] = $eid;

            $openAdj[$u][] = $v;
            if (! $edge->one_way) {
                $openAdj[$v][] = $u;
            }

            /** @var NavNode|null $uNode */
            $uNode = $nodes->get($u);
            /** @var NavNode|null $vNode */
            $vNode = $nodes->get($v);
            if ($uNode && $vNode) {
                if ($uNode->floor_id !== $vNode->floor_id) {
                    if ($uNode->floor_id !== null) {
                        $openBridgeFloorIds[(int) $uNode->floor_id] = true;
                    }
                    if ($vNode->floor_id !== null) {
                        $openBridgeFloorIds[(int) $vNode->floor_id] = true;
                    }
                }
                if ($uNode->building_id !== $vNode->building_id || $uNode->is_outdoor !== $vNode->is_outdoor) {
                    if ($uNode->building_id !== null) {
                        $openExternalConnectedBuildingIds[(int) $uNode->building_id] = true;
                    }
                    if ($vNode->building_id !== null) {
                        $openExternalConnectedBuildingIds[(int) $vNode->building_id] = true;
                    }
                }
            }
        }

        // Seed BFS reachability from active Kiosks (or outdoor/building-entrance anchors if 0 active kiosks exist)
        $activeKiosks = $kiosks->where('is_active', true)->values();
        $seedNodeIds = $activeKiosks
            ->pluck('assigned_node_id')
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $nodes->has($id))
            ->values()
            ->all();

        if ($seedNodeIds === []) {
            $seedNodeIds = $nodes
                ->filter(fn (NavNode $n): bool => $n->is_outdoor || $n->node_type === NodeType::BuildingEntrance)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all();
        }

        $reachable = $this->bfsReachable($openAdj, $seedNodeIds);

        // Index connector stops per floor
        $floorIdsWithConnectorStops = [];
        foreach ($connectors as $conn) {
            foreach ($conn->stops as $stop) {
                $floorIdsWithConnectorStops[(int) $stop->floor_id] = true;
            }
        }

        // Index rooms by primary_node_id for closed-subcomponent checks
        $publicRoomNodeIds = [];
        foreach ($rooms as $room) {
            if ($room->primary_node_id !== null && ! $room->staff_only && $room->is_searchable) {
                $publicRoomNodeIds[(int) $room->primary_node_id] = true;
            }
        }

        /** @var list<array<string, mixed>> $criticalFailures */
        $criticalFailures = [];
        /** @var list<array<string, mixed>> $warnings */
        $warnings = [];

        $disconnectedNodes = [];
        $nodesWithoutEdges = [];
        $unreachableRooms = [];
        $destinationsWithoutNodes = [];
        $roomsWithoutNodes = [];
        $floorsWithoutVerticalLinks = [];
        $buildingsWithoutEntranceConnections = [];

        // 0. Active Kiosk Check
        if ($activeKiosks->isEmpty()) {
            $criticalFailures[] = $this->finding(
                severity: 'critical',
                code: 'no_active_kiosk',
                entityType: 'kiosk',
                entityId: null,
                buildingId: null,
                floorId: null,
                label: 'No active kiosk station configured',
                message: 'At least one active kiosk station is required before publishing.',
            );
        } else {
            foreach ($activeKiosks as $kiosk) {
                if (! $nodes->has((int) $kiosk->assigned_node_id)) {
                    $criticalFailures[] = $this->finding(
                        severity: 'critical',
                        code: 'unreachable_kiosk',
                        entityType: 'kiosk',
                        entityId: (int) $kiosk->id,
                        buildingId: $kiosk->building_id !== null ? (int) $kiosk->building_id : null,
                        floorId: $kiosk->floor_id !== null ? (int) $kiosk->floor_id : null,
                        label: "{$kiosk->code} ({$kiosk->name})",
                        message: "Active kiosk {$kiosk->code} points to a missing navigation node.",
                    );
                }
            }
        }

        // 1. Node Connectivity & Zero-Edge Inspection
        foreach ($nodes as $node) {
            $nid = (int) $node->id;
            $allCount = count($allEdgeIdsByNode[$nid] ?? []);
            $openCount = count($openEdgeIdsByNode[$nid] ?? []);
            $locText = $this->describeNodeLocation($node, $buildings, $floors);
            $nodeEntry = [
                'id' => $nid,
                'label' => $node->label ?: "Node #{$nid}",
                'node_type' => $node->node_type->value,
                'building_id' => $node->building_id !== null ? (int) $node->building_id : null,
                'floor_id' => $node->floor_id !== null ? (int) $node->floor_id : null,
                'location' => $locText,
            ];

            if ($allCount === 0) {
                $nodesWithoutEdges[] = $nodeEntry;

                if ($this->isDocumentedStairStub($node)) {
                    $warnings[] = $this->finding(
                        severity: 'warning',
                        code: 'documented_stair_stub_unlinked',
                        entityType: 'nav_node',
                        entityId: $nid,
                        buildingId: $nodeEntry['building_id'],
                        floorId: $nodeEntry['floor_id'],
                        label: "{$nodeEntry['label']} ({$locText})",
                        message: "Documented unlinked stair stub '{$nodeEntry['label']}' has 0 attached edges.",
                    );
                } else {
                    $disconnectedNodes[] = $nodeEntry;
                    $criticalFailures[] = $this->finding(
                        severity: 'critical',
                        code: 'disconnected_node',
                        entityType: 'nav_node',
                        entityId: $nid,
                        buildingId: $nodeEntry['building_id'],
                        floorId: $nodeEntry['floor_id'],
                        label: "{$nodeEntry['label']} ({$locText})",
                        message: "Node '{$nodeEntry['label']}' in {$locText} has 0 edges and is isolated.",
                    );
                }
                continue;
            }

            if (! isset($reachable[$nid])) {
                if ($openCount === 0 && ! isset($publicRoomNodeIds[$nid])) {
                    $warnings[] = $this->finding(
                        severity: 'warning',
                        code: 'node_behind_closed_links',
                        entityType: 'nav_node',
                        entityId: $nid,
                        buildingId: $nodeEntry['building_id'],
                        floorId: $nodeEntry['floor_id'],
                        label: "{$nodeEntry['label']} ({$locText})",
                        message: "Node '{$nodeEntry['label']}' ({$locText}) sits behind closed/restricted edges only.",
                    );
                } else {
                    $disconnectedNodes[] = $nodeEntry;
                    $criticalFailures[] = $this->finding(
                        severity: 'critical',
                        code: 'disconnected_node',
                        entityType: 'nav_node',
                        entityId: $nid,
                        buildingId: $nodeEntry['building_id'],
                        floorId: $nodeEntry['floor_id'],
                        label: "{$nodeEntry['label']} ({$locText})",
                        message: "Node '{$nodeEntry['label']}' in {$locText} is unreachable from active kiosks over open paths.",
                    );
                }
            }
        }

        // 2. Room Reachability & Missing Doorway Node Inspection
        foreach ($rooms as $room) {
            $locText = $this->describeBuildingFloor($room->building_id, $room->floor_id, $buildings, $floors);
            $roomEntry = [
                'id' => (int) $room->id,
                'name' => $room->name,
                'room_number' => $room->room_number,
                'building_id' => (int) $room->building_id,
                'floor_id' => $room->floor_id !== null ? (int) $room->floor_id : null,
                'staff_only' => (bool) $room->staff_only,
                'is_searchable' => (bool) $room->is_searchable,
                'location' => $locText,
            ];

            if ($room->primary_node_id === null || ! $nodes->has((int) $room->primary_node_id)) {
                $roomsWithoutNodes[] = $roomEntry;

                if (! $room->staff_only && $room->is_searchable) {
                    $destinationsWithoutNodes[] = $roomEntry;
                    $warnings[] = $this->finding(
                        severity: 'warning',
                        code: 'public_room_without_door_node',
                        entityType: 'room',
                        entityId: (int) $room->id,
                        buildingId: (int) $room->building_id,
                        floorId: $room->floor_id !== null ? (int) $room->floor_id : null,
                        label: "{$room->name} ({$locText})",
                        message: "Public room '{$room->name}' ({$locText}) has no doorway primary_node_id (cannot be routed to).",
                    );
                } else {
                    $warnings[] = $this->finding(
                        severity: 'warning',
                        code: 'staff_room_without_door_node',
                        entityType: 'room',
                        entityId: (int) $room->id,
                        buildingId: (int) $room->building_id,
                        floorId: $room->floor_id !== null ? (int) $room->floor_id : null,
                        label: "{$room->name} ({$locText})",
                        message: "Non-public/staff room '{$room->name}' ({$locText}) has no doorway node.",
                    );
                }
                continue;
            }

            if (! isset($reachable[(int) $room->primary_node_id])) {
                if (! $room->staff_only && $room->is_searchable) {
                    $unreachableRooms[] = $roomEntry;
                    $criticalFailures[] = $this->finding(
                        severity: 'critical',
                        code: 'unreachable_public_room',
                        entityType: 'room',
                        entityId: (int) $room->id,
                        buildingId: (int) $room->building_id,
                        floorId: $room->floor_id !== null ? (int) $room->floor_id : null,
                        label: "{$room->name} ({$locText})",
                        message: "Public destination '{$room->name}' ({$locText}) is unreachable from active kiosks over open paths.",
                    );
                } else {
                    $warnings[] = $this->finding(
                        severity: 'warning',
                        code: 'unreachable_staff_room',
                        entityType: 'room',
                        entityId: (int) $room->id,
                        buildingId: (int) $room->building_id,
                        floorId: $room->floor_id !== null ? (int) $room->floor_id : null,
                        label: "{$room->name} ({$locText})",
                        message: "Staff-only room '{$room->name}' ({$locText}) sits in a restricted/closed area.",
                    );
                }
            }
        }

        // 3. Multi-Floor Building Vertical/Bridge Link Check + Floor Reachability
        $floorsByBuilding = $floors->groupBy('building_id');
        foreach ($floorsByBuilding as $bldgId => $bldgFloors) {
            /** @var Building|null $bldg */
            $bldg = $buildings->get((int) $bldgId);
            $isMultiFloor = $bldgFloors->count() >= 2;

            foreach ($bldgFloors as $floor) {
                $fid = (int) $floor->id;
                $floorNodes = $nodes->where('floor_id', $fid);
                $anyReachableOnFloor = $floorNodes->contains(
                    fn (NavNode $n): bool => isset($reachable[(int) $n->id]),
                );

                $hasVerticalOrBridge = isset($floorIdsWithConnectorStops[$fid]) || isset($openBridgeFloorIds[$fid]);

                if ($isMultiFloor && ! $hasVerticalOrBridge) {
                    $entry = [
                        'id' => $fid,
                        'building_id' => (int) $bldgId,
                        'building_name' => $bldg?->name ?? 'Building',
                        'display_name' => $floor->display_name,
                    ];
                    $floorsWithoutVerticalLinks[] = $entry;
                    $criticalFailures[] = $this->finding(
                        severity: 'critical',
                        code: 'floor_without_vertical_or_bridge_link',
                        entityType: 'floor',
                        entityId: $fid,
                        buildingId: (int) $bldgId,
                        floorId: $fid,
                        label: ($bldg?->name ?? '').' — '.$floor->display_name,
                        message: "Multi-floor building floor '{$floor->display_name}' lacks any vertical connector or floor bridge.",
                    );
                } elseif (! $anyReachableOnFloor) {
                    $criticalFailures[] = $this->finding(
                        severity: 'critical',
                        code: 'unreachable_floor',
                        entityType: 'floor',
                        entityId: $fid,
                        buildingId: (int) $bldgId,
                        floorId: $fid,
                        label: ($bldg?->name ?? '').' — '.$floor->display_name,
                        message: "Floor '{$floor->display_name}' ({$bldg?->name}) has no node reachable from active kiosks.",
                    );
                }
            }
        }

        // 4. Building Entrance / Campus Connectivity Check
        foreach ($buildings as $building) {
            $bid = (int) $building->id;
            $hasReachableNode = $nodes->where('building_id', $bid)->contains(
                fn (NavNode $n): bool => isset($reachable[(int) $n->id]),
            );
            $hasExternalLink = isset($openExternalConnectedBuildingIds[$bid]);

            if (! $hasReachableNode || ($building->has_indoor_plans && ! $hasExternalLink && $buildings->count() > 1)) {
                $buildingsWithoutEntranceConnections[] = [
                    'id' => $bid,
                    'code' => $building->code,
                    'name' => $building->name,
                ];
                $criticalFailures[] = $this->finding(
                    severity: 'critical',
                    code: 'building_without_entrance_connection',
                    entityType: 'building',
                    entityId: $bid,
                    buildingId: $bid,
                    floorId: null,
                    label: "{$building->name} ({$building->code})",
                    message: "Building '{$building->name}' lacks an open entrance or cross-building connection to the campus network.",
                );
            }
        }

        // 5. Accessible Tags Without Verification (Option A: Warning in Missing-Data Report)
        $unverifiedAccEdges = [];
        foreach ($edges as $edge) {
            if ($edge->is_accessible && ! $edge->is_verified_accessible) {
                /** @var NavNode|null $fn */
                $fn = $nodes->get((int) $edge->from_node_id);
                /** @var NavNode|null $tn */
                $tn = $nodes->get((int) $edge->to_node_id);
                $loc = $fn ? $this->describeNodeLocation($fn, $buildings, $floors) : 'Campus';
                $entry = [
                    'id' => (int) $edge->id,
                    'from_label' => $fn?->label ?? "Node #{$edge->from_node_id}",
                    'to_label' => $tn?->label ?? "Node #{$edge->to_node_id}",
                    'edge_type' => $edge->edge_type->value,
                    'building_id' => $fn?->building_id !== null ? (int) $fn->building_id : null,
                    'floor_id' => $fn?->floor_id !== null ? (int) $fn->floor_id : null,
                    'location' => $loc,
                ];
                $unverifiedAccEdges[] = $entry;
                $warnings[] = $this->finding(
                    severity: 'warning',
                    code: 'accessible_edge_unverified',
                    entityType: 'nav_edge',
                    entityId: (int) $edge->id,
                    buildingId: $entry['building_id'],
                    floorId: $entry['floor_id'],
                    label: "{$entry['from_label']} -> {$entry['to_label']} ({$loc})",
                    message: "Edge #{$edge->id} ({$entry['from_label']} -> {$entry['to_label']}) is marked is_accessible=true but is_verified_accessible=false.",
                );
            }
        }

        $unverifiedAccConnectors = [];
        foreach ($connectors as $conn) {
            if ($conn->is_accessible && ! $conn->is_verified_accessible) {
                $bldgName = $buildings->get((int) $conn->building_id)?->name ?? 'Building';
                $unverifiedAccConnectors[] = [
                    'id' => (int) $conn->id,
                    'name' => $conn->name,
                    'connector_type' => $conn->connector_type->value,
                    'building_id' => (int) $conn->building_id,
                    'building_name' => $bldgName,
                ];
                $warnings[] = $this->finding(
                    severity: 'warning',
                    code: 'accessible_connector_unverified',
                    entityType: 'floor_connector',
                    entityId: (int) $conn->id,
                    buildingId: (int) $conn->building_id,
                    floorId: null,
                    label: "{$conn->name} ({$bldgName})",
                    message: "Connector '{$conn->name}' ({$bldgName}) is marked is_accessible=true but is_verified_accessible=false.",
                );
            }
        }

        $criticalCount = count($criticalFailures);
        $canPublish = $criticalCount === 0 && (bool) $readiness['can_publish'];

        return [
            'map_version_id' => (int) $version->id,
            'version_number' => (int) $version->version_number,
            'version_label' => $version->label,
            'status' => $version->status->value,
            'can_publish' => $canPublish,
            'critical_count' => $criticalCount,
            'warning_count' => count($warnings),
            'critical_failures' => $criticalFailures,
            'warnings' => $warnings,
            'readiness' => $readiness,
            'connectivity' => [
                'disconnected_nodes' => $disconnectedNodes,
                'unreachable_rooms' => $unreachableRooms,
                'floors_without_vertical_links' => $floorsWithoutVerticalLinks,
                'buildings_without_entrance_connections' => $buildingsWithoutEntranceConnections,
                'destinations_without_nodes' => $destinationsWithoutNodes,
            ],
            'missing_data' => [
                'rooms_without_nodes' => $roomsWithoutNodes,
                'nodes_without_edges' => $nodesWithoutEdges,
                'unverified_items_count' => (int) $readiness['unverified_count'],
                'unverified_counts' => $readiness['counts'],
                'accessible_tags_without_verification' => [
                    'edges' => $unverifiedAccEdges,
                    'connectors' => $unverifiedAccConnectors,
                ],
            ],
        ];
    }

    /**
     * @param array<int, list<int>> $adj
     * @param list<int> $seedIds
     * @return array<int, true>
     */
    private function bfsReachable(array $adj, array $seedIds): array
    {
        $visited = [];
        $queue = $seedIds;
        foreach ($seedIds as $sid) {
            $visited[$sid] = true;
        }

        $idx = 0;
        while ($idx < count($queue)) {
            $u = $queue[$idx++];
            foreach ($adj[$u] ?? [] as $v) {
                if (! isset($visited[$v])) {
                    $visited[$v] = true;
                    $queue[] = $v;
                }
            }
        }

        return $visited;
    }

    private function isDocumentedStairStub(NavNode $node): bool
    {
        if ($node->node_type !== NodeType::Stairs) {
            return false;
        }

        $label = strtolower((string) ($node->label ?? ''));
        $src = strtolower((string) ($node->source_reference ?? ''));

        return str_contains($label, 'no link')
            || str_contains($label, 'no-link')
            || str_contains($src, 'no link')
            || str_contains($src, 'no-link');
    }

    /**
     * @param Collection<int, Building> $buildings
     * @param Collection<int, Floor> $floors
     */
    private function describeNodeLocation(NavNode $node, Collection $buildings, Collection $floors): string
    {
        if ($node->is_outdoor) {
            $bldgName = $node->building_id ? ($buildings->get($node->building_id)?->name ?? 'Campus') : 'Campus Outdoors';

            return "{$bldgName} (Outdoors)";
        }

        return $this->describeBuildingFloor($node->building_id, $node->floor_id, $buildings, $floors);
    }

    /**
     * @param Collection<int, Building> $buildings
     * @param Collection<int, Floor> $floors
     */
    private function describeBuildingFloor(?int $buildingId, ?int $floorId, Collection $buildings, Collection $floors): string
    {
        $bldgName = $buildingId ? ($buildings->get($buildingId)?->name ?? 'Campus') : 'Campus';
        $floorName = $floorId ? ($floors->get($floorId)?->display_name ?? 'Floor') : 'Campus Outdoors';

        return "{$bldgName} — {$floorName}";
    }

    /**
     * @return array<string, mixed>
     */
    private function finding(
        string $severity,
        string $code,
        string $entityType,
        ?int $entityId,
        ?int $buildingId,
        ?int $floorId,
        string $label,
        string $message,
    ): array {
        return [
            'severity' => $severity,
            'code' => $code,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'building_id' => $buildingId,
            'floor_id' => $floorId,
            'label' => $label,
            'message' => $message,
        ];
    }
}

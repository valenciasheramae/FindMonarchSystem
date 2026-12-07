<?php

namespace Tests\Feature\Public;

use App\Enums\ConnectorType;
use App\Enums\EdgeType;
use App\Enums\MapVersionStatus;
use App\Enums\NodeType;
use App\Models\Building;
use App\Models\Floor;
use App\Models\FloorConnector;
use App\Models\FloorConnectorStop;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\Room;
use App\Models\User;
use App\Services\CampusRouteFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoutingEngineTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Build the exact 10-node, 2-floor (+ outdoor) hand-calculated verification graph from CP-022.
     *
     * @return array<string, mixed>
     */
    private function seedHandCalculatedGraph(): array
    {
        $admin = User::factory()->admin()->create();
        $version = MapVersion::query()->create([
            'version_number' => 1,
            'label' => 'TestMap v1',
            'status' => MapVersionStatus::Draft,
            'created_by' => $admin->id,
        ]);

        $building = Building::query()->create([
            'map_version_id' => $version->id,
            'code' => 'TEST',
            'name' => 'Test Hall',
            'has_indoor_plans' => true,
            'source_reference' => '[TEST-CP022]',
            'is_verified' => true,
        ]);

        $f1 = Floor::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'display_name' => 'GROUND FLOOR',
            'level_order' => 1,
            'image_disk' => 'campus_maps',
            'image_path' => 'test_f1.png',
            'image_width_px' => 1000,
            'image_height_px' => 700,
            'is_not_to_scale' => false,
            'scale_verified' => true,
            'source_reference' => '[TEST-CP022]',
            'is_verified' => true,
        ]);

        $f2 = Floor::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'display_name' => 'SECOND FLOOR',
            'level_order' => 2,
            'image_disk' => 'campus_maps',
            'image_path' => 'test_f2.png',
            'image_width_px' => 1000,
            'image_height_px' => 700,
            'is_not_to_scale' => false,
            'scale_verified' => true,
            'source_reference' => '[TEST-CP022]',
            'is_verified' => true,
        ]);

        $makeNode = function (
            ?Floor $floor,
            bool $outdoor,
            NodeType $type,
            string $label,
            float $x,
            float $y,
        ) use ($version, $building): NavNode {
            return NavNode::query()->create([
                'map_version_id' => $version->id,
                'building_id' => $outdoor ? null : $building->id,
                'floor_id' => $floor?->id,
                'is_outdoor' => $outdoor,
                'node_type' => $type,
                'label' => $label,
                'x' => $x,
                'y' => $y,
                'source_reference' => '[TEST-CP022]',
                'is_verified' => true,
            ]);
        };

        $n1 = $makeNode(null, true, NodeType::OutdoorWalkway, 'West Lawn Path', 50, 500);
        $n2 = $makeNode($f1, false, NodeType::BuildingEntrance, 'Test Hall West Entrance', 150, 500);
        $n3 = $makeNode($f1, false, NodeType::Hallway, 'F1 Lobby Junction', 300, 500);
        $n4 = $makeNode($f1, false, NodeType::Hallway, 'F1 East Corridor', 500, 500);
        $n5 = $makeNode($f1, false, NodeType::Stairs, 'F1 Central Stairs Foot', 300, 620);
        $n6 = $makeNode($f1, false, NodeType::Elevator, 'F1 Elevator Lobby', 500, 350);
        $n7 = $makeNode($f2, false, NodeType::Stairs, 'F2 Central Stairs Landing', 300, 620);
        $n8 = $makeNode($f2, false, NodeType::Elevator, 'F2 Elevator Landing', 500, 350);
        $n9 = $makeNode($f2, false, NodeType::RoomEntry, 'Lecture Room 201 Door', 400, 500);
        $n10 = $makeNode($f2, false, NodeType::RoomEntry, 'Studio 202 Door', 400, 380);

        $makeEdge = function (
            NavNode $from,
            NavNode $to,
            EdgeType $type,
            float $dist,
            bool $distVer,
            bool $isAcc,
            bool $verAcc,
            bool $oneWay,
            bool $closed,
            string $fwdInstr,
            ?string $revInstr = null,
        ) use ($version): NavEdge {
            return NavEdge::query()->create([
                'map_version_id' => $version->id,
                'from_node_id' => $from->id,
                'to_node_id' => $to->id,
                'edge_type' => $type,
                'distance' => $dist,
                'distance_is_verified' => $distVer,
                'is_accessible' => $isAcc,
                'is_verified_accessible' => $verAcc,
                'one_way' => $oneWay,
                'is_closed' => $closed,
                'instruction_text' => $fwdInstr,
                'reverse_instruction_text' => $revInstr,
                'source_reference' => '[TEST-CP022]',
                'is_verified' => true,
            ]);
        };

        $e1 = $makeEdge($n1, $n2, EdgeType::Door, 4.0, true, true, true, false, false, 'Enter Test Hall via West Entrance', 'Exit Test Hall to West Lawn Path');
        $e2 = $makeEdge($n2, $n3, EdgeType::Hallway, 6.0, true, true, true, false, false, 'Walk east along Ground Floor main corridor', 'Walk west along Ground Floor main corridor');
        $e3 = $makeEdge($n3, $n4, EdgeType::Hallway, 5.0, true, true, true, false, false, 'Continue east along Ground Floor corridor', 'Continue west along Ground Floor corridor');
        $e4 = $makeEdge($n4, $n6, EdgeType::Hallway, 5.0, true, true, true, false, false, 'Walk north to Ground Floor Elevator Lobby', 'Walk south to F1 East Corridor');
        $e5 = $makeEdge($n3, $n5, EdgeType::Hallway, 3.0, true, true, true, true, false, 'Walk south via one-way corridor to Stairs Foot', null);
        $e6 = $makeEdge($n2, $n6, EdgeType::Hallway, 4.0, true, true, true, false, true, 'Shortcut closed for maintenance', 'Shortcut closed for maintenance');
        $e7 = $makeEdge($n4, $n5, EdgeType::Hallway, 12.0, true, true, true, false, false, 'Walk southwest corridor loop to Stairs Foot', 'Walk northeast corridor loop to F1 East Corridor');
        $e8 = $makeEdge($n5, $n7, EdgeType::Stairs, 10.0, true, false, false, false, false, 'Climb Central Stairs up to Second Floor', 'Descend Central Stairs down to Ground Floor');
        $e9 = $makeEdge($n6, $n8, EdgeType::Elevator, 12.0, true, true, true, false, false, 'Take Elevator up to Second Floor', 'Take Elevator down to Ground Floor');
        $e10 = $makeEdge($n7, $n9, EdgeType::Door, 4.0, false, true, true, false, false, 'Enter Lecture Room 201 from Stairs Landing', 'Exit Lecture Room 201 toward Stairs Landing');
        $e11 = $makeEdge($n8, $n9, EdgeType::Door, 8.0, true, true, true, false, false, 'Enter Lecture Room 201 from Elevator Landing', 'Exit Lecture Room 201 toward Elevator Landing');
        $e12 = $makeEdge($n9, $n10, EdgeType::Door, 5.0, true, true, false, false, false, 'Walk through doorway into Studio 202', 'Exit Studio 202 toward Lecture Room 201');

        $room101 = Room::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $f1->id,
            'primary_node_id' => $n4->id,
            'name' => 'Room 101',
            'category' => 'classroom',
            'staff_only' => false,
            'is_searchable' => true,
            'hotspot_x' => 500,
            'hotspot_y' => 540,
            'hotspot_polygon_json' => [[470, 520], [530, 520], [530, 570], [470, 570]],
            'source_reference' => '[TEST-CP022]',
            'is_verified' => true,
        ]);

        $room201 = Room::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $f2->id,
            'primary_node_id' => $n9->id,
            'name' => 'Lecture Room 201',
            'category' => 'classroom',
            'staff_only' => false,
            'is_searchable' => true,
            'hotspot_x' => 400,
            'hotspot_y' => 530,
            'hotspot_polygon_json' => [[360, 510], [440, 510], [440, 560], [360, 560]],
            'source_reference' => '[TEST-CP022]',
            'is_verified' => true,
        ]);

        $studio202 = Room::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $f2->id,
            'primary_node_id' => $n10->id,
            'name' => 'Studio 202',
            'category' => 'lab',
            'staff_only' => false,
            'is_searchable' => true,
            'hotspot_x' => 400,
            'hotspot_y' => 340,
            'hotspot_polygon_json' => [[360, 320], [440, 320], [440, 370], [360, 370]],
            'source_reference' => '[TEST-CP022]',
            'is_verified' => true,
        ]);

        $stairsConn = FloorConnector::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'name' => 'Central Stairs',
            'connector_type' => ConnectorType::Stairs,
            'is_accessible' => false,
            'is_verified_accessible' => false,
            'source_reference' => '[TEST-CP022]',
            'is_verified' => true,
        ]);
        FloorConnectorStop::query()->create(['floor_connector_id' => $stairsConn->id, 'floor_id' => $f1->id, 'nav_node_id' => $n5->id, 'can_go_up' => true, 'can_go_down' => false, 'is_verified' => true]);
        FloorConnectorStop::query()->create(['floor_connector_id' => $stairsConn->id, 'floor_id' => $f2->id, 'nav_node_id' => $n7->id, 'can_go_up' => false, 'can_go_down' => true, 'is_verified' => true]);

        $elevConn = FloorConnector::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'name' => 'Main Elevator',
            'connector_type' => ConnectorType::Elevator,
            'is_accessible' => true,
            'is_verified_accessible' => true,
            'source_reference' => '[TEST-CP022]',
            'is_verified' => true,
        ]);
        FloorConnectorStop::query()->create(['floor_connector_id' => $elevConn->id, 'floor_id' => $f1->id, 'nav_node_id' => $n6->id, 'can_go_up' => true, 'can_go_down' => false, 'is_verified' => true]);
        FloorConnectorStop::query()->create(['floor_connector_id' => $elevConn->id, 'floor_id' => $f2->id, 'nav_node_id' => $n8->id, 'can_go_up' => false, 'can_go_down' => true, 'is_verified' => true]);

        return compact(
            'version', 'building', 'f1', 'f2',
            'n1', 'n2', 'n3', 'n4', 'n5', 'n6', 'n7', 'n8', 'n9', 'n10',
            'e1', 'e2', 'e3', 'e4', 'e5', 'e6', 'e7', 'e8', 'e9', 'e10', 'e11', 'e12',
            'room101', 'room201', 'studio202', 'stairsConn', 'elevConn',
        );
    }

    public function test_hand_calculated_standard_and_accessible_paths_match_exact_expectations(): void
    {
        $g = $this->seedHandCalculatedGraph();
        /** @var CampusRouteFinder $finder */
        $finder = app(CampusRouteFinder::class);

        // Test 1: Standard mode N1 -> Lecture Room 201 (N9) must take N1->N2->N3->N5->N7->N9
        // Total weight: 4 + 6 + 3 + (10 + 8) + 4 = 35.0; Total distance: 27.0m (ESTIMATED due to E10)
        $std = $finder->findMultiStopRoute($g['version'], $g['n1']->id, [$g['room201']->id], 'standard');

        $this->assertTrue($std['route_found']);
        $this->assertSame([$g['n1']->id, $g['n2']->id, $g['n3']->id, $g['n5']->id, $g['n7']->id, $g['n9']->id], $std['path_node_ids']);
        $this->assertEqualsWithDelta(35.0, $std['total_weight'], 0.001);
        $this->assertEqualsWithDelta(27.0, $std['total_estimated_meters'], 0.001);
        $this->assertSame('ESTIMATED', $std['distance_status']);
        $this->assertTrue($std['all_distances_estimated']);
        $this->assertStringContainsString('ESTIMATED', $std['display_total_distance']);

        // Test 2: Accessible mode N1 -> Lecture Room 201 (N9) must take N1->N2->N3->N4->N6->N8->N9
        // Total weight: 4 + 6 + 5 + 5 + (12 + 3) + 8 = 43.0; Total distance: 40.0m (VERIFIED); ZERO stairs!
        $acc = $finder->findMultiStopRoute($g['version'], $g['n1']->id, [$g['room201']->id], 'accessible');

        $this->assertTrue($acc['route_found']);
        $this->assertSame(
            [$g['n1']->id, $g['n2']->id, $g['n3']->id, $g['n4']->id, $g['n6']->id, $g['n8']->id, $g['n9']->id],
            $acc['path_node_ids'],
        );
        $this->assertEqualsWithDelta(43.0, $acc['total_weight'], 0.001);
        $this->assertEqualsWithDelta(40.0, $acc['total_estimated_meters'], 0.001);
        $this->assertSame('VERIFIED', $acc['distance_status']);
        $this->assertFalse($acc['all_distances_estimated']);

        $steps = collect($acc['steps']);
        $this->assertTrue($steps->every(fn (array $s) => $s['edge_type'] !== EdgeType::Stairs->value));
        $this->assertSame(['START', 'ENTER_BUILDING', 'WALK', 'CHANGE_FLOOR', 'WALK', 'ARRIVE'], $steps->pluck('step_type')->all());

        // Consecutive Ground Floor hallways E2 + E3 + E4 (6 + 5 + 5 = 16.0m VERIFIED) merged into Step 2
        $mergedWalk = $steps[2];
        $this->assertSame([$g['e2']->id, $g['e3']->id, $g['e4']->id], $mergedWalk['edge_ids']);
        $this->assertEqualsWithDelta(16.0, $mergedWalk['distance'], 0.001);
        $this->assertSame('VERIFIED', $mergedWalk['distance_status']);
        $this->assertSame('GROUND FLOOR', $mergedWalk['floor_name']);

        // Omit unverified distance check on Standard route (E10 is unverified)
        $stdOmit = $finder->findMultiStopRoute(
            version: $g['version'],
            originNodeId: $g['n1']->id,
            destinationRoomIds: [$g['room201']->id],
            routeMode: 'standard',
            omitUnverifiedDistances: true,
        );
        $unverifiedStep = collect($stdOmit['steps'])->firstWhere('edge_id', $g['e10']->id);
        $this->assertNotNull($unverifiedStep);
        $this->assertSame('OMITTED', $unverifiedStep['distance_status']);
        $this->assertNull($unverifiedStep['shown_distance']);
        $this->assertNull($unverifiedStep['display_distance']);
    }

    public function test_one_way_and_closed_edges_are_strictly_respected(): void
    {
        $g = $this->seedHandCalculatedGraph();
        $entranceRoom = Room::query()->create([
            'map_version_id' => $g['version']->id,
            'building_id' => $g['building']->id,
            'floor_id' => $g['f1']->id,
            'primary_node_id' => $g['n2']->id,
            'name' => 'West Entrance Bench',
            'category' => 'landmark',
            'staff_only' => false,
            'is_searchable' => true,
            'source_reference' => '[TEST-CP022]',
            'is_verified' => true,
        ]);

        /** @var CampusRouteFinder $finder */
        $finder = app(CampusRouteFinder::class);

        // Test 3: Origin N5 -> N2 must NOT traverse one-way E5 backwards (N5->N3) and must NOT take closed E6 (N6<->N2)
        // Expected path: N5 -> N4 (12) -> N3 (5) -> N2 (6) = 23.0m VERIFIED (E3 + E2 merged = 11.0m)
        $rev = $finder->findMultiStopRoute($g['version'], $g['n5']->id, [$entranceRoom->id], 'accessible');

        $this->assertTrue($rev['route_found']);
        $this->assertSame([$g['n5']->id, $g['n4']->id, $g['n3']->id, $g['n2']->id], $rev['path_node_ids']);
        $this->assertEqualsWithDelta(23.0, $rev['total_estimated_meters'], 0.001);
        $this->assertSame('VERIFIED', $rev['distance_status']);
        $this->assertSame(['START', 'WALK', 'ARRIVE'], collect($rev['steps'])->pluck('step_type')->all());
        $this->assertEqualsWithDelta(23.0, $rev['steps'][1]['distance'], 0.001);
        $this->assertSame([$g['e7']->id, $g['e3']->id, $g['e2']->id], $rev['steps'][1]['edge_ids']);
    }

    public function test_unverified_accessible_edge_and_stairs_only_route_report_blocking_links(): void
    {
        $g = $this->seedHandCalculatedGraph();
        /** @var CampusRouteFinder $finder */
        $finder = app(CampusRouteFinder::class);

        // Test 4: N1 -> Studio 202 (N10) succeeds in Standard (32.0m ESTIMATED), fails in Accessible naming E12
        $std = $finder->findMultiStopRoute($g['version'], $g['n1']->id, [$g['studio202']->id], 'standard');
        $this->assertTrue($std['route_found']);
        $this->assertEqualsWithDelta(32.0, $std['total_estimated_meters'], 0.001);
        $this->assertEqualsWithDelta(40.0, $std['total_weight'], 0.001);

        $acc = $finder->findMultiStopRoute($g['version'], $g['n1']->id, [$g['studio202']->id], 'accessible');
        $this->assertFalse($acc['route_found']);
        $this->assertSame('NO_VERIFIED_ACCESSIBLE_ROUTE', $acc['error_code']);
        $this->assertNotEmpty($acc['blocking_links']);
        $this->assertSame($g['e12']->id, $acc['blocking_links'][0]['edge_id']);
        $this->assertSame('unverified_accessible', $acc['blocking_links'][0]['blocking_reason']);
        $this->assertStringContainsString('Studio 202 Door', $acc['error_reason']);

        // Test 5: Remove elevator edge E9 -> reaching Lecture Room 201 becomes stairs-only via E8.
        // Accessible mode MUST fail with NO_VERIFIED_ACCESSIBLE_ROUTE (never returning a stairs edge!)
        $g['e9']->delete();
        $stairsOnly = $finder->findMultiStopRoute($g['version'], $g['n1']->id, [$g['room201']->id], 'accessible');
        $this->assertFalse($stairsOnly['route_found']);
        $this->assertSame('NO_VERIFIED_ACCESSIBLE_ROUTE', $stairsOnly['error_code']);
        $this->assertSame($g['e8']->id, $stairsOnly['blocking_links'][0]['edge_id']);
        $this->assertSame('stairs_not_accessible', $stairsOnly['blocking_links'][0]['blocking_reason']);

        // Test 6: Close E10 and E11 -> NO_ROUTE in both modes naming closed edge(s)
        $g['e10']->update(['is_closed' => true]);
        $g['e11']->update(['is_closed' => true]);
        $noRoute = $finder->findMultiStopRoute($g['version'], $g['n1']->id, [$g['room201']->id], 'standard');
        $this->assertFalse($noRoute['route_found']);
        $this->assertSame('NO_ROUTE', $noRoute['error_code']);
        $this->assertNotEmpty($noRoute['blocking_links']);
        $this->assertSame('closed', $noRoute['blocking_links'][0]['blocking_reason']);
    }

    public function test_multi_destination_computes_user_order_and_nearest_first_without_optimality_claim(): void
    {
        $g = $this->seedHandCalculatedGraph();
        /** @var CampusRouteFinder $finder */
        $finder = app(CampusRouteFinder::class);

        // Test 7: Origin N2 -> [Lecture Room 201 (N9), Room 101 (N4)] in accessible mode
        // User order: N2->N9 (36m, w=39) + N9->N4 (25m, w=28) = 61.0m (w=67)
        // Nearest-first: N2->N4 (11m, w=11) + N4->N9 (25m, w=28) = 36.0m (w=39), saving 25.0m
        $res = $finder->findMultiStopRoute(
            $g['version'],
            $g['n2']->id,
            [$g['room201']->id, $g['room101']->id],
            'accessible',
        );

        $this->assertTrue($res['route_found']);
        $this->assertEqualsWithDelta(61.0, $res['total_estimated_meters'], 0.001);
        $this->assertEqualsWithDelta(67.0, $res['total_weight'], 0.001);

        $md = $res['multi_destination'];
        $this->assertSame([$g['room201']->id, $g['room101']->id], $md['user_order']['room_ids']);
        $this->assertSame([$g['room101']->id, $g['room201']->id], $md['nearest_first_recommendation']['room_ids']);
        $this->assertTrue($md['nearest_first_recommendation']['differs_from_user_order']);
        $this->assertEqualsWithDelta(36.0, $md['nearest_first_recommendation']['total_meters'], 0.001);
        $this->assertEqualsWithDelta(39.0, $md['nearest_first_recommendation']['total_weight'], 0.001);
        $this->assertEqualsWithDelta(25.0, $md['nearest_first_recommendation']['estimated_savings_meters'], 0.001);
        $this->assertStringContainsString('no claim', strtolower($md['nearest_first_recommendation']['note']));
    }

    public function test_consecutive_same_connector_multi_floor_hops_collapse_into_single_change_floor_step(): void
    {
        $g = $this->seedHandCalculatedGraph();

        $f3 = Floor::query()->create([
            'map_version_id' => $g['version']->id,
            'building_id' => $g['building']->id,
            'display_name' => 'THIRD FLOOR',
            'level_order' => 3,
            'image_disk' => 'campus_maps',
            'image_path' => 'test_f3.png',
            'image_width_px' => 1000,
            'image_height_px' => 700,
            'is_not_to_scale' => false,
            'scale_verified' => true,
            'source_reference' => '[TEST-CP022]',
            'is_verified' => true,
        ]);

        $n11 = NavNode::query()->create([
            'map_version_id' => $g['version']->id,
            'building_id' => $g['building']->id,
            'floor_id' => $f3->id,
            'is_outdoor' => false,
            'node_type' => NodeType::Elevator,
            'label' => 'F3 Elevator Landing',
            'x' => 500,
            'y' => 350,
            'source_reference' => '[TEST-CP022]',
            'is_verified' => true,
        ]);
        $n12 = NavNode::query()->create([
            'map_version_id' => $g['version']->id,
            'building_id' => $g['building']->id,
            'floor_id' => $f3->id,
            'is_outdoor' => false,
            'node_type' => NodeType::RoomEntry,
            'label' => 'Room 301 Door',
            'x' => 420,
            'y' => 350,
            'source_reference' => '[TEST-CP022]',
            'is_verified' => true,
        ]);

        $eElev23 = NavEdge::query()->create([
            'map_version_id' => $g['version']->id,
            'from_node_id' => $g['n8']->id,
            'to_node_id' => $n11->id,
            'edge_type' => EdgeType::Elevator,
            'distance' => 12.0,
            'distance_is_verified' => true,
            'is_accessible' => true,
            'is_verified_accessible' => true,
            'instruction_text' => 'Take Elevator to Third Floor',
            'reverse_instruction_text' => 'Take Elevator to Second Floor',
            'source_reference' => '[TEST-CP022]',
            'is_verified' => true,
        ]);
        $eDoor3 = NavEdge::query()->create([
            'map_version_id' => $g['version']->id,
            'from_node_id' => $n11->id,
            'to_node_id' => $n12->id,
            'edge_type' => EdgeType::Door,
            'distance' => 5.0,
            'distance_is_verified' => true,
            'is_accessible' => true,
            'is_verified_accessible' => true,
            'instruction_text' => 'Enter Room 301',
            'source_reference' => '[TEST-CP022]',
            'is_verified' => true,
        ]);

        $stop2 = FloorConnectorStop::query()->where('floor_connector_id', $g['elevConn']->id)->where('floor_id', $g['f2']->id)->firstOrFail();
        $stop2->update(['can_go_up' => true]);
        FloorConnectorStop::query()->create([
            'floor_connector_id' => $g['elevConn']->id,
            'floor_id' => $f3->id,
            'nav_node_id' => $n11->id,
            'can_go_up' => false,
            'can_go_down' => true,
            'is_verified' => true,
        ]);

        $room301 = Room::query()->create([
            'map_version_id' => $g['version']->id,
            'building_id' => $g['building']->id,
            'floor_id' => $f3->id,
            'primary_node_id' => $n12->id,
            'name' => 'Room 301',
            'category' => 'classroom',
            'staff_only' => false,
            'is_searchable' => true,
            'source_reference' => '[TEST-CP022]',
            'is_verified' => true,
        ]);

        /** @var CampusRouteFinder $finder */
        $finder = app(CampusRouteFinder::class);
        $res = $finder->findMultiStopRoute($g['version'], $g['n6']->id, [$room301->id], 'accessible');

        $this->assertTrue($res['route_found']);
        $steps = collect($res['steps']);
        $this->assertSame(['START', 'CHANGE_FLOOR', 'WALK', 'ARRIVE'], $steps->pluck('step_type')->all());

        $changeFloor = $steps[1];
        $this->assertSame([$g['e9']->id, $eElev23->id], $changeFloor['edge_ids']);
        $this->assertEqualsWithDelta(24.0, $changeFloor['distance'], 0.001);
        $this->assertSame('GROUND FLOOR', $changeFloor['from_floor_name']);
        $this->assertSame('THIRD FLOOR', $changeFloor['to_floor_name']);
        $this->assertSame('Main Elevator', $changeFloor['connector_name']);
        $this->assertSame('VERIFIED', $changeFloor['distance_status']);
    }
}

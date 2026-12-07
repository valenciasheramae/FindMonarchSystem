<?php

namespace Tests\Feature\Admin;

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
use App\Services\MapVersionValidationService;
use App\Support\SampleGridPngGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MapValidationAndPublishGateTest extends TestCase
{
    use RefreshDatabase;

    private function seedBrokenValidatedDraft(User $admin): array
    {
        Storage::fake('campus_maps');
        Storage::disk('campus_maps')->put('map visualization.png', SampleGridPngGenerator::generate(733, 721));
        Storage::disk('campus_maps')->put('b1_f1.png', SampleGridPngGenerator::generate(800, 600));
        Storage::disk('campus_maps')->put('b1_f2.png', SampleGridPngGenerator::generate(800, 600));
        Storage::disk('campus_maps')->put('b2_f1.png', SampleGridPngGenerator::generate(800, 600));

        $version = MapVersion::query()->create([
            'version_number' => 1,
            'label' => 'Validation Test Draft',
            'status' => MapVersionStatus::Draft,
            'created_by' => $admin->id,
        ]);

        // Building 1 (2 floors): Floor 1 connected to Kiosk & Room 101; Floor 2 isolated with no vertical connector!
        $b1 = Building::query()->create([
            'map_version_id' => $version->id,
            'code' => 'MAIN',
            'name' => 'Main Building',
            'has_indoor_plans' => true,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        $b1f1 = Floor::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $b1->id,
            'display_name' => 'GROUND FLOOR',
            'level_order' => 1,
            'image_disk' => 'campus_maps',
            'image_path' => 'b1_f1.png',
            'image_width_px' => 800,
            'image_height_px' => 600,
            'is_not_to_scale' => true,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        $b1f2 = Floor::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $b1->id,
            'display_name' => 'SECOND FLOOR',
            'level_order' => 2,
            'image_disk' => 'campus_maps',
            'image_path' => 'b1_f2.png',
            'image_width_px' => 800,
            'image_height_px' => 600,
            'is_not_to_scale' => true,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        // Building 2: no entrance or bridge edge at all!
        $b2 = Building::query()->create([
            'map_version_id' => $version->id,
            'code' => 'ANNEX',
            'name' => 'Annex Building',
            'has_indoor_plans' => true,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        $b2f1 = Floor::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $b2->id,
            'display_name' => 'FIRST FLOOR',
            'level_order' => 1,
            'image_disk' => 'campus_maps',
            'image_path' => 'b2_f1.png',
            'image_width_px' => 800,
            'image_height_px' => 600,
            'is_not_to_scale' => true,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        // Nodes on B1 F1
        $nKiosk = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $b1->id,
            'floor_id' => $b1f1->id,
            'is_outdoor' => false,
            'node_type' => NodeType::BuildingEntrance,
            'label' => 'Main Entrance',
            'x' => 100,
            'y' => 500,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);
        $nHall = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $b1->id,
            'floor_id' => $b1f1->id,
            'is_outdoor' => false,
            'node_type' => NodeType::Hallway,
            'label' => 'Main Hallway',
            'x' => 300,
            'y' => 400,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);
        $nRoomClosed = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $b1->id,
            'floor_id' => $b1f1->id,
            'is_outdoor' => false,
            'node_type' => NodeType::RoomEntry,
            'label' => 'Closed Wing Room Entry',
            'x' => 450,
            'y' => 400,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);
        $nOrphanHall = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $b1->id,
            'floor_id' => $b1f1->id,
            'is_outdoor' => false,
            'node_type' => NodeType::Hallway,
            'label' => 'Orphan Unused Hallway Node',
            'x' => 600,
            'y' => 200,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);
        $nStairStub = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $b1->id,
            'floor_id' => $b1f1->id,
            'is_outdoor' => false,
            'node_type' => NodeType::Stairs,
            'label' => 'Stairway 2 (Center — no link)',
            'x' => 200,
            'y' => 250,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        // Isolated node on B1 F2 (2nd floor with zero vertical links!)
        $nF2Hall = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $b1->id,
            'floor_id' => $b1f2->id,
            'is_outdoor' => false,
            'node_type' => NodeType::Hallway,
            'label' => '2F Corridor',
            'x' => 300,
            'y' => 400,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        // Edges: Kiosk -> Hallway has is_accessible=true & is_verified_accessible=false (unverified acc warning)
        $eMain = NavEdge::query()->create([
            'map_version_id' => $version->id,
            'from_node_id' => $nKiosk->id,
            'to_node_id' => $nHall->id,
            'edge_type' => EdgeType::Hallway,
            'is_accessible' => true,
            'is_verified_accessible' => false,
            'distance' => 10.0,
            'distance_is_verified' => false,
            'instruction_text' => 'Walk down Main Hallway',
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        // Closed edge locking out public Room 102
        $eClosed = NavEdge::query()->create([
            'map_version_id' => $version->id,
            'from_node_id' => $nHall->id,
            'to_node_id' => $nRoomClosed->id,
            'edge_type' => EdgeType::Door,
            'is_accessible' => true,
            'is_verified_accessible' => true,
            'is_closed' => true,
            'distance' => 5.0,
            'distance_is_verified' => false,
            'instruction_text' => 'Enter Closed Wing Room',
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        // Public Rooms: Room 101 reachable, Room 102 unreachable (behind closed link), Room 103 missing primary_node_id (warning)
        $roomReachable = Room::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $b1->id,
            'floor_id' => $b1f1->id,
            'primary_node_id' => $nHall->id,
            'name' => 'Room 101',
            'category' => 'classroom',
            'staff_only' => false,
            'is_searchable' => true,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);
        $roomUnreachable = Room::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $b1->id,
            'floor_id' => $b1f1->id,
            'primary_node_id' => $nRoomClosed->id,
            'name' => 'Room 102',
            'category' => 'classroom',
            'staff_only' => false,
            'is_searchable' => true,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);
        $roomNoDoor = Room::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $b1->id,
            'floor_id' => $b1f1->id,
            'primary_node_id' => null,
            'name' => 'No Door Alcove',
            'category' => 'office',
            'staff_only' => false,
            'is_searchable' => true,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        $kiosk = Kiosk::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $b1->id,
            'floor_id' => $b1f1->id,
            'assigned_node_id' => $nKiosk->id,
            'code' => 'KIOSK-MAIN',
            'name' => 'Main Kiosk',
            'is_active' => true,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        return compact(
            'version', 'b1', 'b1f1', 'b1f2', 'b2', 'b2f1',
            'nKiosk', 'nHall', 'nRoomClosed', 'nOrphanHall', 'nStairStub', 'nF2Hall',
            'eMain', 'eClosed', 'roomReachable', 'roomUnreachable', 'roomNoDoor', 'kiosk',
        );
    }

    public function test_validation_detects_every_connectivity_and_missing_data_condition_and_critical_failures_block_publishing(): void
    {
        $admin = User::factory()->admin()->create();
        $editor = User::factory()->mapEditor()->create();
        $fx = $this->seedBrokenValidatedDraft($admin);

        // Guest cannot call validation or route tester endpoints
        $this->getJson("/admin/api/map-versions/{$fx['version']->id}/validation")->assertUnauthorized();

        // Validation report catches every condition cleanly (note: all entities have is_verified = true!)
        $resp = $this->actingAs($editor)
            ->getJson("/admin/api/map-versions/{$fx['version']->id}/validation")
            ->assertOk();

        $resp->assertJsonPath('can_publish', false)
            ->assertJsonPath('readiness.unverified_count', 0);

        $data = $resp->json();
        $this->assertGreaterThan(0, $data['critical_count']);
        $this->assertGreaterThan(0, $data['warning_count']);

        // Connectivity sections
        $this->assertContains($fx['nOrphanHall']->id, collect($data['connectivity']['disconnected_nodes'])->pluck('id')->all());
        $this->assertContains($fx['roomUnreachable']->id, collect($data['connectivity']['unreachable_rooms'])->pluck('id')->all());
        $this->assertContains($fx['b1f2']->id, collect($data['connectivity']['floors_without_vertical_links'])->pluck('id')->all());
        $this->assertContains($fx['b2']->id, collect($data['connectivity']['buildings_without_entrance_connections'])->pluck('id')->all());
        $this->assertContains($fx['roomNoDoor']->id, collect($data['connectivity']['destinations_without_nodes'])->pluck('id')->all());

        // Missing-data sections & agreed Option A warning rules
        $this->assertContains($fx['nOrphanHall']->id, collect($data['missing_data']['nodes_without_edges'])->pluck('id')->all());
        $this->assertContains($fx['nStairStub']->id, collect($data['missing_data']['nodes_without_edges'])->pluck('id')->all());
        $this->assertContains($fx['eMain']->id, collect($data['missing_data']['accessible_tags_without_verification']['edges'])->pluck('id')->all());

        // Documented no-link stair stub, no-door public room, and unverified accessible tag must be WARNINGs (not critical)
        $criticalCodes = collect($data['critical_failures'])->pluck('code')->all();
        $warningCodes = collect($data['warnings'])->pluck('code')->all();
        $this->assertContains('documented_stair_stub_unlinked', $warningCodes);
        $this->assertContains('public_room_without_door_node', $warningCodes);
        $this->assertContains('accessible_edge_unverified', $warningCodes);
        $this->assertContains('disconnected_node', $criticalCodes);
        $this->assertContains('unreachable_public_room', $criticalCodes);
        $this->assertContains('floor_without_vertical_or_bridge_link', $criticalCodes);
        $this->assertContains('building_without_entrance_connection', $criticalCodes);

        // CRITICAL failures MUST block publishing even when readiness.unverified_count === 0!
        $this->actingAs($admin)
            ->postJson("/admin/api/map-versions/{$fx['version']->id}/publish")
            ->assertStatus(422)
            ->assertJsonPath('validation.can_publish', false);

        // Fix every critical blocker:
        // 1) Delete orphan non-stair hallway node
        $fx['nOrphanHall']->delete();
        // 2) Open closed edge to Room 102
        $fx['eClosed']->update(['is_closed' => false]);
        // 3) Connect B1 F1 <-> B1 F2 via verified FloorConnector & Stairs edge
        $conn = FloorConnector::query()->create([
            'map_version_id' => $fx['version']->id,
            'building_id' => $fx['b1']->id,
            'name' => 'Main Stairs',
            'connector_type' => ConnectorType::Stairs,
            'is_accessible' => false,
            'is_verified_accessible' => false,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);
        FloorConnectorStop::query()->create(['floor_connector_id' => $conn->id, 'floor_id' => $fx['b1f1']->id, 'nav_node_id' => $fx['nHall']->id, 'can_go_up' => true, 'can_go_down' => false, 'is_verified' => true]);
        FloorConnectorStop::query()->create(['floor_connector_id' => $conn->id, 'floor_id' => $fx['b1f2']->id, 'nav_node_id' => $fx['nF2Hall']->id, 'can_go_up' => false, 'can_go_down' => true, 'is_verified' => true]);
        NavEdge::query()->create([
            'map_version_id' => $fx['version']->id,
            'from_node_id' => $fx['nHall']->id,
            'to_node_id' => $fx['nF2Hall']->id,
            'edge_type' => EdgeType::Stairs,
            'is_accessible' => false,
            'is_verified_accessible' => false,
            'distance' => 8.0,
            'distance_is_verified' => false,
            'instruction_text' => 'Climb Main Stairs to Second Floor',
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);
        // 4) Connect Annex Building F1 to Main Building entrance via open bridge/outdoor node
        $nB2Entry = NavNode::query()->create([
            'map_version_id' => $fx['version']->id,
            'building_id' => $fx['b2']->id,
            'floor_id' => $fx['b2f1']->id,
            'is_outdoor' => false,
            'node_type' => NodeType::BuildingEntrance,
            'label' => 'Annex Entrance',
            'x' => 120,
            'y' => 450,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);
        NavEdge::query()->create([
            'map_version_id' => $fx['version']->id,
            'from_node_id' => $fx['nKiosk']->id,
            'to_node_id' => $nB2Entry->id,
            'edge_type' => EdgeType::Door,
            'is_accessible' => true,
            'is_verified_accessible' => true,
            'distance' => 15.0,
            'distance_is_verified' => false,
            'instruction_text' => 'Cross covered walkway to Annex Building',
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        // Re-check validation -> warnings still visible, critical_count === 0, can_publish === true!
        $cleanResp = $this->actingAs($admin)
            ->getJson("/admin/api/map-versions/{$fx['version']->id}/validation")
            ->assertOk()
            ->assertJsonPath('critical_count', 0)
            ->assertJsonPath('can_publish', true);
        $this->assertGreaterThan(0, $cleanResp->json('warning_count'));

        // Publish now succeeds 200 OK!
        $this->actingAs($admin)
            ->postJson("/admin/api/map-versions/{$fx['version']->id}/publish")
            ->assertOk()
            ->assertJsonPath('version.status', MapVersionStatus::Published->value);
    }

    public function test_admin_route_tester_runs_standard_and_accessible_with_steps_and_blocking_diagnostics(): void
    {
        $admin = User::factory()->admin()->create();
        $editor = User::factory()->mapEditor()->create();
        $fx = $this->seedBrokenValidatedDraft($admin);

        // Make Main Entrance -> Room 101 accessible = unverified in accessible mode so route tester compares both!
        $testResp = $this->actingAs($editor)->postJson("/admin/api/map-versions/{$fx['version']->id}/validate-route", [
            'origin_node_id' => $fx['nKiosk']->id,
            'destination_room_ids' => [$fx['roomReachable']->id],
        ])->assertOk();

        $testResp->assertJsonPath('standard.route_found', true)
            ->assertJsonPath('accessible.route_found', false)
            ->assertJsonPath('accessible.error_code', 'NO_VERIFIED_ACCESSIBLE_ROUTE');
        $this->assertNotEmpty($testResp->json('standard.steps'));
        $this->assertSame($fx['eMain']->id, $testResp->json('accessible.blocking_links.0.edge_id'));
    }

    public function test_real_campus_structure_passes_validation_with_option_a_warnings_only(): void
    {
        Storage::fake('campus_maps');
        foreach ([
            'ADMINGroundFloor.png', 'ADMIN2ndFloor.png', 'ADMIN3rdFloor.png', 'ADMIN4thFloor.png', 'ADMIN5thFloor.png',
            'COLLEGELOWEGROUNDFLOOR.png', 'COLLEGEGroundFloor.png', 'COLLEGE2ncFloor.png', 'COLLEGE3rdFloor.png', 'COLLEGE4thFloor.png', 'COLLEGE5thFloor.png',
            'WESTWINGroundFloor.png', 'WESTWING2ndFloor.png', 'WESTWING3rdFloor.png', 'WESTWING4thFloor.png', 'WESTWING5thFloor.png', 'WESTWING6thFloor.png',
            'CENTERZONEGroundFloor.png', 'CENTERZONE2ndFloor.png', 'CENTERZONE3rdFloor.png', 'CENTERZONE4thFloor.png', 'CENTERZONE5thFloor.png',
            'EASTWINGGroundFloor.png', 'EASTWING2ndFloor.png', 'EASTWING3rdFloor.png', 'LUXEMBOURGHALL.png', 'map visualization.png',
        ] as $img) {
            Storage::disk('campus_maps')->put($img, SampleGridPngGenerator::generate(800, 600));
        }

        $admin = User::factory()->admin()->create();
        $this->artisan('findmonarchs:import-admin')->assertSuccessful();
        $version = MapVersion::query()->latest('id')->firstOrFail();
        $this->artisan('findmonarchs:import-college', ['--map-version' => $version->id])->assertSuccessful();
        $this->artisan('findmonarchs:import-westwing', ['--map-version' => $version->id])->assertSuccessful();
        $this->artisan('findmonarchs:import-centerzone', ['--map-version' => $version->id])->assertSuccessful();
        $this->artisan('findmonarchs:import-eastwing', ['--map-version' => $version->id])->assertSuccessful();
        $this->artisan('findmonarchs:import-luxembourghall', ['--map-version' => $version->id])->assertSuccessful();
        $this->artisan('findmonarchs:import-campus-overview', ['--map-version' => $version->id])->assertSuccessful();
        $this->artisan('findmonarchs:seed-draft-kiosks', ['--map-version' => $version->id])->assertSuccessful();

        $this->artisan('findmonarchs:verify-and-publish', [
            '--map-version' => $version->id,
            '--admin-id' => $admin->id,
        ])->assertSuccessful();

        /** @var MapVersionValidationService $validator */
        $validator = app(MapVersionValidationService::class);
        $report = $validator->validate($version->fresh());

        $this->assertSame(0, $report['critical_count'], json_encode($report['critical_failures']));
        $this->assertTrue($report['can_publish']);
        $this->assertGreaterThan(0, $report['warning_count']);
    }
}

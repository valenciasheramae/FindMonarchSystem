<?php

namespace Tests\Feature\Admin;

use App\Enums\MapVersionStatus;
use App\Models\Floor;
use App\Models\MapVersion;
use App\Models\NavNode;
use App\Models\User;
use App\Support\SampleGridPngGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MapEditorCrudTest extends TestCase
{
    use RefreshDatabase;

    public function test_editor_can_upload_plan_draw_room_polygon_place_nodes_edges_connectors_and_kiosk_and_persist(): void
    {
        Storage::fake('campus_maps');
        $editor = User::factory()->mapEditor()->create();

        // 1. Create Draft Version
        $versionResp = $this->actingAs($editor)->postJson('/admin/api/map-versions', [
            'label' => 'Phase 4 Persistence Verification Draft',
        ]);
        $versionResp->assertCreated();
        $versionId = (int) $versionResp->json('version.id');

        // 2. Create Building & 2 Floors
        $bldgResp = $this->actingAs($editor)->postJson("/admin/api/map-versions/{$versionId}/buildings", [
            'code' => 'TESTB',
            'name' => 'Test Building',
            'source_reference' => '[ADMIN TEST]',
        ]);
        $bldgResp->assertCreated();
        $buildingId = (int) $bldgResp->json('building.id');

        $floor1Resp = $this->actingAs($editor)->postJson("/admin/api/buildings/{$buildingId}/floors", [
            'display_name' => 'Ground Floor',
            'level_order' => 1,
            'is_not_to_scale' => true,
            'source_reference' => '[ADMIN TEST]',
        ]);
        $floor1Resp->assertCreated();
        $floor1Id = (int) $floor1Resp->json('floor.id');

        $floor2Resp = $this->actingAs($editor)->postJson("/admin/api/buildings/{$buildingId}/floors", [
            'display_name' => 'Second Floor',
            'level_order' => 2,
            'is_not_to_scale' => true,
            'source_reference' => '[ADMIN TEST]',
        ]);
        $floor2Resp->assertCreated();
        $floor2Id = (int) $floor2Resp->json('floor.id');

        // 3. Upload PNG on Floor 1
        $png = UploadedFile::fake()->createWithContent('sample.png', SampleGridPngGenerator::generate(900, 600));
        $this->actingAs($editor)
            ->postJson("/admin/api/floors/{$floor1Id}/image", ['image' => $png])
            ->assertOk()
            ->assertJsonPath('floor.image_width_px', 900);

        // 4. Create Hallway & Stairs Nodes
        $nodeHallResp = $this->actingAs($editor)->postJson("/admin/api/map-versions/{$versionId}/nodes", [
            'building_id' => $buildingId,
            'floor_id' => $floor1Id,
            'node_type' => 'hallway',
            'label' => 'Main Corridor',
            'x' => 120.5,
            'y' => 240.25,
            'source_reference' => '[ADMIN TEST]',
        ]);
        $nodeHallResp->assertCreated();
        $hallNodeId = (int) $nodeHallResp->json('nav_node.id');

        $nodeStairs1Resp = $this->actingAs($editor)->postJson("/admin/api/map-versions/{$versionId}/nodes", [
            'building_id' => $buildingId,
            'floor_id' => $floor1Id,
            'node_type' => 'stairs',
            'label' => 'Stairs 1F',
            'x' => 300,
            'y' => 240,
            'source_reference' => '[ADMIN TEST]',
        ]);
        $nodeStairs1Resp->assertCreated();
        $stairs1Id = (int) $nodeStairs1Resp->json('nav_node.id');

        $nodeStairs2Resp = $this->actingAs($editor)->postJson("/admin/api/map-versions/{$versionId}/nodes", [
            'building_id' => $buildingId,
            'floor_id' => $floor2Id,
            'node_type' => 'stairs',
            'label' => 'Stairs 2F',
            'x' => 300,
            'y' => 240,
            'source_reference' => '[ADMIN TEST]',
        ]);
        $nodeStairs2Resp->assertCreated();
        $stairs2Id = (int) $nodeStairs2Resp->json('nav_node.id');

        // 5. Connect Edge between Floor 1 nodes
        $edgeResp = $this->actingAs($editor)->postJson("/admin/api/map-versions/{$versionId}/edges", [
            'from_node_id' => $hallNodeId,
            'to_node_id' => $stairs1Id,
            'edge_type' => 'hallway',
            'is_accessible' => true,
            'instruction_text' => 'Walk east toward stairs',
            'source_reference' => '[ADMIN TEST]',
        ]);
        $edgeResp->assertCreated();

        // 6. Draw Room Polygon + Aliases + Staff-Only
        $roomResp = $this->actingAs($editor)->postJson("/admin/api/map-versions/{$versionId}/rooms", [
            'building_id' => $buildingId,
            'floor_id' => $floor1Id,
            'primary_node_id' => $hallNodeId,
            'name' => 'Faculty Office',
            'room_number' => '101',
            'category' => 'office',
            'aliases_json' => ['Teachers Lounge', 'Admin Annex'],
            'staff_only' => true,
            'hotspot_polygon_json' => [[100, 100], [200, 100], [200, 180], [100, 180]],
            'source_reference' => '[ADMIN TEST]',
        ]);
        $roomResp->assertCreated()
            ->assertJsonPath('room.staff_only', true)
            ->assertJsonPath('room.hotspot_x', 150)
            ->assertJsonPath('room.hotspot_y', 140);

        // 7. Create Multi-Floor Connector & Link Stops
        $connResp = $this->actingAs($editor)->postJson("/admin/api/map-versions/{$versionId}/connectors", [
            'building_id' => $buildingId,
            'name' => 'East Staircase',
            'connector_type' => 'stairs',
            'is_accessible' => false,
            'source_reference' => '[ADMIN TEST]',
        ]);
        $connResp->assertCreated();
        $connectorId = (int) $connResp->json('floor_connector.id');

        $this->actingAs($editor)->postJson("/admin/api/connectors/{$connectorId}/stops", [
            'floor_id' => $floor1Id,
            'nav_node_id' => $stairs1Id,
            'can_go_up' => true,
            'can_go_down' => false,
        ])->assertCreated();

        $this->actingAs($editor)->postJson("/admin/api/connectors/{$connectorId}/stops", [
            'floor_id' => $floor2Id,
            'nav_node_id' => $stairs2Id,
            'can_go_up' => false,
            'can_go_down' => true,
        ])->assertCreated();

        // 8. Assign Kiosk to Hall Node
        $kioskResp = $this->actingAs($editor)->postJson("/admin/api/map-versions/{$versionId}/kiosks", [
            'building_id' => $buildingId,
            'floor_id' => $floor1Id,
            'assigned_node_id' => $hallNodeId,
            'code' => 'KIOSK-01',
            'name' => 'Lobby Kiosk',
        ]);
        $kioskResp->assertCreated()->assertJsonPath('kiosk.assigned_node_id', $hallNodeId);

        // Deleting node while Kiosk is assigned must be rejected (422)
        $this->actingAs($editor)->deleteJson("/admin/api/nodes/{$hallNodeId}")->assertStatus(422);

        // 9. Reload full state (simulating browser refresh) and confirm all geometry & records persist
        $stateResp = $this->actingAs($editor)->getJson("/admin/api/map-versions/{$versionId}");
        $stateResp->assertOk()
            ->assertJsonCount(1, 'buildings')
            ->assertJsonCount(2, 'floors')
            ->assertJsonCount(1, 'rooms')
            ->assertJsonCount(3, 'nav_nodes')
            ->assertJsonCount(1, 'nav_edges')
            ->assertJsonCount(1, 'floor_connectors')
            ->assertJsonCount(2, 'floor_connectors.0.stops')
            ->assertJsonCount(1, 'kiosks');
    }

    public function test_sample_data_creation_and_cleanup_lifecycle(): void
    {
        Storage::fake('campus_maps');
        $admin = User::factory()->admin()->create();

        $createResp = $this->actingAs($admin)->postJson('/admin/api/map-versions/sample-data');
        $createResp->assertCreated();
        $versionId = (int) $createResp->json('version.id');

        $stateResp = $this->actingAs($admin)->getJson("/admin/api/map-versions/{$versionId}");
        $stateResp->assertOk()
            ->assertJsonPath('version.label', '[SAMPLE DATA] Phase 4 Test Sandbox')
            ->assertJsonCount(2, 'rooms')
            ->assertJsonCount(2, 'nav_nodes')
            ->assertJsonCount(1, 'nav_edges')
            ->assertJsonCount(1, 'kiosks');

        $sampleFloor = Floor::query()->where('map_version_id', $versionId)->firstOrFail();
        $sampleImagePath = (string) $sampleFloor->image_path;
        Storage::disk('campus_maps')->assertExists($sampleImagePath);

        // Non-[SAMPLE DATA] draft cannot be deleted via sample-data endpoint
        $realDraft = MapVersion::query()->create([
            'version_number' => 99,
            'label' => 'Real Production Draft',
            'status' => MapVersionStatus::Draft,
            'created_by' => $admin->id,
        ]);
        $this->actingAs($admin)
            ->deleteJson("/admin/api/map-versions/{$realDraft->id}/sample-data")
            ->assertStatus(422);

        // Deleting [SAMPLE DATA] draft removes version, nodes/rooms/kiosk, and generated PNG file
        $this->actingAs($admin)
            ->deleteJson("/admin/api/map-versions/{$versionId}/sample-data")
            ->assertOk()
            ->assertJsonPath('deleted', true);

        $this->assertDatabaseMissing('map_versions', ['id' => $versionId]);
        $this->assertSame(0, NavNode::query()->where('map_version_id', $versionId)->count());
        Storage::disk('campus_maps')->assertMissing($sampleImagePath);
    }

    public function test_editor_can_clone_published_version_into_new_editable_draft(): void
    {
        Storage::fake('campus_maps');
        $admin = User::factory()->admin()->create();
        $editor = User::factory()->mapEditor()->create();

        // Build and verify a minimal draft -> publish it as v1
        $v1Resp = $this->actingAs($admin)->postJson('/admin/api/map-versions', ['label' => 'Campus Live v1'])->assertCreated();
        $v1Id = (int) $v1Resp->json('version.id');

        $bldg = $this->actingAs($admin)->postJson("/admin/api/map-versions/{$v1Id}/buildings", [
            'code' => 'MAIN',
            'name' => 'Main Building',
            'source_reference' => '[TEST]',
        ])->assertCreated()->json('building');

        $floor = $this->actingAs($admin)->postJson("/admin/api/buildings/{$bldg['id']}/floors", [
            'display_name' => 'GROUND FLOOR',
            'level_order' => 1,
            'is_not_to_scale' => true,
            'source_reference' => '[TEST]',
        ])->assertCreated()->json('floor');

        $n1 = $this->actingAs($admin)->postJson("/admin/api/map-versions/{$v1Id}/nodes", [
            'building_id' => $bldg['id'],
            'floor_id' => $floor['id'],
            'node_type' => 'hallway',
            'label' => 'Hall 1',
            'x' => 100,
            'y' => 200,
            'source_reference' => '[TEST]',
        ])->assertCreated()->json('nav_node');

        $n2 = $this->actingAs($admin)->postJson("/admin/api/map-versions/{$v1Id}/nodes", [
            'building_id' => $bldg['id'],
            'floor_id' => $floor['id'],
            'node_type' => 'room_entry',
            'label' => 'Room Door',
            'x' => 220,
            'y' => 200,
            'source_reference' => '[TEST]',
        ])->assertCreated()->json('nav_node');

        $this->actingAs($admin)->postJson("/admin/api/map-versions/{$v1Id}/edges", [
            'from_node_id' => $n1['id'],
            'to_node_id' => $n2['id'],
            'edge_type' => 'hallway',
            'is_accessible' => true,
            'instruction_text' => 'Walk east',
            'source_reference' => '[TEST]',
        ])->assertCreated();

        $this->actingAs($admin)->postJson("/admin/api/map-versions/{$v1Id}/rooms", [
            'building_id' => $bldg['id'],
            'floor_id' => $floor['id'],
            'primary_node_id' => $n2['id'],
            'name' => 'Registrar Office',
            'category' => 'office',
            'hotspot_x' => 240,
            'hotspot_y' => 160,
            'source_reference' => '[TEST]',
        ])->assertCreated();

        $this->actingAs($admin)->postJson("/admin/api/map-versions/{$v1Id}/kiosks", [
            'building_id' => $bldg['id'],
            'floor_id' => $floor['id'],
            'assigned_node_id' => $n1['id'],
            'code' => 'KIOSK-MAIN',
            'name' => 'Main Kiosk',
        ])->assertCreated();

        $this->actingAs($admin)->patchJson("/admin/api/map-versions/{$v1Id}/verify-scope", [
            'scope' => 'floor',
            'floor_id' => $floor['id'],
        ])->assertOk();

        $this->actingAs($admin)->postJson("/admin/api/map-versions/{$v1Id}/publish")->assertOk();

        // Published v1 must reject direct node edits
        $this->actingAs($editor)->patchJson("/admin/api/nodes/{$n1['id']}", ['x' => 150])->assertStatus(422);

        // Clone v1 -> new Draft v2
        $cloneResp = $this->actingAs($editor)->postJson("/admin/api/map-versions/{$v1Id}/clone", [
            'label' => 'Draft v2 Label Fix',
        ]);
        $cloneResp->assertCreated()
            ->assertJsonPath('version.status', MapVersionStatus::Draft->value)
            ->assertJsonPath('version.version_number', 2);

        $v2Id = (int) $cloneResp->json('version.id');
        $v2State = $this->actingAs($editor)->getJson("/admin/api/map-versions/{$v2Id}")->assertOk();
        $v2State->assertJsonCount(1, 'buildings')
            ->assertJsonCount(1, 'floors')
            ->assertJsonCount(2, 'nav_nodes')
            ->assertJsonCount(1, 'nav_edges')
            ->assertJsonCount(1, 'rooms')
            ->assertJsonCount(1, 'kiosks');

        // Cloned v2 node MUST be editable while original v1 remains untouched and published
        $v2NodeId = (int) $v2State->json('nav_nodes.0.id');
        $this->assertNotSame($n1['id'], $v2NodeId);
        $this->actingAs($editor)->patchJson("/admin/api/nodes/{$v2NodeId}", ['x' => 175])->assertOk();
        $this->assertSame(MapVersionStatus::Published, MapVersion::findOrFail($v1Id)->status);
    }
}

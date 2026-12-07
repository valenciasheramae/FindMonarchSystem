<?php

namespace Tests\Feature\Admin;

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
use App\Support\SampleGridPngGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VersionHistoryAndRollbackTest extends TestCase
{
    use RefreshDatabase;

    private function seedReadyCampusV1(User $admin): array
    {
        Storage::fake('campus_maps');
        Storage::disk('campus_maps')->put('map visualization.png', SampleGridPngGenerator::generate(733, 721));
        Storage::disk('campus_maps')->put('v1_f1.png', SampleGridPngGenerator::generate(900, 600));

        $v1 = MapVersion::query()->create([
            'version_number' => 1,
            'label' => 'Initial Baseline Campus v1',
            'status' => MapVersionStatus::Draft,
            'created_by' => $admin->id,
        ]);

        $b1 = Building::query()->create([
            'map_version_id' => $v1->id,
            'code' => 'MAIN',
            'name' => 'Main Building',
            'has_indoor_plans' => true,
            'source_reference' => '[V1]',
            'is_verified' => true,
        ]);

        $f1 = Floor::query()->create([
            'map_version_id' => $v1->id,
            'building_id' => $b1->id,
            'display_name' => 'GROUND FLOOR',
            'level_order' => 1,
            'image_disk' => 'campus_maps',
            'image_path' => 'v1_f1.png',
            'image_width_px' => 900,
            'image_height_px' => 600,
            'is_not_to_scale' => true,
            'source_reference' => '[V1]',
            'is_verified' => true,
        ]);

        $n1 = NavNode::query()->create([
            'map_version_id' => $v1->id,
            'building_id' => $b1->id,
            'floor_id' => $f1->id,
            'is_outdoor' => false,
            'node_type' => NodeType::BuildingEntrance,
            'label' => 'Main Entrance',
            'x' => 100,
            'y' => 450,
            'source_reference' => '[V1]',
            'is_verified' => true,
        ]);

        $n2 = NavNode::query()->create([
            'map_version_id' => $v1->id,
            'building_id' => $b1->id,
            'floor_id' => $f1->id,
            'is_outdoor' => false,
            'node_type' => NodeType::RoomEntry,
            'label' => 'Office Door',
            'x' => 400,
            'y' => 450,
            'source_reference' => '[V1]',
            'is_verified' => true,
        ]);

        $edge = NavEdge::query()->create([
            'map_version_id' => $v1->id,
            'from_node_id' => $n1->id,
            'to_node_id' => $n2->id,
            'edge_type' => EdgeType::Hallway,
            'is_accessible' => true,
            'is_verified_accessible' => true,
            'distance' => 14.0,
            'distance_is_verified' => false,
            'instruction_text' => 'Walk along Main Hallway',
            'source_reference' => '[V1]',
            'is_verified' => true,
        ]);

        $room = Room::query()->create([
            'map_version_id' => $v1->id,
            'building_id' => $b1->id,
            'floor_id' => $f1->id,
            'primary_node_id' => $n2->id,
            'name' => 'V1 Original Office',
            'room_number' => '101',
            'category' => 'office',
            'staff_only' => false,
            'is_searchable' => true,
            'hotspot_x' => 420,
            'hotspot_y' => 400,
            'source_reference' => '[V1]',
            'is_verified' => true,
        ]);

        $kiosk = Kiosk::query()->create([
            'map_version_id' => $v1->id,
            'building_id' => $b1->id,
            'floor_id' => $f1->id,
            'assigned_node_id' => $n1->id,
            'code' => 'KIOSK-MAIN',
            'name' => 'Lobby Kiosk',
            'is_active' => true,
            'source_reference' => '[V1]',
            'is_verified' => true,
        ]);

        return compact('v1', 'b1', 'f1', 'n1', 'n2', 'edge', 'room', 'kiosk');
    }

    private function seedThreeVersionLifecycle(User $admin, User $editor): array
    {
        $fx = $this->seedReadyCampusV1($admin);
        $this->actingAs($admin)->postJson("/admin/api/map-versions/{$fx['v1']->id}/publish")->assertOk();

        // Editor creates Draft v2, edits room name, verifies, and Admin publishes v2 (archiving v1)
        $v2Id = (int) $this->actingAs($editor)->postJson("/admin/api/map-versions/{$fx['v1']->id}/clone", [
            'label' => 'Spring Revision v2',
        ])->assertCreated()->json('version.id');
        $v2 = MapVersion::query()->findOrFail($v2Id);

        $v2Floor = Floor::query()->where('map_version_id', $v2->id)->firstOrFail();
        $v2Room = Room::query()->where('map_version_id', $v2->id)->firstOrFail();
        $this->actingAs($editor)->patchJson("/admin/api/rooms/{$v2Room->id}", ['name' => 'V2 Updated Office'])->assertOk();
        $this->actingAs($editor)->patchJson("/admin/api/map-versions/{$v2->id}/verify-scope", [
            'scope' => 'floor',
            'floor_id' => $v2Floor->id,
        ])->assertOk();
        $this->actingAs($admin)->postJson("/admin/api/map-versions/{$v2->id}/publish")->assertOk();

        // Editor clones v2 into an unfinished Draft v3
        $v3Id = (int) $this->actingAs($editor)->postJson("/admin/api/map-versions/{$v2->id}/clone", [
            'label' => 'Work In Progress Draft v3',
        ])->assertCreated()->json('version.id');
        $v3 = MapVersion::query()->findOrFail($v3Id);
        $v3Room = Room::query()->where('map_version_id', $v3->id)->firstOrFail();
        $this->actingAs($editor)->patchJson("/admin/api/rooms/{$v3Room->id}", ['name' => 'V3 Draft Office'])->assertOk();
        auth()->logout();

        return [
            'v1' => $fx['v1']->fresh(),
            'v2' => $v2->fresh(),
            'v3' => $v3->fresh(),
            'v2Node1' => NavNode::query()->where('map_version_id', $v2->id)->where('label', 'Main Entrance')->firstOrFail(),
            'v2Room' => $v2Room->fresh(),
            'v2Kiosk' => Kiosk::query()->where('map_version_id', $v2->id)->firstOrFail(),
        ];
    }

    public function test_admin_and_map_editor_can_view_complete_version_history_and_system_summary(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Alice Admin']);
        $editor = User::factory()->mapEditor()->create(['name' => 'Bob Editor']);
        $history = $this->seedThreeVersionLifecycle($admin, $editor);

        foreach ([$editor, $admin] as $actor) {
            $resp = $this->actingAs($actor)->getJson('/admin/api/map-versions')->assertOk();
            $resp->assertJsonCount(3, 'versions');
            $resp->assertJsonPath('versions.0.version_number', 3);
            $resp->assertJsonPath('versions.0.status', MapVersionStatus::Draft->value);
            $resp->assertJsonPath('versions.0.creator.name', 'Bob Editor');
            $resp->assertJsonPath('versions.0.cloned_from_version_id', $history['v2']->id);
            $resp->assertJsonPath('versions.0.rooms_count', 1);
            $resp->assertJsonPath('versions.0.kiosks_count', 1);

            $resp->assertJsonPath('versions.1.version_number', 2);
            $resp->assertJsonPath('versions.1.status', MapVersionStatus::Published->value);
            $resp->assertJsonPath('versions.1.publisher.name', 'Alice Admin');

            $resp->assertJsonPath('versions.2.version_number', 1);
            $resp->assertJsonPath('versions.2.status', MapVersionStatus::Archived->value);
            $resp->assertJsonPath('permissions.can_publish', $actor->isAdmin());
        }

        // /admin/system shows Version History & Rollback summary card for Administrators only
        $this->actingAs($editor)->get('/admin/system')->assertForbidden();
        $this->actingAs($admin)
            ->get('/admin/system')
            ->assertOk()
            ->assertSee('System &amp; Publishing Controls', false)
            ->assertSee('Spring Revision v2')
            ->assertSee('Initial Baseline Campus v1')
            ->assertSee('Work In Progress Draft v3');
    }

    public function test_rollback_publishes_archived_content_as_new_version_without_deleting_newer_versions(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Alice Admin']);
        $editor = User::factory()->mapEditor()->create(['name' => 'Bob Editor']);
        $history = $this->seedThreeVersionLifecycle($admin, $editor);

        // Start a mobile QR session on live Published v2 BEFORE rolling back to v1
        $qrV2 = $this->postJson('/api/public/navigation-sessions', [
            'origin_node_id' => $history['v2Node1']->id,
            'destination_room_ids' => [$history['v2Room']->id],
            'kiosk_id' => $history['v2Kiosk']->id,
        ])->assertCreated();
        $v2Token = $qrV2->json('token');

        // Roll back to Archived v1 -> MUST publish v1 content as brand-new v4 without deleting v2 or v3!
        $rollbackResp = $this->actingAs($admin)
            ->postJson("/admin/api/map-versions/{$history['v1']->id}/rollback", [
                'notes' => 'Reverting V2 office edit back to verified V1 layout',
            ])
            ->assertCreated();

        $rollbackResp
            ->assertJsonPath('version.version_number', 4)
            ->assertJsonPath('version.status', MapVersionStatus::Published->value)
            ->assertJsonPath('version.published_by', $admin->id)
            ->assertJsonPath('version.cloned_from_version_id', $history['v1']->id)
            ->assertJsonPath('version.rolled_back_from_version_id', $history['v1']->id)
            ->assertJsonPath('rolled_back_from.id', $history['v1']->id)
            ->assertJsonPath('replaced_version.id', $history['v2']->id);

        $v4Id = (int) $rollbackResp->json('version.id');
        $v4 = MapVersion::query()->findOrFail($v4Id);

        // All 4 versions exist intact: v1 Archived, v2 Archived (NOT deleted!), v3 Draft (untouched!), v4 Published
        $this->assertSame(4, MapVersion::query()->count());
        $this->assertSame(1, MapVersion::query()->where('status', MapVersionStatus::Published->value)->count());
        $this->assertSame(MapVersionStatus::Archived, $history['v1']->fresh()->status);
        $this->assertSame(MapVersionStatus::Archived, $history['v2']->fresh()->status);
        $this->assertSame(MapVersionStatus::Draft, $history['v3']->fresh()->status);
        $this->assertSame(
            'V2 Updated Office',
            Room::query()->where('map_version_id', $history['v2']->id)->value('name'),
        );
        $this->assertSame(
            'V3 Draft Office',
            Room::query()->where('map_version_id', $history['v3']->id)->value('name'),
        );
        $this->assertSame(
            'V1 Original Office',
            Room::query()->where('map_version_id', $v4->id)->value('name'),
        );
        $this->assertSame(2, $v4->validation_summary_json['lineage']['replaced_version_number'] ?? null);
        auth()->logout();

        // Kiosks / public search now serve new Published v4 (restored v1 content)
        $this->getJson('/api/public/rooms?q=Original')
            ->assertOk()
            ->assertJsonPath('map_version_id', $v4->id)
            ->assertJsonCount(1, 'rooms');
        $this->getJson('/api/public/rooms?q=V2%20Updated')
            ->assertOk()
            ->assertJsonCount(0, 'rooms');

        // Existing mobile QR session on v2 remains cleanly pinned to Archived v2!
        $this->getJson("/api/public/navigation-sessions/{$v2Token}")
            ->assertOk()
            ->assertJsonPath('map_version_id', $history['v2']->id);
        $this->getJson("/api/public/rooms?q=Updated&session={$v2Token}")
            ->assertOk()
            ->assertJsonPath('map_version_id', $history['v2']->id)
            ->assertJsonCount(1, 'rooms');

        // Sequential rollback: Admin can roll back to Archived v2 -> creates v5!
        $v5Resp = $this->actingAs($admin)
            ->postJson("/admin/api/map-versions/{$history['v2']->id}/rollback")
            ->assertCreated();
        $v5Resp
            ->assertJsonPath('version.version_number', 5)
            ->assertJsonPath('version.status', MapVersionStatus::Published->value)
            ->assertJsonPath('version.rolled_back_from_version_id', $history['v2']->id);
        $this->assertSame(MapVersionStatus::Archived, $v4->fresh()->status);
        $this->assertSame(5, MapVersion::query()->count());
    }

    public function test_rollback_enforces_admin_role_eligibility_and_atomic_validation_gate(): void
    {
        $admin = User::factory()->admin()->create();
        $editor = User::factory()->mapEditor()->create();
        $history = $this->seedThreeVersionLifecycle($admin, $editor);

        // Guest blocked
        $this->postJson("/admin/api/map-versions/{$history['v1']->id}/rollback")->assertUnauthorized();
        $this->post("/admin/api/map-versions/{$history['v1']->id}/rollback")->assertRedirect('/login');

        // Map Editor strictly forbidden (403 with clear Administrator message)
        $editorResp = $this->actingAs($editor)
            ->postJson("/admin/api/map-versions/{$history['v1']->id}/rollback")
            ->assertForbidden();
        $this->assertStringContainsString('Administrator', (string) $editorResp->json('message'));
        $this->assertSame(3, MapVersion::query()->count());
        $this->assertSame(MapVersionStatus::Published, $history['v2']->fresh()->status);

        // Reject rollback on currently Published version, Draft version, or [SAMPLE DATA]
        $this->actingAs($admin)
            ->postJson("/admin/api/map-versions/{$history['v2']->id}/rollback")
            ->assertStatus(422);
        $this->actingAs($admin)
            ->postJson("/admin/api/map-versions/{$history['v3']->id}/rollback")
            ->assertStatus(422);

        $sampleId = (int) $this->actingAs($admin)
            ->postJson('/admin/api/map-versions/sample-data')
            ->assertCreated()
            ->json('version.id');
        $this->actingAs($admin)
            ->postJson("/admin/api/map-versions/{$sampleId}/rollback")
            ->assertStatus(422);

        // Atomic validation check: if archived snapshot violates D-2/validation (simulated legacy incomplete data),
        // rollback aborts cleanly with 422 and leaves zero orphan versions while v2 stays live!
        DB::table('kiosks')->where('map_version_id', $history['v1']->id)->update(['is_verified' => false]);
        $beforeCount = MapVersion::query()->count();

        $this->actingAs($admin)
            ->postJson("/admin/api/map-versions/{$history['v1']->id}/rollback")
            ->assertStatus(422);

        $this->assertSame($beforeCount, MapVersion::query()->count());
        $this->assertSame(MapVersionStatus::Published, $history['v2']->fresh()->status);
    }
}

<?php

namespace Tests\Feature\Admin;

use App\Enums\EdgeType;
use App\Enums\MapVersionStatus;
use App\Enums\NodeType;
use App\Models\Building;
use App\Models\Floor;
use App\Models\FloorConnector;
use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\Room;
use App\Models\User;
use App\Services\MapVersionCloneService;
use App\Support\SampleGridPngGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

class DraftPublishedIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function seedPublishedV1(User $admin): array
    {
        Storage::fake('campus_maps');
        Storage::disk('campus_maps')->put('v1_f1.png', SampleGridPngGenerator::generate(900, 600));
        Storage::disk('campus_maps')->put('map visualization.png', SampleGridPngGenerator::generate(733, 721));

        $v1 = MapVersion::query()->create([
            'version_number' => 1,
            'label' => 'Published Baseline v1',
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
            'label' => 'Registrar Entry',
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
            'distance' => 15.0,
            'distance_is_verified' => false,
            'instruction_text' => 'Walk down V1 hallway to Registrar',
            'source_reference' => '[V1]',
            'is_verified' => true,
        ]);

        $room = Room::query()->create([
            'map_version_id' => $v1->id,
            'building_id' => $b1->id,
            'floor_id' => $f1->id,
            'primary_node_id' => $n2->id,
            'name' => 'V1 Registrar Office',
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
            'code' => 'KIOSK-V1',
            'name' => 'V1 Lobby Kiosk',
            'is_active' => true,
            'source_reference' => '[V1]',
            'is_verified' => true,
        ]);

        $this->actingAs($admin)->postJson("/admin/api/map-versions/{$v1->id}/publish")->assertOk();
        auth()->logout();
        $v1 = $v1->fresh();

        return compact('v1', 'b1', 'f1', 'n1', 'n2', 'edge', 'room', 'kiosk');
    }

    public function test_all_edits_target_draft_and_published_and_archived_versions_are_strictly_immutable(): void
    {
        $admin = User::factory()->admin()->create();
        $editor = User::factory()->mapEditor()->create();
        $fx = $this->seedPublishedV1($admin);

        // 1. Clone Published v1 -> Editable Draft v2
        /** @var MapVersionCloneService $cloner */
        $cloner = app(MapVersionCloneService::class);
        $v2 = $cloner->cloneToDraft($fx['v1'], $editor->id, 'Draft v2 Labels Fix');

        $v2Floor = Floor::query()->where('map_version_id', $v2->id)->firstOrFail();
        $v2Node = NavNode::query()->where('map_version_id', $v2->id)->where('label', 'Registrar Entry')->firstOrFail();
        $v2Room = Room::query()->where('map_version_id', $v2->id)->firstOrFail();
        $v2Edge = NavEdge::query()->where('map_version_id', $v2->id)->firstOrFail();

        // 2. Edit Draft v2 node coordinates, room name, edge instruction, calibration, and floor PNG
        $this->actingAs($editor)->patchJson("/admin/api/nodes/{$v2Node->id}", ['x' => 525])->assertOk();
        $this->actingAs($editor)->patchJson("/admin/api/rooms/{$v2Room->id}", ['name' => 'V2 Updated Registrar'])->assertOk();
        $this->actingAs($editor)->patchJson("/admin/api/edges/{$v2Edge->id}", ['instruction_text' => 'Walk east along V2 corridor'])->assertOk();
        $this->actingAs($editor)->patchJson("/admin/api/floors/{$v2Floor->id}/calibration", [
            'point_a' => ['x' => 10, 'y' => 10],
            'point_b' => ['x' => 110, 'y' => 10],
            'reference_meters' => 10,
            'is_not_to_scale' => true,
            'scale_verified' => false,
        ])->assertOk();
        $png2 = UploadedFile::fake()->createWithContent('v2.png', SampleGridPngGenerator::generate(1024, 700));
        $this->actingAs($editor)->postJson("/admin/api/floors/{$v2Floor->id}/image", ['image' => $png2])->assertOk();

        // Published v1 and its image must remain untouched!
        $this->assertEqualsWithDelta(400.0, (float) $fx['n2']->fresh()->x, 0.001);
        $this->assertSame('V1 Registrar Office', $fx['room']->fresh()->name);
        $this->assertSame('Walk down V1 hallway to Registrar', $fx['edge']->fresh()->instruction_text);
        Storage::disk('campus_maps')->assertExists('v1_f1.png');

        // 3. HTTP mutations against Published v1 must fail cleanly (422)
        $this->actingAs($admin)->patchJson("/admin/api/nodes/{$fx['n1']->id}", ['x' => 250])->assertStatus(422);
        $this->actingAs($admin)->patchJson("/admin/api/edges/{$fx['edge']->id}", ['distance' => 99])->assertStatus(422);
        $this->actingAs($admin)->patchJson("/admin/api/rooms/{$fx['room']->id}", ['name' => 'Tampered'])->assertStatus(422);
        $this->actingAs($admin)->deleteJson("/admin/api/kiosks/{$fx['kiosk']->id}")->assertStatus(422);
        $this->actingAs($admin)->patchJson("/admin/api/floors/{$fx['f1']->id}/calibration", [
            'point_a' => ['x' => 0, 'y' => 0],
            'point_b' => ['x' => 50, 'y' => 0],
            'reference_meters' => 5,
            'is_not_to_scale' => true,
            'scale_verified' => false,
        ])->assertStatus(422);

        // 4. Direct Eloquent Model mutations / deletions against Published v1 must ALSO fail!
        foreach ([
            fn () => $fx['n1']->update(['x' => 999]),
            fn () => $fx['n1']->delete(),
            fn () => $fx['room']->update(['name' => 'DirectTamper']),
            fn () => $fx['edge']->update(['distance' => 1.0]),
            fn () => $fx['f1']->update(['display_name' => 'TAMPERED FLOOR']),
            fn () => $fx['b1']->update(['name' => 'Tampered Building']),
            fn () => $fx['kiosk']->delete(),
            fn () => NavNode::query()->create([
                'map_version_id' => $fx['v1']->id,
                'building_id' => $fx['b1']->id,
                'floor_id' => $fx['f1']->id,
                'node_type' => NodeType::Hallway,
                'x' => 50,
                'y' => 50,
                'source_reference' => '[BYPASS]',
            ]),
            fn () => $fx['v1']->update(['label' => 'Renamed Live Version']),
            fn () => $fx['v1']->update(['status' => MapVersionStatus::Draft]),
            fn () => $fx['v1']->delete(),
        ] as $illegalMutation) {
            try {
                $illegalMutation();
                $this->fail('Expected Published version mutation/deletion to be blocked at model layer.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_publishing_draft_v2_archives_v1_preserves_history_and_isolates_kiosks_and_phones(): void
    {
        $admin = User::factory()->admin()->create();
        $fx = $this->seedPublishedV1($admin);

        // Create an active QR session on Published v1 BEFORE v2 even exists
        $qrV1 = $this->postJson('/api/public/navigation-sessions', [
            'origin_node_id' => $fx['n1']->id,
            'destination_room_ids' => [$fx['room']->id],
            'route_mode' => 'accessible',
            'kiosk_id' => $fx['kiosk']->id,
        ])->assertCreated();
        $v1Token = $qrV1->json('token');

        // Clone to Draft v2, rename room & add a Draft-only room + Kiosk
        /** @var MapVersionCloneService $cloner */
        $cloner = app(MapVersionCloneService::class);
        $v2 = $cloner->cloneToDraft($fx['v1'], $admin->id, 'Draft v2');

        $v2Bldg = Building::query()->where('map_version_id', $v2->id)->firstOrFail();
        $v2Floor = Floor::query()->where('map_version_id', $v2->id)->firstOrFail();
        $v2Node1 = NavNode::query()->where('map_version_id', $v2->id)->where('label', 'Main Entrance')->firstOrFail();
        $v2Node2 = NavNode::query()->where('map_version_id', $v2->id)->where('label', 'Registrar Entry')->firstOrFail();
        $v2Room = Room::query()->where('map_version_id', $v2->id)->firstOrFail();

        $this->actingAs($admin)->patchJson("/admin/api/rooms/{$v2Room->id}", ['name' => 'V2 Office Preview'])->assertOk();
        $draftOnlyKiosk = Kiosk::query()->create([
            'map_version_id' => $v2->id,
            'building_id' => $v2Bldg->id,
            'floor_id' => $v2Floor->id,
            'assigned_node_id' => $v2Node1->id,
            'code' => 'KIOSK-V2ONLY',
            'name' => 'V2 Preview Kiosk',
            'is_active' => true,
            'source_reference' => '[V2]',
            'is_verified' => true,
        ]);
        auth()->logout();

        // While v2 is still DRAFT: public /, /kiosk, and /api/public/* MUST read ONLY v1 (never v2, even with ?session= or ?preview_draft=1!)
        $this->getJson('/api/public/rooms?q=V2%20Office')
            ->assertOk()
            ->assertJsonCount(0, 'rooms');

        $this->getJson("/api/public/rooms?q=Registrar&session={$v1Token}")
            ->assertOk()
            ->assertJsonPath('map_version_id', $fx['v1']->id);

        $this->get('/kiosk/KIOSK-V2ONLY')->assertNotFound();
        $this->get("/map-assets/floors/{$v2Floor->id}")->assertForbidden();
        $this->get("/kiosk?preview_draft=1&draft_version_id={$v2->id}")->assertForbidden();

        // Kiosk route / QR session rejecting cross-version v2 kiosk/node while v1 is published
        $this->postJson('/api/public/routes', [
            'origin_node_id' => $fx['n1']->id,
            'destination_room_ids' => [$fx['room']->id],
            'kiosk_id' => $draftOnlyKiosk->id,
        ])->assertStatus(422);

        // Verify remaining modified entities on Draft v2 and publish v2 live!
        $this->actingAs($admin)->patchJson("/admin/api/map-versions/{$v2->id}/verify-scope", [
            'scope' => 'floor',
            'floor_id' => $v2Floor->id,
        ])->assertOk();
        $this->actingAs($admin)->postJson("/admin/api/map-versions/{$v2->id}/publish")
            ->assertOk()
            ->assertJsonPath('version.status', MapVersionStatus::Published->value);
        auth()->logout();

        // Check database history: v1 is Archived (NOT deleted; all entities preserved!), v2 is sole Published version
        $this->assertSame(MapVersionStatus::Archived, $fx['v1']->fresh()->status);
        $this->assertSame(1, MapVersion::query()->where('status', MapVersionStatus::Published->value)->count());
        $this->assertSame(1, Room::query()->where('map_version_id', $fx['v1']->id)->count());

        // Archived v1 cannot be modified, published directly, or deleted
        foreach ([
            fn () => $fx['v1']->fresh()->update(['status' => MapVersionStatus::Published]),
            fn () => $fx['v1']->fresh()->update(['status' => MapVersionStatus::Draft]),
            fn () => $fx['v1']->fresh()->update(['notes' => 'Tamper archived']),
            fn () => $fx['v1']->fresh()->delete(),
            fn () => $fx['room']->fresh()->update(['name' => 'Archived tamper']),
        ] as $archivedBypass) {
            try {
                $archivedBypass();
                $this->fail('Expected Archived version mutation/deletion to fail.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Now public kiosks, homepage, and newly generated routes/QR sessions strictly use Published v2 ONLY
        // Even if ?session={v1Token} is passed to /kiosk or /api/public/routes!
        $this->get('/')->assertOk()->assertSee('V2');
        $kioskV2Html = $this->get("/kiosk/KIOSK-V2ONLY?session={$v1Token}")->assertOk()->getContent();
        $this->assertStringNotContainsString('"name":"V1 Registrar Office"', html_entity_decode($kioskV2Html, ENT_QUOTES));

        $pubRoomsV2 = $this->getJson('/api/public/rooms?q=V2%20Office')->assertOk();
        $pubRoomsV2->assertJsonPath('map_version_id', $v2->id)->assertJsonCount(1, 'rooms');

        $kioskRouteWithStaleQuery = $this->postJson("/api/public/routes?session={$v1Token}", [
            'origin_node_id' => $v2Node1->id,
            'destination_room_ids' => [$v2Room->id],
            'kiosk_id' => $draftOnlyKiosk->id,
        ])->assertOk();
        $kioskRouteWithStaleQuery->assertJsonPath('map_version_id', $v2->id);

        // Meanwhile, existing phone QR session /nav/{v1Token} remains pinned to Archived v1 & its v1 floor plan!
        $this->getJson("/api/public/navigation-sessions/{$v1Token}")
            ->assertOk()
            ->assertJsonPath('map_version_id', $fx['v1']->id)
            ->assertJsonPath('route.destinations.0.name', 'V1 Registrar Office');
        $this->get("/map-assets/floors/{$fx['f1']->id}?session={$v1Token}")->assertOk();
    }
}

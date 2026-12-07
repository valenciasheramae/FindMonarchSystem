<?php

namespace Tests\Feature\Admin;

use App\Enums\EdgeType;
use App\Enums\MapVersionStatus;
use App\Enums\NodeType;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Floor;
use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\Room;
use App\Models\User;
use App\Services\MapVersionReadinessService;
use App\Services\MapVersionValidationService;
use App\Services\MapVersionVerificationService;
use App\Support\SampleGridPngGenerator;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

class PublishingPermissionTest extends TestCase
{
    use RefreshDatabase;

    private function seedVerifiedReadyDraft(User $creator, int $versionNumber = 1): array
    {
        Storage::fake('campus_maps');
        Storage::disk('campus_maps')->put('map visualization.png', SampleGridPngGenerator::generate(733, 721));
        Storage::disk('campus_maps')->put("v{$versionNumber}_f1.png", SampleGridPngGenerator::generate(900, 600));

        $version = MapVersion::query()->create([
            'version_number' => $versionNumber,
            'label' => "Draft Map v{$versionNumber}",
            'status' => MapVersionStatus::Draft,
            'created_by' => $creator->id,
        ]);

        $building = Building::query()->create([
            'map_version_id' => $version->id,
            'code' => 'MAIN',
            'name' => 'Main Building',
            'has_indoor_plans' => true,
            'source_reference' => '[CP-028 TEST]',
            'is_verified' => true,
        ]);

        $floor = Floor::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'display_name' => 'GROUND FLOOR',
            'level_order' => 1,
            'image_disk' => 'campus_maps',
            'image_path' => "v{$versionNumber}_f1.png",
            'image_width_px' => 900,
            'image_height_px' => 600,
            'is_not_to_scale' => true,
            'source_reference' => '[CP-028 TEST]',
            'is_verified' => true,
        ]);

        $n1 = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'is_outdoor' => false,
            'node_type' => NodeType::BuildingEntrance,
            'label' => 'Main Entrance',
            'x' => 100,
            'y' => 450,
            'source_reference' => '[CP-028 TEST]',
            'is_verified' => true,
        ]);

        $n2 = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'is_outdoor' => false,
            'node_type' => NodeType::RoomEntry,
            'label' => 'Registrar Door',
            'x' => 400,
            'y' => 450,
            'source_reference' => '[CP-028 TEST]',
            'is_verified' => true,
        ]);

        $edge = NavEdge::query()->create([
            'map_version_id' => $version->id,
            'from_node_id' => $n1->id,
            'to_node_id' => $n2->id,
            'edge_type' => EdgeType::Hallway,
            'is_accessible' => true,
            'is_verified_accessible' => true,
            'distance' => 12.0,
            'distance_is_verified' => false,
            'instruction_text' => 'Walk east down main hallway',
            'source_reference' => '[CP-028 TEST]',
            'is_verified' => true,
        ]);

        $room = Room::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'primary_node_id' => $n2->id,
            'name' => 'Registrar Office',
            'room_number' => '101',
            'category' => 'office',
            'staff_only' => false,
            'is_searchable' => true,
            'hotspot_x' => 420,
            'hotspot_y' => 410,
            'source_reference' => '[CP-028 TEST]',
            'is_verified' => true,
        ]);

        $kiosk = Kiosk::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'assigned_node_id' => $n1->id,
            'code' => "KIOSK-V{$versionNumber}",
            'name' => 'Main Kiosk',
            'is_active' => true,
            'source_reference' => '[CP-028 TEST]',
            'is_verified' => true,
        ]);

        return compact('version', 'building', 'floor', 'n1', 'n2', 'edge', 'room', 'kiosk');
    }

    public function test_guest_and_inactive_users_cannot_publish_or_be_attributed_as_publisher(): void
    {
        $admin = User::factory()->admin()->create();
        $inactiveAdmin = User::factory()->admin()->inactive()->create();
        $fx = $this->seedVerifiedReadyDraft($admin);
        $draft = $fx['version'];

        $this->postJson("/admin/api/map-versions/{$draft->id}/publish")->assertUnauthorized();
        $this->post("/admin/api/map-versions/{$draft->id}/publish")->assertRedirect('/login');

        // Deactivated admin cannot hit publish even if authenticated earlier
        $this->actingAs($inactiveAdmin)
            ->postJson("/admin/api/map-versions/{$draft->id}/publish")
            ->assertForbidden();
        auth()->logout();

        // Service layer rejects inactive administrator attribution
        try {
            app(MapVersionVerificationService::class)->publishVersion(
                $draft,
                $inactiveAdmin->id,
                app(MapVersionReadinessService::class),
                app(MapVersionValidationService::class),
            );
            $this->fail('Expected service layer to reject inactive administrator attribution.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        // Model layer rejects inactive administrator or missing published_by attribution
        foreach ([null, $inactiveAdmin->id] as $badActorId) {
            try {
                $draft->fresh()->update([
                    'status' => MapVersionStatus::Published,
                    'published_by' => $badActorId,
                    'published_at' => now(),
                ]);
                $this->fail('Expected MapVersion model hook to block non-active-admin publish attribution.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(MapVersionStatus::Draft, $draft->fresh()->status);
    }

    public function test_map_editor_can_save_clone_edit_and_verify_drafts_but_is_strictly_blocked_from_publishing(): void
    {
        $admin = User::factory()->admin()->create();
        $editor = User::factory()->mapEditor()->create();

        // Publish baseline v1 cleanly as Administrator
        $v1Fx = $this->seedVerifiedReadyDraft($admin, 1);
        $this->actingAs($admin)
            ->postJson("/admin/api/map-versions/{$v1Fx['version']->id}/publish")
            ->assertOk()
            ->assertJsonPath('version.status', MapVersionStatus::Published->value);
        auth()->logout();

        // Map Editor can clone v1 -> editable Draft v2, create new drafts, edit entities, upload floor PNG, validate, and D-2 verify
        $cloneResp = $this->actingAs($editor)->postJson("/admin/api/map-versions/{$v1Fx['version']->id}/clone", [
            'label' => 'Editor Draft v2',
        ])->assertCreated();
        $v2Id = (int) $cloneResp->json('version.id');
        $v2 = MapVersion::query()->findOrFail($v2Id);

        $newDraftResp = $this->actingAs($editor)->postJson('/admin/api/map-versions', [
            'label' => 'Editor Fresh Draft',
        ])->assertCreated();
        $this->assertSame(MapVersionStatus::Draft->value, $newDraftResp->json('version.status'));

        $v2Floor = Floor::query()->where('map_version_id', $v2->id)->firstOrFail();
        $v2Room = Room::query()->where('map_version_id', $v2->id)->firstOrFail();
        $v2Node = NavNode::query()->where('map_version_id', $v2->id)->where('label', 'Registrar Door')->firstOrFail();

        $this->actingAs($editor)->patchJson("/admin/api/rooms/{$v2Room->id}", ['name' => 'Editor Updated Registrar'])->assertOk();
        $this->actingAs($editor)->patchJson("/admin/api/nodes/{$v2Node->id}", ['x' => 410])->assertOk();
        $png = UploadedFile::fake()->createWithContent('v2_plan.png', SampleGridPngGenerator::generate(960, 640));
        $this->actingAs($editor)->postJson("/admin/api/floors/{$v2Floor->id}/image", ['image' => $png])->assertOk();
        $this->actingAs($editor)->getJson("/admin/api/map-versions/{$v2->id}/validation")->assertOk();
        $this->actingAs($editor)->get("/?preview_draft=1&draft_version_id={$v2->id}")->assertOk();

        // Map Editor can confirm D-2 verifications until Draft v2 is 100% ready
        $this->actingAs($editor)->patchJson("/admin/api/map-versions/{$v2->id}/verify-scope", [
            'scope' => 'floor',
            'floor_id' => $v2Floor->id,
        ])->assertOk()->assertJsonPath('readiness.can_publish', true);

        // Policy, HTTP Publish Endpoint, Service, and Model MUST all block Map Editor from publishing!
        $this->assertTrue(Gate::forUser($editor)->allows('manageDrafts', MapVersion::class));
        $this->assertFalse(Gate::forUser($editor)->allows('publish', $v2));

        $forbiddenResp = $this->actingAs($editor)
            ->postJson("/admin/api/map-versions/{$v2->id}/publish")
            ->assertForbidden();
        $this->assertStringContainsString('Administrator', (string) $forbiddenResp->json('message'));

        try {
            app(MapVersionVerificationService::class)->publishVersion(
                $v2->fresh(),
                $editor->id,
                app(MapVersionReadinessService::class),
                app(MapVersionValidationService::class),
            );
            $this->fail('Expected service layer to reject publishing by a Map Editor.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Administrator', $e->getMessage());
        }

        try {
            $v2->fresh()->update([
                'status' => MapVersionStatus::Published,
                'published_by' => $editor->id,
                'published_at' => now(),
            ]);
            $this->fail('Expected MapVersion model hook to block publishing attributed to a Map Editor.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // Draft v2 remains Draft, and v1 remains sole Published live version
        $this->assertSame(MapVersionStatus::Draft, $v2->fresh()->status);
        $this->assertSame(MapVersionStatus::Published, $v1Fx['version']->fresh()->status);
    }

    public function test_ui_payloads_and_blades_reflect_role_permissions_and_administrator_can_publish(): void
    {
        $admin = User::factory()->admin()->create();
        $editor = User::factory()->mapEditor()->create();
        $fx = $this->seedVerifiedReadyDraft($editor, 1);
        $draft = $fx['version'];

        // Map Editor sees hidden publish permission flags & Administrator-only notice in HTML/API
        $this->actingAs($editor)
            ->getJson('/admin/api/map-versions')
            ->assertOk()
            ->assertJsonPath('permissions.role', UserRole::MapEditor->value)
            ->assertJsonPath('permissions.can_edit_drafts', true)
            ->assertJsonPath('permissions.can_publish', false);

        $this->actingAs($editor)
            ->getJson("/admin/api/map-versions/{$draft->id}")
            ->assertOk()
            ->assertJsonPath('permissions.can_publish', false);

        $this->actingAs($editor)
            ->get('/admin/map-workspace')
            ->assertOk()
            ->assertSee('data-user-role="map_editor"', false)
            ->assertSee('data-can-publish="0"', false);

        $this->actingAs($editor)
            ->get('/admin')
            ->assertOk()
            ->assertDontSee('System &amp; Publishing Controls', false)
            ->assertSee('Administrator-only');
        auth()->logout();

        // Administrator sees enabled publish permissions & Admin links and can publish the Editor's prepared draft
        $this->assertTrue(Gate::forUser($admin)->allows('publish', $draft));

        $this->actingAs($admin)
            ->getJson("/admin/api/map-versions/{$draft->id}")
            ->assertOk()
            ->assertJsonPath('permissions.role', UserRole::Admin->value)
            ->assertJsonPath('permissions.can_publish', true);

        $this->actingAs($admin)
            ->get('/admin/map-workspace')
            ->assertOk()
            ->assertSee('data-user-role="admin"', false)
            ->assertSee('data-can-publish="1"', false);

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertSee('System &amp; Publishing Controls', false);

        $this->actingAs($admin)
            ->postJson("/admin/api/map-versions/{$draft->id}/publish")
            ->assertOk()
            ->assertJsonPath('version.status', MapVersionStatus::Published->value)
            ->assertJsonPath('version.published_by', $admin->id);
    }
}

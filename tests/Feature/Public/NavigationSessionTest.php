<?php

namespace Tests\Feature\Public;

use App\Enums\EdgeType;
use App\Enums\MapVersionStatus;
use App\Enums\NodeType;
use App\Models\Building;
use App\Models\Floor;
use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\NavigationSession;
use App\Models\Room;
use App\Models\RouteLog;
use App\Models\User;
use App\Support\SampleGridPngGenerator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class NavigationSessionTest extends TestCase
{
    use RefreshDatabase;

    private function seedPublishedSimpleCampus(): array
    {
        Storage::fake('campus_maps');
        Storage::disk('campus_maps')->put('floor1.png', SampleGridPngGenerator::generate(800, 600));
        Storage::disk('campus_maps')->put('map visualization.png', SampleGridPngGenerator::generate(733, 721));

        $admin = User::factory()->admin()->create();
        $version = MapVersion::query()->create([
            'version_number' => 1,
            'label' => 'Published Mini Campus',
            'status' => MapVersionStatus::Draft,
            'created_by' => $admin->id,
        ]);

        $building = Building::query()->create([
            'map_version_id' => $version->id,
            'code' => 'ADMIN',
            'name' => 'Admin Building',
            'has_indoor_plans' => true,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        $floor = Floor::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'display_name' => 'ADMIN GROUND FLOOR',
            'level_order' => 1,
            'image_disk' => 'campus_maps',
            'image_path' => 'floor1.png',
            'image_width_px' => 800,
            'image_height_px' => 600,
            'is_not_to_scale' => true,
            'source_reference' => '[TEST]',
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
            'y' => 500,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        $nHall = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'is_outdoor' => false,
            'node_type' => NodeType::Hallway,
            'label' => 'Lobby Center Junction',
            'x' => 200,
            'y' => 400,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        $n2 = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'is_outdoor' => false,
            'node_type' => NodeType::RoomEntry,
            'label' => 'Registrar Door',
            'x' => 300,
            'y' => 300,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        $n3 = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'is_outdoor' => false,
            'node_type' => NodeType::RoomEntry,
            'label' => 'Accounting Door',
            'x' => 500,
            'y' => 300,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        NavEdge::query()->create([
            'map_version_id' => $version->id,
            'from_node_id' => $n1->id,
            'to_node_id' => $nHall->id,
            'edge_type' => EdgeType::Door,
            'distance' => 5.0,
            'distance_is_verified' => false,
            'is_accessible' => true,
            'is_verified_accessible' => true,
            'instruction_text' => 'Enter Lobby Center Junction',
            'reverse_instruction_text' => 'Exit to Main Entrance',
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        NavEdge::query()->create([
            'map_version_id' => $version->id,
            'from_node_id' => $nHall->id,
            'to_node_id' => $n2->id,
            'edge_type' => EdgeType::Hallway,
            'distance' => 7.0,
            'distance_is_verified' => false,
            'is_accessible' => true,
            'is_verified_accessible' => true,
            'instruction_text' => 'Walk north to Registrar Office',
            'reverse_instruction_text' => 'Walk south to Lobby Center Junction',
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        NavEdge::query()->create([
            'map_version_id' => $version->id,
            'from_node_id' => $n2->id,
            'to_node_id' => $n3->id,
            'edge_type' => EdgeType::Hallway,
            'distance' => 8.0,
            'distance_is_verified' => false,
            'is_accessible' => true,
            'is_verified_accessible' => true,
            'instruction_text' => 'Continue east to Accounting Office',
            'reverse_instruction_text' => 'Walk west back to Registrar Office',
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        $registrar = Room::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'primary_node_id' => $n2->id,
            'name' => 'OFFICE OF THE REGISTRAR',
            'category' => 'office',
            'staff_only' => false,
            'is_searchable' => true,
            'hotspot_x' => 300,
            'hotspot_y' => 280,
            'hotspot_polygon_json' => [[260, 220], [360, 220], [360, 300], [260, 300]],
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        $accounting = Room::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'primary_node_id' => $n3->id,
            'name' => 'ACCOUNTING / FINANCE',
            'category' => 'office',
            'staff_only' => false,
            'is_searchable' => true,
            'hotspot_x' => 500,
            'hotspot_y' => 280,
            'hotspot_polygon_json' => [[450, 220], [560, 220], [560, 300], [450, 300]],
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        $kiosk = Kiosk::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'assigned_node_id' => $n1->id,
            'code' => 'KIOSK-ADMIN',
            'name' => 'Admin Lobby Kiosk',
            'is_active' => true,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        $version->update(['status' => MapVersionStatus::Published, 'published_by' => $admin->id, 'published_at' => now()]);

        return compact('admin', 'version', 'building', 'floor', 'n1', 'nHall', 'n2', 'registrar', 'accounting', 'kiosk');
    }

    public function test_qr_session_lifecycle_step_persistence_followup_stop_and_8h_expiry(): void
    {
        $ctx = $this->seedPublishedSimpleCampus();

        // (a) Valid scan creates 1 session with SHA-256 token_hash and exact +8h expires_at
        $createResp = $this->postJson('/api/public/navigation-sessions', [
            'origin_node_id' => $ctx['n1']->id,
            'destination_room_ids' => [$ctx['registrar']->id],
            'route_mode' => 'accessible',
            'kiosk_id' => $ctx['kiosk']->id,
        ]);

        $createResp->assertCreated()
            ->assertJsonPath('expires_in_hours', 8)
            ->assertJsonPath('map_version_id', $ctx['version']->id);

        $rawToken = $createResp->json('token');
        $this->assertNotEmpty($rawToken);
        $this->assertStringEndsWith("/nav/{$rawToken}", $createResp->json('share_url'));

        $this->assertSame(1, NavigationSession::query()->count());
        $session = NavigationSession::query()->firstOrFail();
        $this->assertSame(hash('sha256', $rawToken), $session->token_hash);
        $this->assertSame(0, $session->current_step_index);
        $this->assertSame(1, RouteLog::query()->where('qr_generated', true)->count());

        // (b) Confirm step 0 -> advance current_step_index -> browser refresh keeps same session & step
        $this->patchJson("/api/public/navigation-sessions/{$rawToken}/progress", [
            'action' => 'confirm_step',
            'step_index' => 0,
        ])->assertOk()
            ->assertJsonPath('confirmed_steps.0', 0)
            ->assertJsonPath('current_step_index', 1);

        $pageResp = $this->get("/nav/{$rawToken}");
        $pageResp->assertOk();
        $this->assertStringContainsString('no-store', (string) $pageResp->headers->get('Cache-Control'));

        $this->getJson("/api/public/navigation-sessions/{$rawToken}")
            ->assertOk()
            ->assertJsonPath('state', 'active')
            ->assertJsonPath('current_step_index', 1)
            ->assertJsonPath('confirmed_steps.0', 0);

        // (c) Rescan / fresh browser session reopens exact same session & step without creating duplicates
        $this->flushSession();
        $this->get("/nav/{$rawToken}")->assertOk();
        $rescanState = $this->getJson("/api/public/navigation-sessions/{$rawToken}")->assertOk();
        $rescanState->assertJsonPath('current_step_index', 1);
        $this->assertSame(1, NavigationSession::query()->count());

        // Need-help manual relocation: list verified locations & recalculate from nHall without changing expires_at
        $origExpiresAt = $session->expires_at->toIso8601String();
        $locsResp = $this->getJson("/api/public/navigation-sessions/{$rawToken}/locations")->assertOk();
        $this->assertTrue(collect($locsResp->json('locations'))->contains('id', $ctx['nHall']->id));

        $relocResp = $this->patchJson("/api/public/navigation-sessions/{$rawToken}/progress", [
            'action' => 'relocate',
            'current_node_id' => $ctx['nHall']->id,
        ])->assertOk()
            ->assertJsonPath('current_step_index', 0)
            ->assertJsonCount(0, 'confirmed_steps')
            ->assertJsonPath('route.origin.id', $ctx['nHall']->id);

        $this->assertSame($origExpiresAt, $relocResp->json('expires_at'));

        // Jumping to last step index without clicking "Yes, I arrived" must NOT mark last step confirmed
        $maxIdx = ((int) $relocResp->json('route.step_count')) - 1;
        $this->patchJson("/api/public/navigation-sessions/{$rawToken}/progress", [
            'action' => 'set_step',
            'step_index' => $maxIdx,
        ])->assertOk()
            ->assertJsonPath('current_step_index', $maxIdx)
            ->assertJsonCount(0, 'confirmed_steps');

        // (g) Publishing a new MapVersion v2 (archiving v1) does not alter existing v1 session or v1 assets/rerouting
        $ctx['version']->update(['status' => MapVersionStatus::Archived]);
        $v2 = MapVersion::query()->create([
            'version_number' => 2,
            'label' => 'Updated Campus v2',
            'status' => MapVersionStatus::Published,
            'created_by' => $ctx['admin']->id,
            'published_by' => $ctx['admin']->id,
            'published_at' => now(),
        ]);
        $this->assertNotSame($v2->id, $session->fresh()->map_version_id);
        $this->getJson("/api/public/navigation-sessions/{$rawToken}")
            ->assertOk()
            ->assertJsonPath('map_version_id', $ctx['version']->id);
        $this->get("/map-assets/floors/{$ctx['floor']->id}?session={$rawToken}")->assertOk();

        // Follow-up destination (D-3) appends Accounting cleanly on pinned Archived v1
        $this->patchJson("/api/public/navigation-sessions/{$rawToken}/progress", [
            'action' => 'add_destination',
            'destination_room_id' => $ctx['accounting']->id,
            'route_mode' => 'accessible',
        ])->assertOk()
            ->assertJsonPath('map_version_id', $ctx['version']->id)
            ->assertJsonCount(2, 'destination_room_ids');

        // (h) Tampered or unknown token is strictly rejected
        $tampered = substr($rawToken, 0, -4).'XXXX';
        $this->get("/nav/{$tampered}")->assertNotFound();
        $this->getJson("/api/public/navigation-sessions/{$tampered}")->assertNotFound();
        $this->getJson("/api/public/navigation-sessions/{$tampered}/locations")->assertNotFound();
        $this->patchJson("/api/public/navigation-sessions/{$tampered}/progress", ['action' => 'confirm_step', 'step_index' => 0])->assertNotFound();
        $this->get("/map-assets/floors/{$ctx['floor']->id}?session={$tampered}")->assertForbidden();

        // (f) Explicit user End Session invalidates token immediately
        $this->patchJson("/api/public/navigation-sessions/{$rawToken}/progress", [
            'action' => 'end_session',
        ])->assertOk()->assertJsonPath('state', 'ended');

        $this->get("/nav/{$rawToken}")->assertStatus(410);
        $this->getJson("/api/public/navigation-sessions/{$rawToken}")->assertStatus(410);
        $this->getJson("/api/public/navigation-sessions/{$rawToken}/locations")->assertStatus(410);
        $this->patchJson("/api/public/navigation-sessions/{$rawToken}/progress", ['action' => 'confirm_step', 'step_index' => 0])->assertStatus(410);
        $this->get("/map-assets/floors/{$ctx['floor']->id}?session={$rawToken}")->assertForbidden();
    }

    public function test_qr_session_boundary_at_7h59m_works_and_8h00m_is_rejected_without_extension(): void
    {
        $ctx = $this->seedPublishedSimpleCampus();
        $now = Carbon::parse('2026-12-03 08:00:00');
        Carbon::setTestNow($now);

        $resp = $this->postJson('/api/public/navigation-sessions', [
            'origin_node_id' => $ctx['n1']->id,
            'destination_room_ids' => [$ctx['registrar']->id],
            'route_mode' => 'standard',
        ])->assertCreated();

        $rawToken = $resp->json('token');
        $createdSession = NavigationSession::query()->firstOrFail();
        $immutableExpiry = $createdSession->expires_at->toIso8601String();

        // Archive v1 under a new v2 so we also verify archived asset boundary behavior
        $ctx['version']->update(['status' => MapVersionStatus::Archived]);

        // (d) At 7h59m00s, session still works AND activity never extends expires_at
        Carbon::setTestNow($now->copy()->addHours(7)->addMinutes(59));
        $this->get("/nav/{$rawToken}")->assertOk();
        $state759 = $this->getJson("/api/public/navigation-sessions/{$rawToken}")->assertOk();
        $this->assertSame($immutableExpiry, $state759->json('expires_at'));

        $confirm759 = $this->patchJson("/api/public/navigation-sessions/{$rawToken}/progress", [
            'action' => 'confirm_step',
            'step_index' => 0,
        ])->assertOk();
        $this->assertSame($immutableExpiry, $confirm759->json('expires_at'));
        $this->get("/map-assets/floors/{$ctx['floor']->id}?session={$rawToken}")->assertOk();

        // (e) At exact 8h00m00s, backend strictly rejects every endpoint with 410 Gone (and 403 for archived assets)
        Carbon::setTestNow($now->copy()->addHours(8));
        $this->get("/nav/{$rawToken}")->assertStatus(410);
        $this->getJson("/api/public/navigation-sessions/{$rawToken}")->assertStatus(410);
        $this->getJson("/api/public/navigation-sessions/{$rawToken}/locations")->assertStatus(410);
        $this->patchJson("/api/public/navigation-sessions/{$rawToken}/progress", [
            'action' => 'confirm_step',
            'step_index' => 1,
        ])->assertStatus(410);
        $this->get("/map-assets/floors/{$ctx['floor']->id}?session={$rawToken}")->assertForbidden();

        Carbon::setTestNow();
    }

    public function test_no_geolocation_or_gps_apis_exist_anywhere_in_application(): void
    {
        $paths = array_merge(
            File::allFiles(app_path()),
            File::allFiles(resource_path('js')),
            File::allFiles(resource_path('views')),
        );

        foreach ($paths as $file) {
            $contents = File::get($file->getPathname());
            $this->assertDoesNotMatchRegularExpression(
                '/\b(navigator\.geolocation|getCurrentPosition|watchPosition)\b/i',
                $contents,
                "Forbidden geolocation API reference found in {$file->getRelativePathname()}",
            );
        }

        // (i) Also confirm navigation_sessions table never stores GPS, IP, user_agent, or PII columns
        $columns = Schema::getColumnListing('navigation_sessions');
        foreach (['ip', 'ip_address', 'latitude', 'longitude', 'gps', 'email', 'phone', 'user_agent'] as $forbiddenCol) {
            $this->assertNotContains($forbiddenCol, $columns);
        }
    }
}

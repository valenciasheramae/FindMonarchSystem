<?php

namespace Tests\Feature\Public;

use App\Enums\EdgeType;
use App\Enums\MapVersionStatus;
use App\Models\Building;
use App\Models\Floor;
use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Models\Room;
use App\Models\RouteLog;
use App\Models\SearchLog;
use App\Models\User;
use App\Support\SampleGridPngGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RoutingSearchAndKioskTest extends TestCase
{
    use RefreshDatabase;

    private function seedAllFakeCampusImages(): void
    {
        Storage::fake('campus_maps');
        $images = [
            'ADMINGroundFloor.png' => [1024, 700],
            'ADMIN2ndFloor.png' => [1024, 700],
            'ADMIN3rdFloor.png' => [1024, 700],
            'ADMIN4thFloor.png' => [1024, 700],
            'ADMIN5thFloor.png' => [1024, 700],
            'COLLEGELOWEGROUNDFLOOR.png' => [800, 600],
            'COLLEGEGroundFloor.png' => [800, 600],
            'COLLEGE2ncFloor.png' => [800, 600],
            'COLLEGE3rdFloor.png' => [800, 600],
            'COLLEGE4thFloor.png' => [800, 600],
            'COLLEGE5thFloor.png' => [800, 600],
            'WESTWINGroundFloor.png' => [986, 652],
            'WESTWING2ndFloor.png' => [977, 650],
            'WESTWING3rdFloor.png' => [981, 650],
            'WESTWING4thFloor.png' => [982, 652],
            'WESTWING5thFloor.png' => [981, 653],
            'WESTWING6thFloor.png' => [974, 646],
            'CENTERZONEGroundFloor.png' => [990, 648],
            'CENTERZONE2ndFloor.png' => [991, 648],
            'CENTERZONE3rdFloor.png' => [991, 652],
            'CENTERZONE4thFloor.png' => [987, 649],
            'CENTERZONE5thFloor.png' => [988, 654],
            'EASTWINGGroundFloor.png' => [979, 640],
            'EASTWING2ndFloor.png' => [972, 645],
            'EASTWING3rdFloor.png' => [976, 643],
            'LUXEMBOURGHALL.png' => [1023, 700],
            'map visualization.png' => [733, 721],
        ];

        foreach ($images as $file => [$w, $h]) {
            Storage::disk('campus_maps')->put($file, SampleGridPngGenerator::generate($w, $h));
        }
    }

    private function buildFullDraftCampus(User $admin): MapVersion
    {
        $this->seedAllFakeCampusImages();
        $this->artisan('findmonarchs:import-admin')->assertSuccessful();
        $version = MapVersion::query()->latest('id')->firstOrFail();

        $this->artisan('findmonarchs:import-college', ['--map-version' => $version->id])->assertSuccessful();
        $this->artisan('findmonarchs:import-westwing', ['--map-version' => $version->id])->assertSuccessful();
        $this->artisan('findmonarchs:import-centerzone', ['--map-version' => $version->id])->assertSuccessful();
        $this->artisan('findmonarchs:import-eastwing', ['--map-version' => $version->id])->assertSuccessful();
        $this->artisan('findmonarchs:import-luxembourghall', ['--map-version' => $version->id])->assertSuccessful();
        $this->artisan('findmonarchs:import-campus-overview', ['--map-version' => $version->id])->assertSuccessful();
        $this->artisan('findmonarchs:seed-draft-kiosks', ['--map-version' => $version->id])->assertSuccessful();

        return $version->fresh();
    }

    public function test_public_search_kiosk_routing_and_d2_publish_workflow(): void
    {
        $admin = User::factory()->admin()->create();
        $editor = User::factory()->mapEditor()->create();
        $version = $this->buildFullDraftCampus($admin);

        // 1. Before publishing: guests see unpublished state & cannot bypass via preview_draft=1
        $this->get('/')->assertOk();
        $this->getJson('/api/public/rooms?q=HALL')->assertOk()->assertJsonPath('published', false)->assertJsonCount(0, 'rooms');
        $this->get('/?preview_draft=1')->assertForbidden();
        $this->get('/api/public/rooms?q=CLINIC&preview_draft=1')->assertForbidden();

        // Authenticated Admin CAN preview draft before publishing
        $this->actingAs($admin)
            ->getJson("/api/public/rooms?q=CLINIC&preview_draft=1&draft_version_id={$version->id}")
            ->assertOk()
            ->assertJsonPath('is_preview', true)
            ->assertJsonPath('rooms.0.name', 'CLINIC');

        // 2. Publish blocked while draft items are unverified (D-2); map_editor cannot publish even once verified
        $this->actingAs($editor)->postJson("/admin/api/map-versions/{$version->id}/publish")->assertForbidden();
        $this->actingAs($admin)->postJson("/admin/api/map-versions/{$version->id}/publish")->assertStatus(422);

        // Verify all 26 floors + overview via Admin verify-scope helper (D-2 floor review flow)
        $floors = Floor::query()->where('map_version_id', $version->id)->get();
        foreach ($floors as $fl) {
            $this->actingAs($admin)->patchJson("/admin/api/map-versions/{$version->id}/verify-scope", [
                'scope' => 'floor',
                'floor_id' => $fl->id,
                'source_reference' => '[ADMIN REVIEWED FLOOR]',
            ])->assertOk();
        }
        $this->actingAs($admin)->patchJson("/admin/api/map-versions/{$version->id}/verify-scope", [
            'scope' => 'overview',
            'source_reference' => '[ADMIN REVIEWED OVERVIEW]',
        ])->assertOk();

        // Readiness must now be 100% can_publish = true
        $this->actingAs($admin)
            ->getJson("/admin/api/map-versions/{$version->id}/unverified-summary")
            ->assertOk()
            ->assertJsonPath('can_publish', true)
            ->assertJsonPath('unverified_count', 0);

        $this->actingAs($admin)
            ->postJson("/admin/api/map-versions/{$version->id}/publish")
            ->assertOk()
            ->assertJsonPath('version.status', MapVersionStatus::Published->value);

        // Auth session cleared -> act purely as unauthenticated public visitor/kiosk now
        auth()->logout();

        // 3. Public Search strictly hides staff_only rooms and disambiguates duplicate names
        $this->getJson('/api/public/rooms?q=FACULTY%20LOUNGE')->assertOk()->assertJsonCount(0, 'rooms');
        $this->getJson('/api/public/rooms?q=SERVER%20ROOM')->assertOk()->assertJsonCount(0, 'rooms');
        $this->getJson('/api/public/rooms?q=Corner%20Room')->assertOk()->assertJsonCount(0, 'rooms');

        $room206Resp = $this->getJson('/api/public/rooms?q=ROOM%20206')->assertOk();
        $room206Names = collect($room206Resp->json('rooms'))->pluck('building_code')->sort()->values()->all();
        $this->assertSame(['COLLEGE', 'EAST'], $room206Names);
        $this->assertGreaterThan(0, SearchLog::query()->count());

        // 4. Physical Kiosk Portal works cleanly on /kiosk and /kiosk/KIOSK-LUX
        $this->get('/kiosk')->assertOk();
        $this->get('/kiosk/KIOSK-LUX')->assertOk();
        $this->get('/kiosk/INVALID-STATION')->assertNotFound();

        $luxKiosk = Kiosk::query()->where('map_version_id', $version->id)->where('code', 'KIOSK-LUX')->firstOrFail();
        $clinicRoom = Room::query()->where('map_version_id', $version->id)->where('name', 'CLINIC')->firstOrFail();
        $eastBuilding = Building::query()->where('map_version_id', $version->id)->where('code', 'EAST')->firstOrFail();
        $eastRoom206 = Room::query()->where('building_id', $eastBuilding->id)->where('name', 'ROOM 206')->firstOrFail();

        // 5. Accessible Multi-Stop Route: KIOSK-LUX -> CLINIC -> EAST ROOM 206 (must use zero stairs)
        $accRouteResp = $this->postJson('/api/public/routes', [
            'origin_node_id' => $luxKiosk->assigned_node_id,
            'destination_room_ids' => [$clinicRoom->id, $eastRoom206->id],
            'route_mode' => 'accessible',
            'kiosk_id' => $luxKiosk->id,
        ]);

        $accRouteResp->assertOk()
            ->assertJsonPath('route_found', true)
            ->assertJsonPath('route_mode', 'accessible')
            ->assertJsonPath('all_distances_estimated', true);

        $steps = collect($accRouteResp->json('steps'));
        $this->assertTrue($steps->every(fn ($s) => $s['edge_type'] !== EdgeType::Stairs->value));
        $this->assertGreaterThan(1, count($accRouteResp->json('segments')));
        $this->assertSame(1, RouteLog::query()->where('route_found', true)->count());

        // 6. Wheelchair blocked vs Standard allowed on West 6F VIEWING HALL
        $westBuilding = Building::query()->where('map_version_id', $version->id)->where('code', 'WEST')->firstOrFail();
        $viewingHall = Room::query()->where('building_id', $westBuilding->id)->where('name', 'VIEWING HALL')->firstOrFail();

        $this->postJson('/api/public/routes', [
            'origin_node_id' => $luxKiosk->assigned_node_id,
            'destination_room_ids' => [$viewingHall->id],
            'route_mode' => 'accessible',
        ])->assertStatus(422)->assertJsonPath('accessible_alternative_hint', true);

        $this->postJson('/api/public/routes', [
            'origin_node_id' => $luxKiosk->assigned_node_id,
            'destination_room_ids' => [$viewingHall->id],
            'route_mode' => 'standard',
        ])->assertOk()->assertJsonPath('route_found', true);

        // 7. Protected published floor & overview images stream privately with no-store; draft floors remain blocked
        $pubFloor = $floors->firstOrFail();
        $imgResp = $this->get("/map-assets/floors/{$pubFloor->id}");
        $imgResp->assertOk();
        $this->assertStringContainsString('no-store', (string) $imgResp->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $imgResp->headers->get('X-Content-Type-Options'));

        $this->get("/map-assets/overview/{$version->id}")->assertOk();

        // Create a second unverified draft version -> guest asset fetch must be 403
        $draftResp = $this->actingAs($admin)->postJson('/admin/api/map-versions/sample-data')->assertCreated();
        $draftFloorId = (int) Floor::query()->where('map_version_id', $draftResp->json('version.id'))->firstOrFail()->id;
        auth()->logout();
        $this->get("/map-assets/floors/{$draftFloorId}")->assertForbidden();
    }

    public function test_phase7_kiosk_acceptance_scenarios_map_canvas_and_bulk_publish_command(): void
    {
        $admin = User::factory()->admin()->create();
        $version = $this->buildFullDraftCampus($admin);

        // Bulk-verify all floors + overview and publish via Artisan CLI helper
        $this->artisan('findmonarchs:verify-and-publish', [
            '--map-version' => $version->id,
            '--admin-id' => $admin->id,
        ])->assertSuccessful();

        $version->refresh();
        $this->assertSame(MapVersionStatus::Published, $version->status);

        // Published /, /kiosk, /kiosk/KIOSK-COLLEGE work for unauthenticated visitors with no admin controls
        $this->get('/')->assertOk()->assertSee('published', false);
        $this->get('/kiosk')->assertOk();
        $kioskHtml = $this->get('/kiosk/KIOSK-COLLEGE')->assertOk()->getContent();
        $this->assertStringNotContainsString('/admin', $kioskHtml);

        // Public Map Canvas endpoint serves overview & floor markers while excluding staff_only rooms
        $this->getJson('/api/public/map-canvas?scope=overview')
            ->assertOk()
            ->assertJsonPath('is_overview', true)
            ->assertJsonPath('floor_record.is_not_to_scale', true);

        $college5f = Floor::query()
            ->where('map_version_id', $version->id)
            ->where('display_name', 'COLLEGE BUILDING FIFTH FLOOR')
            ->firstOrFail();

        $canvas5f = $this->getJson("/api/public/map-canvas?floor_id={$college5f->id}")->assertOk();
        $this->assertFalse(collect($canvas5f->json('rooms'))->contains(fn ($r) => (bool) ($r['staff_only'] ?? false)));

        // Acceptance 1: Classroom search (ROOM 501 — returned with explicit Building & Floor; filtered cleanly by building)
        $r501Global = $this->getJson('/api/public/rooms?q=ROOM%20501')->assertOk();
        $this->assertTrue(
            collect($r501Global->json('rooms'))->contains(
                fn ($r) => $r['name'] === 'ROOM 501' && $r['floor_name'] === 'COLLEGE BUILDING FIFTH FLOOR',
            ),
        );
        $this->getJson('/api/public/rooms?q=ROOM%20501&building=COLLEGE')
            ->assertOk()
            ->assertJsonPath('rooms.0.name', 'ROOM 501')
            ->assertJsonPath('rooms.0.floor_name', 'COLLEGE BUILDING FIFTH FLOOR');

        // Acceptance 2: Duplicate room number (ROOM 206 across College Building & East Wing)
        $dupResp = $this->getJson('/api/public/rooms?q=ROOM%20206')->assertOk();
        $dupBuildings = collect($dupResp->json('rooms'))->pluck('building_code')->sort()->values()->all();
        $this->assertSame(['COLLEGE', 'EAST'], $dupBuildings);

        // Acceptance 3: Accessible upper-floor route (KIOSK-COLLEGE -> ROOM 501 via Ramp + Main Elevator, zero stairs)
        $collegeKiosk = Kiosk::query()->where('map_version_id', $version->id)->where('code', 'KIOSK-COLLEGE')->firstOrFail();
        $room501 = Room::query()->where('floor_id', $college5f->id)->where('name', 'ROOM 501')->firstOrFail();

        $acc501 = $this->postJson('/api/public/routes', [
            'origin_node_id' => $collegeKiosk->assigned_node_id,
            'destination_room_ids' => [$room501->id],
            'route_mode' => 'accessible',
            'kiosk_id' => $collegeKiosk->id,
        ])->assertOk()->assertJsonPath('route_found', true);

        $this->assertTrue(collect($acc501->json('steps'))->every(fn ($s) => $s['edge_type'] !== EdgeType::Stairs->value));
        $this->assertTrue(collect($acc501->json('steps'))->contains(fn ($s) => ($s['step_type'] ?? '') === 'CHANGE_FLOOR'));

        // Acceptance 4: Destination with no accessible route (KIOSK-WEST -> VIEWING HALL 6F)
        $westKiosk = Kiosk::query()->where('map_version_id', $version->id)->where('code', 'KIOSK-WEST')->firstOrFail();
        $westBuilding = Building::query()->where('map_version_id', $version->id)->where('code', 'WEST')->firstOrFail();
        $viewingHall = Room::query()->where('building_id', $westBuilding->id)->where('name', 'VIEWING HALL')->firstOrFail();

        $this->postJson('/api/public/routes', [
            'origin_node_id' => $westKiosk->assigned_node_id,
            'destination_room_ids' => [$viewingHall->id],
            'route_mode' => 'accessible',
            'kiosk_id' => $westKiosk->id,
        ])->assertStatus(422)
            ->assertJsonPath('route_found', false)
            ->assertJsonPath('error_code', 'NO_VERIFIED_ACCESSIBLE_ROUTE')
            ->assertJsonPath('accessible_alternative_hint', true);

        // QR handoff -> /nav/{token} works cleanly on published map
        $qrResp = $this->postJson('/api/public/navigation-sessions', [
            'origin_node_id' => $collegeKiosk->assigned_node_id,
            'destination_room_ids' => [$room501->id],
            'route_mode' => 'accessible',
            'kiosk_id' => $collegeKiosk->id,
        ])->assertCreated();

        $this->get('/nav/'.$qrResp->json('token'))->assertOk();
    }
}

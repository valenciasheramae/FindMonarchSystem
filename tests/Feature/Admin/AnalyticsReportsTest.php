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
use App\Models\NavigationSession;
use App\Models\Room;
use App\Models\RouteLog;
use App\Models\SearchLog;
use App\Models\User;
use App\Support\SampleGridPngGenerator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AnalyticsReportsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedCampusWithStandardAndAccessiblePaths(User $admin): array
    {
        Storage::fake('campus_maps');
        Storage::disk('campus_maps')->put('map visualization.png', SampleGridPngGenerator::generate(733, 721));
        Storage::disk('campus_maps')->put('f1.png', SampleGridPngGenerator::generate(900, 600));

        $version = MapVersion::query()->create([
            'version_number' => 1,
            'label' => 'Analytics Live v1',
            'status' => MapVersionStatus::Draft,
            'created_by' => $admin->id,
        ]);

        $bldg = Building::query()->create([
            'map_version_id' => $version->id,
            'code' => 'MAIN',
            'name' => 'Main Building',
            'has_indoor_plans' => true,
            'source_reference' => '[CP-030 TEST]',
            'is_verified' => true,
        ]);

        $floor = Floor::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $bldg->id,
            'display_name' => 'GROUND FLOOR',
            'level_order' => 1,
            'image_disk' => 'campus_maps',
            'image_path' => 'f1.png',
            'image_width_px' => 900,
            'image_height_px' => 600,
            'is_not_to_scale' => true,
            'source_reference' => '[CP-030 TEST]',
            'is_verified' => true,
        ]);

        $nEntrance = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $bldg->id,
            'floor_id' => $floor->id,
            'is_outdoor' => false,
            'node_type' => NodeType::BuildingEntrance,
            'label' => 'Main Entrance',
            'x' => 100,
            'y' => 450,
            'source_reference' => '[CP-030 TEST]',
            'is_verified' => true,
        ]);

        $nRegistrar = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $bldg->id,
            'floor_id' => $floor->id,
            'is_outdoor' => false,
            'node_type' => NodeType::RoomEntry,
            'label' => 'Registrar Entry',
            'x' => 300,
            'y' => 450,
            'source_reference' => '[CP-030 TEST]',
            'is_verified' => true,
        ]);

        $nClinic = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $bldg->id,
            'floor_id' => $floor->id,
            'is_outdoor' => false,
            'node_type' => NodeType::RoomEntry,
            'label' => 'Clinic Entry',
            'x' => 500,
            'y' => 450,
            'source_reference' => '[CP-030 TEST]',
            'is_verified' => true,
        ]);

        // Registrar reachable ONLY by non-accessible steps; Clinic reachable by verified accessible ramp
        NavEdge::query()->create([
            'map_version_id' => $version->id,
            'from_node_id' => $nEntrance->id,
            'to_node_id' => $nRegistrar->id,
            'edge_type' => EdgeType::Stairs,
            'is_accessible' => false,
            'is_verified_accessible' => false,
            'distance' => 10.0,
            'distance_is_verified' => false,
            'instruction_text' => 'Walk up steps to Registrar',
            'source_reference' => '[CP-030 TEST]',
            'is_verified' => true,
        ]);

        NavEdge::query()->create([
            'map_version_id' => $version->id,
            'from_node_id' => $nEntrance->id,
            'to_node_id' => $nClinic->id,
            'edge_type' => EdgeType::Ramp,
            'is_accessible' => true,
            'is_verified_accessible' => true,
            'distance' => 18.0,
            'distance_is_verified' => false,
            'instruction_text' => 'Take verified ramp to Clinic',
            'source_reference' => '[CP-030 TEST]',
            'is_verified' => true,
        ]);

        $registrar = Room::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $bldg->id,
            'floor_id' => $floor->id,
            'primary_node_id' => $nRegistrar->id,
            'name' => 'Registrar Office',
            'room_number' => '101',
            'category' => 'office',
            'staff_only' => false,
            'is_searchable' => true,
            'hotspot_x' => 310,
            'hotspot_y' => 410,
            'source_reference' => '[CP-030 TEST]',
            'is_verified' => true,
        ]);

        $clinic = Room::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $bldg->id,
            'floor_id' => $floor->id,
            'primary_node_id' => $nClinic->id,
            'name' => 'Campus Clinic',
            'room_number' => '102',
            'category' => 'health',
            'staff_only' => false,
            'is_searchable' => true,
            'hotspot_x' => 510,
            'hotspot_y' => 410,
            'source_reference' => '[CP-030 TEST]',
            'is_verified' => true,
        ]);

        $kiosk1 = Kiosk::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $bldg->id,
            'floor_id' => $floor->id,
            'assigned_node_id' => $nEntrance->id,
            'code' => 'KIOSK-01',
            'name' => 'North Lobby Kiosk',
            'is_active' => true,
            'source_reference' => '[CP-030 TEST]',
            'is_verified' => true,
        ]);

        $kiosk2 = Kiosk::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $bldg->id,
            'floor_id' => $floor->id,
            'assigned_node_id' => $nEntrance->id,
            'code' => 'KIOSK-02',
            'name' => 'East Hall Kiosk',
            'is_active' => true,
            'source_reference' => '[CP-030 TEST]',
            'is_verified' => true,
        ]);

        $this->actingAs($admin)->postJson("/admin/api/map-versions/{$version->id}/publish")->assertOk();
        auth()->logout();
        $this->flushSession();

        return compact('version', 'bldg', 'floor', 'nEntrance', 'nRegistrar', 'nClinic', 'registrar', 'clinic', 'kiosk1', 'kiosk2');
    }

    public function test_all_six_reports_aggregate_real_activity_accurately_and_preserve_strict_privacy(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'admin-privacy@sisc.edu.ph']);
        $editor = User::factory()->mapEditor()->create();
        $fx = $this->seedCampusWithStandardAndAccessiblePaths($admin);

        // 09:15 AM: kiosk1 searches (case-insensitive popular + failed), routes, and user-ended QR session
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 9, 15, 0));
        $this->getJson("/api/public/rooms?q=registrar&kiosk_id={$fx['kiosk1']->id}")->assertOk();
        $this->getJson("/api/public/rooms?q=REGISTRAR&kiosk_id={$fx['kiosk1']->id}")->assertOk();
        $this->getJson("/api/public/rooms?q=Swimming%20Pool&kiosk_id={$fx['kiosk1']->id}")->assertOk();
        $this->getJson("/api/public/rooms?q=swimming%20pool&kiosk_id={$fx['kiosk1']->id}")->assertOk();
        $this->getJson('/api/public/rooms?q=UnknownGym')->assertOk(); // non-kiosk portal search

        $this->postJson('/api/public/routes', [
            'origin_node_id' => $fx['nEntrance']->id,
            'destination_room_ids' => [$fx['registrar']->id],
            'route_mode' => 'standard',
            'kiosk_id' => $fx['kiosk1']->id,
        ])->assertOk();

        $this->postJson('/api/public/routes', [
            'origin_node_id' => $fx['nEntrance']->id,
            'destination_room_ids' => [$fx['clinic']->id],
            'route_mode' => 'accessible',
            'kiosk_id' => $fx['kiosk1']->id,
        ])->assertOk();

        $qrEndedToken = $this->postJson('/api/public/navigation-sessions', [
            'origin_node_id' => $fx['nEntrance']->id,
            'destination_room_ids' => [$fx['clinic']->id],
            'route_mode' => 'accessible',
            'kiosk_id' => $fx['kiosk1']->id,
        ])->assertCreated()->json('token');

        $this->patchJson("/api/public/navigation-sessions/{$qrEndedToken}/progress", [
            'action' => 'end_session',
        ])->assertOk();

        // 14:30 PM: kiosk2 routes (1 accessible blocked, 1 standard ok) + QR session that will later expire at +8h
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 14, 30, 0));
        $this->postJson('/api/public/routes', [
            'origin_node_id' => $fx['nEntrance']->id,
            'destination_room_ids' => [$fx['registrar']->id],
            'route_mode' => 'accessible',
            'kiosk_id' => $fx['kiosk2']->id,
        ])->assertStatus(422);

        $this->postJson('/api/public/routes', [
            'origin_node_id' => $fx['nEntrance']->id,
            'destination_room_ids' => [$fx['clinic']->id],
            'route_mode' => 'standard',
            'kiosk_id' => $fx['kiosk2']->id,
        ])->assertOk();

        $this->postJson('/api/public/navigation-sessions', [
            'origin_node_id' => $fx['nEntrance']->id,
            'destination_room_ids' => [$fx['clinic']->id],
            'route_mode' => 'standard',
            'kiosk_id' => $fx['kiosk2']->id,
        ])->assertCreated();

        // 22:45 PM (8h15m later): session #2 is passively expired; create session #3 that remains active
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 22, 45, 0));
        $this->postJson('/api/public/navigation-sessions', [
            'origin_node_id' => $fx['nEntrance']->id,
            'destination_room_ids' => [$fx['registrar']->id],
            'route_mode' => 'standard',
            'kiosk_id' => $fx['kiosk1']->id,
        ])->assertCreated();

        // Guests blocked cleanly
        $this->get('/admin/reports')->assertRedirect('/login');
        $this->getJson('/admin/api/reports')->assertUnauthorized();

        // Both Map Editor and Administrator can view /admin/reports & GET /admin/api/reports
        foreach ([$editor, $admin] as $actor) {
            $html = $this->actingAs($actor)->get('/admin/reports')->assertOk()->getContent();
            $this->assertStringContainsString('Real Activity Only', $html);

            $report = $this->actingAs($actor)->getJson('/admin/api/reports')->assertOk();
            $report->assertJsonPath('filters.activity', 'real');

            // 1. Popular Searches (case-normalized: 'registrar' = 2)
            $report->assertJsonPath('popular_searches.0.query_normalized', 'registrar');
            $report->assertJsonPath('popular_searches.0.search_count', 2);
            $report->assertJsonPath('popular_searches.0.matched_room.name', 'Registrar Office');

            // 2. Failed Searches ('swimming pool' = 2, 'unknowngym' = 1)
            $report->assertJsonPath('failed_searches.0.query_normalized', 'swimming pool');
            $report->assertJsonPath('failed_searches.0.failed_count', 2);
            $report->assertJsonPath('failed_searches.1.query_normalized', 'unknowngym');
            $report->assertJsonPath('failed_searches.1.failed_count', 1);

            // 3. Popular Routes
            // Route logs: Entrance->Clinic (3 successful: 1 std + 1 acc route + 1 acc QR + 1 std QR = 4) & Entrance->Registrar (1 std + 1 std QR; 1 blocked)
            $popularRoutes = collect($report->json('popular_routes'));
            $clinicRoute = $popularRoutes->firstWhere('destination_room_name', 'Campus Clinic');
            $this->assertNotNull($clinicRoute);
            $this->assertSame(4, $clinicRoute['route_found_count']);
            $this->assertSame(2, $clinicRoute['accessible_count']);
            $this->assertSame(2, $clinicRoute['qr_generated_count']);

            // 4. Accessible-Route Usage
            // Total route_logs = 7 (standard: 4 [3 found + 1 unused], accessible: 3 [2 found + 1 blocked])
            $report->assertJsonPath('accessible_usage.total_route_requests', 7);
            $report->assertJsonPath('accessible_usage.standard_count', 4);
            $report->assertJsonPath('accessible_usage.accessible_count', 3);
            $report->assertJsonPath('accessible_usage.accessible_found_count', 2);
            $report->assertJsonPath('accessible_usage.accessible_blocked_count', 1);
            $report->assertJsonPath('accessible_usage.qr_sessions.total', 3);
            $report->assertJsonPath('accessible_usage.qr_sessions.accessible_count', 1);
            $report->assertJsonPath('accessible_usage.qr_sessions.standard_count', 2);

            // 5. Kiosk Usage by Hour (hour 9, 14, 22)
            $hours = collect($report->json('kiosk_usage_by_hour'))->keyBy('hour');
            $this->assertSame(4, $hours[9]['searches']); // registrar x2 + swimming pool x2 on kiosk1
            $this->assertSame(3, $hours[9]['routes']); // std + acc + qr RouteLog on kiosk1
            $this->assertSame(1, $hours[9]['qr_sessions']);
            $this->assertSame(3, $hours[14]['routes']); // blocked + std + qr RouteLog on kiosk2
            $this->assertSame(1, $hours[14]['qr_sessions']);
            $this->assertSame(1, $hours[22]['qr_sessions']);
            $report->assertJsonPath('non_kiosk_portal_counts.searches', 1); // UnknownGym
            $kioskTotals = collect($report->json('kiosk_totals'))->keyBy('code');
            $this->assertSame(10, $kioskTotals['KIOSK-01']['total_events']);
            $this->assertSame(4, $kioskTotals['KIOSK-02']['total_events']);

            // 6. QR Session Counts by End Reason
            $report->assertJsonPath('qr_sessions_by_end_reason.total', 3);
            $report->assertJsonPath('qr_sessions_by_end_reason.counts.user_ended', 1);
            $report->assertJsonPath('qr_sessions_by_end_reason.counts.expired', 1);
            $report->assertJsonPath('qr_sessions_by_end_reason.counts.active', 1);

            // Privacy verification: NO token_hash, email, ip, or GPS coordinates in output
            $rawJson = $report->getContent();
            $this->assertStringNotContainsString('token_hash', $rawJson);
            $this->assertStringNotContainsString('admin-privacy@sisc.edu.ph', $rawJson);
            $this->assertStringNotContainsString('ip_address', $rawJson);
            $this->assertStringNotContainsString('latitude', $rawJson);
        }
    }

    public function test_test_activity_is_distinguished_across_preview_route_tester_and_staff_flag(): void
    {
        $admin = User::factory()->admin()->create();
        $editor = User::factory()->mapEditor()->create();
        $fx = $this->seedCampusWithStandardAndAccessiblePaths($admin);

        // Clone to Draft v2 for preview test traffic
        $v2Id = (int) $this->actingAs($editor)->postJson("/admin/api/map-versions/{$fx['version']->id}/clone", [
            'label' => 'Preview Draft v2',
        ])->assertCreated()->json('version.id');
        auth()->logout();
        $this->flushSession();

        $v2EntranceId = (int) NavNode::query()
            ->where('map_version_id', $v2Id)
            ->where('label', 'Main Entrance')
            ->value('id');
        $v2RegistrarId = (int) Room::query()
            ->where('map_version_id', $v2Id)
            ->where('name', 'Registrar Office')
            ->value('id');

        // 1. Real visitor traffic (including attempting ?is_test=1 while unauthenticated, which MUST still stay real!)
        $this->getJson('/api/public/rooms?q=Registrar&is_test=1')->assertOk();
        $this->postJson('/api/public/routes', [
            'origin_node_id' => $fx['nEntrance']->id,
            'destination_room_ids' => [$fx['clinic']->id],
            'route_mode' => 'accessible',
            'kiosk_id' => $fx['kiosk1']->id,
        ])->assertOk();
        $this->postJson('/api/public/navigation-sessions', [
            'origin_node_id' => $fx['nEntrance']->id,
            'destination_room_ids' => [$fx['clinic']->id],
            'route_mode' => 'accessible',
            'kiosk_id' => $fx['kiosk1']->id,
        ])->assertCreated();

        // 2a. Draft preview test traffic (?preview_draft=1 by Admin against cloned Draft v2 IDs)
        $this->actingAs($admin)
            ->getJson("/api/public/rooms?q=Clinic&preview_draft=1&draft_version_id={$v2Id}")
            ->assertOk();
        $this->actingAs($admin)
            ->postJson("/api/public/routes?preview_draft=1&draft_version_id={$v2Id}", [
                'origin_node_id' => $v2EntranceId,
                'destination_room_ids' => [$v2RegistrarId],
                'route_mode' => 'standard',
            ])->assertOk();

        // 2b. Admin Route Tester (always logged as is_test = true)
        $this->actingAs($admin)
            ->postJson("/admin/api/map-versions/{$fx['version']->id}/validate-route", [
                'origin_node_id' => $fx['nEntrance']->id,
                'destination_room_ids' => [$fx['clinic']->id],
            ])->assertOk();

        // 2c. Explicit ?is_test=1 while authenticated as Map Editor (search, route, QR ended session)
        $this->actingAs($editor)
            ->getJson("/api/public/rooms?q=EditorTestMiss&is_test=1&kiosk_id={$fx['kiosk2']->id}")
            ->assertOk();
        $testToken = $this->actingAs($editor)
            ->postJson('/api/public/navigation-sessions?is_test=1', [
                'origin_node_id' => $fx['nEntrance']->id,
                'destination_room_ids' => [$fx['clinic']->id],
                'route_mode' => 'standard',
                'kiosk_id' => $fx['kiosk2']->id,
            ])->assertCreated()->json('token');
        auth()->logout();
        $this->flushSession();
        $this->patchJson("/api/public/navigation-sessions/{$testToken}/progress", ['action' => 'end_session'])->assertOk();

        // Real-only filter excludes ALL test activity while reporting test_totals separately
        $realReport = $this->actingAs($admin)->getJson('/admin/api/reports?activity=real')->assertOk();
        $realReport->assertJsonPath('overview.real.searches', 1);
        $realReport->assertJsonPath('overview.real.routes', 2); // calculate + store RouteLog
        $realReport->assertJsonPath('overview.real.qr_sessions', 1);
        $realReport->assertJsonPath('overview.test.searches', 2);
        $realReport->assertJsonPath('overview.test.routes', 4); // preview route + 2 validate-route + test QR RouteLog
        $realReport->assertJsonPath('overview.test.qr_sessions', 1);

        $realReport->assertJsonCount(1, 'popular_searches');
        $realReport->assertJsonPath('popular_searches.0.query_normalized', 'registrar');
        $realReport->assertJsonCount(0, 'failed_searches');
        $realReport->assertJsonPath('qr_sessions_by_end_reason.total', 1);
        $realReport->assertJsonPath('qr_sessions_by_end_reason.counts.active', 1);
        $realReport->assertJsonPath('qr_sessions_by_end_reason.counts.user_ended', 0);

        // Test-only filter isolates ONLY test records
        $testReport = $this->actingAs($admin)->getJson('/admin/api/reports?activity=test')->assertOk();
        $testReport->assertJsonCount(1, 'popular_searches');
        $testReport->assertJsonPath('popular_searches.0.query_normalized', 'clinic');
        $testReport->assertJsonCount(1, 'failed_searches');
        $testReport->assertJsonPath('failed_searches.0.query_normalized', 'editortestmiss');
        $testReport->assertJsonPath('accessible_usage.total_route_requests', 4);
        $testReport->assertJsonPath('qr_sessions_by_end_reason.total', 1);
        $testReport->assertJsonPath('qr_sessions_by_end_reason.counts.user_ended', 1);

        // Combined includes both
        $allReport = $this->actingAs($admin)->getJson('/admin/api/reports?activity=all')->assertOk();
        $allReport->assertJsonPath('qr_sessions_by_end_reason.total', 2);
        $allReport->assertJsonPath('accessible_usage.total_route_requests', 6);

        // MapVersion filter narrows report metrics strictly to the requested version
        $v2Only = $this->actingAs($admin)->getJson("/admin/api/reports?activity=test&map_version_id={$v2Id}")->assertOk();
        $v2Only->assertJsonCount(1, 'popular_searches');
        $v2Only->assertJsonPath('popular_searches.0.query_normalized', 'clinic');
        $v2Only->assertJsonCount(0, 'failed_searches');
        $v2Only->assertJsonPath('accessible_usage.total_route_requests', 1);

        // Date-window filter (?days=7) excludes events older than 7 days while keeping 30d/All Time intact
        auth()->logout();
        $this->flushSession();
        Carbon::setTestNow(now()->addDays(15));
        $this->actingAs($admin)->getJson('/admin/api/reports?activity=test&days=7')
            ->assertOk()
            ->assertJsonPath('overview.test.searches', 0)
            ->assertJsonCount(0, 'popular_searches');
        $this->actingAs($admin)->getJson('/admin/api/reports?activity=test&days=30')
            ->assertOk()
            ->assertJsonPath('overview.test.searches', 2)
            ->assertJsonCount(1, 'popular_searches');

        $this->assertSame(1, SearchLog::query()->where('is_test', false)->count());
        $this->assertSame(2, SearchLog::query()->where('is_test', true)->count());
        $this->assertSame(1, NavigationSession::query()->where('is_test', false)->count());
        $this->assertSame(1, NavigationSession::query()->where('is_test', true)->count());
        $this->assertSame(4, RouteLog::query()->where('is_test', true)->count());
    }
}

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
use App\Services\FloorAlignmentService;
use App\Services\MapVersionValidationService;
use App\Support\SampleGridPngGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FixNodeAlignmentCommandTest extends TestCase
{
    use RefreshDatabase;

    private function createTestDraftWithMisalignedGeometry(User $admin): array
    {
        $version = MapVersion::query()->create([
            'version_number' => 1,
            'label' => 'Alignment Test Draft',
            'status' => MapVersionStatus::Draft,
            'created_by' => $admin->id,
        ]);

        $building = Building::query()->create([
            'map_version_id' => $version->id,
            'code' => 'TST',
            'name' => 'Test Building',
            'has_indoor_plans' => true,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        $floor = Floor::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'display_name' => 'Test 1F',
            'level_order' => 1,
            'image_disk' => 'campus_maps',
            'image_path' => 'TESTFloor.png',
            'image_width_px' => 1000,
            'image_height_px' => 700,
            'scale_meters_per_px' => 0.05,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        $entrance = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'is_outdoor' => false,
            'node_type' => NodeType::BuildingEntrance,
            'label' => 'Test Entrance',
            'x' => 300,
            'y' => 270,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        $kioskNode = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'is_outdoor' => false,
            'node_type' => NodeType::Kiosk,
            'label' => 'Test Kiosk Anchor',
            'x' => 300,
            'y' => 255,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        Kiosk::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'code' => 'KIOSK-TEST',
            'name' => 'Main Kiosk',
            'assigned_node_id' => $kioskNode->id,
            'is_active' => true,
            'is_verified' => true,
        ]);

        // Closed room polygon [100..260, 100..220] (corridor lies below y > 220)
        // Hallway node placed intentionally inside room at (180, 205)
        $misalignedHall = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'is_outdoor' => false,
            'node_type' => NodeType::Hallway,
            'label' => 'Hall Inside Room',
            'x' => 180,
            'y' => 205,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        // RoomEntry doorway placed deep inside room at (180, 160)
        $deepDoor = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'is_outdoor' => false,
            'node_type' => NodeType::RoomEntry,
            'label' => 'RM 101 Entry',
            'x' => 180,
            'y' => 160,
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        $room = Room::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'primary_node_id' => $deepDoor->id,
            'name' => 'Room 101',
            'room_number' => '101',
            'category' => 'classroom',
            'is_searchable' => true,
            'hotspot_x' => 120,
            'hotspot_y' => 120,
            'hotspot_polygon_json' => [
                [100, 100],
                [260, 100],
                [260, 220],
                [100, 220],
            ],
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        $unverifiedEdge = NavEdge::query()->create([
            'map_version_id' => $version->id,
            'from_node_id' => $misalignedHall->id,
            'to_node_id' => $deepDoor->id,
            'edge_type' => EdgeType::Hallway,
            'is_accessible' => true,
            'is_verified_accessible' => true,
            'distance' => 99.0,
            'distance_is_verified' => false,
            'instruction_text' => 'Enter Room 101',
            'reverse_instruction_text' => 'Exit Room 101 to hallway',
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        $verifiedDistEdge = NavEdge::query()->create([
            'map_version_id' => $version->id,
            'from_node_id' => $kioskNode->id,
            'to_node_id' => $misalignedHall->id,
            'edge_type' => EdgeType::Hallway,
            'is_accessible' => true,
            'is_verified_accessible' => true,
            'distance' => 12.34,
            'distance_is_verified' => true,
            'instruction_text' => 'Walk along corridor',
            'reverse_instruction_text' => 'Walk back toward kiosk',
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        NavEdge::query()->create([
            'map_version_id' => $version->id,
            'from_node_id' => $entrance->id,
            'to_node_id' => $kioskNode->id,
            'edge_type' => EdgeType::Hallway,
            'is_accessible' => true,
            'is_verified_accessible' => true,
            'distance' => 1.0,
            'distance_is_verified' => true,
            'instruction_text' => 'Proceed to main kiosk',
            'reverse_instruction_text' => 'Walk to building entrance',
            'source_reference' => '[TEST]',
            'is_verified' => true,
        ]);

        return compact(
            'version',
            'building',
            'floor',
            'misalignedHall',
            'deepDoor',
            'room',
            'unverifiedEdge',
            'verifiedDistEdge',
        );
    }

    public function test_command_rejects_non_draft_map_versions(): void
    {
        $admin = User::factory()->admin()->create();
        ['version' => $version] = $this->createTestDraftWithMisalignedGeometry($admin);
        $version->update([
            'status' => MapVersionStatus::Published,
            'published_by' => $admin->id,
            'published_at' => now(),
        ]);

        $this->artisan('findmonarchs:fix-node-alignment', [
            '--map-version' => $version->id,
        ])->assertExitCode(1);
    }

    public function test_alignment_service_snaps_geometry_links_clean_image_and_flags_d2_unverified(): void
    {
        Storage::fake('campus_maps');
        $admin = User::factory()->admin()->create();
        $ctx = $this->createTestDraftWithMisalignedGeometry($admin);

        Storage::disk('campus_maps')->put('clean/~TESTFloor.jpg', SampleGridPngGenerator::generate(1200, 840));
        $manifestPath = Storage::disk('campus_maps')->path('test_manifest.json');
        file_put_contents($manifestPath, json_encode([
            'TESTFloor.png' => [
                'layout_file' => 'TESTFloor.png',
                'clean_file' => 'clean/~TESTFloor.jpg',
                'layout_width_px' => 1000,
                'layout_height_px' => 700,
                'clean_width_px' => 1200,
                'clean_height_px' => 840,
                'crop_right_x' => 1000,
                'overlap_score' => 0.96,
                'viewport_transform' => [
                    'scale_x' => 0.83333,
                    'scale_y' => 0.83333,
                    'offset_x' => 0.0,
                    'offset_y' => 0.0,
                ],
            ],
        ]));

        // First assert dry-run leaves everything untouched
        $drySummary = app(FloorAlignmentService::class)->alignDraftVersion(
            $ctx['version'],
            $manifestPath,
            true,
            true,
            true,
        );
        $this->assertTrue($drySummary['dry_run']);
        $this->assertSame(1, $drySummary['rooms_recentered']);
        $this->assertGreaterThanOrEqual(2, $drySummary['nodes_shifted']);
        $this->assertTrue((bool) $ctx['misalignedHall']->fresh()->is_verified);

        // Now apply real alignment
        $summary = app(FloorAlignmentService::class)->alignDraftVersion(
            $ctx['version'],
            $manifestPath,
            true,
            true,
            false,
        );
        $this->assertFalse($summary['dry_run']);
        $this->assertSame(1, $summary['public_images_linked']);

        $freshFloor = $ctx['floor']->fresh();
        $this->assertSame('clean/~TESTFloor.jpg', $freshFloor->public_image_path);
        $this->assertSame(1200, $freshFloor->public_image_width_px);

        $freshRoom = $ctx['room']->fresh();
        $this->assertEqualsWithDelta(180.0, (float) $freshRoom->hotspot_x, 2.0);
        $this->assertEqualsWithDelta(160.0, (float) $freshRoom->hotspot_y, 2.0);
        $this->assertFalse((bool) $freshRoom->is_verified);

        $freshHall = $ctx['misalignedHall']->fresh();
        $this->assertGreaterThan(220.0, (float) $freshHall->y); // Ejected outside room into corridor
        $this->assertFalse((bool) $freshHall->is_verified);

        $freshDoor = $ctx['deepDoor']->fresh();
        $this->assertEqualsWithDelta(220.0, (float) $freshDoor->y, 5.0); // Projected onto corridor-facing wall
        $this->assertFalse((bool) $freshDoor->is_verified);

        // Unverified distance updated while verified manual distance preserved; both flagged for D-2 inspection
        $freshUnverifiedEdge = $ctx['unverifiedEdge']->fresh();
        $this->assertNotEquals(99.0, (float) $freshUnverifiedEdge->distance);
        $this->assertFalse((bool) $freshUnverifiedEdge->is_verified);

        $freshVerifiedEdge = $ctx['verifiedDistEdge']->fresh();
        $this->assertEqualsWithDelta(12.34, (float) $freshVerifiedEdge->distance, 0.001);
        $this->assertFalse((bool) $freshVerifiedEdge->is_verified);

        // Zero critical publish blockers after alignment
        $validation = app(MapVersionValidationService::class)->validate($ctx['version']->fresh());
        $this->assertSame(0, $validation['critical_count']);
    }
}

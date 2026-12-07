<?php

namespace Tests\Feature\Admin;

use App\Enums\EdgeType;
use App\Enums\MapVersionStatus;
use App\Enums\NodeType;
use App\Models\Building;
use App\Models\Floor;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScaleCalibrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_calibration_forces_scale_verified_false_when_drawing_is_not_to_scale(): void
    {
        $editor = User::factory()->mapEditor()->create();
        $version = MapVersion::query()->create([
            'version_number' => 1,
            'label' => 'Calibration Draft',
            'status' => MapVersionStatus::Draft,
            'created_by' => $editor->id,
        ]);

        $building = Building::query()->create([
            'map_version_id' => $version->id,
            'code' => 'CAL',
            'name' => 'Calibration Building',
            'has_indoor_plans' => true,
            'source_reference' => '[TEST]',
        ]);

        $floor = Floor::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'display_name' => 'Ground Floor',
            'level_order' => 1,
            'is_not_to_scale' => true,
            'source_reference' => '[TEST]',
        ]);

        $response = $this->actingAs($editor)->patchJson("/admin/api/floors/{$floor->id}/calibration", [
            'point_a' => ['x' => 100, 'y' => 100],
            'point_b' => ['x' => 300, 'y' => 100],
            'reference_meters' => 20,
            'is_not_to_scale' => true,
            'scale_verified' => true, // Must be coerced to false because NOT TO SCALE
            'scale_note' => 'NOT TO SCALE (ESTIMATED)',
            'reestimate_unverified_edges' => false,
        ]);

        $response->assertOk()
            ->assertJsonPath('floor.scale_verified', false)
            ->assertJsonPath('floor.is_not_to_scale', true)
            ->assertJsonPath('reestimated_edges_count', 0);

        $fresh = $floor->fresh();
        $this->assertEqualsWithDelta(0.1, (float) $fresh->scale_meters_per_px, 0.0001);
        $this->assertFalse($fresh->scale_verified);
        $this->assertSame(200.0, (float) $fresh->calibration_json['pixel_distance']);
    }

    public function test_calibration_reestimates_unverified_edges_without_overwriting_verified_manual_distances(): void
    {
        $admin = User::factory()->admin()->create();
        $version = MapVersion::query()->create([
            'version_number' => 1,
            'label' => 'Edge Reestimation Draft',
            'status' => MapVersionStatus::Draft,
            'created_by' => $admin->id,
        ]);

        $building = Building::query()->create([
            'map_version_id' => $version->id,
            'code' => 'EDG',
            'name' => 'Edge Test Building',
            'has_indoor_plans' => true,
            'source_reference' => '[TEST]',
        ]);

        $floor = Floor::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'display_name' => 'First Floor',
            'level_order' => 1,
            'is_not_to_scale' => true,
            'source_reference' => '[TEST]',
        ]);

        $n1 = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'node_type' => NodeType::Hallway,
            'x' => 0,
            'y' => 0,
            'source_reference' => '[TEST]',
        ]);
        $n2 = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'node_type' => NodeType::Hallway,
            'x' => 100,
            'y' => 0,
            'source_reference' => '[TEST]',
        ]);
        $n3 = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'node_type' => NodeType::RoomEntry,
            'x' => 100,
            'y' => 100,
            'source_reference' => '[TEST]',
        ]);

        $unverifiedEdge = NavEdge::query()->create([
            'map_version_id' => $version->id,
            'from_node_id' => $n1->id,
            'to_node_id' => $n2->id,
            'edge_type' => EdgeType::Hallway,
            'distance' => 99.0,
            'distance_is_verified' => false,
            'instruction_text' => 'Walk east',
            'source_reference' => '[TEST]',
        ]);

        $verifiedEdge = NavEdge::query()->create([
            'map_version_id' => $version->id,
            'from_node_id' => $n2->id,
            'to_node_id' => $n3->id,
            'edge_type' => EdgeType::Hallway,
            'distance' => 42.50,
            'distance_is_verified' => true,
            'instruction_text' => 'Turn south',
            'source_reference' => '[TEST]',
        ]);

        // 100 px = 5 meters => 0.05 m/px
        $response = $this->actingAs($admin)->patchJson("/admin/api/floors/{$floor->id}/calibration", [
            'point_a' => ['x' => 0, 'y' => 0],
            'point_b' => ['x' => 100, 'y' => 0],
            'reference_meters' => 5,
            'is_not_to_scale' => true,
            'scale_verified' => false,
            'reestimate_unverified_edges' => true,
        ]);

        $response->assertOk()->assertJsonPath('reestimated_edges_count', 1);

        $this->assertEqualsWithDelta(5.0, (float) $unverifiedEdge->fresh()->distance, 0.01);
        $this->assertFalse($unverifiedEdge->fresh()->distance_is_verified);

        $this->assertEqualsWithDelta(42.5, (float) $verifiedEdge->fresh()->distance, 0.01);
        $this->assertTrue($verifiedEdge->fresh()->distance_is_verified);

        // Manual distance override per edge via editor PATCH endpoint
        $this->actingAs($admin)
            ->patchJson("/admin/api/edges/{$unverifiedEdge->id}", [
                'distance' => 13.75,
                'distance_is_verified' => true,
            ])
            ->assertOk()
            ->assertJsonPath('nav_edge.distance_is_verified', true);

        $this->assertEqualsWithDelta(13.75, (float) $unverifiedEdge->fresh()->distance, 0.01);
    }
}

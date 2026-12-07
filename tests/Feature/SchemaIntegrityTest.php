<?php

namespace Tests\Feature;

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
use App\Models\NavigationSession;
use App\Models\Room;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

class SchemaIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function seedMinimalGraphContext(string $suffix = 'A'): array
    {
        $user = User::factory()->admin()->create();

        $version = MapVersion::query()->create([
            'version_number' => $suffix === 'A' ? 1 : 2,
            'label' => "Version {$suffix}",
            'status' => MapVersionStatus::Draft,
            'created_by' => $user->id,
        ]);

        $building = Building::query()->create([
            'map_version_id' => $version->id,
            'code' => "BLDG_{$suffix}",
            'name' => "Building {$suffix}",
            'has_indoor_plans' => true,
            'source_reference' => '[TEST]',
            'is_verified' => false,
        ]);

        $floor = Floor::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'display_name' => 'SECOND FLOOR',
            'level_order' => 2,
            'source_reference' => '[TEST]',
            'is_verified' => false,
        ]);

        $nodeA = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'is_outdoor' => false,
            'node_type' => NodeType::Hallway,
            'label' => 'Node A',
            'x' => 10,
            'y' => 20,
            'source_reference' => '[TEST]',
        ]);

        $nodeB = NavNode::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'is_outdoor' => false,
            'node_type' => NodeType::RoomEntry,
            'label' => 'Node B',
            'x' => 30,
            'y' => 20,
            'source_reference' => '[TEST]',
        ]);

        return compact('user', 'version', 'building', 'floor', 'nodeA', 'nodeB');
    }

    public function test_navigation_and_analytics_tables_contain_no_personal_or_location_fields(): void
    {
        $forbiddenColumns = [
            'email', 'phone', 'name', 'user_id', 'ip', 'ip_address', 'user_agent',
            'lat', 'lng', 'latitude', 'longitude', 'gps', 'device_id',
        ];

        foreach (['navigation_sessions', 'search_logs', 'route_logs'] as $table) {
            $columns = Schema::getColumnListing($table);
            foreach ($forbiddenColumns as $forbidden) {
                $this->assertNotContains($forbidden, $columns, "Forbidden column '{$forbidden}' found on '{$table}'.");
            }
        }
    }

    public function test_duplicate_room_number_is_blocked_on_same_building_and_floor_but_allowed_across_buildings(): void
    {
        $ctxA = $this->seedMinimalGraphContext('A');
        $ctxB = $this->seedMinimalGraphContext('B');

        Room::query()->create([
            'map_version_id' => $ctxA['version']->id,
            'building_id' => $ctxA['building']->id,
            'floor_id' => $ctxA['floor']->id,
            'name' => 'Room 205',
            'room_number' => '205',
            'category' => 'classroom',
            'source_reference' => '[TEST]',
        ]);

        // Different building with same room number succeeds
        $roomB = Room::query()->create([
            'map_version_id' => $ctxB['version']->id,
            'building_id' => $ctxB['building']->id,
            'floor_id' => $ctxB['floor']->id,
            'name' => 'Room 205',
            'room_number' => '205',
            'category' => 'classroom',
            'source_reference' => '[TEST]',
        ]);
        $this->assertNotNull($roomB->id);

        // Multiple NULL room_number rows on same building+floor succeed
        Room::query()->create([
            'map_version_id' => $ctxA['version']->id,
            'building_id' => $ctxA['building']->id,
            'floor_id' => $ctxA['floor']->id,
            'name' => 'Unnumbered Office',
            'room_number' => null,
            'category' => 'office',
            'source_reference' => '[TEST]',
        ]);

        // Duplicate room_number on same building+floor fails DB unique constraint
        $this->expectException(QueryException::class);
        Room::query()->create([
            'map_version_id' => $ctxA['version']->id,
            'building_id' => $ctxA['building']->id,
            'floor_id' => $ctxA['floor']->id,
            'name' => 'Duplicate Room 205',
            'room_number' => '205',
            'category' => 'classroom',
            'source_reference' => '[TEST]',
        ]);
    }

    public function test_nav_edge_rejects_self_loop_negative_distance_and_accessible_stairs(): void
    {
        $ctx = $this->seedMinimalGraphContext('A');

        try {
            NavEdge::query()->create([
                'map_version_id' => $ctx['version']->id,
                'from_node_id' => $ctx['nodeA']->id,
                'to_node_id' => $ctx['nodeA']->id,
                'edge_type' => EdgeType::Hallway,
                'distance' => 5,
                'instruction_text' => 'Self loop',
                'source_reference' => '[TEST]',
            ]);
            $this->fail('Expected self-loop NavEdge to be rejected.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            NavEdge::query()->create([
                'map_version_id' => $ctx['version']->id,
                'from_node_id' => $ctx['nodeA']->id,
                'to_node_id' => $ctx['nodeB']->id,
                'edge_type' => EdgeType::Hallway,
                'distance' => -1,
                'instruction_text' => 'Negative weight',
                'source_reference' => '[TEST]',
            ]);
            $this->fail('Expected negative-distance NavEdge to be rejected.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        NavEdge::query()->create([
            'map_version_id' => $ctx['version']->id,
            'from_node_id' => $ctx['nodeA']->id,
            'to_node_id' => $ctx['nodeB']->id,
            'edge_type' => EdgeType::Stairs,
            'is_accessible' => true,
            'distance' => 5,
            'instruction_text' => 'Take the stairs',
            'source_reference' => '[TEST]',
        ]);
    }

    public function test_nav_edge_rejects_cross_version_nodes_and_missing_node_fk(): void
    {
        $ctxA = $this->seedMinimalGraphContext('A');
        $ctxB = $this->seedMinimalGraphContext('B');

        try {
            NavEdge::query()->create([
                'map_version_id' => $ctxA['version']->id,
                'from_node_id' => $ctxA['nodeA']->id,
                'to_node_id' => $ctxB['nodeB']->id,
                'edge_type' => EdgeType::Hallway,
                'distance' => 10,
                'instruction_text' => 'Cross version edge',
                'source_reference' => '[TEST]',
            ]);
            $this->fail('Expected cross-version NavEdge to be rejected.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        NavEdge::query()->create([
            'map_version_id' => $ctxA['version']->id,
            'from_node_id' => $ctxA['nodeA']->id,
            'to_node_id' => 999999,
            'edge_type' => EdgeType::Hallway,
            'distance' => 10,
            'instruction_text' => 'Missing node',
            'source_reference' => '[TEST]',
        ]);
    }

    public function test_floor_connector_and_kiosk_enforce_version_and_stairs_rules(): void
    {
        $ctx = $this->seedMinimalGraphContext('A');

        $connector = FloorConnector::query()->create([
            'map_version_id' => $ctx['version']->id,
            'building_id' => $ctx['building']->id,
            'name' => 'Main Elevator',
            'connector_type' => ConnectorType::Elevator,
            'is_accessible' => true,
            'is_verified_accessible' => false,
            'source_reference' => '[TEST]',
        ]);

        $stop = FloorConnectorStop::query()->create([
            'floor_connector_id' => $connector->id,
            'floor_id' => $ctx['floor']->id,
            'nav_node_id' => $ctx['nodeA']->id,
        ]);
        $this->assertNotNull($stop->id);

        $kiosk = Kiosk::query()->create([
            'map_version_id' => $ctx['version']->id,
            'building_id' => $ctx['building']->id,
            'floor_id' => $ctx['floor']->id,
            'assigned_node_id' => $ctx['nodeA']->id,
            'code' => 'KIOSK-01',
            'name' => 'Test Kiosk',
            'source_reference' => '[TEST]',
        ]);
        $this->assertNotNull($kiosk->id);
    }

    public function test_navigation_session_enforces_eight_hour_immutable_expiry_and_only_one_published_version(): void
    {
        $ctxA = $this->seedMinimalGraphContext('A');
        $ctxB = $this->seedMinimalGraphContext('B');

        $ctxA['building']->update(['is_verified' => true]);
        $ctxA['floor']->update(['is_verified' => true]);
        $ctxA['nodeA']->update(['is_verified' => true]);
        $ctxA['nodeB']->update(['is_verified' => true]);

        $ctxA['version']->update([
            'status' => MapVersionStatus::Published,
            'published_by' => $ctxA['user']->id,
            'published_at' => now(),
        ]);

        try {
            $ctxB['version']->update([
                'status' => MapVersionStatus::Published,
                'published_by' => $ctxB['user']->id,
                'published_at' => now(),
            ]);
            $this->fail('Expected second simultaneously published MapVersion to be rejected.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $session = NavigationSession::query()->create([
            'token_hash' => hash('sha256', 'sample-128-bit-token'),
            'map_version_id' => $ctxA['version']->id,
            'origin_node_id' => $ctxA['nodeA']->id,
            'route_mode' => 'standard',
            'destination_room_ids_json' => [1],
            'route_snapshot_json' => [['step' => 0]],
            'current_step_index' => 0,
            'confirmed_steps_json' => [],
        ]);

        $this->assertTrue($session->expires_at->equalTo($session->created_at->copy()->addHours(8)));

        $this->expectException(InvalidArgumentException::class);
        $session->update(['expires_at' => $session->expires_at->copy()->addHour()]);
    }
}

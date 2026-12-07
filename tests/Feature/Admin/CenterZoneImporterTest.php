<?php

namespace Tests\Feature\Admin;

use App\Enums\ConnectorType;
use App\Enums\EdgeType;
use App\Enums\MapVersionStatus;
use App\Models\Building;
use App\Models\Floor;
use App\Models\FloorConnector;
use App\Models\FloorConnectorStop;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\Room;
use App\Models\User;
use App\Support\SampleGridPngGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CenterZoneImporterTest extends TestCase
{
    use RefreshDatabase;

    private function seedFakeCenterImages(): void
    {
        Storage::fake('campus_maps');
        $images = [
            'CENTERZONEGroundFloor.png' => [976, 640],
            'CENTERZONE2ndFloor.png' => [981, 642],
            'CENTERZONE3rdFloor.png' => [970, 646],
            'CENTERZONE4thFloor.png' => [973, 646],
            'CENTERZONE5thFloor.png' => [975, 649],
        ];

        foreach ($images as $file => [$w, $h]) {
            Storage::disk('campus_maps')->put($file, SampleGridPngGenerator::generate($w, $h));
        }
    }

    public function test_import_centerzone_creates_exact_counts_and_respects_ramp_accessibility_and_stair_rules(): void
    {
        $this->seedFakeCenterImages();
        User::factory()->admin()->create();

        $this->artisan('findmonarchs:import-centerzone')->assertSuccessful();

        $version = MapVersion::query()->latest('id')->firstOrFail();
        $this->assertSame(MapVersionStatus::Draft, $version->status);

        $building = Building::query()->where('map_version_id', $version->id)->where('code', 'CENTER')->firstOrFail();
        $this->assertFalse($building->is_verified);

        $floors = Floor::query()->where('building_id', $building->id)->orderBy('level_order')->get();
        $this->assertCount(5, $floors);
        $this->assertSame([1, 2, 3, 4, 5], $floors->pluck('level_order')->all());

        // 7 + 6 + 6 + 5 + 9 = 33 rooms (0 restrooms, 5F CORRIDOR represented as hallway node)
        $rooms = Room::query()->where('building_id', $building->id)->get();
        $this->assertCount(33, $rooms);
        $this->assertSame(0, $rooms->whereNull('primary_node_id')->count());
        $this->assertSame(0, $rooms->where('category', 'restroom')->count());
        $this->assertSame(0, $rooms->where('name', 'CORRIDOR')->count());

        // 6 confirmed staff_only rooms: SERVER ROOM (GF & 5F), STOCK ROOM, CONTROL BOOTH, EQUIPMENT ROOM, AUDIO BOOTH
        $staffOnlyNames = $rooms->where('staff_only', true)->pluck('name')->sort()->values()->all();
        $this->assertSame([
            'AUDIO BOOTH',
            'CONTROL BOOTH',
            'EQUIPMENT ROOM',
            'SERVER ROOM',
            'SERVER ROOM',
            'STOCK ROOM',
        ], $staffOnlyNames);

        // Connectors: 4 connectors (7 stops), 0 elevators, 1 verified-accessible RAMP DOWN
        $connectors = FloorConnector::query()->where('building_id', $building->id)->with('stops')->get();
        $this->assertCount(4, $connectors);
        $this->assertSame(0, $connectors->where('connector_type', ConnectorType::Elevator)->count());

        $ramp = $connectors->firstWhere('connector_type', ConnectorType::Ramp);
        $this->assertNotNull($ramp);
        $this->assertTrue($ramp->is_accessible);
        $this->assertTrue($ramp->is_verified_accessible);

        foreach ($connectors->where('connector_type', ConnectorType::Stairs) as $stairConn) {
            $this->assertFalse($stairConn->is_accessible);
            $this->assertFalse($stairConn->is_verified_accessible);
        }
        $this->assertSame(7, FloorConnectorStop::query()->whereIn('floor_connector_id', $connectors->pluck('id'))->count());

        // Nodes & Edges: 64 nodes, 63 edges (60 verified-accessible level + ramp edges, 3 non-accessible stair flights)
        $nodes = NavNode::query()->where('building_id', $building->id)->get();
        $this->assertCount(64, $nodes);
        $edges = NavEdge::query()->where('map_version_id', $version->id)->get();
        $this->assertCount(63, $edges);
        $this->assertSame(60, $edges->where('is_verified_accessible', true)->count());
        $this->assertSame(3, $edges->where('edge_type', EdgeType::Stairs)->count());
        $this->assertSame(1, $edges->where('edge_type', EdgeType::Ramp)->where('is_verified_accessible', true)->count());

        foreach ($edges->where('edge_type', EdgeType::Stairs) as $stairEdge) {
            $this->assertFalse($stairEdge->is_accessible);
            $this->assertFalse($stairEdge->is_verified_accessible);
        }

        // Verify per-floor rooms reachable along level verified-accessible hallways from each floor's West Wing portal
        $accAdj = [];
        $fullAdj = [];
        foreach ($edges as $edge) {
            $fullAdj[$edge->from_node_id][] = $edge->to_node_id;
            $fullAdj[$edge->to_node_id][] = $edge->from_node_id;
            if ($edge->is_verified_accessible) {
                $accAdj[$edge->from_node_id][] = $edge->to_node_id;
                $accAdj[$edge->to_node_id][] = $edge->from_node_id;
            }
        }

        foreach ($floors as $floor) {
            $westPortal = $nodes->where('floor_id', $floor->id)->first(
                fn (NavNode $n) => str_contains((string) $n->label, 'Portal'),
            );
            $this->assertNotNull($westPortal);
            $visitedAcc = $this->bfs($accAdj, $westPortal->id);
            foreach ($rooms->where('floor_id', $floor->id) as $r) {
                $this->assertArrayHasKey($r->primary_node_id, $visitedAcc);
            }
        }

        // Upper Floors 2F–5F are connected internally across Center Zone stairs in full graph (26 rooms)
        $f2Portal = $nodes->firstWhere('label', 'West Wing 2F Portal (Center Zone)');
        $visitedUpper = $this->bfs($fullAdj, $f2Portal->id);
        $f1Id = $floors->firstWhere('level_order', 1)->id;
        foreach ($rooms->where('floor_id', '!=', $f1Id) as $upperRoom) {
            $this->assertArrayHasKey($upperRoom->primary_node_id, $visitedUpper);
        }

        // Idempotency checks
        $this->artisan('findmonarchs:import-centerzone', ['--map-version' => $version->id])->assertFailed();
        $this->artisan('findmonarchs:import-centerzone', ['--map-version' => $version->id, '--replace' => true])->assertSuccessful();
        $this->assertCount(33, Room::query()->where('map_version_id', $version->id)->get());
    }

    /**
     * @param array<int, list<int>> $adj
     * @return array<int, bool>
     */
    private function bfs(array $adj, int $startId): array
    {
        $visited = [$startId => true];
        $queue = [$startId];
        while ($queue !== []) {
            $cur = array_shift($queue);
            foreach ($adj[$cur] ?? [] as $next) {
                if (! isset($visited[$next])) {
                    $visited[$next] = true;
                    $queue[] = $next;
                }
            }
        }

        return $visited;
    }
}

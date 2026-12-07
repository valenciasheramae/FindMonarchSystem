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

class EastWingImporterTest extends TestCase
{
    use RefreshDatabase;

    private function seedFakeEastImages(): void
    {
        Storage::fake('campus_maps');
        $images = [
            'EASTWINGGroundFloor.png' => [979, 640],
            'EASTWING2ndFloor.png' => [972, 645],
            'EASTWING3rdFloor.png' => [976, 643],
        ];

        foreach ($images as $file => [$w, $h]) {
            Storage::disk('campus_maps')->put($file, SampleGridPngGenerator::generate($w, $h));
        }
    }

    public function test_import_eastwing_creates_exact_counts_and_closes_staff_stairway_one(): void
    {
        $this->seedFakeEastImages();
        User::factory()->admin()->create();

        $this->artisan('findmonarchs:import-eastwing')->assertSuccessful();

        $version = MapVersion::query()->latest('id')->firstOrFail();
        $this->assertSame(MapVersionStatus::Draft, $version->status);

        $building = Building::query()->where('map_version_id', $version->id)->where('code', 'EAST')->firstOrFail();
        $this->assertFalse($building->is_verified);

        $floors = Floor::query()->where('building_id', $building->id)->orderBy('level_order')->get();
        $this->assertCount(3, $floors);
        $this->assertSame([
            'EAST WING FIRST FLOOR',
            'EAST WING SECOND FLOOR',
            'EAST WING THIRD FLOOR',
        ], $floors->pluck('display_name')->all());

        // 10 (1F) + 8 (2F) + 9 (3F) = 27 rooms
        $rooms = Room::query()->where('building_id', $building->id)->get();
        $this->assertCount(27, $rooms);
        $this->assertSame(1, $rooms->where('name', 'FACULTY OFFICE')->count());
        $this->assertEqualsWithDelta(169.51, (float) $rooms->firstWhere('name', 'FACULTY OFFICE')->area_sqm, 0.01);
        $this->assertSame(4, $rooms->where('category', 'restroom')->where('is_searchable', true)->count());

        // 4 confirmed staff_only rooms
        $staffOnlyNames = $rooms->where('staff_only', true)->pluck('name')->sort()->values()->all();
        $this->assertSame([
            'ADMIN OFFICE',
            'CAPS OFFICE',
            'CONFERENCE ROOM',
            'FACULTY LOUNGE',
        ], $staffOnlyNames);

        // 1 skipped room without visible doorway: HIGHSCHOOL DEPUTY PRINCIPAL'S OFFICE
        $withoutNode = $rooms->whereNull('primary_node_id')->pluck('name')->all();
        $this->assertSame(["HIGHSCHOOL DEPUTY PRINCIPAL'S OFFICE"], $withoutNode);

        // Connectors: 2 stair connectors (6 stops), 0 elevators
        $connectors = FloorConnector::query()->where('building_id', $building->id)->with('stops')->get();
        $this->assertCount(2, $connectors);
        $this->assertSame(0, $connectors->where('connector_type', ConnectorType::Elevator)->count());
        foreach ($connectors as $conn) {
            $this->assertSame(ConnectorType::Stairs, $conn->connector_type);
            $this->assertFalse($conn->is_accessible);
            $this->assertFalse($conn->is_verified_accessible);
        }
        $this->assertSame(6, FloorConnectorStop::query()->whereIn('floor_connector_id', $connectors->pluck('id'))->count());

        // Nodes & Edges: 46 nodes, 47 edges (43 verified-accessible level edges, 4 stair edges, 2 closed NE Stairway 1 flights)
        $nodes = NavNode::query()->where('building_id', $building->id)->get();
        $this->assertCount(46, $nodes);
        $edges = NavEdge::query()->where('map_version_id', $version->id)->get();
        $this->assertCount(47, $edges);
        $this->assertSame(43, $edges->where('is_verified_accessible', true)->count());
        $this->assertSame(4, $edges->where('edge_type', EdgeType::Stairs)->count());
        $this->assertSame(2, $edges->where('is_closed', true)->count());

        foreach ($edges->where('edge_type', EdgeType::Stairs) as $stairEdge) {
            $this->assertFalse($stairEdge->is_accessible);
            $this->assertFalse($stairEdge->is_verified_accessible);
        }

        // Open public routing (is_closed = false) from South Main Entrance reaches all 26 linked rooms via Stairway 2
        $entrance = $nodes->firstWhere('label', 'East Wing South Main Entrance');
        $this->assertNotNull($entrance);

        $publicAdj = [];
        foreach ($edges->where('is_closed', false) as $edge) {
            $publicAdj[$edge->from_node_id][] = $edge->to_node_id;
            $publicAdj[$edge->to_node_id][] = $edge->from_node_id;
        }
        $visitedPublic = $this->bfs($publicAdj, $entrance->id);
        foreach ($rooms->whereNotNull('primary_node_id') as $linkedRoom) {
            $this->assertArrayHasKey($linkedRoom->primary_node_id, $visitedPublic);
        }

        // Per-floor verified-accessible check on 2F & 3F from Center portals
        $accAdj = [];
        foreach ($edges->where('is_verified_accessible', true)->where('is_closed', false) as $edge) {
            $accAdj[$edge->from_node_id][] = $edge->to_node_id;
            $accAdj[$edge->to_node_id][] = $edge->from_node_id;
        }
        $f2Portal = $nodes->firstWhere('label', 'Center Zone 2F Portal (East Wing)');
        $f3Portal = $nodes->firstWhere('label', 'Center Zone 3F Portal (East Wing)');
        $f2Id = $floors->firstWhere('level_order', 2)->id;
        $f3Id = $floors->firstWhere('level_order', 3)->id;

        $v2 = $this->bfs($accAdj, $f2Portal->id);
        foreach ($rooms->where('floor_id', $f2Id) as $r2) {
            $this->assertArrayHasKey($r2->primary_node_id, $v2);
        }
        $v3 = $this->bfs($accAdj, $f3Portal->id);
        foreach ($rooms->where('floor_id', $f3Id) as $r3) {
            $this->assertArrayHasKey($r3->primary_node_id, $v3);
        }

        // Idempotency checks
        $this->artisan('findmonarchs:import-eastwing', ['--map-version' => $version->id])->assertFailed();
        $this->artisan('findmonarchs:import-eastwing', ['--map-version' => $version->id, '--replace' => true])->assertSuccessful();
        $this->assertCount(27, Room::query()->where('map_version_id', $version->id)->get());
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

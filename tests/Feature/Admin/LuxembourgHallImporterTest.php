<?php

namespace Tests\Feature\Admin;

use App\Enums\EdgeType;
use App\Enums\MapVersionStatus;
use App\Models\Building;
use App\Models\Floor;
use App\Models\FloorConnector;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\Room;
use App\Models\User;
use App\Support\SampleGridPngGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LuxembourgHallImporterTest extends TestCase
{
    use RefreshDatabase;

    private function seedFakeLuxImage(): void
    {
        Storage::fake('campus_maps');
        Storage::disk('campus_maps')->put(
            'LUXEMBOURGHALL.png',
            SampleGridPngGenerator::generate(1023, 700),
        );
    }

    public function test_import_luxembourghall_creates_exact_counts_and_respects_stage_and_corner_rules(): void
    {
        $this->seedFakeLuxImage();
        User::factory()->admin()->create();

        $this->artisan('findmonarchs:import-luxembourghall')->assertSuccessful();

        $version = MapVersion::query()->latest('id')->firstOrFail();
        $this->assertSame(MapVersionStatus::Draft, $version->status);

        $building = Building::query()->where('map_version_id', $version->id)->where('code', 'LUX')->firstOrFail();
        $this->assertFalse($building->is_verified);

        $floors = Floor::query()->where('building_id', $building->id)->get();
        $this->assertCount(1, $floors);
        $floor = $floors->firstOrFail();
        $this->assertSame('LUXEMBOURG HALL', $floor->display_name);
        $this->assertSame(1023, $floor->image_width_px);
        $this->assertSame(700, $floor->image_height_px);
        $this->assertFalse($floor->is_verified);

        // Rooms: 2 public (HALL AREA 531.35 sqm, STAGE AREA) + 5 staff-only corner rooms = 7 total, 0 restrooms
        $rooms = Room::query()->where('building_id', $building->id)->get();
        $this->assertCount(7, $rooms);
        $this->assertSame(0, $rooms->where('category', 'restroom')->count());
        foreach ($rooms as $room) {
            $this->assertFalse($room->is_verified);
        }

        $hallArea = $rooms->firstWhere('name', 'HALL AREA');
        $this->assertNotNull($hallArea);
        $this->assertFalse($hallArea->staff_only);
        $this->assertEqualsWithDelta(531.35, (float) $hallArea->area_sqm, 0.01);

        $stageArea = $rooms->firstWhere('name', 'STAGE AREA');
        $this->assertNotNull($stageArea);
        $this->assertFalse($stageArea->staff_only);

        $staffCornerNames = $rooms->where('staff_only', true)->pluck('name')->sort()->values()->all();
        $this->assertSame([
            'Corner Room (Northeast Inner)',
            'Corner Room (Northeast Outer)',
            'Corner Room (Northwest Inner)',
            'Corner Room (Northwest Outer)',
            'Corner Room (Southwest)',
        ], $staffCornerNames);

        // Only SW corner booth has an interior door into HALL AREA; 4 NW/NE bays stay primary_node_id = null
        $withoutNodeNames = $rooms->whereNull('primary_node_id')->pluck('name')->sort()->values()->all();
        $this->assertSame([
            'Corner Room (Northeast Inner)',
            'Corner Room (Northeast Outer)',
            'Corner Room (Northwest Inner)',
            'Corner Room (Northwest Outer)',
        ], $withoutNodeNames);
        $this->assertNotNull($rooms->firstWhere('name', 'Corner Room (Southwest)')?->primary_node_id);

        // Connectors: 0 (single-floor building)
        $this->assertCount(0, FloorConnector::query()->where('building_id', $building->id)->get());

        // Nodes & Edges: 14 nodes, 15 edges (10 verified-accessible level edges, 3 stair edges, 5 closed edges)
        $nodes = NavNode::query()->where('building_id', $building->id)->get();
        $this->assertCount(14, $nodes);
        $edges = NavEdge::query()->where('map_version_id', $version->id)->get();
        $this->assertCount(15, $edges);
        $this->assertSame(10, $edges->where('is_verified_accessible', true)->count());
        $this->assertSame(3, $edges->where('edge_type', EdgeType::Stairs)->count());
        $this->assertSame(5, $edges->where('is_closed', true)->count());

        foreach ($edges->where('edge_type', EdgeType::Stairs) as $stairEdge) {
            $this->assertFalse($stairEdge->is_accessible);
            $this->assertFalse($stairEdge->is_verified_accessible);
        }
        foreach ($edges as $edge) {
            $this->assertFalse($edge->distance_is_verified);
            $this->assertFalse($edge->is_verified);
        }

        // Open public walking (is_closed = false) from South Main Entrance reaches HALL AREA, SW Corner Booth, and STAGE AREA (via front center steps)
        $entrance = $nodes->firstWhere('label', 'Luxembourg Hall South Main Entrance');
        $this->assertNotNull($entrance);

        $publicAdj = [];
        foreach ($edges->where('is_closed', false) as $edge) {
            $publicAdj[$edge->from_node_id][] = $edge->to_node_id;
            $publicAdj[$edge->to_node_id][] = $edge->from_node_id;
        }
        $visitedPublic = $this->bfs($publicAdj, $entrance->id);
        $this->assertArrayHasKey($hallArea->primary_node_id, $visitedPublic);
        $this->assertArrayHasKey($stageArea->primary_node_id, $visitedPublic);
        $this->assertArrayHasKey($rooms->firstWhere('name', 'Corner Room (Southwest)')?->primary_node_id, $visitedPublic);

        // Emergency exit and backstage side stage stairs must NOT be entered on open public BFS
        $exitSe = $nodes->firstWhere('label', 'Luxembourg Hall Southeast Emergency Exit');
        $stageW = $nodes->firstWhere('label', 'West Side Stage Stairs');
        $stageE = $nodes->firstWhere('label', 'East Side Stage Stairs');
        $this->assertArrayNotHasKey($exitSe->id, $visitedPublic);
        $this->assertArrayNotHasKey($stageW->id, $visitedPublic);
        $this->assertArrayNotHasKey($stageE->id, $visitedPublic);

        // Verified-accessible routing reaches HALL AREA & SW Corner Booth, but blocks STAGE AREA (steps-only)
        $accAdj = [];
        foreach ($edges->where('is_verified_accessible', true)->where('is_closed', false) as $edge) {
            $accAdj[$edge->from_node_id][] = $edge->to_node_id;
            $accAdj[$edge->to_node_id][] = $edge->from_node_id;
        }
        $visitedAcc = $this->bfs($accAdj, $entrance->id);
        $this->assertArrayHasKey($hallArea->primary_node_id, $visitedAcc);
        $this->assertArrayHasKey($rooms->firstWhere('name', 'Corner Room (Southwest)')?->primary_node_id, $visitedAcc);
        $this->assertArrayNotHasKey($stageArea->primary_node_id, $visitedAcc);

        // Idempotency checks
        $this->artisan('findmonarchs:import-luxembourghall', ['--map-version' => $version->id])->assertFailed();
        $this->artisan('findmonarchs:import-luxembourghall', ['--map-version' => $version->id, '--replace' => true])->assertSuccessful();
        $this->assertCount(7, Room::query()->where('map_version_id', $version->id)->get());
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

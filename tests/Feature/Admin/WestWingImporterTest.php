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

class WestWingImporterTest extends TestCase
{
    use RefreshDatabase;

    private function seedFakeWestImages(): void
    {
        Storage::fake('campus_maps');
        $images = [
            'WESTWINGroundFloor.png' => [969, 649],
            'WESTWING2ndFloor.png' => [988, 649],
            'WESTWING3rdFloor.png' => [973, 648],
            'WESTWING4thFloor.png' => [973, 640],
            'WESTWING5thFloor.png' => [979, 639],
            'WESTWING6thFloor.png' => [973, 648],
        ];

        foreach ($images as $file => [$w, $h]) {
            Storage::disk('campus_maps')->put($file, SampleGridPngGenerator::generate($w, $h));
        }
    }

    public function test_import_westwing_creates_exact_counts_and_stops_elevator_at_fifth_floor(): void
    {
        $this->seedFakeWestImages();
        User::factory()->admin()->create();

        $this->artisan('findmonarchs:import-westwing')->assertSuccessful();

        $version = MapVersion::query()->latest('id')->firstOrFail();
        $this->assertSame(MapVersionStatus::Draft, $version->status);

        $building = Building::query()->where('map_version_id', $version->id)->where('code', 'WEST')->firstOrFail();
        $this->assertFalse($building->is_verified);

        $floors = Floor::query()->where('building_id', $building->id)->orderBy('level_order')->get();
        $this->assertCount(6, $floors);
        $this->assertSame([1, 2, 3, 4, 5, 6], $floors->pluck('level_order')->all());

        // 5 (GF) + 7 (2F) + 7 (3F) + 7 (4F) + 7 (5F) + 6 (6F) = 39 rooms
        $rooms = Room::query()->where('building_id', $building->id)->get();
        $this->assertCount(39, $rooms);
        $this->assertSame(0, $rooms->whereNull('primary_node_id')->count());
        $this->assertSame(8, $rooms->where('category', 'restroom')->where('is_searchable', true)->count());

        // 5 confirmed staff_only rooms: ARCHIVE ROOM, ROOF DECK, CONTROL BOOTH, STORAGE ROOM, MECHANICAL ROOM
        $staffOnlyNames = $rooms->where('staff_only', true)->pluck('name')->sort()->values()->all();
        $this->assertSame([
            'ARCHIVE ROOM',
            'CONTROL BOOTH',
            'MECHANICAL ROOM',
            'ROOF DECK',
            'STORAGE ROOM',
        ], $staffOnlyNames);

        // Exact printed sqm preserved
        $this->assertEqualsWithDelta(98.60, (float) $rooms->firstWhere('name', 'TECHNICAL ARTS ROOM')->area_sqm, 0.01);
        $this->assertEqualsWithDelta(103.85, (float) $rooms->firstWhere('name', 'SCHOOL OF THE FUTURE')->area_sqm, 0.01);
        $this->assertNull($rooms->firstWhere('name', 'ROOF DECK')->area_sqm);

        // Connectors: Elevator (5 stops: 1F..5F ONLY), Stairway 1 (6 stops: 1F..6F)
        $connectors = FloorConnector::query()->where('building_id', $building->id)->with('stops')->get();
        $this->assertCount(2, $connectors);

        $elevator = $connectors->firstWhere('connector_type', ConnectorType::Elevator);
        $this->assertNotNull($elevator);
        $this->assertTrue($elevator->is_accessible);
        $this->assertTrue($elevator->is_verified_accessible);
        $this->assertCount(5, $elevator->stops);

        $sixthFloorId = $floors->firstWhere('level_order', 6)->id;
        $this->assertFalse($elevator->stops->pluck('floor_id')->contains($sixthFloorId));

        $stairs = $connectors->firstWhere('connector_type', ConnectorType::Stairs);
        $this->assertNotNull($stairs);
        $this->assertFalse($stairs->is_accessible);
        $this->assertFalse($stairs->is_verified_accessible);
        $this->assertCount(6, $stairs->stops);
        $this->assertSame(11, FloorConnectorStop::query()->whereIn('floor_connector_id', $connectors->pluck('id'))->count());

        // Nodes & Edges
        $nodes = NavNode::query()->where('building_id', $building->id)->get();
        $this->assertCount(68, $nodes);
        $edges = NavEdge::query()->where('map_version_id', $version->id)->get();
        $this->assertCount(71, $edges);
        $this->assertSame(58, $edges->where('is_verified_accessible', true)->count());

        // Accessible BFS reaches ONLY Floors 1..5 (33 rooms) and CANNOT reach 6th Floor rooms (6 rooms)
        $entrance = $nodes->firstWhere('label', 'West Wing South Main Entrance');
        $this->assertNotNull($entrance);

        $accessibleAdj = [];
        $fullAdj = [];
        foreach ($edges as $edge) {
            $fullAdj[$edge->from_node_id][] = $edge->to_node_id;
            $fullAdj[$edge->to_node_id][] = $edge->from_node_id;
            if ($edge->is_verified_accessible) {
                $accessibleAdj[$edge->from_node_id][] = $edge->to_node_id;
                $accessibleAdj[$edge->to_node_id][] = $edge->from_node_id;
            }
        }

        $accessibleVisited = $this->bfs($accessibleAdj, $entrance->id);
        foreach ($rooms->where('floor_id', '!=', $sixthFloorId) as $r) {
            $this->assertArrayHasKey($r->primary_node_id, $accessibleVisited);
        }
        foreach ($rooms->where('floor_id', $sixthFloorId) as $r6) {
            $this->assertArrayNotHasKey($r6->primary_node_id, $accessibleVisited);
        }

        // General BFS reaches all 39 rooms across all 6 floors
        $fullVisited = $this->bfs($fullAdj, $entrance->id);
        foreach ($rooms as $room) {
            $this->assertArrayHasKey($room->primary_node_id, $fullVisited);
        }

        // Idempotency checks
        $this->artisan('findmonarchs:import-westwing', ['--map-version' => $version->id])->assertFailed();
        $this->artisan('findmonarchs:import-westwing', ['--map-version' => $version->id, '--replace' => true])->assertSuccessful();
        $this->assertCount(39, Room::query()->where('map_version_id', $version->id)->get());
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

<?php

namespace Tests\Feature\Admin;

use App\Enums\EdgeType;
use App\Enums\MapVersionStatus;
use App\Models\Building;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\Room;
use App\Models\User;
use App\Support\SampleGridPngGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CampusOverviewImporterTest extends TestCase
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

    public function test_campus_overview_links_all_buildings_bridges_landmarks_and_wheelchair_routes(): void
    {
        $this->seedAllFakeCampusImages();
        User::factory()->admin()->create();

        $this->artisan('findmonarchs:import-admin')->assertSuccessful();
        $version = MapVersion::query()->latest('id')->firstOrFail();

        $this->artisan('findmonarchs:import-college', ['--map-version' => $version->id])->assertSuccessful();
        $this->artisan('findmonarchs:import-westwing', ['--map-version' => $version->id])->assertSuccessful();
        $this->artisan('findmonarchs:import-centerzone', ['--map-version' => $version->id])->assertSuccessful();
        $this->artisan('findmonarchs:import-eastwing', ['--map-version' => $version->id])->assertSuccessful();
        $this->artisan('findmonarchs:import-luxembourghall', ['--map-version' => $version->id])->assertSuccessful();

        $this->artisan('findmonarchs:import-campus-overview', ['--map-version' => $version->id])->assertSuccessful();

        $version->refresh();
        $this->assertSame(MapVersionStatus::Draft, $version->status);

        $buildings = Building::query()->where('map_version_id', $version->id)->get();
        $this->assertCount(8, $buildings);
        $this->assertSame(6, $buildings->where('has_indoor_plans', true)->count());
        $this->assertSame(2, $buildings->where('has_indoor_plans', false)->count());

        foreach ($buildings as $building) {
            $this->assertNotNull($building->overview_x);
            $this->assertNotNull($building->overview_y);
            $this->assertIsArray($building->overview_box_json);
            $this->assertFalse($building->is_verified);
        }

        // Outdoor landmarks: CLINIC & MONARCHS PARK searchable rooms with floor_id = null
        $landmarkRooms = Room::query()->where('map_version_id', $version->id)->whereNull('floor_id')->get();
        $this->assertCount(2, $landmarkRooms);
        $this->assertSame(['CLINIC', 'MONARCHS PARK'], $landmarkRooms->pluck('name')->sort()->values()->all());
        foreach ($landmarkRooms as $landmarkRoom) {
            $this->assertFalse($landmarkRoom->staff_only);
            $this->assertTrue($landmarkRoom->is_searchable);
            $this->assertNotNull($landmarkRoom->primary_node_id);
            $this->assertFalse($landmarkRoom->is_verified);
        }

        // Outdoor nodes (20) & total campus nodes (376 + 20 = 396) & edges (391 + 38 = 429)
        $nodes = NavNode::query()->where('map_version_id', $version->id)->get();
        $this->assertSame(20, $nodes->where('is_outdoor', true)->count());
        $this->assertCount(396, $nodes);

        $edges = NavEdge::query()->where('map_version_id', $version->id)->get();
        $this->assertCount(429, $edges);
        $this->assertSame(25, $edges->where('edge_type', EdgeType::Outdoor)->count());
        foreach ($edges as $edge) {
            $this->assertFalse($edge->distance_is_verified);
            $this->assertFalse($edge->is_verified);
        }

        // 1. Full public walking reachability from ADMIN MAIN ENTRANCE reaches CLINIC, PARK, and all linked indoor rooms
        $adminEntrance = $nodes->firstWhere('label', 'MAIN ENTRANCE');
        $this->assertNotNull($adminEntrance);

        $publicAdj = [];
        foreach ($edges->where('is_closed', false) as $edge) {
            $publicAdj[$edge->from_node_id][] = $edge->to_node_id;
            $publicAdj[$edge->to_node_id][] = $edge->from_node_id;
        }
        $visitedPublic = $this->bfs($publicAdj, $adminEntrance->id);
        $allRooms = Room::query()->where('map_version_id', $version->id)->whereNotNull('primary_node_id')->get();
        foreach ($allRooms as $room) {
            $this->assertArrayHasKey($room->primary_node_id, $visitedPublic, "Room {$room->name} should be reachable publicly.");
        }

        // 2. End-to-end wheelchair-accessible BFS (is_verified_accessible=true, non-stairs, is_closed=false) from LUX HALL Main Entrance
        $luxEntrance = $nodes->firstWhere('label', 'Luxembourg Hall South Main Entrance');
        $this->assertNotNull($luxEntrance);

        $accAdj = [];
        foreach ($edges->where('is_verified_accessible', true)->where('is_closed', false) as $edge) {
            if ($edge->edge_type === EdgeType::Stairs) {
                continue;
            }
            $accAdj[$edge->from_node_id][] = $edge->to_node_id;
            $accAdj[$edge->to_node_id][] = $edge->from_node_id;
        }
        $visitedAcc = $this->bfs($accAdj, $luxEntrance->id);

        // Accessible targets across all 6 buildings + outdoor landmarks via bridges & RAMP DOWN
        $mustBeAccessibleRooms = [
            ['CLINIC', 'CLINIC'],
            ['PARK', 'MONARCHS PARK'],
            ['ADMIN', 'STUFF SHOP'],
            ['COLLEGE', 'OPERATING ROOM / DELIVERY ROOM'],
            ['WEST', 'LECTURE ROOM'],
            ['CENTER', 'MAC LABORATORY'],
            ['EAST', 'ROOM 206'],
            ['EAST', 'ROOM 306'],
        ];
        foreach ($mustBeAccessibleRooms as [$bldgCode, $roomName]) {
            $bldg = $buildings->firstWhere('code', $bldgCode);
            $this->assertNotNull($bldg);
            $room = Room::query()
                ->where('building_id', $bldg->id)
                ->where('name', $roomName)
                ->first();
            $this->assertNotNull($room, "Expected room {$bldgCode}: {$roomName}");
            $this->assertNotNull($room->primary_node_id);
            $this->assertArrayHasKey($room->primary_node_id, $visitedAcc, "Wheelchair path should reach {$bldgCode}: {$roomName}.");
        }

        // Non-accessible stair-only areas must stay blocked on wheelchair BFS
        $mustBeBlockedRooms = [
            ['WEST', 'VIEWING HALL'],
            ['LUX', 'STAGE AREA'],
            ['ADMIN', 'BASIC ED LIBRARY'],
        ];
        foreach ($mustBeBlockedRooms as [$bldgCode, $roomName]) {
            $bldg = $buildings->firstWhere('code', $bldgCode);
            $this->assertNotNull($bldg);
            $room = Room::query()
                ->where('building_id', $bldg->id)
                ->where('name', $roomName)
                ->first();
            $this->assertNotNull($room, "Expected blocked room {$bldgCode}: {$roomName}");
            $this->assertNotNull($room->primary_node_id);
            $this->assertArrayNotHasKey($room->primary_node_id, $visitedAcc, "Wheelchair path must block {$bldgCode}: {$roomName}.");
        }

        // Idempotency checks (--replace clears and recreates cleanly without losing indoor rooms)
        $this->artisan('findmonarchs:import-campus-overview', ['--map-version' => $version->id])->assertFailed();
        $this->artisan('findmonarchs:import-campus-overview', ['--map-version' => $version->id, '--replace' => true])->assertSuccessful();
        $this->assertSame(8, Building::query()->where('map_version_id', $version->id)->count());
        $this->assertSame(231, Room::query()->where('map_version_id', $version->id)->count());
        $this->assertSame(429, NavEdge::query()->where('map_version_id', $version->id)->count());
    }

    public function test_campus_overview_rejects_draft_missing_required_buildings(): void
    {
        $this->seedAllFakeCampusImages();
        User::factory()->admin()->create();

        $this->artisan('findmonarchs:import-admin')->assertSuccessful();
        $version = MapVersion::query()->latest('id')->firstOrFail();

        $this->artisan('findmonarchs:import-campus-overview', ['--map-version' => $version->id])->assertFailed();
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

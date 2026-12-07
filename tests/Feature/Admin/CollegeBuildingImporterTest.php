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

class CollegeBuildingImporterTest extends TestCase
{
    use RefreshDatabase;

    private function seedFakeCampusImages(): void
    {
        Storage::fake('campus_maps');
        $images = [
            'ADMINGroundFloor.png' => [970, 642],
            'ADMIN2ndFloor.png' => [978, 645],
            'ADMIN3rdFloor.png' => [975, 634],
            'ADMIN4thFloor.png' => [970, 646],
            'ADMIN5thFloor.png' => [972, 646],
            'COLLEGELOWEGROUNDFLOOR.png' => [1009, 690],
            'COLLEGEGroundFloor.png' => [1018, 681],
            'COLLEGE2ncFloor.png' => [1009, 694],
            'COLLEGE3rdFloor.png' => [979, 706],
            'COLLEGE4thFloor.png' => [1006, 673],
            'COLLEGE5thFloor.png' => [1011, 676],
        ];

        foreach ($images as $file => [$w, $h]) {
            Storage::disk('campus_maps')->put($file, SampleGridPngGenerator::generate($w, $h));
        }
    }

    public function test_import_college_creates_exact_counts_and_supports_accessible_six_floor_routing_via_ramp_and_elevator(): void
    {
        $this->seedFakeCampusImages();
        User::factory()->admin()->create();

        // First import Admin into Draft v1, then append College into the SAME Draft v1
        $this->artisan('findmonarchs:import-admin')->assertSuccessful();
        $version = MapVersion::query()->latest('id')->firstOrFail();

        $this->artisan('findmonarchs:import-college', ['--map-version' => $version->id])->assertSuccessful();
        $this->assertSame(MapVersionStatus::Draft, $version->fresh()->status);

        $building = Building::query()
            ->where('map_version_id', $version->id)
            ->where('code', 'COLLEGE')
            ->firstOrFail();
        $this->assertFalse($building->is_verified);

        $floors = Floor::query()->where('building_id', $building->id)->orderBy('level_order')->get();
        $this->assertCount(6, $floors);
        $this->assertSame([0, 1, 2, 3, 4, 5], $floors->pluck('level_order')->all());

        // 5 (LG) + 6 (1F) + 14 (2F) + 15 (3F) + 13 (4F) + 16 (5F) = 69 rooms
        $rooms = Room::query()->where('building_id', $building->id)->get();
        $this->assertCount(69, $rooms);
        $this->assertTrue($rooms->every(fn (Room $r) => $r->area_sqm === null && ! $r->is_verified));

        // 8 public WC rooms, 10 staff_only (incl. 3 utility boxes west of Elevator)
        $this->assertSame(8, $rooms->where('category', 'restroom')->where('is_searchable', true)->count());
        $this->assertSame(10, $rooms->where('staff_only', true)->count());
        $this->assertSame(3, $rooms->where('name', 'Utility Box (West of Elevator)')->where('is_searchable', false)->count());

        // HEALTH CENTER is a real student clinic (public)
        $healthCenter = $rooms->firstWhere('name', 'HEALTH CENTER');
        $this->assertNotNull($healthCenter);
        $this->assertFalse($healthCenter->staff_only);
        $this->assertSame('clinic', $healthCenter->category);

        // Exactly 5 rooms without a primary node (Generator, LG middle Lounge, 3 Utility Boxes)
        $withoutNode = $rooms->whereNull('primary_node_id')->pluck('name')->all();
        $this->assertCount(5, $withoutNode);
        $this->assertContains('GENERATOR ROOM', $withoutNode);
        $this->assertContains("STUDENTS' LOUNGE", $withoutNode);

        // Nodes & Connectors
        $nodes = NavNode::query()->where('building_id', $building->id)->get();
        $this->assertCount(102, $nodes);
        $nodeIds = $nodes->pluck('id')->all();

        $connectors = FloorConnector::query()->where('building_id', $building->id)->with('stops')->get();
        $this->assertCount(3, $connectors);

        $elevator = $connectors->firstWhere('connector_type', ConnectorType::Elevator);
        $this->assertNotNull($elevator);
        $this->assertTrue($elevator->is_accessible);
        $this->assertTrue($elevator->is_verified_accessible);
        $this->assertCount(6, $elevator->stops);

        foreach ($connectors->where('connector_type', ConnectorType::Stairs) as $stairConn) {
            $this->assertFalse($stairConn->is_accessible);
            $this->assertFalse($stairConn->is_verified_accessible);
        }
        $this->assertSame(14, FloorConnectorStop::query()->whereIn('floor_connector_id', $connectors->pluck('id'))->count());

        // Lower Ground center Stairway 2 has no inter-floor link / edges
        $lgStairs2 = $nodes->firstWhere('label', 'Stairway 2 (LG Center — no link)');
        $this->assertNotNull($lgStairs2);
        $this->assertSame(0, NavEdge::query()->where('from_node_id', $lgStairs2->id)->orWhere('to_node_id', $lgStairs2->id)->count());

        // Verify College edges (108): stairs never accessible, accessible graph reaches ALL 64 linked rooms from RAMP UP
        $collegeEdges = NavEdge::query()
            ->where('map_version_id', $version->id)
            ->whereIn('from_node_id', $nodeIds)
            ->whereIn('to_node_id', $nodeIds)
            ->get();
        $this->assertCount(108, $collegeEdges);

        foreach ($collegeEdges->where('edge_type', EdgeType::Stairs) as $stairEdge) {
            $this->assertFalse($stairEdge->is_accessible);
            $this->assertFalse($stairEdge->is_verified_accessible);
        }

        // BFS using ONLY wheelchair-verified accessible edges from RAMP UP foot
        $accessibleAdj = [];
        foreach ($collegeEdges->where('is_verified_accessible', true) as $edge) {
            $accessibleAdj[$edge->from_node_id][] = $edge->to_node_id;
            if (! $edge->one_way) {
                $accessibleAdj[$edge->to_node_id][] = $edge->from_node_id;
            }
        }
        $rampFoot = $nodes->firstWhere('label', 'MAIN ENTRANCE (RAMP UP Foot)');
        $this->assertNotNull($rampFoot);

        $visited = [$rampFoot->id => true];
        $queue = [$rampFoot->id];
        while ($queue !== []) {
            $cur = array_shift($queue);
            foreach ($accessibleAdj[$cur] ?? [] as $next) {
                if (! isset($visited[$next])) {
                    $visited[$next] = true;
                    $queue[] = $next;
                }
            }
        }

        foreach ($rooms->whereNotNull('primary_node_id') as $linkedRoom) {
            $this->assertArrayHasKey(
                $linkedRoom->primary_node_id,
                $visited,
                "Room '{$linkedRoom->name}' on floor #{$linkedRoom->floor_id} is unreachable via verified-accessible route from RAMP UP.",
            );
        }

        // Replacing COLLEGE preserves ADMIN in the same draft version
        $this->artisan('findmonarchs:import-college', ['--map-version' => $version->id])->assertFailed();
        $this->artisan('findmonarchs:import-college', ['--map-version' => $version->id, '--replace' => true])->assertSuccessful();
        $this->assertNotNull(Building::query()->where('map_version_id', $version->id)->where('code', 'ADMIN')->first());
        $this->assertCount(69, Room::query()->where('map_version_id', $version->id)->whereHas('building', fn ($q) => $q->where('code', 'COLLEGE'))->get());
    }
}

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
use App\Services\MapVersionReadinessService;
use App\Support\SampleGridPngGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminBuildingImporterTest extends TestCase
{
    use RefreshDatabase;

    private function seedFakeAdminImages(): void
    {
        Storage::fake('campus_maps');
        $images = [
            'ADMINGroundFloor.png' => [970, 642],
            'ADMIN2ndFloor.png' => [978, 645],
            'ADMIN3rdFloor.png' => [975, 634],
            'ADMIN4thFloor.png' => [970, 646],
            'ADMIN5thFloor.png' => [972, 646],
        ];

        foreach ($images as $file => [$w, $h]) {
            Storage::disk('campus_maps')->put($file, SampleGridPngGenerator::generate($w, $h));
        }
    }

    public function test_import_admin_creates_exact_verified_counts_and_respects_d2_and_accessibility_rules(): void
    {
        $this->seedFakeAdminImages();
        User::factory()->admin()->create();

        $this->artisan('findmonarchs:import-admin')->assertSuccessful();

        $version = MapVersion::query()->latest('id')->firstOrFail();
        $this->assertSame(MapVersionStatus::Draft, $version->status);

        $building = Building::query()->where('map_version_id', $version->id)->where('code', 'ADMIN')->firstOrFail();
        $this->assertFalse($building->is_verified);

        $floors = Floor::query()->where('building_id', $building->id)->orderBy('level_order')->get();
        $this->assertCount(5, $floors);
        $this->assertSame([1, 2, 3, 4, 5], $floors->pluck('level_order')->all());
        foreach ($floors as $floor) {
            $this->assertTrue($floor->is_not_to_scale);
            $this->assertFalse($floor->scale_verified);
            $this->assertFalse($floor->is_verified);
            $this->assertNotNull($floor->image_width_px);
            $this->assertNotNull($floor->image_height_px);
        }

        // 8+2 (Ground) + 19 (2F) + 9 (3F) + 9+1 (4F) + 5+1 (5F) = 54 rooms
        $rooms = Room::query()->where('building_id', $building->id)->get();
        $this->assertCount(54, $rooms);

        // Unreadable entries omitted; 16 confirmed staff-only rooms
        $this->assertSame(0, $rooms->where('name', 'UNREADABLE')->count());
        $staffOnlyRooms = $rooms->where('staff_only', true);
        $this->assertCount(16, $staffOnlyRooms);

        // Kept exact "STUFF SHOP" spelling (not renamed)
        $stuffShop = $rooms->firstWhere('name', 'STUFF SHOP');
        $this->assertNotNull($stuffShop);
        $this->assertFalse($stuffShop->staff_only);
        $this->assertEqualsWithDelta(49.42, (float) $stuffShop->area_sqm, 0.01);

        // Rooms without a primary node match skipped/unreadable doors only (4 rooms)
        $withoutNode = $rooms->whereNull('primary_node_id')->pluck('name')->values()->all();
        $this->assertCount(4, $withoutNode);
        $this->assertContains('STORAGE RM', $withoutNode);
        $this->assertContains('ACCOUNTING / FINANCE', $withoutNode);
        $this->assertContains('LUX CONFERENCE', $withoutNode);
        $this->assertContains('PHOTOCOPY AREA', $withoutNode);

        // Restrooms added as searchable room records (4 blocks)
        $this->assertSame(4, $rooms->where('category', 'restroom')->where('is_searchable', true)->count());

        // Accessibility tags: Ground level edges verified accessible, stairs never accessible
        $edges = NavEdge::query()->where('map_version_id', $version->id)->get();
        $this->assertCount(87, $edges);
        foreach ($edges->where('edge_type', EdgeType::Stairs) as $stairEdge) {
            $this->assertFalse($stairEdge->is_accessible);
            $this->assertFalse($stairEdge->is_verified_accessible);
            $this->assertFalse($stairEdge->distance_is_verified);
        }

        $groundFloorId = $floors->firstWhere('level_order', 1)->id;
        $groundNodeIds = NavNode::query()->where('floor_id', $groundFloorId)->pluck('id')->all();
        $groundEdges = $edges->filter(
            fn (NavEdge $e) => in_array($e->from_node_id, $groundNodeIds, true)
                && in_array($e->to_node_id, $groundNodeIds, true),
        );
        $this->assertNotEmpty($groundEdges);
        foreach ($groundEdges as $ge) {
            $this->assertTrue($ge->is_accessible);
            $this->assertTrue($ge->is_verified_accessible);
            $this->assertFalse($ge->distance_is_verified);
        }

        // Stair connectors: Stairway 1, Stairway 2, Stairway 3 (12 stops total)
        $connectors = FloorConnector::query()->where('building_id', $building->id)->with('stops')->get();
        $this->assertCount(3, $connectors);
        foreach ($connectors as $connector) {
            $this->assertSame(ConnectorType::Stairs, $connector->connector_type);
            $this->assertFalse($connector->is_accessible);
            $this->assertFalse($connector->is_verified_accessible);
        }
        $this->assertSame(12, FloorConnectorStop::query()->whereIn('floor_connector_id', $connectors->pluck('id'))->count());

        // Graph reachability from MAIN ENTRANCE reaches all 50 linked rooms (including 5F Room 502 via Stairway 1)
        $adjacency = [];
        foreach ($edges as $edge) {
            $adjacency[$edge->from_node_id][] = $edge->to_node_id;
            if (! $edge->one_way) {
                $adjacency[$edge->to_node_id][] = $edge->from_node_id;
            }
        }
        $entranceNode = NavNode::query()
            ->where('floor_id', $groundFloorId)
            ->where('label', 'MAIN ENTRANCE')
            ->firstOrFail();

        $visited = [$entranceNode->id => true];
        $queue = [$entranceNode->id];
        while ($queue !== []) {
            $current = array_shift($queue);
            foreach ($adjacency[$current] ?? [] as $neighbor) {
                if (! isset($visited[$neighbor])) {
                    $visited[$neighbor] = true;
                    $queue[] = $neighbor;
                }
            }
        }

        foreach ($rooms->whereNotNull('primary_node_id') as $linkedRoom) {
            $this->assertArrayHasKey(
                $linkedRoom->primary_node_id,
                $visited,
                "Room '{$linkedRoom->name}' primary node is unreachable from MAIN ENTRANCE.",
            );
        }

        // D-2 verification gate blocks publishing until confirmed one-by-one
        $readiness = app(MapVersionReadinessService::class)->summarize($version);
        $this->assertFalse($readiness['can_publish']);
        $this->assertGreaterThan(0, $readiness['unverified_count']);

        // Re-importing with --map-version requires --replace, and --replace stays idempotent
        $this->artisan('findmonarchs:import-admin', ['--map-version' => $version->id])->assertFailed();
        $this->artisan('findmonarchs:import-admin', ['--map-version' => $version->id, '--replace' => true])->assertSuccessful();
        $this->assertCount(54, Room::query()->where('map_version_id', $version->id)->get());
    }
}

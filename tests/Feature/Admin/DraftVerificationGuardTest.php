<?php

namespace Tests\Feature\Admin;

use App\Enums\MapVersionStatus;
use App\Models\MapVersion;
use App\Models\NavNode;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

class DraftVerificationGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_unverified_sample_items_block_publishing_until_verified_one_by_one(): void
    {
        Storage::fake('campus_maps');
        $admin = User::factory()->admin()->create();

        $sampleResp = $this->actingAs($admin)->postJson('/admin/api/map-versions/sample-data');
        $sampleResp->assertCreated();
        $versionId = (int) $sampleResp->json('version.id');

        $summaryResp = $this->actingAs($admin)->getJson("/admin/api/map-versions/{$versionId}/unverified-summary");
        $summaryResp->assertOk()
            ->assertJsonPath('can_publish', false);

        $unverifiedItems = $summaryResp->json('unverified_items');
        $this->assertNotEmpty($unverifiedItems);

        // Publishing while unverified items remain must fail
        $version = MapVersion::query()->findOrFail($versionId);
        $this->expectException(InvalidArgumentException::class);
        try {
            $version->update([
                'status' => MapVersionStatus::Published,
                'published_by' => $admin->id,
                'published_at' => now(),
            ]);
        } catch (InvalidArgumentException $e) {
            // Confirm every item one-by-one via D-2 verification endpoint
            foreach ($unverifiedItems as $item) {
                $this->actingAs($admin)->patchJson("/admin/api/map-versions/{$versionId}/verify", [
                    'entity_type' => $item['entity_type'],
                    'entity_id' => $item['id'],
                    'is_verified' => true,
                    'source_reference' => $item['source_reference'] ?: '[CONFIRMED BY ADMIN]',
                ])->assertOk();
            }

            $afterResp = $this->actingAs($admin)->getJson("/admin/api/map-versions/{$versionId}/unverified-summary");
            $afterResp->assertOk()
                ->assertJsonPath('can_publish', true)
                ->assertJsonPath('unverified_count', 0);

            $version->refresh()->update([
                'status' => MapVersionStatus::Published,
                'published_by' => $admin->id,
                'published_at' => now(),
            ]);

            $this->assertSame(MapVersionStatus::Published, $version->fresh()->status);

            // Editing any node on a published version is rejected by DraftMapGuard
            $anyNode = NavNode::query()->where('map_version_id', $versionId)->firstOrFail();
            $this->actingAs($admin)->patchJson("/admin/api/nodes/{$anyNode->id}", [
                'label' => 'Illegal Edit',
            ])->assertStatus(422);

            throw $e;
        }
    }

    public function test_moving_verified_node_or_room_polygon_resets_is_verified_to_false(): void
    {
        Storage::fake('campus_maps');
        $editor = User::factory()->mapEditor()->create();

        $sampleResp = $this->actingAs($editor)->postJson('/admin/api/map-versions/sample-data');
        $sampleResp->assertCreated();
        $versionId = (int) $sampleResp->json('version.id');

        $node = NavNode::query()->where('map_version_id', $versionId)->firstOrFail();
        $room = Room::query()->where('map_version_id', $versionId)->firstOrFail();

        // Confirm node and room via D-2 endpoint
        $this->actingAs($editor)->patchJson("/admin/api/map-versions/{$versionId}/verify", [
            'entity_type' => 'nav_node',
            'entity_id' => $node->id,
            'is_verified' => true,
            'source_reference' => '[CHECKED ON GRID]',
        ])->assertOk();

        $this->actingAs($editor)->patchJson("/admin/api/map-versions/{$versionId}/verify", [
            'entity_type' => 'room',
            'entity_id' => $room->id,
            'is_verified' => true,
            'source_reference' => '[CHECKED ON GRID]',
        ])->assertOk();

        $this->assertTrue($node->fresh()->is_verified);
        $this->assertTrue($room->fresh()->is_verified);

        // Moving node coordinates resets is_verified = false automatically
        $this->actingAs($editor)->patchJson("/admin/api/nodes/{$node->id}", [
            'x' => 275,
            'y' => 410,
        ])->assertOk()->assertJsonPath('nav_node.is_verified', false);

        // Changing room polygon coordinates resets is_verified = false automatically
        $this->actingAs($editor)->patchJson("/admin/api/rooms/{$room->id}", [
            'hotspot_polygon_json' => [[100, 100], [320, 100], [320, 300], [100, 300]],
        ])->assertOk()->assertJsonPath('room.is_verified', false);
    }
}

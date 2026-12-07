<?php

namespace Tests\Feature\Admin;

use App\Enums\MapVersionStatus;
use App\Models\Building;
use App\Models\Floor;
use App\Models\MapVersion;
use App\Models\User;
use App\Services\MapVersionCloneService;
use App\Support\SampleGridPngGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FloorImageServingTest extends TestCase
{
    use RefreshDatabase;

    private function createDraftFloor(User $owner): array
    {
        $version = MapVersion::query()->create([
            'version_number' => 1,
            'label' => 'Test Draft',
            'status' => MapVersionStatus::Draft,
            'created_by' => $owner->id,
        ]);

        $building = Building::query()->create([
            'map_version_id' => $version->id,
            'code' => 'BLDG1',
            'name' => 'Test Building',
            'has_indoor_plans' => true,
            'source_reference' => '[TEST]',
        ]);

        $floor = Floor::query()->create([
            'map_version_id' => $version->id,
            'building_id' => $building->id,
            'display_name' => 'Ground Floor',
            'level_order' => 1,
            'source_reference' => '[TEST]',
        ]);

        return compact('version', 'building', 'floor');
    }

    public function test_guest_cannot_access_floor_image_or_overview_endpoints(): void
    {
        $admin = User::factory()->admin()->create();
        ['version' => $version, 'floor' => $floor] = $this->createDraftFloor($admin);

        $this->get("/admin/api/floors/{$floor->id}/image")->assertRedirect('/login');
        $this->get("/admin/api/map-versions/{$version->id}/overview-image")->assertRedirect('/login');

        $this->getJson("/admin/api/floors/{$floor->id}/image")->assertUnauthorized();
        $this->getJson("/admin/api/map-versions/{$version->id}/overview-image")->assertUnauthorized();
    }

    public function test_campus_maps_disk_is_configured_as_private_and_not_publicly_served(): void
    {
        $this->assertFalse((bool) config('filesystems.disks.campus_maps.serve', false));
        $this->assertFileDoesNotExist(public_path('campus-maps'));
    }

    public function test_editor_can_upload_png_and_stream_it_with_private_no_store_headers(): void
    {
        Storage::fake('campus_maps');
        $editor = User::factory()->mapEditor()->create();
        ['version' => $version, 'floor' => $floor] = $this->createDraftFloor($editor);

        $pngContent = SampleGridPngGenerator::generate(800, 600);
        $file = UploadedFile::fake()->createWithContent('test-floor.png', $pngContent);

        $uploadResp = $this->actingAs($editor)
            ->postJson("/admin/api/floors/{$floor->id}/image", [
                'image' => $file,
            ]);

        $uploadResp->assertOk()
            ->assertJsonPath('floor.image_width_px', 800)
            ->assertJsonPath('floor.image_height_px', 600)
            ->assertJsonPath('floor.image_disk', 'campus_maps');

        $freshFloor = $floor->fresh();
        $this->assertNotNull($freshFloor->image_path);
        $this->assertStringStartsWith('uploads/', (string) $freshFloor->image_path);
        Storage::disk('campus_maps')->assertExists((string) $freshFloor->image_path);

        $imageResp = $this->actingAs($editor)->get("/admin/api/floors/{$floor->id}/image");
        $imageResp->assertOk();

        $cacheControl = strtolower((string) $imageResp->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertSame('nosniff', $imageResp->headers->get('X-Content-Type-Options'));

        // Overview image is also private and streams only from campus_maps disk
        Storage::disk('campus_maps')->put('map visualization.png', $pngContent);
        $overviewResp = $this->actingAs($editor)->get("/admin/api/map-versions/{$version->id}/overview-image");
        $overviewResp->assertOk();
        $this->assertSame('nosniff', $overviewResp->headers->get('X-Content-Type-Options'));
    }

    public function test_path_traversal_and_invalid_image_uploads_are_rejected(): void
    {
        Storage::fake('campus_maps');
        $admin = User::factory()->admin()->create();
        ['floor' => $floor] = $this->createDraftFloor($admin);

        // Non-image text disguised with .png extension fails getimagesize validation
        $badFile = UploadedFile::fake()->createWithContent('not-an-image.png', 'plain text content');
        $this->actingAs($admin)
            ->postJson("/admin/api/floors/{$floor->id}/image", ['image' => $badFile])
            ->assertStatus(422);

        // Path traversal string stored on a floor record is rejected safely with 404
        $floor->update([
            'image_disk' => 'campus_maps',
            'image_path' => '../../.env',
        ]);

        $this->actingAs($admin)
            ->get("/admin/api/floors/{$floor->id}/image")
            ->assertNotFound();
    }

    public function test_public_floor_asset_streams_clean_image_while_admin_serves_measured_image_and_clone_preserves_fields(): void
    {
        Storage::fake('campus_maps');
        $admin = User::factory()->admin()->create();
        ['version' => $version, 'building' => $building, 'floor' => $floor] = $this->createDraftFloor($admin);

        $measuredPng = SampleGridPngGenerator::generate(800, 600);
        $cleanPng = SampleGridPngGenerator::generate(1024, 768);
        Storage::disk('campus_maps')->put('measured-floor.png', $measuredPng);
        Storage::disk('campus_maps')->put('clean/~clean-floor.png', $cleanPng);

        $building->update(['is_verified' => true]);
        $floor->update([
            'image_disk' => 'campus_maps',
            'image_path' => 'measured-floor.png',
            'image_width_px' => 800,
            'image_height_px' => 600,
            'public_image_disk' => 'campus_maps',
            'public_image_path' => 'clean/~clean-floor.png',
            'public_image_width_px' => 1024,
            'public_image_height_px' => 768,
            'public_viewport_transform_json' => [
                'scale_x' => 0.78125,
                'scale_y' => 0.78125,
                'offset_x' => 1.5,
                'offset_y' => -2.0,
            ],
            'is_verified' => true,
        ]);

        // Publish version so public guest endpoint can serve it
        $version->update([
            'status' => MapVersionStatus::Published,
            'published_by' => $admin->id,
            'published_at' => now(),
        ]);

        $publicResp = $this->get("/map-assets/floors/{$floor->id}");
        $publicResp->assertOk();
        $this->assertSame($cleanPng, file_get_contents($publicResp->baseResponse->getFile()->getPathname()));

        $adminResp = $this->actingAs($admin)->get("/admin/api/floors/{$floor->id}/image");
        $adminResp->assertOk();
        $this->assertSame($measuredPng, file_get_contents($adminResp->baseResponse->getFile()->getPathname()));

        // Verify cloning preserves public_image_* and viewport transform fields
        $cloned = app(MapVersionCloneService::class)->cloneToDraft($version->fresh(), $admin->id, 'v2 Draft');
        $clonedFloor = Floor::query()->where('map_version_id', $cloned->id)->firstOrFail();

        $this->assertSame('campus_maps', $clonedFloor->public_image_disk);
        $this->assertSame('clean/~clean-floor.png', $clonedFloor->public_image_path);
        $this->assertSame(1024, $clonedFloor->public_image_width_px);
        $this->assertSame(768, $clonedFloor->public_image_height_px);
        $this->assertEqualsWithDelta(0.78125, (float) $clonedFloor->public_viewport_transform_json['scale_x'], 0.0001);

        // Fallback check: when public_image_path is null, public asset serves standard image_path
        $clonedFloor->update(['public_image_path' => null]);
        $version->update(['status' => MapVersionStatus::Archived]);
        $cloned->update([
            'status' => MapVersionStatus::Published,
            'published_by' => $admin->id,
            'published_at' => now(),
        ]);

        $fallbackResp = $this->get("/map-assets/floors/{$clonedFloor->id}");
        $fallbackResp->assertOk();
        $this->assertSame($measuredPng, file_get_contents($fallbackResp->baseResponse->getFile()->getPathname()));
    }
}

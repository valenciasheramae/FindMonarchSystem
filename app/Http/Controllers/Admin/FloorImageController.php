<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UploadFloorImageRequest;
use App\Models\Floor;
use App\Models\MapVersion;
use App\Support\DraftMapGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Handles private floor-plan image uploads and controlled image streaming inside /admin.
 */
class FloorImageController extends Controller
{
    private const PRIVATE_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function upload(UploadFloorImageRequest $request, Floor $floor): JsonResponse
    {
        DraftMapGuard::assertEditableVersion($floor->mapVersion);

        $file = $request->file('image');
        $imageSize = @getimagesize($file->getRealPath());

        if (! is_array($imageSize) || $imageSize[0] < 1 || $imageSize[1] < 1) {
            return response()->json([
                'message' => 'Uploaded file must be a valid raster image with readable pixel dimensions.',
            ], 422);
        }

        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'png');
        $storedPath = 'uploads/'.Str::uuid().'.'.$extension;
        Storage::disk('campus_maps')->putFileAs(
            'uploads',
            $file,
            basename($storedPath),
        );

        $oldPath = $floor->image_path;
        $oldDisk = $floor->image_disk ?: 'campus_maps';

        $floor->update([
            'image_disk' => 'campus_maps',
            'image_path' => $storedPath,
            'image_width_px' => (int) $imageSize[0],
            'image_height_px' => (int) $imageSize[1],
        ]);

        if (
            $oldPath
            && str_starts_with($oldPath, 'uploads/')
            && $oldPath !== $storedPath
            && ! Floor::query()->where('image_path', $oldPath)->exists()
        ) {
            Storage::disk($oldDisk)->delete($oldPath);
        }

        return response()->json([
            'floor' => $floor->fresh(),
        ]);
    }

    public function show(Floor $floor): BinaryFileResponse
    {
        $disk = $floor->image_disk ?: 'campus_maps';
        $absolutePath = DraftMapGuard::resolveSafeDiskFilePath($disk, $floor->image_path);

        return $this->privateImageResponse($absolutePath);
    }

    public function overview(MapVersion $mapVersion): BinaryFileResponse
    {
        $absolutePath = DraftMapGuard::resolveSafeDiskFilePath('campus_maps', 'map visualization.png');

        return $this->privateImageResponse($absolutePath);
    }

    private function privateImageResponse(string $absolutePath): BinaryFileResponse
    {
        $response = response()->file($absolutePath, self::PRIVATE_HEADERS);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store', true);

        return $response;
    }
}

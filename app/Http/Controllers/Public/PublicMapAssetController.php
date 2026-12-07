<?php

namespace App\Http\Controllers\Public;

use App\Enums\MapVersionStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Floor;
use App\Models\MapVersion;
use App\Support\DraftMapGuard;
use App\Support\PublicMapResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Streams confidential campus floor plans and overview drawings strictly for published versions or active QR sessions (D-7, D-8).
 */
class PublicMapAssetController extends Controller
{
    private const PRIVATE_HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function floorImage(Request $request, Floor $floor): BinaryFileResponse
    {
        $version = $floor->mapVersion;
        $this->authorizeVersionAccess($request, $version);

        $publicPath = is_string($floor->public_image_path) && trim($floor->public_image_path) !== ''
            ? $floor->public_image_path
            : null;
        $disk = $publicPath !== null
            ? ($floor->public_image_disk ?: ($floor->image_disk ?: 'campus_maps'))
            : ($floor->image_disk ?: 'campus_maps');
        $path = $publicPath ?? $floor->image_path;

        $absolutePath = DraftMapGuard::resolveSafeDiskFilePath($disk, $path);

        return $this->streamPrivate($absolutePath);
    }

    public function overviewImage(Request $request, MapVersion $mapVersion): BinaryFileResponse
    {
        $this->authorizeVersionAccess($request, $mapVersion);

        $absolutePath = DraftMapGuard::resolveSafeDiskFilePath('campus_maps', 'map visualization.png');

        return $this->streamPrivate($absolutePath);
    }

    private function authorizeVersionAccess(Request $request, MapVersion $version): void
    {
        if ($version->status === MapVersionStatus::Published) {
            return;
        }

        $rawToken = $request->query('session');
        if (is_string($rawToken) && $rawToken !== '') {
            $session = PublicMapResolver::findSessionByRawToken($rawToken);
            if ($session && $session->isActive() && (int) $session->map_version_id === (int) $version->id) {
                return;
            }
        }

        if ($request->boolean('preview_draft')) {
            $user = Auth::user();
            if (
                $user !== null
                && $user->is_active
                && in_array($user->role, [UserRole::Admin, UserRole::MapEditor], true)
            ) {
                return;
            }
        }

        abort(403, 'Unauthorized map asset access.');
    }

    private function streamPrivate(string $absolutePath): BinaryFileResponse
    {
        $response = response()->file($absolutePath, self::PRIVATE_HEADERS);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store', true);

        return $response;
    }
}

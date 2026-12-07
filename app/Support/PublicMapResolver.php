<?php

namespace App\Support;

use App\Enums\MapVersionStatus;
use App\Enums\UserRole;
use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Models\NavigationSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Resolves either the single published MapVersion for public requests, a mobile session-pinned version,
 * or an authorized admin draft preview.
 */
final class PublicMapResolver
{
    /**
     * Resolve strictly the single Published MapVersion (ignoring ?session= tokens).
     * Used by public directory, kiosks, origins, route calculation, and QR session creation.
     *
     * @return array{version: MapVersion|null, is_preview: bool}
     */
    public static function resolvePublishedOnly(Request $request): array
    {
        if ($preview = self::resolveAdminPreview($request)) {
            return $preview;
        }

        return self::resolvePublishedVersion();
    }

    /**
     * Resolve target MapVersion including active mobile QR ?session= pinning (for /nav/{token} assets & search).
     *
     * @return array{version: MapVersion|null, is_preview: bool}
     */
    public static function resolveForRequest(Request $request): array
    {
        if ($preview = self::resolveAdminPreview($request)) {
            return $preview;
        }

        $rawSession = $request->query('session');
        if (is_string($rawSession) && $rawSession !== '' && Schema::hasTable('navigation_sessions')) {
            $session = self::findSessionByRawToken($rawSession);
            if ($session && $session->isActive()) {
                $pinnedVersion = $session->mapVersion()->first();
                if ($pinnedVersion) {
                    return [
                        'version' => $pinnedVersion,
                        'is_preview' => $pinnedVersion->status !== MapVersionStatus::Published,
                    ];
                }
            }
        }

        return self::resolvePublishedVersion();
    }

    /**
     * Ensure an optional kiosk_id belongs to the resolved active MapVersion and is active/verified.
     */
    public static function assertPublicKioskValid(?int $kioskId, MapVersion $version, bool $isPreview): void
    {
        if ($kioskId === null) {
            return;
        }

        $kiosk = Kiosk::query()->find($kioskId);
        if (! $kiosk || (int) $kiosk->map_version_id !== (int) $version->id) {
            throw new InvalidArgumentException('Selected kiosk does not belong to the active map version.');
        }

        if (! $kiosk->is_active || (! $isPreview && ! $kiosk->is_verified)) {
            throw new InvalidArgumentException('Selected kiosk is inactive or unverified.');
        }
    }

    /**
     * Check whether the current request is authenticated as an active Administrator or Map Editor.
     */
    public static function hasAuthorizedStaffSession(): bool
    {
        $user = Auth::user();

        return $user !== null
            && $user->is_active
            && in_array($user->role, [UserRole::Admin, UserRole::MapEditor], true);
    }

    /**
     * Determine whether public telemetry (search/route/QR session) should be tagged as test activity.
     * Draft previews are always test activity; explicit ?is_test=1 honors only active Admin/Editor sessions.
     */
    public static function isTestActivity(Request $request, bool $isPreview): bool
    {
        if ($isPreview) {
            return true;
        }

        return $request->boolean('is_test') && self::hasAuthorizedStaffSession();
    }

    /**
     * Resolve authenticated Administrator / Map Editor draft preview mode when ?preview_draft=1 is supplied.
     *
     * @return array{version: MapVersion|null, is_preview: bool}|null
     */
    private static function resolveAdminPreview(Request $request): ?array
    {
        if (! $request->boolean('preview_draft')) {
            return null;
        }

        if (! self::hasAuthorizedStaffSession()) {
            abort(403, 'Draft preview requires an active Administrator or Map Editor account.');
        }

        if (! Schema::hasTable('map_versions')) {
            return ['version' => null, 'is_preview' => true];
        }

        $draftId = $request->integer('draft_version_id');
        $draft = $draftId > 0
            ? MapVersion::query()->find($draftId)
            : MapVersion::query()
                ->where('status', MapVersionStatus::Draft->value)
                ->orderByDesc('version_number')
                ->first();

        return [
            'version' => $draft,
            'is_preview' => true,
        ];
    }

    /**
     * Resolve the single Published MapVersion from persistence.
     *
     * @return array{version: MapVersion|null, is_preview: bool}
     */
    private static function resolvePublishedVersion(): array
    {
        if (! Schema::hasTable('map_versions')) {
            return ['version' => null, 'is_preview' => false];
        }

        $published = MapVersion::query()
            ->where('status', MapVersionStatus::Published->value)
            ->first();

        return [
            'version' => $published,
            'is_preview' => false,
        ];
    }

    /**
     * Find an active, unexpired NavigationSession by raw URL token (hashed with SHA-256).
     */
    public static function findSessionByRawToken(?string $rawToken): ?NavigationSession
    {
        if ($rawToken === null || trim($rawToken) === '') {
            return null;
        }

        $hash = hash('sha256', trim($rawToken));

        return NavigationSession::query()
            ->where('token_hash', $hash)
            ->first();
    }
}

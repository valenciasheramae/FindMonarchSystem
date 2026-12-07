<?php

namespace App\Support;

use App\Enums\MapVersionStatus;
use App\Models\MapVersion;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Shared guard helpers for draft-only editor mutations and safe private-disk file resolution.
 */
final class DraftMapGuard
{
    /**
     * Execute a draft write action and translate domain/constraint exceptions into 422 validation errors.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function run(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'domain' => [$e->getMessage()],
            ]);
        } catch (QueryException $e) {
            if (in_array((string) $e->getCode(), ['23000', '23505'], true)) {
                throw ValidationException::withMessages([
                    'constraint' => ['Database uniqueness or foreign-key constraint failed. Check duplicate codes/room numbers.'],
                ]);
            }

            throw $e;
        }
    }

    /**
     * Reject any edit attempts against published or archived map versions.
     */
    public static function assertEditableVersion(MapVersion $version): void
    {
        if ($version->status !== MapVersionStatus::Draft) {
            throw ValidationException::withMessages([
                'map_version' => ['Only draft map versions can be edited. Published or archived versions are read-only.'],
            ]);
        }
    }

    /**
     * Resolve an existing file strictly inside the configured private storage disk root.
     */
    public static function resolveSafeDiskFilePath(string $diskName, ?string $relativePath): string
    {
        if ($relativePath === null || $relativePath === '' || str_contains($relativePath, '..')) {
            abort(404, 'Floor image not found.');
        }

        $disk = Storage::disk($diskName);
        if (! $disk->exists($relativePath)) {
            abort(404, 'Floor image not found.');
        }

        $rootRealPath = realpath($disk->path(''));
        $fileRealPath = realpath($disk->path($relativePath));

        if ($rootRealPath === false || $fileRealPath === false) {
            abort(404, 'Floor image not found.');
        }

        $normalizedRoot = rtrim(strtolower(str_replace('\\', '/', $rootRealPath)), '/').'/';
        $normalizedFile = strtolower(str_replace('\\', '/', $fileRealPath));

        if (! str_starts_with($normalizedFile, $normalizedRoot)) {
            abort(403, 'Invalid storage file path.');
        }

        return $fileRealPath;
    }
}

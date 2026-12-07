<?php

namespace App\Support;

use App\Enums\MapVersionStatus;
use App\Models\Floor;
use App\Models\MapVersion;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Shared domain invariant checks for campus map entities and routing graph integrity.
 */
final class DomainGuards
{
    /**
     * Register Eloquent creating/updating/deleting hooks ensuring entities may only mutate in Draft map versions.
     *
     * @param  class-string<Model>  $modelClass
     * @param  null|callable(Model): (int|array<int, int>)  $resolveVersionId
     */
    public static function enforceDraftOnlyLifecycle(
        string $modelClass,
        ?callable $resolveVersionId = null,
        ?string $context = null,
    ): void {
        $label = $context ?? class_basename($modelClass);

        $assertDraft = static function (Model $model) use ($resolveVersionId, $label): void {
            if ($resolveVersionId !== null) {
                $versionIds = array_values(array_unique(array_map('intval', (array) $resolveVersionId($model))));
            } else {
                $versionIds = [(int) $model->getAttribute('map_version_id')];
                if ($model->exists && $model->isDirty('map_version_id')) {
                    $versionIds[] = (int) $model->getOriginal('map_version_id');
                    $versionIds = array_values(array_unique($versionIds));
                }
            }

            foreach ($versionIds as $versionId) {
                self::assertDraftVersionForMutation($versionId, $label);
            }
        };

        $modelClass::creating($assertDraft);
        $modelClass::updating($assertDraft);
        $modelClass::deleting($assertDraft);
    }

    /**
     * Assert that the referenced MapVersion exists and has Draft status before creating, updating, or deleting entities.
     */
    public static function assertDraftVersionForMutation(int $mapVersionId, string $context): void
    {
        $version = MapVersion::query()->find($mapVersionId);

        if (! $version || $version->status !== MapVersionStatus::Draft) {
            $statusLabel = $version?->status?->value ?? 'missing';
            throw new InvalidArgumentException(
                "{$context} cannot modify MapVersion #{$mapVersionId} because its status is '{$statusLabel}' (only draft versions are mutable)."
            );
        }
    }
    /**
     * Ensure an entity references a parent record belonging to the same map version.
     */
    public static function assertSameVersion(int $expectedVersionId, int $actualVersionId, string $context): void
    {
        if ($expectedVersionId !== $actualVersionId) {
            throw new InvalidArgumentException("{$context} must belong to map version {$expectedVersionId}.");
        }
    }

    /**
     * Ensure a floor belongs to the expected building and map version.
     */
    public static function assertFloorBelongsToBuilding(Floor $floor, int $buildingId, int $versionId, string $context): void
    {
        self::assertSameVersion($versionId, (int) $floor->map_version_id, $context);

        if ((int) $floor->building_id !== $buildingId) {
            throw new InvalidArgumentException("{$context} floor {$floor->id} does not belong to building {$buildingId}.");
        }
    }

    /**
     * Enforce accessibility invariants: stairs can never be accessible, and verified accessibility requires accessible=true.
     */
    public static function assertAccessibilityFlags(
        bool $isAccessible,
        bool $isVerifiedAccessible,
        bool $isStairs,
        string $context,
    ): void {
        if ($isStairs && ($isAccessible || $isVerifiedAccessible)) {
            throw new InvalidArgumentException("{$context} of type stairs cannot be marked accessible.");
        }

        if ($isVerifiedAccessible && ! $isAccessible) {
            throw new InvalidArgumentException("{$context} cannot be verified accessible while is_accessible is false.");
        }
    }
}

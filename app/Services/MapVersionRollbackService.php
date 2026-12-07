<?php

namespace App\Services;

use App\Enums\MapVersionStatus;
use App\Models\MapVersion;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Atomically clones an archived MapVersion's content into a brand-new MapVersion and publishes it live
 * while archiving the previous published version and preserving all historical versions.
 */
final class MapVersionRollbackService
{
    public function __construct(
        private readonly MapVersionCloneService $cloner,
        private readonly MapVersionReadinessService $readiness,
        private readonly MapVersionValidationService $validator,
        private readonly MapVersionVerificationService $verification,
    ) {}

    /**
     * @return array{
     *     version: MapVersion,
     *     rolled_back_from: MapVersion,
     *     replaced_version: MapVersion|null,
     *     readiness: array<string, mixed>,
     *     validation: array<string, mixed>,
     * }
     */
    public function rollback(
        MapVersion $sourceVersion,
        int $adminUserId,
        ?string $label = null,
        ?string $notes = null,
    ): array {
        $publisher = User::query()->find($adminUserId);
        if (! $publisher || ! $publisher->is_active || ! $publisher->isAdmin()) {
            throw new DomainException('Only an active Administrator can roll back and publish a map version.');
        }

        if (str_starts_with($sourceVersion->label, '[SAMPLE DATA]')) {
            throw new DomainException('Sample data versions cannot be published via rollback.');
        }

        if ($sourceVersion->status === MapVersionStatus::Published) {
            throw new DomainException("Version v{$sourceVersion->version_number} is already the currently published live version.");
        }

        if ($sourceVersion->status !== MapVersionStatus::Archived) {
            throw new DomainException(
                "Only archived historical versions can be rolled back directly; Draft v{$sourceVersion->version_number} can be published directly once verified."
            );
        }

        return DB::transaction(function () use ($sourceVersion, $adminUserId, $label, $notes): array {
            $source = MapVersion::query()->findOrFail($sourceVersion->id);
            if ($source->status !== MapVersionStatus::Archived) {
                throw new DomainException("Version v{$source->version_number} is no longer archived and cannot be rolled back.");
            }

            $currentPublished = MapVersion::query()
                ->where('status', MapVersionStatus::Published->value)
                ->first();

            $trimmedLabel = trim((string) ($label ?? ''));
            $resolvedLabel = $trimmedLabel !== ''
                ? mb_substr($trimmedLabel, 0, 120)
                : mb_substr("Rollback to v{$source->version_number} ({$source->label})", 0, 120);

            $baseNote = "Rolled back from MapVersion #{$source->id} (v{$source->version_number} — {$source->label}).";
            if ($currentPublished) {
                $baseNote .= " Replaced published v{$currentPublished->version_number} ({$currentPublished->label}).";
            }
            $customNote = trim((string) ($notes ?? ''));
            $resolvedNotes = $customNote !== '' ? "{$baseNote} Reason: {$customNote}" : $baseNote;

            $clonedDraft = $this->cloner->cloneToDraft(
                source: $source,
                userId: $adminUserId,
                label: $resolvedLabel,
                notes: $resolvedNotes,
                rolledBackFromVersionId: (int) $source->id,
            );

            $lineageMeta = [
                'type' => 'rollback',
                'rolled_back_from_version_id' => (int) $source->id,
                'rolled_back_from_version_number' => (int) $source->version_number,
                'replaced_version_id' => $currentPublished ? (int) $currentPublished->id : null,
                'replaced_version_number' => $currentPublished ? (int) $currentPublished->version_number : null,
            ];

            $pubResult = $this->verification->publishVersion(
                mapVersion: $clonedDraft->fresh(),
                adminUserId: $adminUserId,
                readiness: $this->readiness,
                validator: $this->validator,
                lineageMeta: $lineageMeta,
            );

            $publishedVersion = $pubResult['version']->load([
                'creator:id,name,email',
                'publisher:id,name,email',
                'clonedFrom:id,version_number,label',
                'rolledBackFrom:id,version_number,label',
            ]);

            return [
                'version' => $publishedVersion,
                'rolled_back_from' => $source->fresh(),
                'replaced_version' => $currentPublished?->fresh(),
                'readiness' => $pubResult['readiness'],
                'validation' => $pubResult['validation'],
            ];
        });
    }
}

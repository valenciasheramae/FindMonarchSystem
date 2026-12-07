<?php

namespace App\Console\Commands;

use App\Enums\MapVersionStatus;
use App\Enums\UserRole;
use App\Models\MapVersion;
use App\Models\User;
use App\Services\FloorAlignmentService;
use App\Services\MapVersionCloneService;
use App\Services\MapVersionValidationService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Registers clean public floor-plan images and aligns misaligned Draft graph coordinates into corridors.
 */
class FixNodeAlignmentCommand extends Command
{
    protected $signature = 'findmonarchs:fix-node-alignment
        {--map-version= : Target Draft MapVersion ID to align}
        {--clone-published : Clone the currently Published MapVersion into a new Draft before aligning}
        {--draft-label= : Custom label when using --clone-published}
        {--dry-run : Preview image links and proposed geometry shifts without writing DB changes}
        {--skip-public-images : Skip linking public clean floor-plan drawings and viewport transforms}
        {--skip-geometry : Skip node, room centroid, and edge distance geometry adjustments}';

    protected $description = 'Link clean public floor-plan images and automatically snap misaligned Draft nodes into open corridors';

    public function handle(
        FloorAlignmentService $alignment,
        MapVersionCloneService $cloneService,
        MapVersionValidationService $validator,
    ): int {
        $clonePublished = (bool) $this->option('clone-published');
        $dryRun = (bool) $this->option('dry-run');
        $applyPublicImages = ! (bool) $this->option('skip-public-images');
        $applyGeometry = ! (bool) $this->option('skip-geometry');

        $version = $this->resolveTargetVersion($clonePublished, $dryRun, $cloneService);
        if (! $version) {
            return self::FAILURE;
        }

        try {
            $summary = $alignment->alignDraftVersion(
                $version,
                null,
                $applyPublicImages,
                $applyGeometry,
                $dryRun,
            );
        } catch (ValidationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $mode = $dryRun ? 'DRY RUN' : 'APPLIED';
        $this->info("[{$mode}] Alignment Summary — MapVersion #{$version->id} (v{$version->version_number}: {$version->label} [{$version->status->value}])");

        $this->table(
            ['Metric', 'Count'],
            [
                ['Floors processed', $summary['floors_processed']],
                ['Public clean images linked', $summary['public_images_linked']],
                ['Room centroids recentered', $summary['rooms_recentered']],
                ['Total nodes shifted (is_verified=false)', $summary['nodes_shifted']],
                ['  - Hallway/junction nodes snapped', $summary['hallway_nodes_shifted']],
                ['  - Doorway (room_entry) nodes snapped', $summary['doorway_nodes_shifted']],
                ['Edges flagged & distance-synced', $summary['edges_updated']],
            ],
        );

        $perFloorRows = [];
        foreach ($summary['per_floor'] as $row) {
            $perFloorRows[] = [
                $row['display_name'],
                $row['public_image_path'] ?: '-',
                $row['overlap_score'] !== null ? round(((float) $row['overlap_score']) * 100, 1).'%' : '-',
                $row['rooms_recentered'],
                $row['hallway_nodes_shifted'],
                $row['doorway_nodes_shifted'],
                $row['other_nodes_shifted'],
                $row['edges_updated'],
            ];
        }

        if ($perFloorRows !== []) {
            $this->table(
                ['Floor', 'Public Image', 'Overlap', 'Rooms', 'Hall', 'Door', 'Other', 'Edges'],
                $perFloorRows,
            );
        }

        if (! $dryRun) {
            $validation = $validator->validate($version->fresh());
            $this->line(sprintf(
                'Post-Alignment Validation: Critical Blockers=%d | Warnings=%d | D-2 Unverified Remaining=%d | Status=%s',
                $validation['critical_count'],
                $validation['warning_count'],
                $validation['missing_data']['unverified_items_count'],
                $version->fresh()->status->value,
            ));

            if ($validation['critical_count'] > 0) {
                $this->error('Critical validation blockers detected after alignment!');

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    private function resolveTargetVersion(
        bool $clonePublished,
        bool $dryRun,
        MapVersionCloneService $cloneService,
    ): ?MapVersion {
        $versionOpt = $this->option('map-version');

        if ($clonePublished) {
            if ($dryRun) {
                $this->error('Use --map-version=<draft_id> --dry-run to dry-run against an existing Draft, or run --clone-published without --dry-run.');

                return null;
            }

            $published = MapVersion::query()
                ->where('status', MapVersionStatus::Published)
                ->orderByDesc('id')
                ->first();

            if (! $published) {
                $this->error('No active Published MapVersion found to clone.');

                return null;
            }

            $admin = User::query()
                ->where('role', UserRole::Admin->value)
                ->where('is_active', true)
                ->orderBy('id')
                ->first();

            if (! $admin) {
                $this->error('No active Administrator user found to attribute Draft clone.');

                return null;
            }

            $customLabel = trim((string) ($this->option('draft-label') ?? ''));
            $nextNum = ((int) MapVersion::query()->max('version_number')) + 1;
            $label = $customLabel !== ''
                ? $customLabel
                : "SISC Campus Map v{$nextNum} (Clean UI & Auto-Alignment Draft)";

            $draft = $cloneService->cloneToDraft(
                $published,
                (int) $admin->id,
                $label,
                "Auto-cloned and aligned by findmonarchs:fix-node-alignment from MapVersion #{$published->id}.",
            );

            $this->info("Cloned Published MapVersion #{$published->id} -> Draft MapVersion #{$draft->id} (v{$draft->version_number}: {$draft->label}).");

            return $draft;
        }

        if ($versionOpt === null || $versionOpt === '') {
            $draft = MapVersion::query()
                ->where('status', MapVersionStatus::Draft)
                ->orderByDesc('id')
                ->first();

            if (! $draft) {
                $this->error('No Draft MapVersion found. Pass --map-version=<id> or --clone-published.');

                return null;
            }

            return $draft;
        }

        $version = MapVersion::query()->find((int) $versionOpt);
        if (! $version) {
            $this->error("MapVersion #{$versionOpt} not found.");

            return null;
        }

        return $version;
    }
}

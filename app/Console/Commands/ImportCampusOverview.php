<?php

namespace App\Console\Commands;

use App\Models\MapVersion;
use App\Services\CampusOverviewImporter;
use Illuminate\Console\Command;
use Throwable;

/**
 * Imports CP-016 Campus Overview geometry, cross-building bridges, landmarks, and outdoor walkways into a Draft MapVersion.
 */
class ImportCampusOverview extends Command
{
    protected $signature = 'findmonarchs:import-campus-overview
        {--map-version=1 : Target draft MapVersion ID containing the 6 indoor campus buildings}
        {--replace : Replace any existing CLINIC/PARK landmarks, outdoor nodes/edges, and cross-building bridges}';

    protected $description = 'Import CP-016 Campus Overview coordinates, cross-building bridges, CLINIC & MONARCHS PARK landmarks, and outdoor walkways';

    public function handle(CampusOverviewImporter $importer): int
    {
        $versionId = (int) $this->option('map-version');
        $targetVersion = MapVersion::query()->find($versionId);

        if (! $targetVersion) {
            $this->error("MapVersion ID {$versionId} not found.");

            return self::FAILURE;
        }

        try {
            $summary = $importer->import(
                targetVersion: $targetVersion,
                replace: (bool) $this->option('replace'),
            );
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Imported Campus Overview & Cross-Building Graph into Draft MapVersion #{$summary['map_version_id']} (v{$summary['version_number']} — {$summary['label']}).");
        $this->table(
            ['Metric', 'Count'],
            [
                ['Indoor Buildings Updated (overview geometry)', (string) $summary['buildings_updated']],
                ['Outdoor Landmark Buildings Added (CLINIC, PARK)', (string) $summary['landmarks_created']],
                ['Searchable Landmark Rooms (floor_id = null)', (string) $summary['landmark_rooms']],
                ['Outdoor NavNodes (is_outdoor = true)', (string) $summary['outdoor_nodes']],
                ['Cross-Building Indoor Bridge Edges', (string) $summary['cross_building_bridges']],
                ['Building Entrance Threshold Edges', (string) $summary['entrance_thresholds']],
                ['Outdoor Walkway Edges', (string) $summary['outdoor_walkways']],
                ['Total New NavEdges Created', (string) $summary['total_edges_created']],
            ],
        );

        return self::SUCCESS;
    }
}

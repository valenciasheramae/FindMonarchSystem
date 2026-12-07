<?php

namespace App\Console\Commands;

use App\Models\MapVersion;
use App\Models\User;
use App\Services\AdminBuildingImporter;
use Illuminate\Console\Command;
use Throwable;

/**
 * Imports verified Phase 3 Admin Building data (CP-010) into a Draft MapVersion under D-2 rules.
 */
class ImportAdminBuilding extends Command
{
    protected $signature = 'findmonarchs:import-admin
        {--map-version= : Target an existing draft MapVersion ID instead of creating a new draft}
        {--replace : Replace any existing ADMIN building inside the targeted draft MapVersion}';

    protected $description = 'Import verified Phase 3 Admin Building floors, rooms, nodes, edges, and connectors into a draft MapVersion';

    public function handle(AdminBuildingImporter $importer): int
    {
        $versionOpt = $this->option('map-version');
        $targetVersion = null;

        if ($versionOpt !== null && $versionOpt !== '') {
            $targetVersion = MapVersion::query()->find((int) $versionOpt);
            if (! $targetVersion) {
                $this->error("MapVersion ID {$versionOpt} not found.");

                return self::FAILURE;
            }
        }

        $creator = User::query()->orderBy('id')->first();

        try {
            $summary = $importer->import(
                targetVersion: $targetVersion,
                actor: $creator,
                replace: (bool) $this->option('replace'),
            );
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Imported Admin Building into Draft MapVersion #{$summary['map_version_id']} (v{$summary['version_number']} — {$summary['label']}).");
        $this->table(
            ['Metric', 'Count'],
            [
                ['Floors', (string) $summary['floors']],
                ['Rooms (total)', (string) $summary['rooms']],
                ['Rooms with primary node', (string) $summary['rooms_with_node']],
                ['Rooms without primary node', (string) count($summary['rooms_without_node'])],
                ['NavNodes', (string) $summary['nav_nodes']],
                ['NavEdges', (string) $summary['nav_edges']],
                ['FloorConnectors', (string) $summary['floor_connectors']],
                ['FloorConnectorStops', (string) $summary['floor_connector_stops']],
            ],
        );

        if ($summary['rooms_without_node'] !== []) {
            $this->warn('Rooms without a primary routing node (REQUIRES VERIFICATION / skipped doors):');
            foreach ($summary['rooms_without_node'] as $roomLabel) {
                $this->line(" - {$roomLabel}");
            }
        }

        return self::SUCCESS;
    }
}

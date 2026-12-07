<?php

namespace App\Console\Commands;

use App\Models\MapVersion;
use App\Services\DraftKioskSeeder;
use Illuminate\Console\Command;
use Throwable;

/**
 * Seeds the 5 building entrance Kiosk stations (is_verified = false per D-2) into a Draft MapVersion.
 */
class SeedDraftKiosks extends Command
{
    protected $signature = 'findmonarchs:seed-draft-kiosks
        {--map-version=1 : Target Draft MapVersion ID}
        {--replace : Replace any existing starter lobby Kiosks in that draft version}';

    protected $description = 'Create the 5 starter building lobby Kiosk stations in a draft MapVersion';

    public function handle(DraftKioskSeeder $seeder): int
    {
        $versionId = (int) $this->option('map-version');
        $version = MapVersion::query()->find($versionId);

        if (! $version) {
            $this->error("MapVersion ID {$versionId} not found.");

            return self::FAILURE;
        }

        try {
            $created = $seeder->seed($version, replace: (bool) $this->option('replace'));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Seeded ".count($created)." starter Kiosks into Draft MapVersion #{$version->id} (all is_verified = false per D-2):");
        $this->table(
            ['Code', 'Name', 'Building', 'Floor', 'Anchored Node'],
            array_map(fn (array $row): array => [
                $row['code'],
                $row['name'],
                $row['building_code'],
                $row['floor_name'],
                $row['assigned_node_label'],
            ], $created),
        );

        return self::SUCCESS;
    }
}

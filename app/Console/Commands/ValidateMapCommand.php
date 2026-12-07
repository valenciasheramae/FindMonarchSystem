<?php

namespace App\Console\Commands;

use App\Models\MapVersion;
use App\Services\MapVersionValidationService;
use Illuminate\Console\Command;

/**
 * Runs the connectivity, missing-data, and publish-readiness validation suite from the command line.
 */
class ValidateMapCommand extends Command
{
    protected $signature = 'findmonarchs:validate-map {--map-version=1 : Target MapVersion ID}';

    protected $description = 'Inspect connectivity, missing-data warnings, unverified counts, and publish gate blockers for a MapVersion';

    public function handle(MapVersionValidationService $validator): int
    {
        $versionId = (int) $this->option('map-version');
        $version = MapVersion::query()->find($versionId);

        if (! $version) {
            $this->error("MapVersion #{$versionId} not found.");

            return self::FAILURE;
        }

        $report = $validator->validate($version);

        $this->info("Validation Report — MapVersion #{$version->id} (v{$version->version_number}: {$version->label} [{$version->status->value}])");
        $this->line(sprintf(
            'Publish Gate: %s | Critical Blockers: %d | Warnings: %d | Unverified (D-2): %d',
            $report['can_publish'] ? 'PASS (READY)' : 'BLOCKED',
            $report['critical_count'],
            $report['warning_count'],
            $report['missing_data']['unverified_items_count'],
        ));

        $this->table(
            ['Category', 'Count'],
            [
                ['Disconnected nodes (critical)', count($report['connectivity']['disconnected_nodes'])],
                ['Unreachable public rooms (critical)', count($report['connectivity']['unreachable_rooms'])],
                ['Floors without vertical/bridge links (critical)', count($report['connectivity']['floors_without_vertical_links'])],
                ['Buildings without entrance/bridge links (critical)', count($report['connectivity']['buildings_without_entrance_connections'])],
                ['Public destinations without doorway node (warning)', count($report['connectivity']['destinations_without_nodes'])],
                ['All rooms without doorway node (public + staff)', count($report['missing_data']['rooms_without_nodes'])],
                ['Nodes with 0 edges', count($report['missing_data']['nodes_without_edges'])],
                ['Accessible-tagged edges lacking verification (warning)', count($report['missing_data']['accessible_tags_without_verification']['edges'])],
                ['Accessible-tagged connectors lacking verification (warning)', count($report['missing_data']['accessible_tags_without_verification']['connectors'])],
                ['Unverified D-2 entities remaining', $report['missing_data']['unverified_items_count']],
            ],
        );

        if ($report['critical_failures'] !== []) {
            $this->error('Critical Publish Blockers:');
            $this->table(
                ['Code', 'Entity', 'Label', 'Message'],
                array_map(fn (array $f): array => [$f['code'], $f['entity_type'], $f['label'], $f['message']], $report['critical_failures']),
            );
        }

        if ($report['warnings'] !== []) {
            $this->warn('Advisory / Missing-Data Warnings (first 15):');
            $this->table(
                ['Code', 'Entity', 'Label'],
                array_map(fn (array $w): array => [$w['code'], $w['entity_type'], $w['label']], array_slice($report['warnings'], 0, 15)),
            );
        }

        return $report['critical_count'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}

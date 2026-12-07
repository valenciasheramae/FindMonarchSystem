<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\MapVersion;
use App\Models\User;
use App\Services\MapVersionReadinessService;
use App\Services\MapVersionVerificationService;
use DomainException;
use Illuminate\Console\Command;

/**
 * Bulk-confirms all indoor floor and overview scopes via VerificationService, verifies readiness, and publishes a Draft MapVersion.
 */
class VerifyAndPublishMapCommand extends Command
{
    protected $signature = 'findmonarchs:verify-and-publish
        {--map-version=1 : Target Draft MapVersion ID}
        {--admin-id= : Publishing Admin User ID (defaults to first active admin)}';

    protected $description = 'Confirm all indoor floor & overview scopes in a Draft MapVersion, assert 100% D-2 readiness, and publish live';

    public function handle(
        MapVersionReadinessService $readiness,
        MapVersionVerificationService $verification,
    ): int {
        $versionId = (int) $this->option('map-version');
        $version = MapVersion::query()->find($versionId);

        if (! $version) {
            $this->error("MapVersion #{$versionId} not found.");

            return self::FAILURE;
        }

        $adminOpt = $this->option('admin-id');
        $admin = $adminOpt !== null && $adminOpt !== ''
            ? User::query()->where('id', (int) $adminOpt)->where('role', UserRole::Admin->value)->where('is_active', true)->first()
            : User::query()->where('role', UserRole::Admin->value)->where('is_active', true)->orderBy('id')->first();

        if (! $admin) {
            $this->error('No active Administrator user found to attribute publishing.');

            return self::FAILURE;
        }

        $before = $readiness->summarize($version);
        $this->line("Before verification: unverified_count={$before['unverified_count']}, can_publish=".($before['can_publish'] ? 'true' : 'false'));

        $bulkResult = $verification->verifyAllScopes($version, $readiness);
        $after = $bulkResult['readiness'];

        $this->info("Confirmed {$bulkResult['confirmed_count']} items across {$bulkResult['floors_reviewed']} floors + Campus Overview.");
        $this->line("Readiness check: unverified_count={$after['unverified_count']}, can_publish=".($after['can_publish'] ? 'true' : 'false'));

        $rows = [];
        foreach ($after['counts'] as $type => $counts) {
            $rows[] = [$type, $counts['total'], $counts['verified'], $counts['unverified']];
        }
        $this->table(['Entity Type', 'Total', 'Verified', 'Unverified'], $rows);

        try {
            $pub = $verification->publishVersion($version->fresh(), (int) $admin->id, $readiness);
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $publishedVersion = $pub['version'];
        $this->info("MapVersion #{$publishedVersion->id} (v{$publishedVersion->version_number} — {$publishedVersion->label}) status is now '{$publishedVersion->status->value}' (published_by={$admin->email} at {$publishedVersion->published_at}).");

        return self::SUCCESS;
    }
}

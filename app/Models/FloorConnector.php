<?php

namespace App\Models;

use App\Enums\ConnectorType;
use App\Support\DomainGuards;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Named vertical or ramp connector (stairs, elevator, ramp) serving explicit building floors.
 */
class FloorConnector extends Model
{
    protected $fillable = [
        'map_version_id',
        'building_id',
        'name',
        'connector_type',
        'is_accessible',
        'is_verified_accessible',
        'source_reference',
        'is_verified',
    ];

    protected function casts(): array
    {
        return [
            'connector_type' => ConnectorType::class,
            'is_accessible' => 'boolean',
            'is_verified_accessible' => 'boolean',
            'is_verified' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        DomainGuards::enforceDraftOnlyLifecycle(self::class, null, 'FloorConnector');

        static::saving(function (self $connector): void {
            DomainGuards::assertAccessibilityFlags(
                (bool) $connector->is_accessible,
                (bool) $connector->is_verified_accessible,
                $connector->connector_type === ConnectorType::Stairs,
                'FloorConnector',
            );

            $building = Building::query()->findOrFail($connector->building_id);
            DomainGuards::assertSameVersion((int) $connector->map_version_id, (int) $building->map_version_id, 'FloorConnector building');
        });
    }

    public function mapVersion(): BelongsTo
    {
        return $this->belongsTo(MapVersion::class);
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function stops(): HasMany
    {
        return $this->hasMany(FloorConnectorStop::class);
    }
}

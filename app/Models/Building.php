<?php

namespace App\Models;

use App\Support\DomainGuards;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Campus building or standalone named site area within a map version.
 */
class Building extends Model
{
    protected $fillable = [
        'map_version_id',
        'code',
        'name',
        'has_indoor_plans',
        'overview_x',
        'overview_y',
        'overview_box_json',
        'source_reference',
        'is_verified',
    ];

    protected function casts(): array
    {
        return [
            'has_indoor_plans' => 'boolean',
            'overview_x' => 'float',
            'overview_y' => 'float',
            'overview_box_json' => 'array',
            'is_verified' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        DomainGuards::enforceDraftOnlyLifecycle(self::class, null, 'Building');
    }

    public function mapVersion(): BelongsTo
    {
        return $this->belongsTo(MapVersion::class);
    }

    public function floors(): HasMany
    {
        return $this->hasMany(Floor::class)->orderBy('level_order');
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(Room::class);
    }

    public function floorConnectors(): HasMany
    {
        return $this->hasMany(FloorConnector::class);
    }
}

<?php

namespace App\Models;

use App\Support\DomainGuards;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Building floor storing its own printed display label, cross-building level order, and private drawing reference.
 */
class Floor extends Model
{
    protected $fillable = [
        'map_version_id',
        'building_id',
        'display_name',
        'level_order',
        'image_disk',
        'image_path',
        'image_width_px',
        'image_height_px',
        'public_image_disk',
        'public_image_path',
        'public_image_width_px',
        'public_image_height_px',
        'public_viewport_transform_json',
        'scale_meters_per_px',
        'scale_note',
        'is_not_to_scale',
        'scale_verified',
        'calibration_json',
        'source_reference',
        'is_verified',
    ];

    protected function casts(): array
    {
        return [
            'level_order' => 'integer',
            'image_width_px' => 'integer',
            'image_height_px' => 'integer',
            'public_image_width_px' => 'integer',
            'public_image_height_px' => 'integer',
            'public_viewport_transform_json' => 'array',
            'scale_meters_per_px' => 'float',
            'is_not_to_scale' => 'boolean',
            'scale_verified' => 'boolean',
            'calibration_json' => 'array',
            'is_verified' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        DomainGuards::enforceDraftOnlyLifecycle(self::class, null, 'Floor');

        static::saving(function (self $floor): void {
            $building = Building::query()->findOrFail($floor->building_id);
            DomainGuards::assertSameVersion((int) $floor->map_version_id, (int) $building->map_version_id, 'Building');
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

    public function rooms(): HasMany
    {
        return $this->hasMany(Room::class);
    }

    public function navNodes(): HasMany
    {
        return $this->hasMany(NavNode::class);
    }
}

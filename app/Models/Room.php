<?php

namespace App\Models;

use App\Support\DomainGuards;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * Searchable or staff-only room, office, laboratory, or standalone campus facility.
 */
class Room extends Model
{
    protected $fillable = [
        'map_version_id',
        'building_id',
        'floor_id',
        'primary_node_id',
        'name',
        'room_number',
        'category',
        'aliases_json',
        'keywords_text',
        'area_sqm',
        'staff_only',
        'is_searchable',
        'hotspot_x',
        'hotspot_y',
        'hotspot_polygon_json',
        'source_reference',
        'is_verified',
    ];

    protected function casts(): array
    {
        return [
            'aliases_json' => 'array',
            'area_sqm' => 'float',
            'staff_only' => 'boolean',
            'is_searchable' => 'boolean',
            'hotspot_x' => 'float',
            'hotspot_y' => 'float',
            'hotspot_polygon_json' => 'array',
            'is_verified' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        DomainGuards::enforceDraftOnlyLifecycle(self::class, null, 'Room');

        static::updating(function (self $room): void {
            $geometryDirty = $room->isDirty('hotspot_x')
                || $room->isDirty('hotspot_y')
                || $room->isDirty('hotspot_polygon_json');

            if ($geometryDirty && ! $room->isDirty('is_verified')) {
                $room->is_verified = false;
            }
        });

        static::saving(function (self $room): void {
            $building = Building::query()->findOrFail($room->building_id);
            DomainGuards::assertSameVersion((int) $room->map_version_id, (int) $building->map_version_id, 'Room building');

            if ($room->floor_id !== null) {
                $floor = Floor::query()->findOrFail($room->floor_id);
                DomainGuards::assertFloorBelongsToBuilding($floor, (int) $room->building_id, (int) $room->map_version_id, 'Room');
            }

            if ($room->primary_node_id !== null) {
                $node = NavNode::query()->findOrFail($room->primary_node_id);
                DomainGuards::assertSameVersion((int) $room->map_version_id, (int) $node->map_version_id, 'Room primary_node');
            }

            if ($room->room_number !== null && $room->floor_id === null) {
                $duplicate = self::query()
                    ->where('building_id', $room->building_id)
                    ->whereNull('floor_id')
                    ->where('room_number', $room->room_number)
                    ->when($room->exists, fn ($q) => $q->whereKeyNot($room->getKey()))
                    ->exists();

                if ($duplicate) {
                    throw new InvalidArgumentException("Duplicate room_number {$room->room_number} on building {$room->building_id}.");
                }
            }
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

    public function floor(): BelongsTo
    {
        return $this->belongsTo(Floor::class);
    }

    public function primaryNode(): BelongsTo
    {
        return $this->belongsTo(NavNode::class, 'primary_node_id');
    }
}

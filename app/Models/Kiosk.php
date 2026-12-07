<?php

namespace App\Models;

use App\Support\DomainGuards;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Configured physical kiosk station anchored to a verified graph node.
 */
class Kiosk extends Model
{
    protected $fillable = [
        'map_version_id',
        'building_id',
        'floor_id',
        'assigned_node_id',
        'code',
        'name',
        'is_active',
        'source_reference',
        'is_verified',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_verified' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        DomainGuards::enforceDraftOnlyLifecycle(self::class, null, 'Kiosk');

        static::saving(function (self $kiosk): void {
            $node = NavNode::query()->findOrFail($kiosk->assigned_node_id);
            DomainGuards::assertSameVersion((int) $kiosk->map_version_id, (int) $node->map_version_id, 'Kiosk assigned_node');

            if ($kiosk->floor_id !== null && $kiosk->building_id !== null) {
                $floor = Floor::query()->findOrFail($kiosk->floor_id);
                DomainGuards::assertFloorBelongsToBuilding($floor, (int) $kiosk->building_id, (int) $kiosk->map_version_id, 'Kiosk');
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

    public function assignedNode(): BelongsTo
    {
        return $this->belongsTo(NavNode::class, 'assigned_node_id');
    }
}

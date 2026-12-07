<?php

namespace App\Models;

use App\Enums\NodeType;
use App\Support\DomainGuards;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

/**
 * Navigation graph vertex placed on a floor plan or outdoor campus overview.
 */
class NavNode extends Model
{
    protected $fillable = [
        'map_version_id',
        'building_id',
        'floor_id',
        'is_outdoor',
        'node_type',
        'label',
        'x',
        'y',
        'source_reference',
        'is_verified',
    ];

    protected function casts(): array
    {
        return [
            'is_outdoor' => 'boolean',
            'node_type' => NodeType::class,
            'x' => 'float',
            'y' => 'float',
            'is_verified' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        DomainGuards::enforceDraftOnlyLifecycle(self::class, null, 'NavNode');

        static::updating(function (self $node): void {
            if (($node->isDirty('x') || $node->isDirty('y')) && ! $node->isDirty('is_verified')) {
                $node->is_verified = false;
            }
        });

        static::saving(function (self $node): void {
            if ($node->x < 0 || $node->y < 0) {
                throw new InvalidArgumentException('NavNode coordinates x and y must be non-negative.');
            }

            if ($node->is_outdoor) {
                if ($node->floor_id !== null) {
                    throw new InvalidArgumentException('Outdoor NavNode cannot reference a floor.');
                }

                if ($node->building_id !== null) {
                    $building = Building::query()->findOrFail($node->building_id);
                    DomainGuards::assertSameVersion((int) $node->map_version_id, (int) $building->map_version_id, 'Building');
                }

                return;
            }

            if ($node->building_id === null || $node->floor_id === null) {
                throw new InvalidArgumentException('Indoor NavNode requires both building_id and floor_id.');
            }

            $floor = Floor::query()->findOrFail($node->floor_id);
            DomainGuards::assertFloorBelongsToBuilding($floor, (int) $node->building_id, (int) $node->map_version_id, 'NavNode');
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

    public function outgoingEdges(): HasMany
    {
        return $this->hasMany(NavEdge::class, 'from_node_id');
    }

    public function incomingEdges(): HasMany
    {
        return $this->hasMany(NavEdge::class, 'to_node_id');
    }
}

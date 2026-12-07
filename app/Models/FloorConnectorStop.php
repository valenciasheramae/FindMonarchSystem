<?php

namespace App\Models;

use App\Support\DomainGuards;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Specific floor stop and navigation node served by a FloorConnector.
 */
class FloorConnectorStop extends Model
{
    protected $fillable = [
        'floor_connector_id',
        'floor_id',
        'nav_node_id',
        'can_go_up',
        'can_go_down',
        'is_verified',
    ];

    protected function casts(): array
    {
        return [
            'can_go_up' => 'boolean',
            'can_go_down' => 'boolean',
            'is_verified' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        DomainGuards::enforceDraftOnlyLifecycle(
            self::class,
            static function (self $stop): array {
                $connector = FloorConnector::query()->findOrFail($stop->floor_connector_id);
                $ids = [(int) $connector->map_version_id];

                if ($stop->exists && $stop->isDirty('floor_connector_id')) {
                    $origConnector = FloorConnector::query()->findOrFail($stop->getOriginal('floor_connector_id'));
                    $ids[] = (int) $origConnector->map_version_id;
                }

                return $ids;
            },
            'FloorConnectorStop',
        );

        static::saving(function (self $stop): void {
            $connector = FloorConnector::query()->findOrFail($stop->floor_connector_id);
            $floor = Floor::query()->findOrFail($stop->floor_id);
            $node = NavNode::query()->findOrFail($stop->nav_node_id);

            DomainGuards::assertFloorBelongsToBuilding(
                $floor,
                (int) $connector->building_id,
                (int) $connector->map_version_id,
                'FloorConnectorStop floor',
            );
            DomainGuards::assertSameVersion((int) $connector->map_version_id, (int) $node->map_version_id, 'FloorConnectorStop node');
        });
    }

    public function connector(): BelongsTo
    {
        return $this->belongsTo(FloorConnector::class, 'floor_connector_id');
    }

    public function floor(): BelongsTo
    {
        return $this->belongsTo(Floor::class);
    }

    public function navNode(): BelongsTo
    {
        return $this->belongsTo(NavNode::class);
    }
}

<?php

namespace App\Models;

use App\Enums\EdgeType;
use App\Support\DomainGuards;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * Directed or bidirectional traversal edge between two navigation nodes.
 */
class NavEdge extends Model
{
    protected $fillable = [
        'map_version_id',
        'from_node_id',
        'to_node_id',
        'edge_type',
        'is_accessible',
        'is_verified_accessible',
        'one_way',
        'is_closed',
        'distance',
        'distance_is_verified',
        'instruction_text',
        'reverse_instruction_text',
        'source_reference',
        'is_verified',
    ];

    protected function casts(): array
    {
        return [
            'edge_type' => EdgeType::class,
            'is_accessible' => 'boolean',
            'is_verified_accessible' => 'boolean',
            'one_way' => 'boolean',
            'is_closed' => 'boolean',
            'distance' => 'float',
            'distance_is_verified' => 'boolean',
            'is_verified' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        DomainGuards::enforceDraftOnlyLifecycle(self::class, null, 'NavEdge');

        static::saving(function (self $edge): void {
            if ((int) $edge->from_node_id === (int) $edge->to_node_id) {
                throw new InvalidArgumentException('NavEdge cannot connect a node to itself.');
            }

            if ($edge->distance < 0) {
                throw new InvalidArgumentException('NavEdge distance must be non-negative.');
            }

            DomainGuards::assertAccessibilityFlags(
                (bool) $edge->is_accessible,
                (bool) $edge->is_verified_accessible,
                $edge->edge_type === EdgeType::Stairs,
                'NavEdge',
            );

            $fromNode = NavNode::query()->findOrFail($edge->from_node_id);
            $toNode = NavNode::query()->findOrFail($edge->to_node_id);

            DomainGuards::assertSameVersion((int) $edge->map_version_id, (int) $fromNode->map_version_id, 'NavEdge from_node');
            DomainGuards::assertSameVersion((int) $edge->map_version_id, (int) $toNode->map_version_id, 'NavEdge to_node');
        });
    }

    public function mapVersion(): BelongsTo
    {
        return $this->belongsTo(MapVersion::class);
    }

    public function fromNode(): BelongsTo
    {
        return $this->belongsTo(NavNode::class, 'from_node_id');
    }

    public function toNode(): BelongsTo
    {
        return $this->belongsTo(NavNode::class, 'to_node_id');
    }
}

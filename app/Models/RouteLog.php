<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aggregated anonymous route calculation and kiosk utilization log (zero personal or location data).
 */
class RouteLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'map_version_id',
        'kiosk_id',
        'origin_node_id',
        'destination_room_id',
        'destination_count',
        'route_mode',
        'route_found',
        'qr_generated',
        'is_test',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'destination_count' => 'integer',
            'route_found' => 'boolean',
            'qr_generated' => 'boolean',
            'is_test' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $log): void {
            $log->created_at ??= now();
        });
    }

    public function mapVersion(): BelongsTo
    {
        return $this->belongsTo(MapVersion::class);
    }

    public function kiosk(): BelongsTo
    {
        return $this->belongsTo(Kiosk::class);
    }

    public function originNode(): BelongsTo
    {
        return $this->belongsTo(NavNode::class, 'origin_node_id');
    }

    public function destinationRoom(): BelongsTo
    {
        return $this->belongsTo(Room::class, 'destination_room_id');
    }
}

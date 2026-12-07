<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Server-persisted QR guided step-by-step navigation session (maximum 8-hour lifetime, zero personal/location fields).
 */
class NavigationSession extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'token_hash',
        'kiosk_id',
        'map_version_id',
        'origin_node_id',
        'route_mode',
        'destination_room_ids_json',
        'route_snapshot_json',
        'current_step_index',
        'confirmed_steps_json',
        'created_at',
        'expires_at',
        'ended_at',
        'end_reason',
        'is_test',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'destination_room_ids_json' => 'array',
            'route_snapshot_json' => 'array',
            'current_step_index' => 'integer',
            'confirmed_steps_json' => 'array',
            'created_at' => 'datetime',
            'expires_at' => 'datetime',
            'ended_at' => 'datetime',
            'is_test' => 'boolean',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $session): void {
            $createdAt = $session->created_at ? Carbon::parse($session->created_at) : now();
            $maxExpiresAt = $createdAt->copy()->addHours(8);

            $session->created_at = $createdAt;
            $session->expires_at = $session->expires_at ? Carbon::parse($session->expires_at) : $maxExpiresAt;
            $session->updated_at = $createdAt;

            if ($session->expires_at->gt($maxExpiresAt)) {
                throw new InvalidArgumentException('NavigationSession expires_at cannot exceed created_at + 8 hours.');
            }
        });

        static::updating(function (self $session): void {
            if ($session->isDirty('created_at') || $session->isDirty('expires_at')) {
                throw new InvalidArgumentException('NavigationSession created_at and expires_at are immutable.');
            }

            $session->updated_at = now();
        });
    }

    public function isActive(): bool
    {
        return $this->ended_at === null && now()->lt($this->expires_at);
    }

    public function kiosk(): BelongsTo
    {
        return $this->belongsTo(Kiosk::class);
    }

    public function mapVersion(): BelongsTo
    {
        return $this->belongsTo(MapVersion::class);
    }

    public function originNode(): BelongsTo
    {
        return $this->belongsTo(NavNode::class, 'origin_node_id');
    }
}

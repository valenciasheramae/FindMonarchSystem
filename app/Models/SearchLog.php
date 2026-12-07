<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aggregated anonymous search query log (contains no personal or user-location data).
 */
class SearchLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'map_version_id',
        'kiosk_id',
        'query_text',
        'matched_room_id',
        'result_count',
        'is_test',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'result_count' => 'integer',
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

    public function matchedRoom(): BelongsTo
    {
        return $this->belongsTo(Room::class, 'matched_room_id');
    }
}

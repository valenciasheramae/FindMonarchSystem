<?php

namespace App\Models;

use App\Enums\MapVersionStatus;
use App\Services\MapVersionReadinessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

/**
 * Draft, published, or archived snapshot of the campus map and routing graph.
 */
class MapVersion extends Model
{
    protected $fillable = [
        'version_number',
        'label',
        'status',
        'notes',
        'created_by',
        'published_by',
        'published_at',
        'validation_summary_json',
        'cloned_from_version_id',
        'rolled_back_from_version_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => MapVersionStatus::class,
            'published_at' => 'datetime',
            'validation_summary_json' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $version): void {
            $persistedRaw = self::query()->whereKey($version->getKey())->value('status');
            $originalRaw = $persistedRaw ?? $version->getOriginal('status');
            $origStatus = $originalRaw instanceof MapVersionStatus
                ? $originalRaw
                : MapVersionStatus::from((string) $originalRaw);

            $newStatus = $version->status instanceof MapVersionStatus
                ? $version->status
                : MapVersionStatus::from((string) $version->status);

            if ($origStatus === MapVersionStatus::Archived) {
                throw new InvalidArgumentException('Archived map versions are permanently immutable and cannot be modified.');
            }

            if ($origStatus === MapVersionStatus::Published) {
                $dirtyKeys = array_values(array_diff(
                    array_keys($version->getDirty()),
                    [$version->getUpdatedAtColumn()],
                ));

                if ($newStatus !== MapVersionStatus::Archived || $dirtyKeys !== ['status']) {
                    throw new InvalidArgumentException(
                        'Published map versions are immutable and may only transition to archived when replaced.'
                    );
                }

                return;
            }

            if (! in_array($newStatus, [MapVersionStatus::Draft, MapVersionStatus::Published], true)) {
                throw new InvalidArgumentException(
                    'Draft map versions may only remain draft or transition directly to published.'
                );
            }
        });

        static::deleting(function (self $version): void {
            $persistedRaw = self::query()->whereKey($version->getKey())->value('status');
            $statusRaw = $persistedRaw ?? $version->status;
            $status = $statusRaw instanceof MapVersionStatus
                ? $statusRaw
                : MapVersionStatus::from((string) $statusRaw);

            if ($status !== MapVersionStatus::Draft) {
                throw new InvalidArgumentException(
                    "Cannot delete {$status->value} map version #{$version->id}; version history is immutable."
                );
            }
        });

        static::saving(function (self $version): void {
            if ($version->status !== MapVersionStatus::Published) {
                return;
            }

            $publisherId = $version->published_by !== null ? (int) $version->published_by : 0;
            $publisher = $publisherId > 0 ? User::query()->find($publisherId) : null;
            if (! $publisher || ! $publisher->is_active || ! $publisher->isAdmin()) {
                throw new InvalidArgumentException(
                    'Publishing a map version requires a non-null, active Administrator user in published_by.'
                );
            }

            $otherPublished = self::query()
                ->where('status', MapVersionStatus::Published->value)
                ->when($version->exists, fn ($q) => $q->whereKeyNot($version->getKey()))
                ->exists();

            if ($otherPublished) {
                throw new InvalidArgumentException('Only one map version may be published at a time.');
            }

            if ($version->exists) {
                $summary = app(MapVersionReadinessService::class)->summarize($version);
                if (! $summary['can_publish']) {
                    throw new InvalidArgumentException(
                        "Cannot publish map version with {$summary['unverified_count']} unverified item(s)."
                    );
                }
            }
        });
    }

    /**
     * Build a shared query eager-loading creator/publisher/lineage info and entity counts for history views.
     */
    public static function historyQuery(): Builder
    {
        return self::query()
            ->with([
                'creator:id,name,email',
                'publisher:id,name,email',
                'clonedFrom:id,version_number,label',
                'rolledBackFrom:id,version_number,label',
            ])
            ->withCount([
                'buildings',
                'floors',
                'rooms',
                'navNodes',
                'navEdges',
                'floorConnectors',
                'kiosks',
            ])
            ->orderByDesc('version_number');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function clonedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'cloned_from_version_id');
    }

    public function rolledBackFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'rolled_back_from_version_id');
    }

    public function buildings(): HasMany
    {
        return $this->hasMany(Building::class);
    }

    public function floors(): HasMany
    {
        return $this->hasMany(Floor::class);
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(Room::class);
    }

    public function navNodes(): HasMany
    {
        return $this->hasMany(NavNode::class);
    }

    public function navEdges(): HasMany
    {
        return $this->hasMany(NavEdge::class);
    }

    public function floorConnectors(): HasMany
    {
        return $this->hasMany(FloorConnector::class);
    }

    public function kiosks(): HasMany
    {
        return $this->hasMany(Kiosk::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Something the company owns. AssetService changes who has it and where it is; `holder_name` is set while someone does. */
class Asset extends Model
{
    public const STOCK = 'stock';

    public const IN_USE = 'in_use';

    /** On a gate pass and not back yet. */
    public const OUT = 'out';

    /** Sold, scrapped or lost: kept for its history. */
    public const RETIRED = 'retired';

    public const STATUSES = [self::STOCK, self::IN_USE, self::OUT, self::RETIRED];

    public const RETIRED_REASONS = ['sold', 'scrapped', 'lost', 'other'];

    protected $attributes = ['status' => self::STOCK];

    protected $fillable = [
        'workspace_id', 'tag', 'name', 'category', 'serial', 'supplier', 'price', 'currency', 'bought_on', 'warranty_until', 'note',
        'status', 'office_id', 'user_id', 'holder_name', 'held_since', 'problem', 'retired_reason', 'retired_on', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'user_id' => 'integer',
            'office_id' => 'integer',
            'bought_on' => 'date',
            'warranty_until' => 'date',
            'held_since' => 'date',
            'retired_on' => 'date',
        ];
    }

    public function holder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(AssetFile::class);
    }

    public function passItems(): HasMany
    {
        return $this->hasMany(GatePassItem::class);
    }

    public function isHeld(): bool
    {
        return $this->holder_name !== null;
    }

    /**
     * Still with someone who is no longer in the workspace.
     *
     * @param  Builder<Asset>  $query
     */
    public function scopeToReturn(Builder $query): void
    {
        $query->where('status', '!=', self::RETIRED)->whereNotNull('holder_name')
            ->where(fn ($held) => $held->whereNull('user_id')->orWhereNotIn('user_id', WorkspaceMember::query()
                ->whereColumn('workspace_members.workspace_id', 'assets.workspace_id')->select('user_id')));
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One asset on a gate pass, and how it ended: back, or gone for good. */
class GatePassItem extends Model
{
    public const BACK = 'back';

    public const FIXED = 'fixed';

    public const NOT_FIXED = 'not_fixed';

    /** The ways it does not come back. They are what the asset is retired as. */
    public const GONE = ['sold', 'scrapped', 'lost'];

    public $timestamps = false;

    protected $fillable = ['gate_pass_id', 'asset_id', 'user_id', 'holder_name', 'settled_on', 'outcome', 'cost', 'currency', 'note'];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'settled_on' => 'date', 'cost' => 'integer'];
    }

    public function pass(): BelongsTo
    {
        return $this->belongsTo(GatePass::class, 'gate_pass_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /** @return list<string> */
    public static function outcomesFor(string $reason): array
    {
        return [...($reason === GatePass::REPAIR ? [self::FIXED, self::NOT_FIXED] : [self::BACK]), ...self::GONE];
    }
}

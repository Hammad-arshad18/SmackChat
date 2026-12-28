<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One thing that happened to an asset, or a follow-up note on a gate pass. Added, never changed. */
class AssetEvent extends Model
{
    public const ADDED = 'added';

    public const GIVEN = 'given';

    public const RETURNED = 'returned';

    public const MOVED = 'moved';

    public const PROBLEM = 'problem';

    public const SOLVED = 'solved';

    public const WENT_OUT = 'went_out';

    public const CAME_BACK = 'came_back';

    public const PASS_CANCELLED = 'cancelled';

    public const RETIRED = 'retired';

    public const RESTORED = 'restored';

    /** Belongs to a gate pass and to no single asset. */
    public const NOTE = 'note';

    protected $fillable = [
        'workspace_id', 'asset_id', 'gate_pass_id', 'type', 'happened_on', 'user_id', 'person_name', 'place', 'detail', 'note', 'created_by', 'author_name',
    ];

    protected function casts(): array
    {
        return ['happened_on' => 'date', 'user_id' => 'integer'];
    }

    public function pass(): BelongsTo
    {
        return $this->belongsTo(GatePass::class, 'gate_pass_id');
    }
}

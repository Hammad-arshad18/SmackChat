<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A kind of leave a workspace allows. Turned off rather than deleted, so its history stays. */
class LeaveType extends Model
{
    /** Only days on the office schedule use up quota. */
    public const WORKING = 'working';

    /** Every day from the first to the last does, weekends and holidays included. */
    public const CALENDAR = 'calendar';

    protected $fillable = ['workspace_id', 'name', 'counting', 'active', 'first_year'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'first_year' => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function quotas(): HasMany
    {
        return $this->hasMany(LeaveQuota::class);
    }
}

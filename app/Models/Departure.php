<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Someone leaving the company: why, on which dates, and what has to be done first. */
class Departure extends Model
{
    public const OPEN = 'open';

    public const FINISHED = 'finished';

    /** They came back since. It says nothing about them any more. */
    public const RETURNED = 'returned';

    public const REASONS = ['resigned', 'terminated', 'contract_ended', 'retired', 'other'];

    /** Kept apart, because each can be another day. */
    public const DATES = ['notice_on', 'last_day', 'ended_on', 'visa_cancelled_on'];

    protected $fillable = ['workspace_id', 'user_id', 'status', 'reason', ...self::DATES, 'note', 'started_by', 'finished_by', 'finished_at'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer', 'note' => 'encrypted', 'finished_at' => 'datetime',
            ...array_fill_keys(self::DATES, 'date'),
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    public function finisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finished_by');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(DepartureTask::class)->orderBy('id');
    }
}

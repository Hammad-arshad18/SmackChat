<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** How a poll is counted. What it asks is in its message, which the server cannot read. */
class Poll extends Model
{
    public const RESULTS_ALWAYS = 'always';

    public const RESULTS_VOTED = 'voted';

    public const RESULTS_CLOSED = 'closed';

    protected $fillable = [
        'message_id',
        'max_choices',
        'anonymous',
        'results',
        'allow_add',
        'closes_at',
        'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'max_choices' => 'integer',
            'anonymous' => 'boolean',
            'allow_add' => 'boolean',
            'closes_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(PollOption::class)->orderBy('id');
    }

    public function votes(): HasMany
    {
        return $this->hasMany(PollVote::class);
    }

    /** `closed_at` follows within a minute of `closes_at`; votes stop at once. */
    public function isClosed(): bool
    {
        return $this->closed_at !== null || ($this->closes_at !== null && $this->closes_at->isPast());
    }
}

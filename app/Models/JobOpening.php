<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A position the company wants to fill, and the people who are considered for it. */
class JobOpening extends Model
{
    public const DRAFT = 'draft';

    public const OPEN = 'open';

    public const ON_HOLD = 'on_hold';

    public const CLOSED = 'closed';

    /** Every position has someone. Set by hiring, never by hand. */
    public const FILLED = 'filled';

    /** What a person can set. */
    public const CHOSEN = [self::DRAFT, self::OPEN, self::ON_HOLD, self::CLOSED];

    protected $fillable = [
        'workspace_id', 'title', 'department', 'office_id', 'employment_type', 'positions', 'description', 'requirements',
        'status', 'created_by', 'creator_name', 'opened_on', 'closed_on',
    ];

    protected function casts(): array
    {
        return ['office_id' => 'integer', 'positions' => 'integer', 'opened_on' => 'date', 'closed_on' => 'date'];
    }

    public function applications(): HasMany
    {
        return $this->hasMany(JobApplication::class);
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    /** Candidates can still be added and moved along. */
    public function takesCandidates(): bool
    {
        return in_array($this->status, [self::DRAFT, self::OPEN, self::ON_HOLD], true);
    }
}

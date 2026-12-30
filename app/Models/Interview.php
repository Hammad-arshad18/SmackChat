<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One round of talking to a candidate: when, how, and with which colleagues. */
class Interview extends Model
{
    public const SCHEDULED = 'scheduled';

    public const DONE = 'done';

    public const CANCELLED = 'cancelled';

    public const KINDS = ['phone', 'video', 'onsite'];

    /** From "no" to "strong yes". */
    public const RATINGS = [1, 2, 3, 4];

    protected $fillable = ['workspace_id', 'job_application_id', 'round', 'starts_at', 'minutes', 'kind', 'place', 'status', 'note', 'created_by'];

    protected function casts(): array
    {
        return ['round' => 'integer', 'starts_at' => 'datetime', 'minutes' => 'integer', 'note' => 'encrypted', 'created_by' => 'integer'];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(JobApplication::class, 'job_application_id');
    }

    public function panelists(): HasMany
    {
        return $this->hasMany(InterviewPanelist::class);
    }
}

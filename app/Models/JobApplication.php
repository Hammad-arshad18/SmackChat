<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One candidate considered for one opening, and how far that has come. */
class JobApplication extends Model
{
    public const APPLIED = 'applied';

    public const SHORTLISTED = 'shortlisted';

    public const INTERVIEW = 'interview';

    public const OFFER = 'offer';

    public const HIRED = 'hired';

    public const REJECTED = 'rejected';

    public const WITHDRAWN = 'withdrawn';

    public const STAGES = [self::APPLIED, self::SHORTLISTED, self::INTERVIEW, self::OFFER, self::HIRED, self::REJECTED, self::WITHDRAWN];

    /** Still being considered, and moved between by hand. */
    public const ACTIVE = [self::APPLIED, self::SHORTLISTED, self::INTERVIEW, self::OFFER];

    /** Over without a hire. */
    public const ENDED = [self::REJECTED, self::WITHDRAWN];

    public const OFFER_STATUSES = ['made', 'accepted', 'declined'];

    public const OFFER_BASES = ['month', 'year', 'hour'];

    protected $fillable = [
        'workspace_id', 'job_opening_id', 'candidate_id', 'stage', 'stage_before', 'stage_changed_at', 'source', 'reason',
        'screening', 'screened_at', 'offer_title', 'offer_start_on', 'offer_status', 'offer_amount', 'offer_currency', 'offer_basis',
        'offer_token', 'offer_sent_at', 'offer_sent_by', 'offer_answer_by', 'offer_answered_at',
        'invitation_id', 'hired_by', 'hired_at', 'joined_at', 'added_by',
    ];

    /** The link of an offer is a secret of the candidate's. */
    protected $hidden = ['offer_token'];

    protected function casts(): array
    {
        return [
            'stage_changed_at' => 'datetime',
            'reason' => 'encrypted',
            'screening' => 'encrypted:array',
            'screened_at' => 'datetime',
            'offer_start_on' => 'date',
            'offer_amount' => 'encrypted',
            'offer_sent_at' => 'datetime',
            'offer_sent_by' => 'integer',
            'offer_answer_by' => 'date',
            'offer_answered_at' => 'datetime',
            'invitation_id' => 'integer',
            'hired_at' => 'datetime',
            'joined_at' => 'datetime',
        ];
    }

    public function opening(): BelongsTo
    {
        return $this->belongsTo(JobOpening::class, 'job_opening_id');
    }

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class);
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(JobApplicationEvent::class)->orderBy('id');
    }

    public function interviews(): HasMany
    {
        return $this->hasMany(Interview::class)->orderBy('starts_at');
    }

    public function isActive(): bool
    {
        return in_array($this->stage, self::ACTIVE, true);
    }

    /** Null without an amount. */
    public function offerAmount(): ?int
    {
        return $this->offer_amount === null ? null : (int) $this->offer_amount;
    }
}

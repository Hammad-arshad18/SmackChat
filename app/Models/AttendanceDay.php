<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class AttendanceDay extends Model
{
    protected $fillable = [
        'workspace_id',
        'user_id',
        'work_date',
        'check_in_at',
        'check_out_at',
        'check_in_latitude',
        'check_in_longitude',
        'check_in_ip',
        'check_out_latitude',
        'check_out_longitude',
        'check_out_ip',
        'work_minutes',
        'break_minutes',
        'status',
        'outside_hours',
        'non_working_day',
        'holiday_name',
        'source',
        'office_id',
        'filed_at',
        'missing_checkout',
        'needs_review',
        'corrected_at',
        'corrected_by',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'check_in_at' => 'datetime',
            'check_out_at' => 'datetime',
            'check_in_latitude' => 'float',
            'check_in_longitude' => 'float',
            'check_out_latitude' => 'float',
            'check_out_longitude' => 'float',
            'outside_hours' => 'boolean',
            'non_working_day' => 'boolean',
            'filed_at' => 'datetime',
            'missing_checkout' => 'boolean',
            'needs_review' => 'boolean',
            'corrected_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    /** The events the day is worked out from. */
    public function events(): HasMany
    {
        return $this->allEvents()->where('superseded', false);
    }

    /** Also the ones a machine punch or a correction has replaced. */
    public function allEvents(): HasMany
    {
        return $this->hasMany(AttendanceEvent::class);
    }

    /**
     * Whether the hours come from an attendance machine, which may not have seen the breaks. In an office
     * with both, a day made with the buttons alone is an ordinary one: people press for their breaks.
     */
    public function fromMachine(): bool
    {
        return $this->source === 'machine'
            || ($this->source === 'both' && $this->events->contains(fn (AttendanceEvent $event) => $event->source !== 'app'));
    }

    /** Still changing: a machine day before its cutoff. */
    public function isProvisional(): bool
    {
        return $this->source !== 'app' && $this->filed_at === null;
    }

    /** Checked in at the machine and not out yet: the hours are the machine's to tell, not a clock's. */
    public function hoursPending(): bool
    {
        return $this->source === 'machine' && in_array($this->status, ['open', 'on_break'], true);
    }

    /**
     * How far an open day's hours count. The machine's check-out can arrive late, so its days stop
     * at the last moment its connector was in touch, and never run on while it is silent.
     */
    public function countedUntil(): Carbon
    {
        if (! $this->hoursPending()) {
            return now();
        }

        $last = $this->events->max('happened_at') ?? $this->check_in_at;
        $synced = $this->office?->connector?->synced_at;

        return $synced?->gt($last) ? $synced : $last;
    }
}

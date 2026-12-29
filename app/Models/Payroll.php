<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One round of paying people: a period, an extra one, or the last pay of someone who leaves. */
class Payroll extends Model
{
    public const DRAFT = 'draft';

    public const SUBMITTED = 'submitted';

    public const APPROVED = 'approved';

    public const PAID = 'paid';

    public const CANCELLED = 'cancelled';

    public const REGULAR = 'regular';

    public const EXTRA = 'extra';

    public const SETTLEMENT = 'settlement';

    protected $fillable = [
        'workspace_id', 'pay_schedule_id', 'kind', 'name', 'period_from', 'period_to', 'pay_on', 'status', 'version', 'currency', 'rates', 'options', 'frozen', 'note',
        'created_by', 'submitted_by', 'submitted_at', 'approved_by', 'approved_at', 'released_at', 'paid_at', 'calculated_at',
    ];

    protected function casts(): array
    {
        return [
            'period_from' => 'date',
            'period_to' => 'date',
            'pay_on' => 'date',
            'version' => 'integer',
            'rates' => 'array',
            'options' => 'array',
            'frozen' => 'encrypted:array',
            'note' => 'encrypted',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'released_at' => 'datetime',
            'paid_at' => 'datetime',
            'calculated_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(PaySchedule::class, 'pay_schedule_id');
    }

    public function payslips(): HasMany
    {
        return $this->hasMany(Payslip::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(PayrollEntry::class);
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(PayrollAdjustment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** Approved, whether or not the money has gone out. */
    public function isFinal(): bool
    {
        return in_array($this->status, [self::APPROVED, self::PAID], true);
    }
}

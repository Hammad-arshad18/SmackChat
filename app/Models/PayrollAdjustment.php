<?php

namespace App\Models;

use App\Casts\EncryptedInteger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A smaller deduction than the rules make, for one person in one payroll: asked for, and decided on once.
 * Nothing else about it is ever changed.
 */
class PayrollAdjustment extends Model
{
    public const WAITING = 'waiting';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    /** Taken back by whoever asked, or its payroll was cancelled. */
    public const WITHDRAWN = 'withdrawn';

    protected $fillable = ['payroll_id', 'user_id', 'line', 'label', 'currency', 'was', 'amount', 'removes', 'reason', 'status', 'created_by', 'decided_by', 'decided_at', 'note'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'label' => 'encrypted',
            'was' => EncryptedInteger::class,
            'amount' => EncryptedInteger::class,
            'removes' => 'boolean',
            'reason' => 'encrypted',
            'created_by' => 'integer',
            'decided_by' => 'integer',
            'decided_at' => 'datetime',
            'note' => 'encrypted',
        ];
    }

    public function payroll(): BelongsTo
    {
        return $this->belongsTo(Payroll::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}

<?php

namespace App\Models;

use App\Casts\EncryptedInteger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Money given ahead of pay and taken back from later payslips. */
class PayLoan extends Model
{
    public const KINDS = ['advance', 'loan'];

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'workspace_id', 'user_id', 'kind', 'status', 'currency', 'amount', 'installments', 'starts_on', 'with_payroll',
        'reason', 'note', 'created_by', 'decided_by', 'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'amount' => EncryptedInteger::class,
            'installments' => 'integer',
            'starts_on' => 'date',
            'with_payroll' => 'boolean',
            'reason' => 'encrypted',
            'note' => 'encrypted',
            'decided_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PayLoanPayment::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @param  'out'|'back'  $direction */
    public function sum(string $direction): int
    {
        return (int) $this->payments->where('direction', $direction)->sum('amount');
    }

    /** Handed over and not returned yet. What is planned in an open payroll counts as done, so nothing is taken twice. */
    public function balance(): int
    {
        return $this->status === self::APPROVED ? max(0, $this->sum('out') - $this->sum('back')) : 0;
    }

    /** What one payslip takes back. The last one takes what rounding left. */
    public function installment(): int
    {
        return min($this->balance(), intdiv($this->amount + $this->installments - 1, $this->installments));
    }
}

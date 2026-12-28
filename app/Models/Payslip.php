<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What one person gets from one payroll. Never worked out again once the payroll is approved. */
class Payslip extends Model
{
    public const INCLUDED = 'included';

    /** Approved with the others, but not paid out yet. */
    public const HELD = 'held';

    /** Not in this payroll. */
    public const LEFT_OUT = 'left_out';

    protected $fillable = ['payroll_id', 'workspace_id', 'user_id', 'name', 'status', 'currency', 'figures', 'account', 'paid_on', 'paid_reference', 'seen_at'];

    protected $hidden = ['account'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'figures' => 'encrypted:array',
            'account' => 'encrypted:array',
            'paid_on' => 'date',
            'paid_reference' => 'encrypted',
            'seen_at' => 'datetime',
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

    public function total(string $key): int
    {
        return (int) ($this->figures['totals'][$key] ?? 0);
    }

    /** Whether the person it is for may open it. */
    public function isOut(): bool
    {
        return $this->status === self::INCLUDED && $this->payroll->isFinal() && $this->payroll->released_at !== null;
    }
}

<?php

namespace App\Models;

use App\Casts\EncryptedInteger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What someone earns from a date on. The newest one that has started is the one that applies. */
class PayTerm extends Model
{
    public const BASES = ['monthly', 'daily', 'hourly'];

    protected $fillable = [
        'workspace_id', 'user_id', 'pay_schedule_id', 'effective_from', 'currency', 'basis', 'amount', 'items',
        'earns_overtime', 'follows_attendance', 'note', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'effective_from' => 'date',
            'amount' => EncryptedInteger::class,
            // By pay item id: { amount } or { percent } of their own, or { off: true }.
            'items' => 'encrypted:array',
            'earns_overtime' => 'boolean',
            'follows_attendance' => 'boolean',
            'note' => 'encrypted',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(PaySchedule::class, 'pay_schedule_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'pay_schedule_id' => $this->pay_schedule_id,
            'effective_from' => $this->effective_from->toDateString(),
            'currency' => $this->currency,
            'basis' => $this->basis,
            'amount' => $this->amount,
            'items' => (object) ($this->items ?? []),
            'earns_overtime' => $this->earns_overtime,
            'follows_attendance' => $this->follows_attendance,
            'note' => $this->note,
            'created_by' => $this->creator?->name,
        ];
    }
}

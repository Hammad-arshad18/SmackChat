<?php

namespace App\Models;

use App\Casts\EncryptedInteger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A smaller deduction than the rules make, as it was agreed on for one person in one payroll. Added, never changed. */
class PayrollAdjustment extends Model
{
    protected $fillable = ['payroll_id', 'user_id', 'line', 'label', 'currency', 'was', 'amount', 'reason', 'created_by'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'label' => 'encrypted',
            'was' => EncryptedInteger::class,
            'amount' => EncryptedInteger::class,
            'reason' => 'encrypted',
            'created_by' => 'integer',
        ];
    }

    public function payroll(): BelongsTo
    {
        return $this->belongsTo(Payroll::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

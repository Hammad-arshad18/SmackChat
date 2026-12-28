<?php

namespace App\Models;

use App\Casts\EncryptedInteger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Part of a loan handed over or returned, with a payslip or outside of payroll. */
class PayLoanPayment extends Model
{
    protected $fillable = ['pay_loan_id', 'payslip_id', 'direction', 'amount', 'happened_on', 'created_by'];

    protected function casts(): array
    {
        return [
            'amount' => EncryptedInteger::class,
            'happened_on' => 'date',
        ];
    }

    public function loan(): BelongsTo
    {
        return $this->belongsTo(PayLoan::class, 'pay_loan_id');
    }

    public function payslip(): BelongsTo
    {
        return $this->belongsTo(Payslip::class);
    }
}

<?php

namespace App\Models;

use App\Casts\EncryptedInteger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Added to one payroll for one person by hand. */
class PayrollEntry extends Model
{
    protected $fillable = ['payroll_id', 'user_id', 'pay_item_id', 'kind', 'label', 'amount', 'quantity', 'taxable', 'note', 'happened_on', 'corrects_payslip_id', 'created_by'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'pay_item_id' => 'integer',
            'label' => 'encrypted',
            'amount' => EncryptedInteger::class,
            'quantity' => 'float',
            'taxable' => 'boolean',
            'note' => 'encrypted',
            'happened_on' => 'date',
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

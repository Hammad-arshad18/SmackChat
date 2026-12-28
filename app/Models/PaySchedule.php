<?php

namespace App\Models;

use App\Support\PayPeriods;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** When a group of people is paid. */
class PaySchedule extends Model
{
    protected $fillable = ['workspace_id', 'name', 'frequency', 'start_day', 'anchor', 'pay_after_days', 'active'];

    protected function casts(): array
    {
        return [
            'start_day' => 'integer',
            'anchor' => 'date',
            'pay_after_days' => 'integer',
            'active' => 'boolean',
        ];
    }

    public function terms(): HasMany
    {
        return $this->hasMany(PayTerm::class);
    }

    public function payrolls(): HasMany
    {
        return $this->hasMany(Payroll::class);
    }

    public function periods(): PayPeriods
    {
        return new PayPeriods($this->frequency, $this->start_day, $this->anchor?->toDateString());
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'frequency' => $this->frequency,
            'start_day' => $this->start_day,
            'anchor' => $this->anchor?->toDateString(),
            'pay_after_days' => $this->pay_after_days,
            'active' => $this->active,
        ];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** How and where someone is paid. Only whoever prepares payroll changes it, never the person. */
class PayAccount extends Model
{
    public const METHODS = ['bank', 'cash', 'cheque'];

    public const DETAILS = ['account_name', 'account_number', 'bank', 'branch', 'swift'];

    protected $fillable = ['workspace_id', 'user_id', 'method', 'details', 'left_on', 'updated_by', 'changed_at'];

    protected $hidden = ['details'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'details' => 'encrypted:array',
            'left_on' => 'date',
            'changed_at' => 'datetime',
        ];
    }

    public function ready(): bool
    {
        return $this->method !== 'bank' || filled($this->details['account_number'] ?? null);
    }

    /** @return array<string, mixed> kept with a payslip when it is submitted, so a later change does not reach it */
    public function snapshot(): array
    {
        return ['method' => $this->method, ...collect(self::DETAILS)->mapWithKeys(fn (string $key) => [$key => $this->details[$key] ?? null])->all()];
    }

    /** The last four characters, enough to recognise an account by. */
    public static function masked(?string $number): ?string
    {
        return filled($number) ? '••••'.mb_substr($number, -4) : null;
    }
}

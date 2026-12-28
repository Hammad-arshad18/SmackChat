<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Something added to or taken off pay by a rule: an allowance, a tax, a contribution of the employer. */
class PayItem extends Model
{
    public const EARNING = 'earning';

    public const DEDUCTION = 'deduction';

    /** On top of what the person gets: it costs the company and is not in their net pay. */
    public const EMPLOYER = 'employer';

    public const KINDS = [self::EARNING, self::DEDUCTION, self::EMPLOYER];

    /** `fixed` an amount a month, `percent` of something, `rate` for each hour, day or unit, `bands` like a tax. */
    public const METHODS = ['fixed', 'percent', 'rate', 'bands'];

    protected $fillable = ['workspace_id', 'name', 'kind', 'method', 'config', 'everyone', 'starts_on', 'ends_on', 'code', 'position', 'active'];

    protected function casts(): array
    {
        return [
            'config' => 'array',
            'everyone' => 'boolean',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'position' => 'integer',
            'active' => 'boolean',
        ];
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'kind' => $this->kind,
            'method' => $this->method,
            'config' => $this->config,
            'everyone' => $this->everyone,
            'starts_on' => $this->starts_on?->toDateString(),
            'ends_on' => $this->ends_on?->toDateString(),
            'code' => $this->code,
            'position' => $this->position,
            'active' => $this->active,
        ];
    }
}

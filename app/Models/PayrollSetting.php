<?php

namespace App\Models;

use App\Support\PayrollRules;
use Illuminate\Database\Eloquent\Model;

/** Whether a company runs payroll here, its main currency, and its own rules. */
class PayrollSetting extends Model
{
    protected $fillable = ['workspace_id', 'enabled', 'currency', 'rules'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'rules' => 'array',
        ];
    }

    /** What a company has before anyone saved anything: off. */
    public static function for(Workspace $workspace): self
    {
        return self::query()->where('workspace_id', $workspace->id)->first() ?? new self([
            'workspace_id' => $workspace->id,
            'enabled' => false,
            'currency' => 'USD',
            'rules' => [],
        ]);
    }

    /** @return array<string, mixed> every rule, with the usual answer where the company gave none */
    public function allRules(): array
    {
        return PayrollRules::complete($this->rules ?? []);
    }
}

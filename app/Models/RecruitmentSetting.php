<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Whether a company hires through SmackChat, how long it keeps people it did not hire, and whether it emails them. */
class RecruitmentSetting extends Model
{
    public const KEEP_MONTHS = 12;

    protected $fillable = ['workspace_id', 'enabled', 'keep_months', 'email_candidates', 'currency'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'keep_months' => 'integer', 'email_candidates' => 'boolean'];
    }

    /** What a company has before anyone saved anything: off, in the currency of its payroll. */
    public static function for(Workspace $workspace): self
    {
        return self::query()->where('workspace_id', $workspace->id)->first() ?? new self([
            'workspace_id' => $workspace->id,
            'enabled' => false,
            'keep_months' => self::KEEP_MONTHS,
            'email_candidates' => true,
            'currency' => PayrollSetting::for($workspace)->currency,
        ]);
    }
}

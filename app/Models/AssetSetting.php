<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Whether a company keeps its assets here, and the currency it usually buys in. */
class AssetSetting extends Model
{
    protected $fillable = ['workspace_id', 'enabled', 'currency'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }

    /** What a company has before anyone saved anything: off, in the currency of its payroll. */
    public static function for(Workspace $workspace): self
    {
        return self::query()->where('workspace_id', $workspace->id)->first() ?? new self([
            'workspace_id' => $workspace->id,
            'enabled' => false,
            'currency' => PayrollSetting::for($workspace)->currency,
        ]);
    }
}

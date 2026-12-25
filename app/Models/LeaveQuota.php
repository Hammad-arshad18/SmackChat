<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Days a year for one leave type from a year on: everyone's (scope_key 0) or one person's. */
class LeaveQuota extends Model
{
    public const DAYS = 'days';

    public const UNLIMITED = 'unlimited';

    /** One person is back on what everyone gets. */
    public const DEFAULT = 'default';

    protected $fillable = ['leave_type_id', 'user_id', 'scope_key', 'from_year', 'mode', 'units', 'carry_units'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'scope_key' => 'integer',
            'from_year' => 'integer',
            'units' => 'integer',
            'carry_units' => 'integer',
        ];
    }
}

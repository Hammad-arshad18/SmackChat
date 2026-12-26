<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceTerminal extends Model
{
    protected $fillable = [
        'workspace_id',
        'office_id',
        'serial',
        'name',
        'area',
        'area_id',
        'last_activity_at',
    ];

    /** The connector reports every five minutes, so this leaves room for one report that got lost. */
    public const QUIET_MINUTES = 15;

    protected function casts(): array
    {
        return [
            'area_id' => 'integer',
            'last_activity_at' => 'datetime',
        ];
    }
}

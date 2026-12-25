<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A punch exactly as the machine recorded it. Saved once and never changed. */
class AttendancePunch extends Model
{
    protected $fillable = [
        'workspace_id',
        'biotime_server_id',
        'office_id',
        'attendance_terminal_id',
        'attendance_identity_id',
        'external_id',
        'punched_at',
        'work_date',
        'state',
    ];

    protected function casts(): array
    {
        return [
            'punched_at' => 'datetime',
            'work_date' => 'date',
        ];
    }
}

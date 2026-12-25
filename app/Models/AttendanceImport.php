<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One run of the connector's history import, with BioTime's count beside ours for each month. */
class AttendanceImport extends Model
{
    protected $fillable = [
        'attendance_connector_id',
        'office_id',
        'external_id',
        'until',
        'done',
        'months',
    ];

    protected function casts(): array
    {
        return [
            'until' => 'date',
            'done' => 'boolean',
            'months' => 'array',
        ];
    }
}

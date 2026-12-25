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
    ];
}

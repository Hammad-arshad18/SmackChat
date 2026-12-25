<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceEvent extends Model
{
    protected $fillable = [
        'attendance_day_id',
        'type',
        'happened_at',
        'client_id',
        'source',
        'superseded',
    ];

    protected function casts(): array
    {
        return [
            'happened_at' => 'datetime',
            'superseded' => 'boolean',
        ];
    }

    public function day(): BelongsTo
    {
        return $this->belongsTo(AttendanceDay::class, 'attendance_day_id');
    }
}

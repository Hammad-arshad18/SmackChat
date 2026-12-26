<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A BioTime employee, matched to a person here or not yet. */
class AttendanceIdentity extends Model
{
    protected $fillable = [
        'workspace_id',
        'biotime_server_id',
        'user_id',
        'code',
        'name',
        'department',
        'former_user_id',
        'areas',
        'blocked_areas',
        'blocked_at',
        'use_warned_at',
    ];

    protected function casts(): array
    {
        return [
            // BioTime area ids. Being in a machine's area is being on that machine.
            'areas' => 'array',
            'blocked_areas' => 'array',
            'blocked_at' => 'datetime',
            'use_warned_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function punches(): HasMany
    {
        return $this->hasMany(AttendancePunch::class);
    }
}

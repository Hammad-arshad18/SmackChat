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
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function punches(): HasMany
    {
        return $this->hasMany(AttendancePunch::class);
    }
}

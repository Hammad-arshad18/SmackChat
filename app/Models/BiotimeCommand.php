<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One change to make in BioTime. `BiotimeCommands` is the only class that writes these. */
class BiotimeCommand extends Model
{
    public const BLOCK = 'block';

    public const RESTORE = 'restore';

    public const CREATE = 'create';

    public const AREAS = 'areas';

    public const WAITING = 'waiting';

    public const SENT = 'sent';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    public const OPEN = [self::WAITING, self::SENT];

    protected $fillable = [
        'workspace_id', 'biotime_server_id', 'attendance_identity_id', 'user_id', 'requested_by', 'attendance_connector_id',
        'type', 'code', 'name', 'payload', 'status', 'error', 'attempts', 'lease_until', 'warned_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'lease_until' => 'datetime',
            'warned_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', self::OPEN);
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function identity(): BelongsTo
    {
        return $this->belongsTo(AttendanceIdentity::class, 'attendance_identity_id');
    }

    /** @return array<string, mixed> what the people who set up attendance see */
    public function summary(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'code' => $this->code,
            'name' => $this->name,
            'status' => $this->status,
            'error' => $this->error,
            'created_at' => $this->created_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
        ];
    }
}

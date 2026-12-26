<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** One office token, and the PC that uses it. */
class AttendanceConnector extends Model
{
    /** Silent for longer than this and the owner is told. It calls every minute. */
    public const SILENT_MINUTES = 10;

    protected $fillable = [
        'workspace_id',
        'office_id',
        'biotime_server_id',
        'created_by',
        'jti',
        'hint',
        'installation_id',
        'computer_name',
        'version',
        'last_seen_at',
        'synced_at',
        'changes_allowed',
        'biotime_ok',
        'paused',
        'last_error',
        'warned_at',
        'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            // The last report with nothing wrong: until then, the machine's punches are all here.
            'synced_at' => 'datetime',
            // Set by someone at the office, in the connector's own window.
            'changes_allowed' => 'boolean',
            'biotime_ok' => 'boolean',
            'paused' => 'boolean',
            'warned_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(BiotimeServer::class, 'biotime_server_id');
    }

    public function imports(): HasMany
    {
        return $this->hasMany(AttendanceImport::class);
    }

    public function import(): HasOne
    {
        return $this->hasOne(AttendanceImport::class)->latestOfMany();
    }

    public function status(): string
    {
        return match (true) {
            $this->last_seen_at === null => 'waiting',
            $this->last_seen_at->lt(now()->subMinutes(self::SILENT_MINUTES)) => 'silent',
            $this->paused => 'paused',
            ! $this->biotime_ok || filled($this->last_error) => 'problem',
            default => 'working',
        };
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Office extends Model
{
    public const APP = 'app';

    public const MACHINE = 'machine';

    public const BOTH = 'both';

    public const TYPES = [self::APP, self::MACHINE, self::BOTH];

    protected $fillable = [
        'workspace_id',
        'name',
        'attendance_type',
        'machine_since',
    ];

    protected function casts(): array
    {
        return [
            'machine_since' => 'date',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function connectors(): HasMany
    {
        return $this->hasMany(AttendanceConnector::class);
    }

    /** The token in use. Making a new one cancels the one before. */
    public function connector(): HasOne
    {
        return $this->hasOne(AttendanceConnector::class)->whereNull('revoked_at')->latestOfMany();
    }

    public function terminals(): HasMany
    {
        return $this->hasMany(AttendanceTerminal::class);
    }

    /** People here punch at the machine and never in the app, so the app has no reason to ask where they are. */
    public function machineOnly(): bool
    {
        return $this->attendance_type === self::MACHINE;
    }

    /** Whether the machine's punches make the day on this date. */
    public function usesMachineOn(string $date): bool
    {
        return $this->attendance_type !== self::APP
            && $this->machine_since !== null
            && $date >= $this->machine_since->toDateString();
    }
}

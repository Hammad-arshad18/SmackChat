<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Workspace extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'logo_path',
        'logo_disk',
        'owner_id',
        'timezone',
        'ably_key',
        'work_start',
        'work_end',
        'break_allowance_minutes',
        'work_days',
        'location_restricted',
        'location_mode',
        'location_guards_login',
        'location_latitude',
        'location_longitude',
        'location_radius_m',
        'location_allowed_ips',
        'leave_approver_id',
        'plan',
        'plan_seats',
        'plan_activated_at',
    ];

    protected $hidden = [
        'ably_key',
    ];

    protected function casts(): array
    {
        return [
            'work_days' => 'array',
            'ably_key' => 'encrypted',
            'break_allowance_minutes' => 'integer',
            'location_restricted' => 'boolean',
            'location_guards_login' => 'boolean',
            'location_latitude' => 'float',
            'location_longitude' => 'float',
            'location_radius_m' => 'integer',
            'location_allowed_ips' => 'array',
            'plan_activated_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'workspace_members')
            ->withPivot('role', 'office_id')
            ->withTimestamps();
    }

    public function channels(): HasMany
    {
        return $this->hasMany(Channel::class);
    }

    public function holidays(): HasMany
    {
        return $this->hasMany(Holiday::class);
    }

    public function leaveTypes(): HasMany
    {
        return $this->hasMany(LeaveType::class);
    }

    public function offices(): HasMany
    {
        return $this->hasMany(Office::class);
    }

    /** The office someone belongs to. A person nobody has placed is in the first one. */
    public function officeOf(User $user): ?Office
    {
        $officeId = WorkspaceMember::query()
            ->where('workspace_id', $this->id)
            ->where('user_id', $user->id)
            ->value('office_id');

        return $officeId
            ? $this->offices()->find($officeId)
            : $this->firstOffice();
    }

    public function firstOffice(): ?Office
    {
        return $this->offices()->orderBy('id')->first();
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }

    public function retainsForever(): bool
    {
        return $this->plan === 'archive';
    }

    public function ablyKey(): ?string
    {
        $key = $this->ably_key;

        return is_string($key) && trim($key) !== '' ? trim($key) : null;
    }

    public function usesOwnAblyKey(): bool
    {
        return $this->ablyKey() !== null;
    }

    public function maskedAblyKey(): ?string
    {
        $key = $this->ablyKey();

        if (! $key) {
            return null;
        }

        $secret = str_contains($key, ':') ? substr($key, strrpos($key, ':') + 1) : $key;

        return '••••'.substr($secret, -4);
    }

    public function callLimit(): int
    {
        return $this->plan === 'archive'
            ? max(2, (int) config('smackchat.call_group_limit', 8))
            : 2;
    }

    public function logoUrl(): ?string
    {
        if (! $this->logo_path) {
            return null;
        }

        $version = $this->updated_at?->getTimestamp() ?? $this->id;

        return '/api/workspaces/'.$this->slug.'/logo?v='.$version;
    }

    public function clockLabel(string $value): string
    {
        return substr((string) $value, 0, 5);
    }

    public function windowMinutes(): int
    {
        return max(0, $this->clockMinutes($this->work_end) - $this->clockMinutes($this->work_start));
    }

    public function standardDayMinutes(): int
    {
        $fallback = (int) config('smackchat.standard_day_minutes', 480);
        $window = $this->windowMinutes();

        if ($window <= 0) {
            return $fallback;
        }

        return max(0, $window - max(0, (int) ($this->break_allowance_minutes ?? 0)));
    }

    /**
     * What a day asks for when the breaks came from an attendance machine. It often records only the way
     * in and the way out, so just the break it did record is taken off: an unrecorded one is still inside
     * the hours worked, and taking it off here as well would turn it into overtime.
     */
    public function machineDayMinutes(int $recordedBreak): int
    {
        $allowance = max(0, (int) ($this->break_allowance_minutes ?? 0));

        return $this->windowMinutes() <= 0
            ? $this->standardDayMinutes()
            : max(0, $this->windowMinutes() - min($allowance, max(0, $recordedBreak)));
    }

    private function clockMinutes(?string $value): int
    {
        $clock = $this->clockLabel((string) ($value ?: '00:00'));
        [$hour, $minute] = array_map('intval', explode(':', $clock.':0'));

        return ($hour * 60) + $minute;
    }
}

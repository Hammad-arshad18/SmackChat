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
            'paper_details' => 'array',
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
            ->withPivot('role', 'office_id', 'access_revoked_at')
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

    public function specialHours(): HasMany
    {
        return $this->hasMany(SpecialHours::class)->orderBy('starts_on');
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

    /**
     * The office hours of a date: the special ones that apply then, or the normal ones. Whatever is about
     * one day has to ask with its date. Without one, these are the normal hours.
     *
     * @return array{name: ?string, work_start: string, work_end: string, break_allowance_minutes: int}
     */
    public function hoursOn(?string $date = null): array
    {
        $this->loadMissing('specialHours');
        $hours = $date === null ? null : $this->specialHours->first(fn (SpecialHours $hours) => $hours->covers($date));

        return [
            'name' => $hours?->name,
            'work_start' => (string) ($hours ?? $this)->work_start,
            'work_end' => (string) ($hours ?? $this)->work_end,
            'break_allowance_minutes' => max(0, (int) ($hours ?? $this)->break_allowance_minutes),
        ];
    }

    /** "09:00–17:00" */
    public function hoursLabel(?string $date = null): string
    {
        $hours = $this->hoursOn($date);

        return $this->clockLabel($hours['work_start']).'–'.$this->clockLabel($hours['work_end']);
    }

    public function windowMinutes(?string $date = null): int
    {
        $hours = $this->hoursOn($date);

        return max(0, $this->clockMinutes($hours['work_end']) - $this->clockMinutes($hours['work_start']));
    }

    public function standardDayMinutes(?string $date = null): int
    {
        $fallback = (int) config('smackchat.standard_day_minutes', 480);
        $window = $this->windowMinutes($date);

        if ($window <= 0) {
            return $fallback;
        }

        return max(0, $window - $this->hoursOn($date)['break_allowance_minutes']);
    }

    /**
     * What a day asks for when the breaks came from an attendance machine. It often records only the way
     * in and the way out, so just the break it did record is taken off: an unrecorded one is still inside
     * the hours worked, and taking it off here as well would turn it into overtime.
     */
    public function machineDayMinutes(int $recordedBreak, ?string $date = null): int
    {
        $window = $this->windowMinutes($date);

        return $window <= 0
            ? $this->standardDayMinutes($date)
            : max(0, $window - min($this->hoursOn($date)['break_allowance_minutes'], max(0, $recordedBreak)));
    }

    private function clockMinutes(?string $value): int
    {
        $clock = $this->clockLabel((string) ($value ?: '00:00'));
        [$hour, $minute] = array_map('intval', explode(':', $clock.':0'));

        return ($hour * 60) + $minute;
    }

    /** @return array{address: ?string, phone: ?string, email: ?string, website: ?string, registration: ?string} for the head of its papers */
    public function paperDetails(): array
    {
        return array_merge(array_fill_keys(['address', 'phone', 'email', 'website', 'registration'], null), $this->paper_details ?? []);
    }
}

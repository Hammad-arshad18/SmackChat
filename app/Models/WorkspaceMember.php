<?php

namespace App\Models;

use App\Support\Permissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkspaceMember extends Model
{
    public const OWNER = 'owner';

    public const ADMIN = 'admin';

    public const MEMBER = 'member';

    protected $fillable = [
        'workspace_id',
        'user_id',
        'role',
        'office_id',
        'permissions',
        'leave_approver_id',
        'access_revoked_at',
        'feed_seen_post_id',
    ];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'access_revoked_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    /** Members the workspace opens for. The others are still members, with their access revoked. */
    public function scopeWithAccess(Builder $query): void
    {
        $query->whereNull('access_revoked_at');
    }

    public function managesOffice(): bool
    {
        return in_array($this->role, [self::OWNER, self::ADMIN], true);
    }

    /** The owner may do all of it, an admin most of it. Beyond that, what the owner gave them. */
    public function allows(string $permission): bool
    {
        return in_array($permission, $this->effectivePermissions(), true);
    }

    /** @return array<int, string> */
    public function effectivePermissions(): array
    {
        return match ($this->role) {
            self::OWNER => Permissions::ALL,
            self::ADMIN => Permissions::normalize([...array_diff(Permissions::ALL, Permissions::OWNER_GIVES), ...$this->grantedPermissions()]),
            default => $this->grantedPermissions(),
        };
    }

    /**
     * Only what was given to this person by name.
     *
     * @return array<int, string>
     */
    public function grantedPermissions(): array
    {
        return array_values(array_intersect(Permissions::normalize($this->permissions), Permissions::givenTo($this->role)));
    }
}

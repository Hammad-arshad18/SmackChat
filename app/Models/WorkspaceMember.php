<?php

namespace App\Models;

use App\Support\Permissions;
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
    ];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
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

    public function managesOffice(): bool
    {
        return in_array($this->role, [self::OWNER, self::ADMIN], true);
    }

    /** Owners and admins may do all of it. A member may do what the owner gave them. */
    public function allows(string $permission): bool
    {
        return in_array($permission, $this->effectivePermissions(), true);
    }

    /** @return array<int, string> */
    public function effectivePermissions(): array
    {
        return $this->managesOffice() ? Permissions::ALL : $this->grantedPermissions();
    }

    /**
     * Only what was given to this person by name.
     *
     * @return array<int, string>
     */
    public function grantedPermissions(): array
    {
        return Permissions::normalize($this->permissions);
    }
}

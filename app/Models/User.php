<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** The version of the app that everyone is welcomed to once. The same number as in resources/js/lib/welcome.js. */
    public const WELCOME = 2;

    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $attributes = [
        'read_receipts' => true,
        'welcome_seen' => 0,
    ];

    protected $fillable = [
        'name',
        'email',
        'password',
        'timezone',
        'title',
        'avatar_color',
        'avatar_path',
        'avatar_disk',
        'status_text',
        'status_emoji',
        'read_receipts',
        'menu',
        'welcome_seen',
        'last_seen_at',
        'current_workspace_id',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'read_receipts' => 'boolean',
            'menu' => 'array',
            'welcome_seen' => 'integer',
            'last_seen_at' => 'datetime',
        ];
    }

    /** The ones that open for this person. */
    public function workspaces(): BelongsToMany
    {
        return $this->allWorkspaces()->wherePivotNull('access_revoked_at');
    }

    /** Also those where their access was revoked: they are still a member there. */
    public function allWorkspaces(): BelongsToMany
    {
        return $this->belongsToMany(Workspace::class, 'workspace_members')
            ->withPivot('role', 'access_revoked_at')
            ->withTimestamps();
    }

    public function currentWorkspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class, 'current_workspace_id');
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subMinutes(3)->subSeconds(30));
    }

    public function avatarUrl(): ?string
    {
        if (! $this->avatar_path) {
            return null;
        }

        // Changes with the photo and with nothing else, so a browser keeps its copy.
        return '/api/avatars/'.$this->id.'?v='.substr(sha1($this->avatar_path), 0, 12);
    }

    public static function colorFor(string $email): string
    {
        $palette = ['#e23d2b', '#0f6e62', '#1d4e89', '#b86e00', '#6d4c9a', '#0e7490', '#9a3412'];

        return $palette[abs(crc32(strtolower($email))) % count($palette)];
    }
}

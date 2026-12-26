<?php

namespace App\Services\Assistant;

use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;

/** Whose question it is. Everything the assistant reads or suggests is limited to what this person may do. */
final readonly class Asker
{
    public function __construct(
        public User $user,
        public Workspace $workspace,
        public WorkspaceMember $membership,
        public ?string $ip,
    ) {}
}

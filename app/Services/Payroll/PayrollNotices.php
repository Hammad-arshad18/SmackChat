<?php

namespace App\Services\Payroll;

use App\Models\User;
use App\Models\Workspace;
use App\Services\AblyPublisher;
use App\Services\Notices;
use App\Support\PushPayloads;

/** Tells people that something about their pay, or waiting for them, changed. Never what it says. */
class PayrollNotices
{
    public function __construct(private AblyPublisher $ably, private Notices $notices) {}

    /** Open tabs look again. Every member hears this, so it carries nothing. */
    public function changed(Workspace $workspace): void
    {
        $this->ably->announce($workspace->id, 'payroll.changed');
    }

    /** @param  iterable<int>  $people */
    public function tell(Workspace $workspace, iterable $people, string $what, string $tag, ?User $by = null): void
    {
        $this->notices->send($workspace, $people, PushPayloads::payroll($workspace, $what, $tag, $by), $by?->id);
    }

    public function settled(Workspace $workspace, string $tag): void
    {
        $this->notices->settled($workspace, PushPayloads::payrollTag($tag));
    }

    /** @return list<int> everyone in the workspace who may do this */
    public function holders(Workspace $workspace, string $permission): array
    {
        return $this->notices->holders($workspace, $permission);
    }
}

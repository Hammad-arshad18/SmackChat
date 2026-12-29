<?php

namespace App\Services\Hr;

use App\Models\Workspace;
use App\Services\AblyPublisher;
use App\Services\Notices;
use App\Support\PushPayloads;

/** Tells open tabs that something of HR changed, and people that something is up to them. */
class HrNotices
{
    public function __construct(private AblyPublisher $ably, private Notices $notices) {}

    /** Every member hears this, so it carries nothing. */
    public function changed(Workspace $workspace): void
    {
        $this->ably->announce($workspace->id, 'hr.changed');
    }

    /** @param  iterable<int|null>  $people */
    public function tell(Workspace $workspace, string $what, iterable $people, string $tag, ?string $name = null, ?int $except = null, ?string $person = null): void
    {
        $this->notices->send($workspace, $people, PushPayloads::hr($workspace, $what, $tag, $name, $person), $except);
    }

    public function settled(Workspace $workspace, string $tag): void
    {
        $this->notices->settled($workspace, PushPayloads::hrTag($tag));
    }

    /** @return list<int> */
    public function holders(Workspace $workspace, string ...$permissions): array
    {
        return $this->notices->holders($workspace, ...$permissions);
    }
}

<?php

namespace App\Services\Supplies;

use App\Models\SupplyRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AblyPublisher;
use App\Services\Notices;
use App\Support\PushPayloads;

/** Tells open tabs that something about supplies changed, and people that a request is up to them. */
class SupplyNotices
{
    public function __construct(private AblyPublisher $ably, private Notices $notices) {}

    /** Every member hears this, so it carries nothing. */
    public function changed(Workspace $workspace): void
    {
        $this->ably->announce($workspace->id, 'supplies.changed');
    }

    /** @param  iterable<int|null>  $people */
    public function tell(Workspace $workspace, SupplyRequest $request, string $what, iterable $people, User $by): void
    {
        $this->notices->send($workspace, $people, PushPayloads::supplies($workspace, $request, $what, $by), $by->id);
    }

    public function settled(Workspace $workspace, SupplyRequest $request): void
    {
        $this->notices->settled($workspace, PushPayloads::supplyTag($request->id));
    }

    /** @return list<int> */
    public function holders(Workspace $workspace, string ...$permissions): array
    {
        return $this->notices->holders($workspace, ...$permissions);
    }
}

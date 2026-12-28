<?php

namespace App\Services\Assets;

use App\Models\User;
use App\Models\Workspace;
use App\Services\AblyPublisher;
use App\Services\Notices;
use App\Support\PushPayloads;

/** Tells open tabs that something about assets changed, and people that something is up to them. */
class AssetNotices
{
    public function __construct(private AblyPublisher $ably, private Notices $notices) {}

    /** Every member hears this, so it carries nothing. */
    public function changed(Workspace $workspace): void
    {
        $this->ably->announce($workspace->id, 'assets.changed');
    }

    /** @param  iterable<int>  $people */
    public function tell(Workspace $workspace, iterable $people, string $what, string $path, string $tag, string $name, ?User $by = null): void
    {
        $this->notices->send($workspace, $people, PushPayloads::asset($workspace, $what, $path, $tag, $name), $by?->id);
    }

    /** @return list<int> everyone in the workspace who may do this */
    public function holders(Workspace $workspace, string $permission): array
    {
        return $this->notices->holders($workspace, $permission);
    }
}

<?php

namespace App\Services\Recruitment;

use App\Models\Interview;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AblyPublisher;
use App\Services\Notices;
use App\Support\PushPayloads;

/** Tells open tabs that something about recruitment changed, and interviewers that an interview is theirs. */
class RecruitmentNotices
{
    public function __construct(private AblyPublisher $ably, private Notices $notices) {}

    /** Every member hears this, so it carries nothing. */
    public function changed(Workspace $workspace): void
    {
        $this->ably->announce($workspace->id, 'recruitment.changed');
    }

    /** @param  iterable<int|null>  $people */
    public function tell(Workspace $workspace, Interview $interview, string $what, iterable $people, User $by): void
    {
        $this->notices->send($workspace, $people, PushPayloads::recruitment($workspace, $what, $interview->id, $by->name), $by->id);
    }

    public function settled(Workspace $workspace, Interview $interview): void
    {
        $this->notices->settled($workspace, PushPayloads::recruitmentTag($interview->id));
    }
}

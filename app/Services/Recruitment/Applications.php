<?php

namespace App\Services\Recruitment;

use App\Models\Candidate;
use App\Models\Interview;
use App\Models\JobApplication;
use App\Models\JobOpening;
use App\Models\User;
use App\Models\Workspace;
use Closure;

/**
 * One candidate on the way through one opening: added, moved between the stages, rejected, and offered the
 * job. Every change is inside the company's lock, checks the stage again, and writes what happened.
 */
class Applications
{
    public function __construct(private Recruitment $recruitment, private RecruitmentNotices $notices) {}

    public function add(Workspace $workspace, JobOpening $opening, Candidate $candidate, User $by, ?string $source = null): JobApplication
    {
        return $this->recruitment->locked($workspace, function () use ($workspace, $opening, $candidate, $by, $source) {
            $opening = $opening->fresh() ?? abort(404);
            abort_unless($opening->takesCandidates(), 409, 'This opening is closed or filled. Open it again to add candidates.');
            abort_if(JobApplication::query()->where('job_opening_id', $opening->id)->where('candidate_id', $candidate->id)->exists(), 409, 'This candidate is considered for that opening already.');
            $application = JobApplication::query()->create([
                'workspace_id' => $workspace->id, 'job_opening_id' => $opening->id, 'candidate_id' => $candidate->id,
                'stage' => JobApplication::APPLIED, 'stage_changed_at' => now(), 'source' => $source ?? $candidate->source, 'added_by' => $by->id,
            ]);
            $this->wrote($application, 'added', $by, JobApplication::APPLIED);
            $this->recruitment->touched($candidate);
            $this->recruitment->done($workspace, 'recruitment.application_added', $by, $application);

            return $application;
        });
    }

    /** Between the stages someone is still considered in. Hired is reached by hiring only. */
    public function move(Workspace $workspace, JobApplication $application, User $by, string $stage): JobApplication
    {
        return $this->change($workspace, $application, $by, 'recruitment.application_moved', function (JobApplication $application) use ($by, $stage) {
            abort_unless($application->isActive(), 409, 'This application is not being considered any more. Look at it again.');
            abort_if($application->stage === $stage, 409, 'It is in that stage already. Look at it again.');
            $this->assertOpen($application);
            $this->to($application, $stage, $by);
        });
    }

    /** @param  string  $stage  rejected by the company, or withdrawn by the candidate */
    public function end(Workspace $workspace, JobApplication $application, User $by, string $stage, ?string $reason): JobApplication
    {
        return $this->change($workspace, $application, $by, 'recruitment.application_'.$stage, function (JobApplication $application) use ($by, $stage, $reason) {
            abort_unless($application->isActive(), 409, 'This application is not being considered any more. Look at it again.');
            $application->fill(['stage_before' => $application->stage, 'reason' => $reason]);
            $this->to($application, $stage, $by);
        });
    }

    /** Back to where it was before it was rejected or withdrawn. */
    public function restore(Workspace $workspace, JobApplication $application, User $by): JobApplication
    {
        return $this->change($workspace, $application, $by, 'recruitment.application_restored', function (JobApplication $application) use ($by) {
            abort_unless(in_array($application->stage, JobApplication::ENDED, true), 409, 'This application is being considered already. Look at it again.');
            abort_unless($application->opening->takesCandidates(), 409, 'Its opening is closed or filled. Open that again first.');
            $before = in_array($application->stage_before, JobApplication::ACTIVE, true) ? $application->stage_before : JobApplication::APPLIED;
            $application->fill(['stage_before' => null, 'reason' => null]);
            $this->to($application, $before, $by);
        });
    }

    public function note(Workspace $workspace, JobApplication $application, User $by, string $note): JobApplication
    {
        return $this->change($workspace, $application, $by, 'recruitment.application_noted', fn (JobApplication $application) => $this->wrote($application, 'note', $by, null, $note));
    }

    /**
     * What the company offers. An amount is only in `$offer` when whoever sends it may see amounts: without
     * the key, the one that is there stays.
     *
     * @param  array<string, mixed>  $offer
     */
    public function offer(Workspace $workspace, JobApplication $application, User $by, array $offer): JobApplication
    {
        return $this->change($workspace, $application, $by, 'recruitment.offer_set', function (JobApplication $application) use ($by, $offer) {
            abort_unless($application->isActive(), 409, 'This application is not being considered any more. Look at it again.');
            $this->assertOpen($application);
            $application->fill([...$offer, 'offer_status' => $application->offer_status ?? 'made']);
            // The link in an email that went out is for what that email said. Other terms need another email.
            if ($application->isDirty(['offer_title', 'offer_start_on', 'offer_amount', 'offer_currency', 'offer_basis'])) {
                $application->offer_token = null;
            }
            if ($application->stage !== JobApplication::OFFER) {
                $this->to($application, JobApplication::OFFER, $by);
            } else {
                $application->save();
                $this->wrote($application, 'offer', $by);
            }
        });
    }

    /** What the candidate said to it. */
    public function answer(Workspace $workspace, JobApplication $application, User $by, string $status): JobApplication
    {
        return $this->change($workspace, $application, $by, 'recruitment.offer_'.$status, function (JobApplication $application) use ($by, $status) {
            abort_unless($application->stage === JobApplication::OFFER, 409, 'There is no offer to answer. Look at it again.');
            // Noted by a recruiter, so the link in the email has nothing left to answer.
            $application->update(['offer_status' => $status, 'offer_token' => null, 'offer_answered_at' => null]);
            $this->wrote($application, 'offer_'.$status, $by);
        });
    }

    /** A row of the history. `$note` is encrypted and for recruiters only. */
    public function wrote(JobApplication $application, string $type, ?User $by, ?string $stage = null, ?string $note = null, ?string $actor = null): void
    {
        $application->events()->create(['type' => $type, 'stage' => $stage, 'note' => $note, 'user_id' => $by?->id, 'actor_name' => $by?->name ?? $actor]);
    }

    /** A closed opening is over: its candidates are rejected or left, not moved along. */
    public function assertOpen(JobApplication $application): void
    {
        abort_if($application->opening->status === JobOpening::CLOSED, 409, 'This opening is closed. Open it again to go on with its candidates.');
    }

    /** Inside the lock: the new stage, the time, and a row of the history. */
    public function to(JobApplication $application, string $stage, ?User $by): void
    {
        $application->fill(['stage' => $stage, 'stage_changed_at' => now(), ...($stage === JobApplication::OFFER ? [] : ['offer_token' => null])])->save();
        $this->wrote($application, 'stage', $by, $stage);
        if (! $application->isActive()) {
            $this->closeInterviews($application, $by);
        }
    }

    /**
     * Decided: nobody is asked about this candidate any more. An interview that is still to come is off, and
     * its panel is told; one that took place is over, whoever said something or not.
     */
    private function closeInterviews(JobApplication $application, ?User $by): void
    {
        $workspace = Workspace::query()->findOrFail($application->workspace_id);
        foreach ($application->interviews()->with('panelists')->where('status', Interview::SCHEDULED)->get() as $interview) {
            $coming = $interview->starts_at->isFuture();
            $interview->update(['status' => $coming ? Interview::CANCELLED : Interview::DONE]);
            $this->notices->settled($workspace, $interview);
            if ($coming && $by) {
                $this->notices->tell($workspace, $interview, 'cancelled', $interview->panelists->pluck('user_id'), $by);
            }
        }
    }

    /** @param  Closure(JobApplication): void  $step  checks it as it is now, and changes it */
    public function change(Workspace $workspace, JobApplication $application, ?User $by, string $action, Closure $step): JobApplication
    {
        return $this->recruitment->locked($workspace, function () use ($workspace, $application, $by, $action, $step) {
            $application = $application->fresh(['opening', 'candidate']) ?? abort(404);
            $step($application);
            $this->recruitment->touched($application->candidate);
            $this->recruitment->done($workspace, $action, $by, $application);

            return $application;
        });
    }
}

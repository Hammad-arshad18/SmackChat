<?php

namespace App\Services\Recruitment;

use App\Models\Interview;
use App\Models\InterviewPanelist;
use App\Models\JobApplication;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Validation\ValidationException;

/** The rounds of talking to a candidate: when, with whom, and what each interviewer thought. */
class Interviews
{
    public const PANEL_MOST = 8;

    public function __construct(private Recruitment $recruitment, private Applications $applications, private RecruitmentNotices $notices) {}

    /**
     * @param  array{starts_at: string, minutes: int, kind: string, place: ?string, note: ?string}  $details
     * @param  list<int>  $panel
     */
    public function schedule(Workspace $workspace, JobApplication $application, User $by, array $details, array $panel): Interview
    {
        $interview = null;
        $application = $this->applications->change($workspace, $application, $by, 'recruitment.interview_scheduled', function (JobApplication $application) use ($workspace, $by, $details, $panel, &$interview) {
            abort_unless($application->isActive(), 409, 'This application is not being considered any more. Look at it again.');
            $this->applications->assertOpen($application);
            $people = $this->panel($workspace, $application, $panel);
            $interview = Interview::query()->create([
                ...$details, 'workspace_id' => $workspace->id, 'job_application_id' => $application->id,
                'round' => (int) $application->interviews()->max('round') + 1, 'status' => Interview::SCHEDULED, 'created_by' => $by->id,
            ]);
            $interview->panelists()->createMany(array_map(fn (int $id) => ['user_id' => $id], $people));
            $this->applications->wrote($application, 'interview', $by);
            if (in_array($application->stage, [JobApplication::APPLIED, JobApplication::SHORTLISTED], true)) {
                $this->applications->to($application, JobApplication::INTERVIEW, $by);
            }
        });
        $this->notices->tell($workspace, $interview, 'asked', $panel, $by);

        return $interview;
    }

    /**
     * Another time, place or panel. Whoever gave feedback stays, whoever is new is asked.
     *
     * @param  array<string, mixed>  $details
     * @param  list<int>|null  $panel
     */
    public function change(Workspace $workspace, Interview $interview, User $by, array $details, ?array $panel): Interview
    {
        [$interview, $moved, $added] = $this->recruitment->locked($workspace, function () use ($workspace, $interview, $by, $details, $panel) {
            $interview = $interview->fresh(['application.candidate', 'panelists']) ?? abort(404);
            abort_unless($interview->status === Interview::SCHEDULED, 409, 'This interview is over or was cancelled. Look at it again.');
            $interview->fill($details);
            $moved = $interview->isDirty('starts_at');
            $interview->save();
            $added = [];
            if ($panel !== null) {
                $have = $interview->panelists->pluck('user_id')->all();
                // Whoever sits there stays, also someone who left since: only the new ones have to work here.
                $added = $this->panel($workspace, $interview->application, array_values(array_diff(array_map('intval', $panel), $have)), true);
                $interview->panelists()->whereNotIn('user_id', array_map('intval', $panel))->whereNull('given_at')->delete();
                $interview->panelists()->createMany(array_map(fn (int $id) => ['user_id' => $id], $added));
                $this->recruitment->finishIfAnswered($interview);
            }
            $this->recruitment->done($workspace, 'recruitment.interview_changed', $by, $interview);

            return [$interview->fresh('panelists'), $moved, $added];
        });
        $this->notices->tell($workspace, $interview, 'asked', $added, $by);
        if ($moved) {
            $this->notices->tell($workspace, $interview, 'moved', array_diff($interview->panelists->pluck('user_id')->all(), $added), $by);
        }

        return $interview;
    }

    public function cancel(Workspace $workspace, Interview $interview, User $by): Interview
    {
        $interview = $this->recruitment->locked($workspace, function () use ($workspace, $interview, $by) {
            $interview = $interview->fresh('panelists') ?? abort(404);
            abort_unless($interview->status === Interview::SCHEDULED, 409, 'This interview is over or was cancelled already. Look at it again.');
            $interview->update(['status' => Interview::CANCELLED]);
            $this->applications->wrote($interview->application, 'interview_off', $by);
            $this->recruitment->done($workspace, 'recruitment.interview_cancelled', $by, $interview);

            return $interview;
        });
        $this->notices->settled($workspace, $interview);
        $this->notices->tell($workspace, $interview, 'cancelled', $interview->panelists->pluck('user_id'), $by);

        return $interview;
    }

    /** What one interviewer thought. It can be put right until the application is decided. */
    public function feedback(Workspace $workspace, Interview $interview, User $by, int $rating, string $feedback): Interview
    {
        [$interview, $first] = $this->recruitment->locked($workspace, function () use ($workspace, $interview, $by, $rating, $feedback) {
            $interview = $interview->fresh('application') ?? abort(404);
            abort_if($interview->status === Interview::CANCELLED, 409, 'This interview was cancelled. Look at it again.');
            abort_unless($interview->application->isActive(), 409, 'This candidate was decided on already.');
            $seat = InterviewPanelist::query()->where('interview_id', $interview->id)->where('user_id', $by->id)->first();
            abort_unless($seat, 403, 'Only the interviewers give feedback on an interview.');
            $first = $seat->given_at === null;
            $seat->update(['rating' => $rating, 'feedback' => $feedback, 'given_at' => now()]);
            $this->recruitment->finishIfAnswered($interview);
            if ($first) {
                $this->applications->wrote($interview->application, 'feedback', $by);
            }
            $this->recruitment->done($workspace, 'recruitment.feedback_given', $by, $interview);

            return [$interview->refresh(), $first];
        });
        if ($interview->status === Interview::DONE) {
            $this->notices->settled($workspace, $interview);
        }
        if ($first) {
            $this->notices->tell($workspace, $interview, 'feedback', [$interview->created_by], $by);
        }

        return $interview;
    }

    /**
     * Colleagues who can open the workspace, and never the candidate: someone who applied does not interview themself.
     *
     * @param  list<int>  $panel
     * @param  bool  $none  whether nobody is fine: when a panel is changed and nobody is new
     * @return list<int>
     */
    private function panel(Workspace $workspace, JobApplication $application, array $panel, bool $none = false): array
    {
        $panel = array_values(array_unique(array_map('intval', $panel)));
        $here = User::query()->whereKey($panel)
            ->whereIn('id', WorkspaceMember::query()->where('workspace_id', $workspace->id)->withAccess()->select('user_id'))->get();
        if (($panel === [] && ! $none) || $here->count() !== count($panel) || $here->contains(fn (User $user) => $application->candidate->isAbout($user))) {
            throw ValidationException::withMessages(['panel' => 'Choose interviewers who work here and are not the candidate.']);
        }

        return $panel;
    }
}

<?php

namespace App\Services\Recruitment;

use App\Models\Candidate;
use App\Models\CandidateFile;
use App\Models\Interview;
use App\Models\InterviewPanelist;
use App\Models\JobApplication;
use App\Models\JobOpening;
use App\Models\RecruitmentSetting;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AuditLogger;
use App\Services\FileStore;
use App\Support\Permissions;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Openings and the pool of candidates, and who may see which of them. What happens to one application is in
 * `Applications`, the interviews in `Interviews`, and a hire in `Hiring`.
 */
class Recruitment
{
    public function __construct(private RecruitmentNotices $notices, private AuditLogger $audit, private FileStore $files) {}

    /**
     * One change to a company's recruitment at a time: two people must not hire for the last position, and
     * nobody moves an application that was rejected a moment ago.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function locked(Workspace $workspace, Closure $work): mixed
    {
        return DB::transaction(function () use ($workspace, $work) {
            Workspace::query()->whereKey($workspace->id)->lockForUpdate()->value('id');

            return $work();
        });
    }

    // ---- who may ---------------------------------------------------------------------------------

    public function sees(WorkspaceMember $member): bool
    {
        return $member->allows(Permissions::RECRUITMENT_VIEW);
    }

    /** A colleague who only interviews sees the candidates they talk to, and nothing else of them. */
    public function interviews(Workspace $workspace, User $viewer): Builder
    {
        return Interview::query()->where('interviews.workspace_id', $workspace->id)
            ->whereHas('panelists', fn (Builder $panel) => $panel->where('user_id', $viewer->id))
            ->whereHas('application.candidate', fn (Builder $candidate) => $candidate->notAbout($viewer));
    }

    public function interviewsCandidate(Workspace $workspace, User $viewer, Candidate $candidate): bool
    {
        return $this->interviews($workspace, $viewer)->where('status', '!=', Interview::CANCELLED)
            ->whereHas('application', fn (Builder $application) => $application->where('candidate_id', $candidate->id))->exists();
    }

    /**
     * For the menu. `mine` is whether they have interviews at all, `waiting` those that are over and still
     * need their feedback.
     *
     * @return array{enabled: bool, sees: bool, mine: int, waiting: int}
     */
    public function status(Workspace $workspace, WorkspaceMember $member, User $viewer): array
    {
        $settings = RecruitmentSetting::for($workspace);
        if (! $settings->enabled) {
            return ['enabled' => false, 'sees' => false, 'mine' => 0, 'waiting' => 0];
        }
        $mine = $this->interviews($workspace, $viewer)->where('status', '!=', Interview::CANCELLED);

        return [
            'enabled' => true,
            'sees' => $this->sees($member),
            'mine' => (clone $mine)->count(),
            'waiting' => (clone $mine)->where('status', Interview::SCHEDULED)->where('starts_at', '<=', now())
                ->whereHas('panelists', fn (Builder $panel) => $panel->where('user_id', $viewer->id)->whereNull('given_at'))->count(),
        ];
    }

    // ---- openings --------------------------------------------------------------------------------

    /** @param  array<string, mixed>  $details */
    public function open(Workspace $workspace, User $by, array $details): JobOpening
    {
        $opening = JobOpening::query()->create([
            ...$details,
            'workspace_id' => $workspace->id,
            'created_by' => $by->id,
            'creator_name' => $by->name,
            ...$this->dates($workspace, $details['status'] ?? JobOpening::DRAFT),
        ]);
        $this->done($workspace, 'recruitment.opening_added', $by, $opening);

        return $opening;
    }

    /** @param  array<string, mixed>  $details */
    public function editOpening(Workspace $workspace, JobOpening $opening, User $by, array $details): JobOpening
    {
        return $this->locked($workspace, function () use ($workspace, $opening, $by, $details) {
            $opening = $opening->fresh() ?? abort(404);
            $opening->fill($details);
            $hired = $opening->applications()->where('stage', JobApplication::HIRED)->count();
            if ($opening->positions < max(1, $hired)) {
                throw ValidationException::withMessages(['positions' => 'There are '.$hired.' people hired for this opening already.']);
            }
            // More positions than people: it is open again. As many as people: it is filled.
            if ($opening->status === JobOpening::FILLED && $hired < $opening->positions) {
                $opening->fill(['status' => JobOpening::OPEN, 'closed_on' => null]);
            } elseif ($opening->status === JobOpening::OPEN && $hired >= $opening->positions) {
                $opening->status = JobOpening::FILLED;
            }
            $opening->save();
            $this->done($workspace, 'recruitment.opening_changed', $by, $opening);

            return $opening;
        });
    }

    public function setStatus(Workspace $workspace, JobOpening $opening, User $by, string $status): JobOpening
    {
        return $this->locked($workspace, function () use ($workspace, $opening, $by, $status) {
            $opening = $opening->fresh() ?? abort(404);
            abort_if($opening->status === $status, 409, 'This opening is that already. Look at it again.');
            abort_if($opening->status === JobOpening::FILLED, 409, 'Every position of this opening has someone. Add a position to open it again.');
            $full = $opening->applications()->where('stage', JobApplication::HIRED)->count() >= $opening->positions;
            abort_if($status === JobOpening::OPEN && $full, 409, 'Every position of this opening has someone. Add a position to open it again.');
            $opening->update(['status' => $status, ...$this->dates($workspace, $status, $opening)]);
            $this->done($workspace, 'recruitment.opening_'.$status, $by, $opening);

            return $opening;
        });
    }

    /** Only one that nobody was considered for. The others are closed, and stay as what happened. */
    public function deleteOpening(Workspace $workspace, JobOpening $opening, User $by): void
    {
        $this->locked($workspace, function () use ($workspace, $opening, $by) {
            $opening = $opening->fresh() ?? abort(404);
            abort_if($opening->applications()->exists(), 409, 'This opening has candidates. Close it instead.');
            $opening->delete();
            $this->done($workspace, 'recruitment.opening_deleted', $by, $opening);
        });
    }

    /** Hiring fills an opening, and taking a hire back opens it again. Inside the lock. */
    public function recount(Workspace $workspace, JobOpening $opening): void
    {
        $hired = $opening->applications()->where('stage', JobApplication::HIRED)->count();
        if ($opening->status === JobOpening::FILLED && $hired < $opening->positions) {
            $opening->update(['status' => JobOpening::OPEN, 'closed_on' => null]);
        } elseif ($opening->takesCandidates() && $hired >= $opening->positions) {
            $opening->update(['status' => JobOpening::FILLED, 'closed_on' => now()->timezone($workspace->timezone)->toDateString()]);
        }
    }

    // ---- candidates ------------------------------------------------------------------------------

    /**
     * A new person in the pool, or the one who is there with that address already.
     *
     * @param  array<string, mixed>  $details
     * @return array{0: Candidate, 1: bool} the candidate, and whether they are new
     */
    public function addCandidate(Workspace $workspace, User $by, array $details): array
    {
        return $this->locked($workspace, function () use ($workspace, $by, $details) {
            $email = isset($details['email']) ? strtolower($details['email']) : null;
            $known = $email ? Candidate::query()->where('workspace_id', $workspace->id)->where('email', $email)->first() : null;
            if ($known) {
                // Not for someone to find out that a colleague, or they themself, are in the pool.
                abort_if($known->isAbout($by), 422, 'You cannot add yourself as a candidate.');

                return [$known, false];
            }
            abort_if($email !== null && $email === strtolower($by->email), 422, 'You cannot add yourself as a candidate.');
            $candidate = Candidate::query()->create([...$details, 'email' => $email, 'workspace_id' => $workspace->id, 'added_by' => $by->id, 'touched_at' => now()]);
            $this->done($workspace, 'recruitment.candidate_added', $by, $candidate);

            return [$candidate, true];
        });
    }

    /** @param  array<string, mixed>  $details */
    public function editCandidate(Workspace $workspace, Candidate $candidate, User $by, array $details): Candidate
    {
        return $this->locked($workspace, function () use ($workspace, $candidate, $by, $details) {
            $candidate = $candidate->fresh() ?? abort(404);
            if (array_key_exists('email', $details)) {
                $details['email'] = $details['email'] ? strtolower($details['email']) : null;
                // Before anything is looked up: what comes after must not say whether they are in the pool themself.
                abort_if($details['email'] !== null && $details['email'] === strtolower($by->email), 422, 'You cannot add yourself as a candidate.');
                $changes = $details['email'] !== $candidate->email;
                // The account they were hired into has this address. Another one would no longer be them.
                abort_if($changes && $candidate->user_id, 422, 'This person works here now. Their email is the one of their account.');
                // The invite went to this address, and whoever accepts it is found by it.
                abort_if($changes && $candidate->applications()->where('stage', JobApplication::HIRED)->exists(), 422, 'They were hired and invited at this email. Revoke the invite under People to change it.');
                $taken = $details['email'] && Candidate::query()->where('workspace_id', $workspace->id)->where('email', $details['email'])->whereKeyNot($candidate->id)->exists();
                if ($taken) {
                    throw ValidationException::withMessages(['email' => 'Another candidate has this email already.']);
                }
            }
            $candidate->update($details);
            $this->done($workspace, 'recruitment.candidate_changed', $by, $candidate);

            return $candidate;
        });
    }

    /** With the files and everything that was written about them. Not someone who was hired: that is part of what the company did. */
    public function deleteCandidate(Workspace $workspace, Candidate $candidate, User $by): void
    {
        $this->locked($workspace, function () use ($workspace, $candidate, $by) {
            $candidate = $candidate->fresh() ?? abort(404);
            abort_if($candidate->applications()->where('stage', JobApplication::HIRED)->exists(), 409, 'This person was hired. Their profile stays with the opening.');
            $this->forget($candidate);
            $this->done($workspace, 'recruitment.candidate_deleted', $by, $candidate);
        });
        defer(fn () => $this->files->sweep());
    }

    /** The row and what hangs on it go, and FileStore is told of the files in the same transaction. */
    public function forget(Candidate $candidate): void
    {
        $this->files->rememberToDelete($candidate->files()->get(['disk', 'path'])->map(fn (CandidateFile $file) => [$file->disk, $file->path]));
        $candidate->delete();
    }

    /** Something happened to them, so the time until they are deleted starts again. */
    public function touched(Candidate $candidate): void
    {
        $candidate->forceFill(['touched_at' => now()])->saveQuietly();
    }

    // ---- when people go --------------------------------------------------------------------------

    /** They left the company: nobody waits for their feedback, and they sit in no interview that is still to come. */
    public function personLeft(Workspace $workspace, User $user): void
    {
        $seats = InterviewPanelist::query()->with('interview')->where('user_id', $user->id)->whereNull('given_at')
            ->whereHas('interview', fn (Builder $interview) => $interview->where('workspace_id', $workspace->id)->where('status', Interview::SCHEDULED))->get();
        foreach ($seats as $seat) {
            $seat->delete();
            $this->finishIfAnswered($seat->interview);
        }
        if ($seats->isNotEmpty()) {
            $this->notices->changed($workspace);
        }
    }

    /** Over once everyone who still sits there said what they thought. Inside the lock. */
    public function finishIfAnswered(Interview $interview): void
    {
        if ($interview->status === Interview::SCHEDULED && $interview->panelists()->exists() && ! $interview->panelists()->whereNull('given_at')->exists()) {
            $interview->update(['status' => Interview::DONE]);
        }
    }

    /**
     * The account is deleted: what a company kept about them as a candidate goes with it. By the address
     * only in a company they were in: an address alone does not prove who someone is, and another company's
     * candidates are not theirs to delete. Their seat in interviews goes by itself.
     */
    public function accountGoing(User $user): void
    {
        $theirs = $user->allWorkspaces()->pluck('workspaces.id');
        Candidate::query()->where('user_id', $user->id)
            ->orWhere(fn (Builder $here) => $here->where('email', strtolower($user->email))->whereIn('workspace_id', $theirs))->get()
            ->each(fn (Candidate $candidate) => $this->forget($candidate));
    }

    /** Candidates nobody hired, so many months after the last thing that happened to them. Each night. */
    public function prune(): int
    {
        $gone = 0;
        RecruitmentSetting::query()->where('enabled', true)->whereNotNull('keep_months')->get()->each(function (RecruitmentSetting $settings) use (&$gone) {
            $workspace = Workspace::query()->find($settings->workspace_id);
            if (! $workspace) {
                return;
            }
            $before = now()->subMonths($settings->keep_months);
            Candidate::query()->where('workspace_id', $workspace->id)->whereNull('user_id')
                ->where(fn (Builder $old) => $old->where('touched_at', '<', $before)->orWhere(fn (Builder $never) => $never->whereNull('touched_at')->where('created_at', '<', $before)))
                // Someone who is still being considered, or was hired, is not forgotten.
                ->whereDoesntHave('applications', fn (Builder $application) => $application->whereNotIn('stage', JobApplication::ENDED))
                ->eachById(function (Candidate $candidate) use ($workspace, $before, &$gone) {
                    $gone += (int) $this->locked($workspace, function () use ($candidate, $before) {
                        // As they are now: someone may have added them to an opening a moment ago.
                        $candidate = $candidate->fresh();
                        $kept = ! $candidate || $candidate->user_id || ($candidate->touched_at ?? $candidate->created_at)->gte($before)
                            || $candidate->applications()->whereNotIn('stage', JobApplication::ENDED)->exists();
                        if (! $kept) {
                            $this->forget($candidate);
                        }

                        return ! $kept;
                    });
                });
        });
        if ($gone > 0) {
            $this->files->sweep();
        }

        return $gone;
    }

    // ---- shared ----------------------------------------------------------------------------------

    /** The audit log says which opening or candidate by its number, never a name or what was written. */
    public function done(Workspace $workspace, string $action, ?User $by, JobOpening|Candidate|JobApplication|Interview $subject): void
    {
        $this->audit->record($action, $workspace, $by, [], $subject);
        $this->notices->changed($workspace);
    }

    /** @return array<string, ?string> */
    private function dates(Workspace $workspace, string $status, ?JobOpening $opening = null): array
    {
        $today = now()->timezone($workspace->timezone)->toDateString();

        return match ($status) {
            JobOpening::OPEN => ['opened_on' => $opening?->opened_on?->toDateString() ?? $today, 'closed_on' => null],
            JobOpening::CLOSED => ['closed_on' => $today],
            default => [],
        };
    }
}

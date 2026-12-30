<?php

namespace App\Services\Recruitment;

use App\Models\CandidateFile;
use App\Models\EmployeeDocument;
use App\Models\EmployeeRecord;
use App\Models\Invitation;
use App\Models\JobApplication;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AuditLogger;
use App\Services\EmployeeDocuments;
use App\Services\FileStore;
use App\Services\Invitations;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A candidate becomes an employee. Hiring sends the invite everyone joins with. When they accept it,
 * what was agreed goes into their employee record and their CV into their documents.
 */
class Hiring
{
    public function __construct(
        private Recruitment $recruitment,
        private Applications $applications,
        private Invitations $invitations,
        private FileStore $files,
        private EmployeeDocuments $documents,
        private AuditLogger $audit,
    ) {}

    /** Whether the invite of a hire still opens. Null once they joined, or for someone who was not hired. */
    public function inviteState(JobApplication $application): ?string
    {
        return match (true) {
            $application->stage !== JobApplication::HIRED => null,
            $application->joined_at !== null => 'joined',
            (bool) $application->invitation?->isOpen() => 'invited',
            default => 'expired',
        };
    }

    /** From the offer, or once more for a hire whose invite ran out. */
    public function hire(Workspace $workspace, JobApplication $application, User $by): JobApplication
    {
        return $this->applications->change($workspace, $application, $by, 'recruitment.hired', function (JobApplication $application) use ($workspace, $by) {
            $again = $this->inviteState($application) === 'expired';
            abort_unless($application->stage === JobApplication::OFFER || $again, 409, 'Only a candidate with an offer can be hired. Look at it again.');
            abort_if($application->offer_status === 'declined', 409, 'The candidate declined the offer.');
            $candidate = $application->candidate;
            abort_if($candidate->email === null, 422, 'Add the candidate\'s email first. The invite goes there.');
            $opening = $application->opening;
            if (! $again) {
                abort_unless($opening->takesCandidates(), 409, 'This opening is closed or filled. Open it again, or add a position.');
                abort_if($opening->applications()->where('stage', JobApplication::HIRED)->count() >= $opening->positions, 409, 'Every position of this opening has someone. Add a position first.');
            }

            $account = User::query()->whereRaw('lower(email) = ?', [$candidate->email])->first();
            $member = $account && WorkspaceMember::query()->where('workspace_id', $workspace->id)->where('user_id', $account->id)->exists();
            $invitation = $member ? null : ($this->invitations->pending($workspace, $candidate->email) ?? $this->invite($workspace, $candidate->email, $by));

            $application->fill(['invitation_id' => $invitation?->id, 'hired_by' => $by->id, 'hired_at' => now(), 'offer_status' => 'accepted']);
            if ($again) {
                $application->save();
                $this->applications->wrote($application, 'invited', $by);
            } else {
                $this->applications->to($application, JobApplication::HIRED, $by);
            }
            $this->recruitment->recount($workspace, $opening);

            // A colleague who applied is here already: there is nothing to wait for. Their record is theirs
            // and their employer's, and a hire by someone who only recruits writes nothing into it.
            if ($member) {
                $this->settle($workspace, $application, $account, false);
            }
        });
    }

    /** Every way into a company comes through here. Whoever was hired with this address has arrived. */
    public function joined(Workspace $workspace, User $user): void
    {
        $waiting = JobApplication::query()->with(['opening', 'candidate'])->where('workspace_id', $workspace->id)
            ->where('stage', JobApplication::HIRED)->whereNull('joined_at')
            ->whereHas('candidate', fn ($candidate) => $candidate->where('email', strtolower($user->email)))->orderBy('id')->get();

        foreach ($waiting as $application) {
            DB::transaction(fn () => $this->settle($workspace, $application, $user));
        }
    }

    /** The invite of a hire was taken back: the candidate has the offer again, and the position is free. */
    public function inviteRevoked(Workspace $workspace, Invitation $invitation, User $by): void
    {
        $hired = JobApplication::query()->where('workspace_id', $workspace->id)->where('invitation_id', $invitation->id)->whereNull('joined_at')->get();

        foreach ($hired as $application) {
            $this->applications->change($workspace, $application, $by, 'recruitment.hire_taken_back', function (JobApplication $application) use ($workspace, $by) {
                if ($application->stage !== JobApplication::HIRED || $application->joined_at !== null) {
                    return;
                }
                $application->fill(['invitation_id' => null, 'hired_by' => null, 'hired_at' => null]);
                $this->applications->to($application, JobApplication::OFFER, $by);
                $this->recruitment->recount($workspace, $application->opening);
            });
        }
    }

    private function invite(Workspace $workspace, string $email, User $by): Invitation
    {
        $invitation = $this->invitations->send($workspace, $email, WorkspaceMember::MEMBER, $by);
        $this->audit->record('member.invited', $workspace, $by, ['email' => $invitation->email, 'role' => $invitation->role], $invitation);

        return $invitation;
    }

    /**
     * Inside a transaction. Only what is still empty is filled in: what someone typed about them stays.
     *
     * @param  bool  $fill  false for someone who worked here already: they have a record, and it is not recruitment's to write
     */
    private function settle(Workspace $workspace, JobApplication $application, User $user, bool $fill = true): void
    {
        $candidate = $application->candidate;
        $opening = $application->opening;
        $candidate->forceFill(['user_id' => $user->id])->save();
        $application->forceFill(['joined_at' => now()])->save();
        $this->applications->wrote($application, 'joined', null);
        if (! $fill) {
            return;
        }

        $record = EmployeeRecord::query()->firstOrNew(['workspace_id' => $workspace->id, 'user_id' => $user->id]);
        $record->department ??= $opening->department;
        $record->employment_type ??= in_array($opening->employment_type, EmployeeRecord::EMPLOYMENT_TYPES, true) ? $opening->employment_type : null;
        $record->hired_on ??= $application->offer_start_on;
        $record->phone ??= $candidate->phone;
        $record->save();

        // The account is theirs. A company fills in the job title only for someone who is in no other one.
        if (blank($user->title) && $user->allWorkspaces()->count() === 1) {
            $user->forceFill(['title' => mb_substr($application->offer_title ?: $opening->title, 0, 80)])->save();
        }

        $this->audit->record('recruitment.joined', $workspace, null, ['member_id' => $user->id], $application);
        $this->fileCv($workspace, $application, $user);
    }

    /**
     * Their CV goes into their record, where they can read it: it is theirs. Nothing else of the candidacy
     * does. Joining must not fail because storage is away, so a copy that fails is only reported.
     */
    private function fileCv(Workspace $workspace, JobApplication $application, User $user): void
    {
        $cv = $application->candidate->files()->where('kind', CandidateFile::CV)->whereIn('extension', array_keys(EmployeeDocument::TYPES))->latest('id')->first();
        if (! $cv) {
            return;
        }
        $document = new EmployeeDocument([
            'workspace_id' => $workspace->id, 'user_id' => $user->id, 'uploaded_by' => $application->hired_by, 'name' => 'CV', 'category' => 'cv',
            'original_name' => $cv->original_name, 'extension' => $cv->extension, 'size' => $cv->size,
            // Like any document someone adds to a record: it waits unless whoever hired them also approves documents.
            'status' => $this->approves($workspace, $application->hired_by) ? EmployeeDocument::APPROVED : EmployeeDocument::WAITING,
        ]);
        $document->disk = $this->files->diskFor($workspace);
        $document->path = FileStore::newPath($document->folder(), $cv->extension);

        try {
            $this->files->transfer($cv->disk, $cv->path, $document->disk, $document->path, $document->mime());
        } catch (Throwable $exception) {
            report($exception);

            return;
        }
        try {
            $first = $this->documents->add($workspace, $document);
        } catch (Throwable $exception) {
            $this->files->eraseOrRemember($document->disk, $document->path, $workspace->id);
            report($exception);

            return;
        }
        try {
            $this->documents->asked($workspace, $document, $first);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function approves(Workspace $workspace, ?int $userId): bool
    {
        $member = $userId ? WorkspaceMember::query()->where('workspace_id', $workspace->id)->where('user_id', $userId)->withAccess()->first() : null;

        return $member !== null && ! $this->documents->waits($member);
    }
}

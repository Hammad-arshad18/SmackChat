<?php

namespace App\Services\Recruitment;

use App\Mail\CandidateMail;
use App\Models\CandidateFile;
use App\Models\JobApplication;
use App\Models\RecruitmentSetting;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\FileStore;
use App\Services\Notices;
use App\Support\OpaqueId;
use App\Support\Permissions;
use App\Support\PushPayloads;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * An offer on its way to the candidate: the email a recruiter wrote, the offer letter that goes with it, and
 * the link with which the candidate says yes or no themself. The link is a secret of the candidate's: only
 * its hash is kept, it answers once, and it stops when the offer changes, is answered or runs out.
 */
class Offers
{
    public function __construct(private Recruitment $recruitment, private Applications $applications, private CandidateMails $mails, private FileStore $files, private Notices $notices) {}

    public function canSend(Workspace $workspace, JobApplication $application): bool
    {
        return $application->stage === JobApplication::OFFER && $application->offer_status !== 'accepted' && $this->mails->can($workspace, $application);
    }

    /** The offer letter of an application, if one was added. */
    public function letter(JobApplication $application): ?CandidateFile
    {
        return CandidateFile::query()->where('job_application_id', $application->id)->where('kind', CandidateFile::OFFER)->latest('id')->first();
    }

    /**
     * Emails the offer. `$letter` is a new offer letter, which replaces the one that was there.
     *
     * @param  array{subject: string, body: string, details: list<array{label: string, value: string}>, answer: bool, answer_by: ?string, attach: bool}  $mail
     */
    public function send(Workspace $workspace, JobApplication $application, User $by, array $mail, ?UploadedFile $letter, string $extension = ''): JobApplication
    {
        abort_unless($this->canSend($workspace, $application->loadMissing('candidate')), 409, 'This offer cannot be emailed now. Look at it again.');
        $former = $letter ? CandidateFile::query()->where('job_application_id', $application->id)->where('kind', CandidateFile::OFFER)->get() : collect();
        $kept = $letter ? $this->keepLetter($workspace, $application, $by, $letter, $extension) : null;

        $link = $mail['answer'] ? Str::random(48) : null;
        try {
            $application = $this->applications->change($workspace, $application, $by, 'recruitment.offer_sent', function (JobApplication $application) use ($workspace, $by, $mail, $link) {
                abort_unless($this->canSend($workspace, $application), 409, 'This offer cannot be emailed now. Look at it again.');
                $application->update([
                    'offer_status' => 'made',
                    'offer_token' => $link ? hash('sha256', $link) : null,
                    'offer_sent_at' => now(),
                    'offer_sent_by' => $by->id,
                    'offer_answer_by' => $mail['answer_by'],
                    'offer_answered_at' => null,
                ]);
                $this->applications->wrote($application, 'offer_sent', $by);
            });
        } catch (Throwable $exception) {
            // The offer changed meanwhile: the letter that was just stored is nobody's.
            if ($kept) {
                $kept->delete();
                $this->files->eraseOrRemember($kept->disk, $kept->path, $workspace->id);
            }

            throw $exception;
        }
        // The letter before this one: the file first, and its row only once the file is gone.
        foreach ($former as $old) {
            if ($this->files->erase($old->disk, $old->path)) {
                $old->delete();
            }
        }

        $attached = $mail['attach'] ? ($kept ?? $this->letter($application)) : null;
        $page = rtrim((string) config('app.url'), '/').'/offer/'.$link;
        $message = new CandidateMail(
            $workspace->name, $mail['subject'], $mail['body'], $by->email, $by->name,
            details: $mail['details'],
            actions: $link ? [['label' => 'Accept the offer', 'url' => $page.'?answer=accept'], ['label' => 'Decline', 'url' => $page.'?answer=decline', 'quiet' => true]] : [],
            file: $attached ? ['name' => $attached->original_name, 'mime' => $attached->mime(), 'disk' => $attached->disk, 'path' => $attached->path] : null,
        );
        $to = $application->candidate->email;
        defer(function () use ($to, $message) {
            try {
                Mail::to($to)->send($message);
            } catch (Throwable $exception) {
                report($exception);
            }
        });

        return $application;
    }

    /**
     * The offer behind a link, while it still answers. Null for a link that was never one, was used, was
     * replaced by a newer email, or whose company turned recruitment off.
     */
    public function behind(string $link): ?JobApplication
    {
        $application = JobApplication::query()->with(['opening', 'candidate'])->where('offer_token', hash('sha256', $link))->where('stage', JobApplication::OFFER)->first();

        return $application && RecruitmentSetting::query()->where('workspace_id', $application->workspace_id)->where('enabled', true)->exists() ? $application : null;
    }

    /** The last day to answer has gone by, by the clock of the company. */
    public function late(Workspace $workspace, JobApplication $application): bool
    {
        return $application->offer_answer_by !== null && now()->timezone($workspace->timezone)->toDateString() > $application->offer_answer_by->toDateString();
    }

    /** The candidate's own answer. The link has answered and is no more. Whoever sent the offer is told that one came, not what it says. */
    public function answer(string $link, bool $accepts): JobApplication
    {
        $found = $this->behind($link) ?? abort(404);
        $workspace = Workspace::query()->findOrFail($found->workspace_id);
        $application = $this->applications->change($workspace, $found, null, $accepts ? 'recruitment.offer_accepted' : 'recruitment.offer_declined', function (JobApplication $application) use ($workspace, $link, $accepts) {
            // As it is now, under the lock: a second press, or a recruiter a moment earlier, finds nothing to answer.
            abort_unless($application->stage === JobApplication::OFFER && $application->offer_token !== null && hash_equals($application->offer_token, hash('sha256', $link)), 409, 'This offer was answered already.');
            abort_if($this->late($workspace, $application), 410, 'The time to answer this offer is over.');
            $application->update(['offer_status' => $accepts ? 'accepted' : 'declined', 'offer_token' => null, 'offer_answered_at' => now()]);
            $this->applications->wrote($application, $accepts ? 'offer_accepted' : 'offer_declined', null, actor: 'The candidate, from the email');
        });
        $this->notices->send($workspace, $this->toTell($workspace, $application), PushPayloads::offerAnswered($workspace, $application->id, OpaqueId::encode($application->candidate_id)));

        return $application;
    }

    /** Whoever sent it, while they still recruit here. Otherwise everyone who does. Never the candidate, should they work here. */
    private function toTell(Workspace $workspace, JobApplication $application): array
    {
        $recruiters = collect($this->notices->holders($workspace, Permissions::RECRUITMENT_MANAGE));
        $own = WorkspaceMember::query()->where('workspace_id', $workspace->id)->whereIn('user_id', $recruiters)->with('user')->get()
            ->filter(fn (WorkspaceMember $member) => $member->user && $application->candidate->isAbout($member->user))->pluck('user_id');
        $recruiters = $recruiters->diff($own)->values();

        return $recruiters->contains($application->offer_sent_by) ? [$application->offer_sent_by] : $recruiters->all();
    }

    private function keepLetter(Workspace $workspace, JobApplication $application, User $by, UploadedFile $letter, string $extension): CandidateFile
    {
        $file = new CandidateFile([
            'workspace_id' => $workspace->id, 'candidate_id' => $application->candidate_id, 'job_application_id' => $application->id, 'uploaded_by' => $by->id,
            'kind' => CandidateFile::OFFER, 'disk' => $this->files->diskFor($workspace), 'original_name' => mb_substr($letter->getClientOriginalName(), -180),
            'extension' => $extension, 'size' => $letter->getSize(),
        ]);
        $file->path = FileStore::newPath($file->folder(), $extension);
        $this->files->keep($file->disk, $file->path, $letter, $file->mime(), fn () => $file->save());

        return $file;
    }
}

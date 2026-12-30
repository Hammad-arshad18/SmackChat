<?php

namespace App\Services\Recruitment;

use App\Mail\CandidateMail;
use App\Models\JobApplication;
use App\Models\RecruitmentSetting;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Mail;

/** Emails a candidate what a recruiter wrote, and notes in the history that it went out. Never what it said. */
class CandidateMails
{
    public function __construct(private Applications $applications) {}

    public function can(Workspace $workspace, JobApplication $application): bool
    {
        return RecruitmentSetting::for($workspace)->email_candidates && $application->candidate->email !== null;
    }

    /** @param  array{subject: string, body: string}|null  $mail  null when the recruiter chose to tell them another way */
    public function send(Workspace $workspace, JobApplication $application, User $by, ?array $mail, ?string $calendar = null): bool
    {
        if ($mail === null || ! $this->can($workspace, $application)) {
            return false;
        }
        $message = new CandidateMail($workspace->name, $mail['subject'], $mail['body'], $by->email, $by->name, $calendar);
        $to = $application->candidate->email;
        $this->applications->wrote($application, 'emailed', $by);

        defer(function () use ($to, $message) {
            try {
                Mail::to($to)->send($message);
            } catch (\Throwable $exception) {
                report($exception);
            }
        });

        return true;
    }
}

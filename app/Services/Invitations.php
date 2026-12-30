<?php

namespace App\Services;

use App\Mail\InvitationMail;
use App\Models\Invitation;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** Makes an invite and mails its link. People invites someone this way, and so does hiring a candidate. */
class Invitations
{
    private const DAYS = 14;

    /** The invite that still waits for this address, if there is one. */
    public function pending(Workspace $workspace, string $email): ?Invitation
    {
        return $workspace->invitations()->whereRaw('lower(email) = ?', [strtolower($email)])->whereNull('accepted_at')->where('expires_at', '>', now())->first();
    }

    public function send(Workspace $workspace, string $email, string $role, User $by): Invitation
    {
        $invitation = $workspace->invitations()->create([
            'email' => strtolower($email),
            'role' => $role,
            'token' => Str::random(48),
            'invited_by' => $by->id,
            'expires_at' => now()->addDays(self::DAYS),
        ]);
        $url = $this->url($invitation);
        $name = $by->name;

        defer(function () use ($name, $invitation, $url) {
            try {
                Mail::to($invitation->email)->send(new InvitationMail($invitation, $name, $url));
            } catch (\Throwable $exception) {
                report($exception);
            }
        });

        return $invitation;
    }

    public function url(Invitation $invitation): string
    {
        return rtrim((string) config('app.url'), '/').'/invite/'.$invitation->token;
    }
}

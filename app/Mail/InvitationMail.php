<?php

namespace App\Mail;

use App\Models\Invitation;
use App\Models\WorkspaceMember;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class InvitationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Invitation $invitation, public string $inviterName, public string $url) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Join '.$this->invitation->workspace->name.' on SmackChat');
    }

    public function content(): Content
    {
        $workspace = $this->invitation->workspace;

        return new Content(
            view: 'mail.invitation',
            text: 'mail.invitation-text',
            with: [
                'workspaceName' => $workspace->name,
                'email' => $this->invitation->email,
                'role' => $this->invitation->role === WorkspaceMember::ADMIN ? 'an admin' : 'a member',
                'expires' => $this->invitation->expires_at->copy()->setTimezone($workspace->timezone ?: 'UTC')->format('j F Y'),
                // What the phone app asks for the first time it is opened.
                'address' => rtrim((string) config('app.url'), '/'),
                'playStoreUrl' => config('smackchat.play_store.listed') ? config('smackchat.play_store.url') : null,
            ],
        );
    }
}

<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Someone who runs the workspace reset this person's password. Only they get the link. */
class PasswordResetByWorkspaceMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $workspaceName, public string $url, public bool $signedOut) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Choose a new SmackChat password');
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.password-reset',
            text: 'mail.password-reset-text',
            with: ['validMinutes' => (int) config('auth.passwords.users.expire')],
        );
    }
}

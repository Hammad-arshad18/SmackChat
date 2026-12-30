<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** What a recruiter writes to a candidate: the time of an interview, or that someone else was chosen. A reply goes to the recruiter. */
class CandidateMail extends Mailable
{
    use Queueable;

    /** @param  string|null  $calendar  the interview as a calendar file */
    public function __construct(public string $company, public string $title, public string $text, public string $replyAddress, public string $replyName, public ?string $calendar = null) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->title, replyTo: [new Address($this->replyAddress, $this->replyName)]);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.candidate', text: 'mail.candidate-text', with: ['company' => $this->company, 'lines' => preg_split('/\R/', $this->text)]);
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return $this->calendar === null ? [] : [Attachment::fromData(fn () => $this->calendar, 'interview.ics')->withMime('text/calendar')];
    }
}

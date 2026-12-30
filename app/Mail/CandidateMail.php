<?php

namespace App\Mail;

use App\Services\FileStore;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * What a recruiter writes to a candidate: the time of an interview, that someone else was chosen, or an
 * offer. Everything in it was on the recruiter's screen before it went. A reply goes to the recruiter.
 */
class CandidateMail extends Mailable
{
    use Queueable;

    /**
     * @param  string|null  $calendar  the interview as a calendar file
     * @param  list<array{label: string, value: string}>  $details  shown as a table under the text: the terms of an offer
     * @param  list<array{label: string, url: string, quiet?: bool}>  $actions  buttons under the table
     * @param  array{name: string, mime: string, disk: string, path: string}|null  $file  a stored file to attach, such as the offer letter
     */
    public function __construct(
        public string $company,
        public string $title,
        public string $text,
        public string $replyAddress,
        public string $replyName,
        public ?string $calendar = null,
        public array $details = [],
        public array $actions = [],
        public ?array $file = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->title, replyTo: [new Address($this->replyAddress, $this->replyName)]);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.candidate', text: 'mail.candidate-text', with: [
            'company' => $this->company,
            'lines' => preg_split('/\R/', $this->text),
            'details' => $this->details,
            'actions' => $this->actions,
            'replyName' => $this->replyName,
        ]);
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        $attached = $this->calendar === null ? [] : [Attachment::fromData(fn () => $this->calendar, 'interview.ics')->withMime('text/calendar')];
        if ($this->file !== null) {
            // Read when the mail goes out, after the answer to the recruiter.
            $file = $this->file;
            $attached[] = Attachment::fromData(fn () => (string) app(FileStore::class)->contents($file['disk'], $file['path']), $file['name'])->withMime($file['mime']);
        }

        return $attached;
    }
}

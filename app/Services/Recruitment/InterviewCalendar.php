<?php

namespace App\Services\Recruitment;

use App\Models\Interview;
use App\Models\Workspace;

/** An interview as a calendar file, for Outlook, Google Calendar and the like. */
class InterviewCalendar
{
    /** @param  string  $summary  what the entry is called: it differs for the candidate and the interviewers */
    public function ics(Workspace $workspace, Interview $interview, string $summary): string
    {
        $start = $interview->starts_at->copy()->utc();
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//SmackChat//Recruitment//EN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:interview-'.$interview->id.'-'.$workspace->id.'@'.(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'smackchat'),
            // Counts up with each change, so a calendar replaces the entry it has.
            'SEQUENCE:'.max(0, (int) $interview->updated_at?->getTimestamp() - (int) $interview->created_at?->getTimestamp()),
            'DTSTAMP:'.now()->utc()->format('Ymd\THis\Z'),
            'DTSTART:'.$start->format('Ymd\THis\Z'),
            'DTEND:'.$start->copy()->addMinutes($interview->minutes)->format('Ymd\THis\Z'),
            'SUMMARY:'.$this->text($summary),
            ...($interview->place ? ['LOCATION:'.$this->text($interview->place)] : []),
            'STATUS:'.($interview->status === Interview::CANCELLED ? 'CANCELLED' : 'CONFIRMED'),
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        return implode("\r\n", array_map($this->fold(...), $lines))."\r\n";
    }

    private function text(string $value): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\;', '\,', '\n', '\n', ''], $value);
    }

    /** No line of a calendar file is longer than 75 bytes. */
    private function fold(string $line): string
    {
        $parts = [];
        while (strlen($line) > 73) {
            $cut = mb_strcut($line, 0, 73);
            $parts[] = $cut;
            $line = ' '.substr($line, strlen($cut));
        }
        $parts[] = $line;

        return implode("\r\n", $parts);
    }
}

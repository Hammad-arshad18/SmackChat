<?php

namespace App\Console\Commands;

use App\Models\AttendanceConnector;
use App\Models\Office;
use App\Services\BiotimeCommands;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

class CheckConnectors extends Command
{
    protected $signature = 'smackchat:check-connectors';

    protected $description = 'Email the owner once when an office connector goes quiet, or a leaver is not blocked on the machine';

    public function handle(BiotimeCommands $commands): int
    {
        $quiet = AttendanceConnector::query()
            ->with(['workspace.owner', 'office'])
            ->whereNull('revoked_at')
            ->whereNull('warned_at')
            ->where('last_seen_at', '<', now()->subMinutes(AttendanceConnector::SILENT_MINUTES))
            // While SmackChat's own buttons are in use, a quiet machine changes nobody's day.
            ->whereHas('office', fn ($query) => $query->where('attendance_type', '!=', Office::APP))
            ->get();

        foreach ($quiet as $connector) {
            // Marked first, so a mail server that is down does not mean an email every five minutes.
            $connector->update(['warned_at' => now()]);
            $workspace = $connector->workspace;
            $since = $connector->last_seen_at->timezone($workspace->timezone)->format('j M, g:i A');

            try {
                Mail::raw(
                    'The attendance connector for '.$connector->office->name.' last reached SmackChat at '.$since.'. '
                    .'New punches are not showing. Check that the computer'.($connector->computer_name ? ' '.$connector->computer_name : '').' is on and has internet. '
                    .'Punches are kept in BioTime and arrive when it is back.',
                    fn ($mail) => $mail->to($workspace->owner->email)->subject('Attendance is not syncing: '.$connector->office->name),
                );
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $blocks = $commands->warnAboutBlocks();

        $this->info('Warned about '.$quiet->count().' connectors and '.$blocks.' blocks.');

        return self::SUCCESS;
    }
}

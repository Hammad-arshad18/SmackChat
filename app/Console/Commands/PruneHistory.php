<?php

namespace App\Console\Commands;

use App\Models\AssistantConversation;
use App\Models\AssistantUsage;
use App\Models\Attachment;
use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\AuditEvent;
use App\Models\Message;
use App\Models\Notice;
use App\Models\RegistrationChallenge;
use App\Services\ChatFiles;
use App\Services\Feed\FeedFiles;
use App\Services\FileMover;
use App\Services\FileStore;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class PruneHistory extends Command
{
    protected $signature = 'smackchat:prune-history';

    protected $description = 'Delete chat history older than 90 days for workspaces that have not kept the forever archive';

    public function handle(ChatFiles $chatFiles, FileStore $store, FileMover $mover): int
    {
        $cutoff = now()->subDays(config('smackchat.retention_days'));
        $standard = fn ($query) => $query->where('plan', 'standard');

        $oldRoots = Message::query()
            ->whereNull('parent_id')
            ->where('created_at', '<', $cutoff)
            ->whereHas('channel.workspace', $standard)
            ->pluck('id');

        $oldReplies = Message::query()
            ->whereNotNull('parent_id')
            ->where('created_at', '<', $cutoff)
            ->whereHas('channel.workspace', $standard)
            ->pluck('id');

        $cascadeReplies = $oldRoots->isEmpty()
            ? collect()
            : Message::query()->whereIn('parent_id', $oldRoots)->pluck('id');

        $messageIds = $oldRoots->merge($oldReplies)->merge($cascadeReplies)->unique()->values();
        $files = $this->forgetAttachmentFiles($messageIds, $chatFiles);

        // A file that storage did not delete keeps its message, and the thread around it, until the next run.
        $kept = Message::query()
            ->whereIn('id', Attachment::query()->whereIn('message_id', $messageIds)->pluck('message_id'))
            ->get(['id', 'parent_id'])
            ->flatMap(fn (Message $message) => [$message->id, $message->parent_id]);
        $oldRoots = $oldRoots->diff($kept);
        $oldReplies = $oldReplies->diff($kept);

        $roots = $oldRoots->isEmpty()
            ? 0
            : Message::query()->whereIn('id', $oldRoots)->delete();

        $replies = $oldReplies->isEmpty()
            ? 0
            : Message::query()->whereIn('id', $oldReplies)->delete();

        Message::query()
            ->whereNull('parent_id')
            ->where('reply_count', '>', 0)
            ->eachById(fn (Message $parent) => $parent->countReplies());

        $this->info('Pruned '.$roots.' conversations, '.$replies.' older replies, and '.$files.' attachment files.');

        $this->pruneHousekeeping($chatFiles, $store, $mover);

        return self::SUCCESS;
    }

    private function pruneHousekeeping(ChatFiles $chatFiles, FileStore $store, FileMover $mover): void
    {
        $challenges = RegistrationChallenge::query()
            ->where('expires_at', '<', now()->subDay())
            ->delete();

        $auditDays = (int) config('smackchat.audit_retention_days', 365);
        $audit = $auditDays > 0
            ? AuditEvent::query()->where('created_at', '<', now()->subDays($auditDays))->delete()
            : 0;

        $attendanceDays = (int) config('smackchat.attendance_retention_days', 0);
        $attendance = $attendanceDays > 0
            ? AttendanceDay::query()->where('work_date', '<', now()->subDays($attendanceDays)->toDateString())->delete()
            : 0;

        if ($attendanceDays > 0) {
            AttendancePunch::query()->where('work_date', '<', now()->subDays($attendanceDays)->toDateString())->delete();
        }

        // Whatever the plan: these are notes to an outside service, not the company's records.
        $talks = AssistantConversation::query()
            ->where('updated_at', '<', now()->subDays(config('smackchat.assistant.retention_days')))
            ->delete();
        Notice::query()->where('created_at', '<', now()->subDays(60))->delete();
        AssistantUsage::query()->where('day', '<', now()->subYear()->toDateString())->delete();

        $uploads = $chatFiles->sweep();
        // Posts of the feed are never pruned. What was uploaded for it and not posted is.
        $unused = $chatFiles->sweepUnused() + app(FeedFiles::class)->sweep() + $store->sweep();
        $mover->forgetFormerBuckets();

        $this->info('Housekeeping: '.$uploads.' unfinished uploads, '.$unused.' unused files, '.$challenges.' expired codes, '.$audit.' audit rows, '.$attendance.' attendance rows, '.$talks.' assistant conversations.');
    }

    /**
     * @param  Collection<int, int>  $messageIds
     */
    private function forgetAttachmentFiles($messageIds, ChatFiles $chatFiles): int
    {
        if ($messageIds->isEmpty()) {
            return 0;
        }

        $removed = 0;

        Attachment::query()
            ->whereIn('message_id', $messageIds)
            ->get()
            ->each(function (Attachment $attachment) use (&$removed, $chatFiles) {
                if ($chatFiles->discard($attachment)) {
                    $removed++;
                }
            });

        return $removed;
    }
}

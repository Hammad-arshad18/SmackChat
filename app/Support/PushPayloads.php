<?php

namespace App\Support;

use App\Models\Call;
use App\Models\Channel;
use App\Models\LeaveRequest;
use App\Models\Message;
use App\Models\SupplyRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Support\Collection;

/**
 * What a push says, shared by Web Push and the native app so the two never
 * drift. None of it may carry user-written text: an end-to-end message is
 * only ever "New message".
 */
class PushPayloads
{
    /**
     * @return array<string, mixed>
     */
    public static function message(Channel $channel, User $author, Message $message, string $excerpt): array
    {
        $channel->loadMissing('workspace');
        $parentId = $message->parent_id;
        $label = $channel->type === Channel::DM ? 'Direct message' : $channel->name;
        $title = $parentId ? 'Thread in '.$label : $label;
        // Only a server-written post (welcome, attendance checkout) has text
        // the server may repeat. A user's post is sealed end to end.
        $excerpt = $message->cipher === 'server' ? trim($excerpt) : '';
        $body = trim($author->name.': '.($excerpt !== '' ? $excerpt : 'New message'));
        $url = '/w/'.$channel->workspace->slug.'/c/'.$channel->slug;
        $url .= $parentId
            ? '?m='.OpaqueId::encode($parentId).'&reply='.OpaqueId::encode($message->id)
            : '?m='.OpaqueId::encode($message->id);

        return [
            'type' => 'message',
            'title' => $title,
            'body' => $body,
            'url' => $url,
            'tag' => 'smack-m-'.$message->id,
            'workspace' => $channel->workspace->slug,
            'channel' => $channel->slug,
            'channel_id' => $channel->id,
            'parent_id' => $parentId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function ring(Call $call, User $caller): array
    {
        $call->loadMissing(['channel.workspace']);
        $channel = $call->channel;
        $isDm = $channel->type === Channel::DM;
        $startedAt = $call->started_at ?? now();
        $ringFor = self::ringSeconds();

        return [
            'type' => 'call',
            // The caller is the headline, the way a phone shows a call.
            'title' => $caller->name,
            'body' => $isDm
                ? ($call->kind === Call::VIDEO ? 'Incoming video call' : 'Incoming voice call')
                : 'Huddle in #'.$channel->name,
            'url' => '/w/'.$channel->workspace->slug.'/c/'.$channel->slug.'?call='.$call->id,
            'tag' => 'smack-call-'.$call->id,
            'call_id' => $call->id,
            'workspace' => $channel->workspace->slug,
            'channel' => $channel->slug,
            'caller_id' => $caller->id,
            'caller_name' => $caller->name,
            'is_dm' => $isDm,
            'kind' => $call->kind,
            'started_at' => $startedAt->getTimestampMs(),
            'expires_at' => $startedAt->copy()->addSeconds($ringFor)->getTimestampMs(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function callEnded(Call $call, bool $answered): array
    {
        $call->loadMissing(['channel.workspace', 'starter']);
        $caller = $call->starter?->name ?? 'Someone';

        return [
            'type' => 'call-ended',
            'title' => $answered ? 'Call ended' : 'Missed call',
            'body' => $answered ? 'The call has ended.' : 'Missed call from '.$caller,
            'url' => '/w/'.$call->channel->workspace->slug.'/c/'.$call->channel->slug,
            'tag' => 'smack-call-'.$call->id,
            'call_id' => $call->id,
            'workspace' => $call->channel->workspace->slug,
            'answered' => $answered,
        ];
    }

    /**
     * Neither the type nor the reason: a lock screen is read by others too.
     *
     * @return array<string, mixed>
     */
    public static function leave(Workspace $workspace, LeaveRequest $request, string $what, User $by): array
    {
        return [
            'type' => 'leave',
            'title' => $workspace->name,
            'body' => match ($what) {
                'asked' => $by->name.' asked for leave',
                'withdrawn' => $by->name.' cancelled their leave',
                'approved' => 'Your leave request was approved',
                'rejected' => 'Your leave request was declined',
                default => 'Your leave was cancelled',
            },
            'url' => '/w/'.$workspace->slug.'/leave',
            ...($what === 'asked' ? self::approvals($workspace) : []),
            'tag' => self::leaveTag($request->id),
            'workspace' => $workspace->slug,
        ];
    }

    /**
     * Never an amount, and not what an expense or a loan is for.
     *
     * @return array<string, mixed>
     */
    public static function payroll(Workspace $workspace, string $what, string $tag, ?User $by = null): array
    {
        $name = $by?->name ?? 'Someone';

        return [
            'type' => 'payroll',
            'title' => $workspace->name,
            'body' => match ($what) {
                'payslip' => 'Your payslip is ready',
                'submitted' => $name.' submitted a payroll for approval',
                'sent-back' => $name.' sent a payroll back',
                'approved' => $name.' approved a payroll',
                'asked' => $name.' sent a request to payroll',
                'deduction-asked' => $name.' asks for a smaller deduction',
                'deduction-approved' => $name.' approved a smaller deduction',
                'deduction-declined' => $name.' declined a smaller deduction',
                'request-approved' => 'Your request was approved',
                default => 'Your request was declined',
            },
            'url' => '/w/'.$workspace->slug.'/payroll',
            ...(in_array($what, ['submitted', 'asked', 'deduction-asked'], true) ? self::approvals($workspace) : []),
            'tag' => self::payrollTag($tag),
            'workspace' => $workspace->slug,
        ];
    }

    /**
     * Which gate pass, but not what is on it or what is wrong with it.
     *
     * @return array<string, mixed>
     */
    public static function asset(Workspace $workspace, string $what, string $path, string $tag, string $name): array
    {
        return [
            'type' => 'asset',
            'title' => $workspace->name,
            'body' => match ($what) {
                'given' => $name.' gave you an asset to use',
                'problem' => $name.' reported a problem with an asset',
                default => $name.' is late: something on it should be back by now',
            },
            'url' => '/w/'.$workspace->slug.'/assets'.$path,
            'tag' => 'smack-asset-'.$tag,
            'workspace' => $workspace->slug,
        ];
    }

    /**
     * Which request, but not what is on it, what it cost or why it was declined.
     *
     * @return array<string, mixed>
     */
    public static function supplies(Workspace $workspace, SupplyRequest $request, string $what, User $by): array
    {
        return [
            'type' => 'supplies',
            'title' => $workspace->name,
            'body' => match ($what) {
                'asked' => $by->name.' asked for office supplies',
                'withdrawn' => $by->name.' cancelled a supplies request',
                'approved' => 'Your supplies request was approved',
                'rejected' => 'Your supplies request was declined',
                'cancelled' => 'Your supplies request was cancelled',
                'ready' => 'Supplies request '.$request->number.' was approved and is ready for the next step',
                default => 'Your office supplies were issued. Confirm when you have them.',
            },
            'url' => '/w/'.$workspace->slug.'/supplies/'.OpaqueId::encode($request->id),
            ...(in_array($what, ['asked', 'ready'], true) ? self::approvals($workspace) : []),
            'tag' => self::supplyTag($request->id),
            'workspace' => $workspace->slug,
        ];
    }

    /**
     * Never which document or date it is, whose it is, or which letter. `$person` is the token of whoever's own page it opens.
     *
     * @return array<string, mixed>
     */
    public static function hr(Workspace $workspace, string $what, string $tag, ?string $name = null, ?string $person = null): array
    {
        return [
            'type' => 'hr',
            'title' => $workspace->name,
            'body' => match ($what) {
                'expiring' => 'Some employee documents or contracts expire soon or have expired',
                'yours-expires' => 'One of your documents expires soon or has expired. Check the dates in your details.',
                'letter-asked' => ($name ?? 'Someone').' asked for a letter',
                'letter-declined' => 'Your letter request was declined',
                default => 'A letter from HR is ready for you',
            },
            'url' => '/w/'.$workspace->slug.match ($what) {
                'expiring' => '/hr?tab=expiries',
                'yours-expires' => '/members/'.$person,
                default => '/hr?tab=letters',
            },
            ...($what === 'letter-asked' ? self::approvals($workspace) : []),
            'tag' => self::hrTag($tag),
            'workspace' => $workspace->slug,
        ];
    }

    /**
     * That a document waits or was decided on, and who added it. Never which document, what kind it is or whose record it is for.
     * `$person` is the token of the page it opens.
     *
     * @return array<string, mixed>
     */
    public static function document(Workspace $workspace, string $what, string $tag, string $person, ?string $name = null): array
    {
        return [
            'type' => 'document',
            'title' => $workspace->name,
            'body' => match ($what) {
                'asked' => ($name ?? 'Someone').' added documents to approve',
                'approved' => 'A document you added was approved',
                default => 'A document you added was declined',
            },
            'url' => '/w/'.$workspace->slug.'/members/'.$person,
            ...($what === 'asked' ? self::approvals($workspace) : []),
            'tag' => self::documentTag($tag),
            'workspace' => $workspace->slug,
        ];
    }

    /**
     * That an interview is theirs, moved or off, or that someone gave feedback. Never the candidate, the job or a word of the feedback.
     *
     * @return array<string, mixed>
     */
    public static function recruitment(Workspace $workspace, string $what, int $interview, string $name): array
    {
        return [
            'type' => 'recruitment',
            'title' => $workspace->name,
            'body' => match ($what) {
                'asked' => $name.' asked you to interview a candidate',
                'moved' => 'An interview you take part in has a new time',
                'cancelled' => 'An interview you were to take part in was cancelled',
                default => $name.' gave feedback on an interview',
            },
            'url' => '/w/'.$workspace->slug.'/recruitment?tab=interviews',
            'tag' => self::recruitmentTag($interview),
            'workspace' => $workspace->slug,
        ];
    }

    /**
     * That a candidate answered an offer from the email. Never who, for which job or what they said.
     * `$candidate` is the token of the page it opens.
     *
     * @return array<string, mixed>
     */
    public static function offerAnswered(Workspace $workspace, int $application, string $candidate): array
    {
        return [
            'type' => 'recruitment',
            'title' => $workspace->name,
            'body' => 'A candidate answered an offer',
            'url' => '/w/'.$workspace->slug.'/recruitment/candidates/'.$candidate,
            'tag' => 'smack-recruitment-offer-'.$application,
            'workspace' => $workspace->slug,
        ];
    }

    public static function recruitmentTag(int $interview): string
    {
        return 'smack-recruitment-'.$interview;
    }

    public static function documentTag(string $tag): string
    {
        return 'smack-document-'.$tag;
    }

    /**
     * Which post, and who it was. Never a word of the caption or the comment, and not what was posted.
     *
     * @return array<string, mixed>
     */
    public static function feed(Workspace $workspace, string $what, string $post, string $tag, string $name): array
    {
        return [
            'type' => 'feed',
            'title' => $workspace->name,
            'body' => match ($what) {
                'commented' => $name.' commented on your post',
                'reacted' => $name.' reacted to your post',
                'mentioned-comment' => $name.' mentioned you in a comment',
                default => $name.' mentioned you in a post',
            },
            'url' => '/w/'.$workspace->slug.'/feed?post='.$post,
            'tag' => $tag,
            'workspace' => $workspace->slug,
        ];
    }

    public static function feedTag(string $tag): string
    {
        return 'smack-feed-'.$tag;
    }

    public static function hrTag(string $tag): string
    {
        return 'smack-hr-'.$tag;
    }

    public static function leaveTag(int $id): string
    {
        return 'smack-leave-'.$id;
    }

    public static function payrollTag(string $tag): string
    {
        return 'smack-payroll-'.$tag;
    }

    public static function supplyTag(int $id): string
    {
        return 'smack-supplies-'.$id;
    }

    /** Everything to decide on is on one page in the browser. The phone app has a screen for each, so its `url` stays. */
    private static function approvals(Workspace $workspace): array
    {
        return ['web_url' => '/w/'.$workspace->slug.'/approvals'];
    }

    public static function ringSeconds(): int
    {
        return max(30, (int) config('smackchat.call_ring_seconds', 75));
    }

    /**
     * Everyone who reads the channel. Not someone whose access was revoked.
     *
     * @return Collection<int, int>
     */
    public static function channelAudience(Channel $channel): Collection
    {
        $members = WorkspaceMember::query()->where('workspace_id', $channel->workspace_id)->withAccess()->pluck('user_id');

        return $channel->isOpen() ? $members : $channel->members()->pluck('users.id')->intersect($members)->values();
    }

    /**
     * The caller plus everyone who took a seat. They know the call ended.
     *
     * @return array<int, int>
     */
    public static function joinedUserIds(Call $call): array
    {
        return array_values(array_unique(
            $call->participants()->pluck('user_id')->push($call->started_by)->map(fn ($id) => (int) $id)->all()
        ));
    }
}

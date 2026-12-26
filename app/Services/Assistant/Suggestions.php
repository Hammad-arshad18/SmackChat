<?php

namespace App\Services\Assistant;

use App\Models\Channel;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Office;
use App\Models\User;
use App\Services\ChannelAccess;
use App\Services\LeaveService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * What the assistant can suggest. Nothing here changes anything, and nothing may: each one checks what
 * the model asked for and turns it into a card. The person's own app does it once they confirm, through
 * the API its buttons use, which checks everything again.
 *
 * `lines` is what the person agrees to, so it is made from `input` and our own records. Words the
 * model chose appear only where they are the thing being sent, such as the text of a message.
 */
class Suggestions
{
    private const PUNCHES = [
        'check_in' => 'Check in',
        'break_in' => 'Start a break',
        'break_out' => 'End the break',
        'check_out' => 'Check out',
    ];

    public function __construct(
        private Lookups $lookups,
        private ChannelAccess $access,
        private LeaveService $leaveService,
    ) {}

    /** @return array<string, mixed> */
    public function punch(Asker $asker, array $input): array
    {
        $data = $this->check($input, ['action' => ['required', Rule::in(array_keys(self::PUNCHES))]]);

        if ($asker->workspace->officeOf($asker->user)?->attendance_type === Office::MACHINE) {
            $this->refuse('action', 'This person clocks in at the attendance machine, not in the app.');
        }

        return $this->card(self::PUNCHES[$data['action']], [
            'When' => 'As soon as you confirm',
            ...($data['action'] === 'check_out' ? ['Note' => 'This ends your day and posts your hours to Timesheets'] : []),
        ], $data);
    }

    /** @return array<string, mixed> */
    public function requestLeave(Asker $asker, array $input): array
    {
        $data = $this->check($input, [
            'leave_type_id' => ['required', 'integer'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'half' => ['nullable', Rule::in(LeaveRequest::HALVES)],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        ['quote' => $quote, 'available_days' => $left] = $this->lookups->leaveQuote($asker, collect($data)->except('reason')->filter()->all());
        $type = $asker->workspace->leaveTypes()->findOrFail($data['leave_type_id']);
        $approver = User::query()->find($this->leaveService->approverId($asker->workspace, $asker->user->id));

        if ($quote['days'] <= 0) {
            $this->refuse('start_date', 'There is no working day in those dates.');
        }

        return $this->card('Request leave', [
            'Type' => $type->name,
            'Dates' => $this->dates($data['start_date'], $data['end_date']).(empty($data['half']) ? '' : ', '.$data['half'].' only'),
            'Uses' => $this->days($quote['days']).($quote['over_days'] > 0 ? ', '.$this->days($quote['over_days']).' past your quota' : ''),
            'You have left' => $left === null ? 'No limit' : $this->days(max(0, $left)).' now, '.$this->days(max(0, $left - $quote['days'])).' after this',
            'Reason' => $data['reason'] ?? null,
            'Goes to' => $approver?->name,
        ], array_filter($data, fn ($value) => $value !== null));
    }

    /** @return array<string, mixed> */
    public function cancelLeave(Asker $asker, array $input): array
    {
        $data = $this->check($input, ['request_id' => ['required', 'integer']]);
        // Their own only, also for someone who decides on others'.
        $item = LeaveRequest::query()
            ->with('type')
            ->where('workspace_id', $asker->workspace->id)
            ->where('user_id', $asker->user->id)
            ->find($data['request_id']) ?? $this->refuse('request_id', 'This person has no such leave request.');

        if (! $this->leaveService->canCancel($asker->membership, $asker->workspace, $item)) {
            $this->refuse('request_id', 'This request can no longer be cancelled by this person.');
        }

        return $this->card('Cancel leave', [
            'Type' => $item->type->name,
            'Dates' => $this->dates($item->start_date->toDateString(), $item->end_date->toDateString()),
            'Now' => ucfirst($item->status),
        ], ['request_id' => $item->id]);
    }

    /**
     * The numbers on the card go along with the decision. LeaveService::approve refuses it when they
     * are not true any more, so pay is never decided on what somebody did not see.
     *
     * @return array<string, mixed>
     */
    public function decideLeave(Asker $asker, array $input): array
    {
        $data = $this->check($input, [
            'request_id' => ['required', 'integer'],
            'approve' => ['required', 'boolean'],
            'paid' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $item = collect($this->lookups->decidable($asker))->firstWhere('id', $data['request_id'])
            ?? $this->refuse('request_id', 'There is no such request waiting for this person. Use a `request_id` from get_leave_to_decide.');
        $person = $asker->workspace->members()->where('users.id', $item['user']['id'])->firstOrFail();
        $approve = (bool) $data['approve'];

        if ($approve && $item['days'] <= 0) {
            $this->refuse('request_id', 'There is no working day left in those dates, so it cannot be approved.');
        }

        // Without a word about pay: what the quota covers is paid, what it does not is not. As on the Leave page.
        $over = $item['over_days'];
        $paid = $data['paid'] ?? ($item['half'] !== null && $over == 0);
        $pay = match (true) {
            $item['half'] !== null => $paid ? 'Paid' : 'Unpaid',
            $over == 0 => 'Paid from the quota',
            $paid => 'All paid, also '.$this->days($over).' past the quota',
            default => ($item['covered_days'] > 0 ? $this->days($item['covered_days']).' paid, ' : '').$this->days($over).' past the quota unpaid',
        };

        return $this->card($approve ? 'Approve leave' : 'Decline leave', [
            'Person' => $this->who($person),
            'Type' => $item['type'],
            'Dates' => $this->dates($item['start_date'], $item['end_date']).($item['half'] ? ', '.$item['half'].' only' : ''),
            'Asks for' => $this->days($item['days']),
            'Has left' => $item['available_days'] === null ? 'No limit' : $this->days(max(0, $item['available_days'])),
            'Pay' => $approve ? $pay : null,
            'Already worked' => $approve && $item['worked_days'] ? $this->days($item['worked_days']).' of this. Those hours become overtime' : null,
            // It is private, so it is not copied into this conversation.
            'Reason' => $item['reason'] !== null ? 'They gave one. Read it on the Leave page' : null,
            'Note to them' => $data['note'] ?? null,
        ], [
            'request_id' => $item['id'],
            'approve' => $approve,
            'note' => $data['note'] ?? null,
            ...($approve ? ['over_days' => $over, ...($item['half'] !== null ? ['paid' => $paid] : ['pay_over_quota' => $paid])] : []),
        ]);
    }

    /** @return array<string, mixed> */
    public function createLeaveType(Asker $asker, array $input): array
    {
        $data = $this->check($input, [
            // As in LeaveSettingsController::store, which checks it again.
            'name' => ['required', 'string', 'max:60', Rule::unique('leave_types', 'name')->where('workspace_id', $asker->workspace->id)],
            ...$this->quotaRules(),
            'counting' => ['nullable', Rule::in([LeaveType::WORKING, LeaveType::CALENDAR])],
            'carry_days' => ['nullable', 'numeric', 'min:0', 'max:366', 'multiple_of:0.5'],
        ]);
        $quota = $this->quota($data);
        $counting = $data['counting'] ?? LeaveType::WORKING;
        $carry = $quota ? (float) ($data['carry_days'] ?? 0) : 0;
        // Late in the year most leave was taken before SmackChat knew of it. As the Settings page suggests.
        $today = now()->timezone($asker->workspace->timezone);
        $first = $today->year + ($today->month >= 10 ? 1 : 0);

        return $this->card('Add a leave type', [
            'Name' => $data['name'],
            'Each person gets' => $this->perYear($quota),
            'Counts' => $counting === LeaveType::WORKING ? 'Working days' : 'Every day, weekends and holidays too',
            'Carries over' => $carry > 0 ? 'Up to '.$this->days($carry)." a year, starting with those of {$first}" : 'Nothing',
            'For' => 'Everyone in '.$asker->workspace->name,
        ], ['name' => $data['name'], 'counting' => $counting, 'quota_days' => $quota, 'carry_days' => $carry, 'first_year' => $first]);
    }

    /** @return array<string, mixed> */
    public function setLeaveQuota(Asker $asker, array $input): array
    {
        $data = $this->check($input, [
            'person_id' => ['required', 'integer'],
            'leave_type_id' => ['required', 'integer'],
            'same_as_everyone' => ['nullable', 'boolean'],
            ...(empty($input['same_as_everyone']) ? $this->quotaRules() : []),
        ]);
        $person = $asker->workspace->members()->where('users.id', $data['person_id'])->first()
            ?? $this->refuse('person_id', 'That is not a teammate. Use a `person_id` from find_people.');
        $type = $asker->workspace->leaveTypes()->find($data['leave_type_id'])
            ?? $this->refuse('leave_type_id', 'There is no such leave type. Use a `leave_type_id` from get_leave_setup.');
        $inherit = (bool) ($data['same_as_everyone'] ?? false);
        $quota = $inherit ? null : $this->quota($data);

        return $this->card('Change someone\'s leave quota', [
            'Person' => $this->who($person),
            'Type' => $type->name,
            'Gets' => $inherit ? 'The same as everyone else' : $this->perYear($quota),
            'From' => (string) now()->timezone($asker->workspace->timezone)->year.' on. Earlier years stay as they are',
        ], ['person_id' => $person->id, 'leave_type_id' => $type->id, ...($inherit ? ['inherit' => true] : ['quota_days' => $quota])]);
    }

    /** @return array<string, mixed> */
    public function setStatus(Asker $asker, array $input): array
    {
        $data = $this->check($input, [
            'status_text' => ['present', 'nullable', 'string', 'max:60'],
            'status_emoji' => ['nullable', 'string', 'max:12'],
        ]);
        $status = trim(($data['status_emoji'] ?? '').' '.($data['status_text'] ?? ''));

        return $this->card($status === '' ? 'Clear your status' : 'Set your status', [
            'Status' => $status ?: null,
            'Seen by' => 'Everyone in your workspaces',
        ], ['status_text' => $data['status_text'] ?? null, 'status_emoji' => $data['status_emoji'] ?? null]);
    }

    /** @return array<string, mixed> */
    public function sendMessage(Asker $asker, array $input): array
    {
        $data = $this->check($input, [
            'channel' => ['required_without:person_id', 'prohibits:person_id', 'string', 'max:120'],
            'person_id' => ['required_without:channel', 'integer'],
            'text' => ['required', 'string', 'max:4000'],
        ]);

        if (isset($data['person_id'])) {
            $person = $this->teammate($asker, $data['person_id']);

            return $this->card('Send a message', ['To' => $this->who($person), 'Message' => $data['text']], ['person_id' => $person->id, 'text' => $data['text']]);
        }

        $channel = $this->channel($asker, $data['channel']);

        if ($channel->type === Channel::ATTENDANCE) {
            $this->refuse('channel', 'Timesheets is filled by check-outs. Nobody writes there from here.');
        }

        return $this->card('Send a message', [
            'To' => $this->label($asker, $channel),
            'Message' => $data['text'],
        ], ['channel' => $channel->slug, 'text' => $data['text']]);
    }

    /** @return array<string, mixed> */
    public function openDirect(Asker $asker, array $input): array
    {
        $data = $this->check($input, ['person_id' => ['required', 'integer']]);
        $person = $this->teammate($asker, $data['person_id']);

        return $this->card('Open a direct message', ['With' => $this->who($person)], ['person_id' => $person->id]);
    }

    /** @return array<string, mixed> */
    public function createChannel(Asker $asker, array $input): array
    {
        $data = $this->check($input, [
            // As in ChannelController::store, which checks it again.
            'name' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9][A-Za-z0-9 _-]{0,59}$/'],
            'description' => ['nullable', 'string', 'max:200'],
            'private' => ['required', 'boolean'],
            'member_ids' => ['sometimes', 'array', 'max:60'],
            'member_ids.*' => ['integer'],
        ]);
        $private = (bool) $data['private'];
        $members = $private ? array_map(fn ($id) => $this->teammate($asker, (int) $id), array_unique($data['member_ids'] ?? [])) : [];

        return $this->card('Create a channel', [
            'Name' => '#'.$data['name'],
            'Who can see it' => $private ? 'Only the people in it' : 'Everyone in '.$asker->workspace->name,
            'People' => $private ? collect($members)->map($this->who(...))->prepend('You')->implode("\n") : 'Everyone is added',
            'Description' => $data['description'] ?? null,
        ], [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'private' => $private,
            'member_ids' => collect($members)->pluck('id')->all(),
        ]);
    }

    /** @return array<string, mixed> */
    public function setTopic(Asker $asker, array $input): array
    {
        $data = $this->check($input, [
            'channel' => ['required', 'string', 'max:120'],
            'topic' => ['present', 'nullable', 'string', 'max:160'],
        ]);
        $channel = $this->channel($asker, $data['channel']);

        if (! in_array($channel->type, [Channel::PUBLIC, Channel::PRIVATE], true)) {
            $this->refuse('channel', 'Only a channel has a topic.');
        }

        return $this->card('Change a channel topic', [
            'Channel' => $this->label($asker, $channel),
            'Now' => $channel->topic ?: 'No topic',
            'New topic' => $data['topic'] ?: 'No topic',
        ], ['channel' => $channel->slug, 'topic' => $data['topic'] ?? null]);
    }

    /** One this person can open and send in. Whether another one exists is not said. */
    private function channel(Asker $asker, string $slug): Channel
    {
        $channel = Channel::query()->where('workspace_id', $asker->workspace->id)->where('slug', $slug)->first();
        $visible = $channel && ($channel->isOpen() || $channel->members()->where('user_id', $asker->user->id)->exists());

        if (! $visible) {
            $this->refuse('channel', 'There is no such channel. Use the `channel` value from list_channels.');
        }

        if (! $this->access->canPost($channel, $asker->user)) {
            $this->refuse('channel', 'Only chosen people can write in this channel, and this person is not one of them.');
        }

        return $channel;
    }

    private function teammate(Asker $asker, int $id): User
    {
        $person = $id === $asker->user->id ? null : $asker->workspace->members()->where('users.id', $id)->first();

        return $person ?? $this->refuse('person_id', 'That is not a teammate. Use a `person_id` from find_people.');
    }

    /** With who reads it: two channels can have the same name. */
    private function label(Asker $asker, Channel $channel): string
    {
        if ($channel->type === Channel::DM) {
            $other = $channel->members()->where('users.id', '!=', $asker->user->id)->first();

            return $other ? $this->who($other) : 'Direct message';
        }

        $people = $channel->members()->count();

        return "#{$channel->name} (".match (true) {
            $channel->isOpen() => 'public, everyone in '.$asker->workspace->name,
            $people === 1 => 'private, only you',
            default => "private, {$people} people",
        }.')';
    }

    /** With the email: anyone can take the name of someone else. */
    private function who(User $person): string
    {
        return "{$person->name} ({$person->email})";
    }

    /**
     * @param  array<string, string|null>  $lines
     * @param  array<string, mixed>  $input
     * @return array{title: string, lines: list<array{label: string, value: string}>, input: array<string, mixed>}
     */
    private function card(string $title, array $lines, array $input): array
    {
        $lines = array_filter($lines, fn (?string $value) => $value !== null && $value !== '');

        return [
            'title' => $title,
            'lines' => array_map(fn (string $label, string $value) => ['label' => $label, 'value' => $value], array_keys($lines), $lines),
            'input' => $input,
        ];
    }

    /** No limit has to be said. It is never what a missing number means. */
    private function quotaRules(): array
    {
        return [
            'no_limit' => ['nullable', 'boolean'],
            'days_a_year' => ['nullable', 'required_without:no_limit', 'numeric', 'min:0', 'max:366', 'multiple_of:0.5'],
        ];
    }

    private function quota(array $data): ?float
    {
        if (! empty($data['no_limit'])) {
            return null;
        }

        return isset($data['days_a_year']) ? (float) $data['days_a_year'] : $this->refuse('days_a_year', 'Say how many days a year, or that there is no limit.');
    }

    private function perYear(?float $quota): string
    {
        return match ($quota) {
            null => 'No limit',
            0.0 => 'No paid days: always unpaid, unless the approver pays for it',
            default => $this->days($quota).' a year',
        };
    }

    private function dates(string $from, string $to): string
    {
        $words = fn (string $date) => Carbon::parse($date)->format('D j M Y');

        return $from === $to ? $words($from) : $words($from).' to '.$words($to);
    }

    private function days(float|int $days): string
    {
        return $days.($days == 1 ? ' day' : ' days');
    }

    /** @return array<string, mixed> */
    private function check(array $input, array $rules): array
    {
        return Validator::make($input, $rules)->validate();
    }

    private function refuse(string $field, string $why): never
    {
        throw ValidationException::withMessages([$field => $why]);
    }
}

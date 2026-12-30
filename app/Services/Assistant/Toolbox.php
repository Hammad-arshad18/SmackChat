<?php

namespace App\Services\Assistant;

use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayLoan;
use App\Models\SupplyRequest;
use App\Models\WorkspaceMember;
use App\Services\LeaveService;
use App\Support\Permissions;
use App\Support\VisibleText;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * The whole list of what a model can ask for. A name that is not here does nothing.
 *
 * `look` reads and `suggest` makes a card for the person to confirm. There is no third kind: no tool
 * changes anything, runs SQL, code or a command, opens a file, or calls an address. Deleting, people's
 * access, billing, storage, keys, exports and the assistant's own settings are left out on purpose.
 * Of pay, assets, supplies and HR letters there is only the person's own: what they have and what
 * they ask for. Nothing of anyone else's, and no deciding on any of it.
 * AssistantTest and AssistantModulesTest have the list too; adding one is a decision about safety, so
 * it has to be made twice.
 */
class Toolbox
{
    private const DECIDES = 'decides';

    public function __construct(private Lookups $lookups, private Suggestions $suggestions, private LeaveService $leave, private Modules $modules) {}

    /**
     * The tools this person's assistant gets.
     *
     * @return list<array{name: string, description: string, schema: array<string, mixed>}>
     */
    public function for(Asker $asker): array
    {
        return collect($this->all())
            ->filter(fn (array $tool) => $this->isFor($asker, $tool))
            ->map(fn (array $tool, string $name) => [
                'name' => $name,
                'description' => $tool['description'],
                'schema' => [
                    'type' => 'object',
                    // An empty list would be sent as [] and refused.
                    'properties' => (object) ($tool['fields'] ?? []),
                    'required' => $tool['required'] ?? [],
                    'additionalProperties' => false,
                ],
            ])
            ->values()
            ->all();
    }

    /** What the person reads while it works, or null for a tool that is not theirs. */
    public function label(Asker $asker, string $name): ?string
    {
        $tool = $this->find($asker, $name);

        return $tool && isset($tool['look']) ? $tool['label'] : null;
    }

    /** Whether this makes a card, rather than an answer for the model. */
    public function suggests(string $name): bool
    {
        return isset($this->all()[$name]['suggest']);
    }

    /**
     * Never throws: what went wrong is told to the model, in words that give nothing away.
     *
     * @param  array<string, mixed>  $input
     * @return array{ok: bool, data: array<string, mixed>|string}
     */
    public function run(Asker $asker, string $name, array $input): array
    {
        $tool = $this->find($asker, $name);

        if (! $tool) {
            return ['ok' => false, 'data' => 'There is no such tool.'];
        }

        try {
            // A person agrees to a suggestion by reading it, so it holds nothing they cannot see.
            return ['ok' => true, 'data' => isset($tool['suggest'])
                ? VisibleText::in($tool['suggest']($asker, VisibleText::in($input)))
                : $tool['look']($asker, $input)];
        } catch (ValidationException $exception) {
            return ['ok' => false, 'data' => $exception->validator->errors()->first()];
        } catch (ModelNotFoundException) {
            return ['ok' => false, 'data' => 'That was not found.'];
        } catch (HttpExceptionInterface $exception) {
            return ['ok' => false, 'data' => $exception->getStatusCode() === 403 ? 'This person may not see or do that.' : 'That is not possible.'];
        } catch (Throwable $exception) {
            report($exception);

            return ['ok' => false, 'data' => 'That did not work.'];
        }
    }

    /** @return array<string, mixed>|null */
    private function find(Asker $asker, string $name): ?array
    {
        $tool = $this->all()[$name] ?? null;

        return $tool && $this->isFor($asker, $tool) ? $tool : null;
    }

    /**
     * `module` is a part of SmackChat that has to be on. `needs` is one of App\Support\Permissions, or
     * `decides` for whoever approves someone's leave.
     */
    private function isFor(Asker $asker, array $tool): bool
    {
        if (isset($tool['module']) && ! $this->modules->has($asker->workspace, $tool['module'])) {
            return false;
        }

        return match ($tool['needs'] ?? null) {
            null => true,
            self::DECIDES => $asker->membership->role === WorkspaceMember::OWNER || $this->leave->decidesFor($asker->workspace, $asker->user)->isNotEmpty(),
            default => $asker->membership->allows($tool['needs']),
        };
    }

    /** @return array<string, array<string, mixed>> */
    private function all(): array
    {
        $text = fn (string $description) => ['type' => 'string', 'description' => $description];
        $number = fn (string $description) => ['type' => 'integer', 'description' => $description];
        $period = ['from' => $text('First date, YYYY-MM-DD.'), 'to' => $text('Last date, YYYY-MM-DD. At most a year after the first.')];
        $person = $number('`person_id` from find_people.');
        $channel = $text('`channel` from list_channels.');

        return [
            // ---- looking things up ----
            'get_my_day' => [
                'label' => 'Checked your day',
                'description' => 'The time now, the office hours today, and this person\'s own shift today: check-in, breaks, hours.',
                'look' => fn (Asker $asker) => $this->lookups->myToday($asker),
            ],
            'get_my_attendance' => [
                'label' => 'Looked at your attendance',
                'description' => 'This person\'s own days and total hours, overtime and leave in a period.',
                'fields' => $period,
                'required' => ['from', 'to'],
                'look' => fn (Asker $asker, array $input) => $this->lookups->myAttendance($asker, $input),
            ],
            'get_team_attendance' => [
                'label' => 'Looked at the team\'s attendance',
                'description' => 'Total hours, overtime and leave of each person in a period. Leave out person_ids for everyone.',
                'needs' => Permissions::ATTENDANCE_VIEW,
                'fields' => [...$period, 'person_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => '`person_id`s from find_people.']],
                'required' => ['from', 'to'],
                'look' => fn (Asker $asker, array $input) => $this->lookups->teamAttendance($asker, $input),
            ],
            'get_who_is_in' => [
                'label' => 'Checked who is in',
                'description' => 'Everyone who checked in today, and whether they are working, on a break or done.',
                'needs' => Permissions::ATTENDANCE_VIEW,
                'look' => fn (Asker $asker) => $this->lookups->whoIsIn($asker),
            ],
            'get_leave' => [
                'label' => 'Looked at your leave',
                'description' => 'Leave types, this person\'s own balances and requests, and who is away in the next 30 days.',
                'fields' => ['year' => $number('Balances, and the requests with a day in that year. This year when left out; next year is a separate call.')],
                'look' => fn (Asker $asker, array $input) => $this->lookups->leave($asker, $input),
            ],
            'get_leave_to_decide' => [
                'label' => 'Looked at requests waiting for you',
                'description' => 'Leave requests this person can approve or decline, with the days each would use and what that teammate has left.',
                'needs' => self::DECIDES,
                'look' => fn (Asker $asker) => $this->lookups->leaveToDecide($asker),
            ],
            'get_leave_setup' => [
                'label' => 'Looked at the leave settings',
                'description' => 'The company\'s leave types with days a year and carry-over, and people who have their own number.',
                'needs' => Permissions::LEAVE_MANAGE,
                'look' => fn (Asker $asker) => $this->lookups->leaveSetup($asker),
            ],
            'find_people' => [
                'label' => 'Looked up people',
                'description' => 'Teammates: name, title, email, role, and whether they are online or on leave. For people who may see employee records also department and manager.',
                'fields' => ['search' => $text('Part of a name, title, email or department. Everyone when left out.')],
                'look' => fn (Asker $asker, array $input) => $this->lookups->people($asker, $input),
            ],
            'get_my_employment' => [
                'label' => 'Looked at your employment details',
                'description' => 'This person\'s own title, department, manager, hire date, and end of probation or contract.',
                'look' => fn (Asker $asker) => $this->lookups->myRecord($asker),
            ],
            'get_schedule' => [
                'label' => 'Looked at the schedule',
                'description' => 'Office hours, working days, timezone and holidays.',
                'look' => fn (Asker $asker) => $this->lookups->schedule($asker),
            ],
            'list_channels' => [
                'label' => 'Looked at your channels',
                'description' => 'The channels and direct messages this person can open, with topic and number of unread messages. Never what was written in them.',
                'look' => fn (Asker $asker) => $this->lookups->channels($asker),
            ],

            'get_waiting_for_me' => [
                'label' => 'Looked at what waits for you',
                'description' => 'How many requests wait for this person\'s decision, by kind, and what they were told and have not read yet. Deciding on anything but leave happens on the Approvals page.',
                'look' => fn (Asker $asker) => $this->lookups->waiting($asker),
            ],
            'get_my_pay' => [
                'label' => 'Looked at your pay',
                'description' => 'This person\'s own payslips with net and gross pay, their advances and loans with what is left, and their expense claims. Nobody else\'s.',
                'module' => Modules::PAYROLL,
                'look' => fn (Asker $asker) => $this->lookups->myPay($asker),
            ],
            'get_my_payslip' => [
                'label' => 'Read your payslip',
                'description' => 'Every line of one of this person\'s own payslips: what was earned, what came off and why.',
                'module' => Modules::PAYROLL,
                'fields' => ['payslip' => $text('`payslip` from get_my_pay.')],
                'required' => ['payslip'],
                'look' => fn (Asker $asker, array $input) => $this->lookups->myPayslip($asker, $input),
            ],
            'get_my_assets' => [
                'label' => 'Looked at your items',
                'description' => 'What the company gave this person to use: name, tag, since when, an open problem, and whether it is out for repair.',
                'module' => Modules::ASSETS,
                'look' => fn (Asker $asker) => $this->lookups->myAssets($asker),
            ],
            'get_my_supplies' => [
                'label' => 'Looked at your supplies requests',
                'description' => 'This person\'s own requests for office supplies and where each stands, the items people usually ask for, and who approves.',
                'module' => Modules::SUPPLIES,
                'look' => fn (Asker $asker) => $this->lookups->mySupplies($asker),
            ],
            'get_my_letters' => [
                'label' => 'Looked at your letters',
                'description' => 'The HR letters this person asked for or was given, with their status, and the kinds of letter they can ask for. Never what a letter says.',
                'module' => Modules::LETTERS,
                'look' => fn (Asker $asker) => $this->lookups->myLetters($asker),
            ],

            // ---- suggesting something, for the person to confirm ----
            'suggest_punch' => [
                'description' => 'Suggest checking in or out, or starting (break_in) or ending (break_out) a break, for this person.',
                'fields' => ['action' => ['type' => 'string', 'enum' => ['check_in', 'break_in', 'break_out', 'check_out']]],
                'required' => ['action'],
                'suggest' => fn (Asker $asker, array $input) => $this->suggestions->punch($asker, $input),
            ],
            'suggest_leave_request' => [
                'description' => 'Suggest a leave request for this person. Get the leave types from get_leave first.',
                'fields' => [
                    'leave_type_id' => $number('`id` of a type from get_leave.'),
                    'start_date' => $text('YYYY-MM-DD.'),
                    'end_date' => $text('YYYY-MM-DD. The same as start_date for one day.'),
                    'half' => ['type' => 'string', 'enum' => LeaveRequest::HALVES, 'description' => 'Only for half a day.'],
                    'reason' => $text('Only when the person gave one.'),
                ],
                'required' => ['leave_type_id', 'start_date', 'end_date'],
                'suggest' => fn (Asker $asker, array $input) => $this->suggestions->requestLeave($asker, $input),
            ],
            'suggest_leave_cancellation' => [
                'description' => 'Suggest cancelling one of this person\'s own leave requests.',
                'fields' => ['request_id' => $number('`id` from my_requests in get_leave.')],
                'required' => ['request_id'],
                'suggest' => fn (Asker $asker, array $input) => $this->suggestions->cancelLeave($asker, $input),
            ],
            'suggest_leave_decision' => [
                'description' => 'Suggest approving or declining one teammate\'s leave request. One card for each request. Never decide for the person: they say which to approve or decline.',
                'needs' => self::DECIDES,
                'fields' => [
                    'request_id' => $number('`request_id` from get_leave_to_decide.'),
                    'approve' => ['type' => 'boolean', 'description' => 'false declines it.'],
                    'paid' => ['type' => 'boolean', 'description' => 'Only when the person says so: whether half a day, or the days past the quota, are paid. When left out the quota decides.'],
                    'note' => $text('A note the teammate will read. Only when the person wants one.'),
                ],
                'required' => ['request_id', 'approve'],
                'suggest' => fn (Asker $asker, array $input) => $this->suggestions->decideLeave($asker, $input),
            ],
            'suggest_leave_type' => [
                'description' => 'Suggest adding a leave type for the whole company, such as annual or sick leave. Look at get_leave_setup first. Ask how many days a year if the person did not say.',
                'needs' => Permissions::LEAVE_MANAGE,
                'fields' => [
                    'name' => $text('At most 60 characters.'),
                    'days_a_year' => ['type' => 'number', 'description' => 'Paid days each person gets, whole or half. 0 is leave that is always unpaid.'],
                    'no_limit' => ['type' => 'boolean', 'description' => 'true instead of days_a_year when there is no limit.'],
                    'counting' => ['type' => 'string', 'enum' => [LeaveType::WORKING, LeaveType::CALENDAR], 'description' => 'working (the usual) leaves out weekends and holidays; calendar counts every day.'],
                    'carry_days' => ['type' => 'number', 'description' => 'How many unused days move to the next year. None when left out.'],
                ],
                'required' => ['name'],
                'suggest' => fn (Asker $asker, array $input) => $this->suggestions->createLeaveType($asker, $input),
            ],
            'suggest_leave_quota' => [
                'description' => 'Suggest giving one teammate their own number of days a year for a leave type, or the same as everyone again.',
                'needs' => Permissions::LEAVE_MANAGE,
                'fields' => [
                    'person_id' => $person,
                    'leave_type_id' => $number('From get_leave_setup.'),
                    'days_a_year' => ['type' => 'number', 'description' => 'Whole or half days.'],
                    'no_limit' => ['type' => 'boolean'],
                    'same_as_everyone' => ['type' => 'boolean', 'description' => 'true to take their own number away.'],
                ],
                'required' => ['person_id', 'leave_type_id'],
                'suggest' => fn (Asker $asker, array $input) => $this->suggestions->setLeaveQuota($asker, $input),
            ],
            'suggest_status' => [
                'description' => 'Suggest a status for this person, or an empty text to clear it.',
                'fields' => ['status_text' => $text('At most 60 characters.'), 'status_emoji' => $text('One emoji.')],
                'required' => ['status_text'],
                'suggest' => fn (Asker $asker, array $input) => $this->suggestions->setStatus($asker, $input),
            ],
            'suggest_message' => [
                'description' => 'Suggest a message for this person to send, either to a channel or to one teammate. Give channel or person_id, not both. Plain text, in the person\'s voice.',
                'fields' => ['channel' => $channel, 'person_id' => $person, 'text' => $text('The whole message, ready to send.')],
                'required' => ['text'],
                'suggest' => fn (Asker $asker, array $input) => $this->suggestions->sendMessage($asker, $input),
            ],
            'suggest_direct_message' => [
                'description' => 'Suggest opening a direct message with a teammate, without sending anything.',
                'fields' => ['person_id' => $person],
                'required' => ['person_id'],
                'suggest' => fn (Asker $asker, array $input) => $this->suggestions->openDirect($asker, $input),
            ],
            'suggest_channel' => [
                'description' => 'Suggest creating a channel. A public one adds everyone; a private one only the people given.',
                'fields' => [
                    'name' => $text('Letters, digits, spaces, - and _. At most 60.'),
                    'description' => $text('What it is for.'),
                    'private' => ['type' => 'boolean'],
                    'member_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'For a private channel: `person_id`s from find_people.'],
                ],
                'required' => ['name', 'private'],
                'suggest' => fn (Asker $asker, array $input) => $this->suggestions->createChannel($asker, $input),
            ],
            'suggest_channel_topic' => [
                'description' => 'Suggest a new topic for a channel.',
                'fields' => ['channel' => $channel, 'topic' => $text('At most 160 characters.')],
                'required' => ['channel', 'topic'],
                'suggest' => fn (Asker $asker, array $input) => $this->suggestions->setTopic($asker, $input),
            ],
            'suggest_loan_request' => [
                'description' => 'Suggest asking for an advance on this person\'s pay, or a loan paid back from several payslips. Look at get_my_pay first: it says whether they can ask, and the limits. Ask for the amount if the person did not say.',
                'module' => Modules::PAYROLL,
                'fields' => [
                    'kind' => ['type' => 'string', 'enum' => PayLoan::KINDS, 'description' => 'advance comes off the next payslip; loan off several.'],
                    'amount' => ['type' => 'number', 'description' => 'In the currency of their pay, such as 1500 or 250.50.'],
                    'installments' => $number('How many payslips it is paid back from. 1 when left out.'),
                    'reason' => $text('Only when the person gave one.'),
                ],
                'required' => ['kind', 'amount'],
                'suggest' => fn (Asker $asker, array $input) => $this->suggestions->requestLoan($asker, $input),
            ],
            'suggest_supplies_request' => [
                'description' => 'Suggest a request for office supplies for this person. One request can have many items.',
                'module' => Modules::SUPPLIES,
                'fields' => [
                    'items' => ['type' => 'array', 'description' => 'What is asked for.', 'items' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => $text('What it is. At most 120 characters.'),
                            'quantity' => $number('How many. 1 when left out.'),
                            'urgency' => ['type' => 'string', 'enum' => SupplyRequest::URGENCIES],
                            'remarks' => $text('Size, colour or the like. Only when the person said so.'),
                        ],
                        'required' => ['name'],
                        'additionalProperties' => false,
                    ]],
                    'department' => $text('Only when it is for another department than their own.'),
                ],
                'required' => ['items'],
                'suggest' => fn (Asker $asker, array $input) => $this->suggestions->requestSupplies($asker, $input),
            ],
            'suggest_supplies_received' => [
                'description' => 'Suggest confirming that this person received the items of one of their own supplies requests.',
                'module' => Modules::SUPPLIES,
                'fields' => ['request' => $text('`request` from get_my_supplies.')],
                'required' => ['request'],
                'suggest' => fn (Asker $asker, array $input) => $this->suggestions->receiveSupplies($asker, $input),
            ],
            'suggest_supplies_cancellation' => [
                'description' => 'Suggest cancelling one of this person\'s own supplies requests.',
                'module' => Modules::SUPPLIES,
                'fields' => ['request' => $text('`request` from get_my_supplies.')],
                'required' => ['request'],
                'suggest' => fn (Asker $asker, array $input) => $this->suggestions->cancelSupplies($asker, $input),
            ],
            'suggest_asset_problem' => [
                'description' => 'Suggest reporting a problem with something the company gave this person to use.',
                'module' => Modules::ASSETS,
                'fields' => ['asset' => $text('`asset` from get_my_assets.'), 'problem' => $text('What is wrong, in the person\'s words. At most 500 characters.')],
                'required' => ['asset', 'problem'],
                'suggest' => fn (Asker $asker, array $input) => $this->suggestions->reportAsset($asker, $input),
            ],
            'suggest_letter_request' => [
                'description' => 'Suggest asking HR for a letter, such as a salary certificate. HR writes it; never write it yourself.',
                'module' => Modules::LETTERS,
                'fields' => [
                    'letter_id' => $number('`letter_id` of a kind from get_my_letters.'),
                    'addressed_to' => $text('Whom it is for, such as a bank or an embassy. Only when the person said so.'),
                    'purpose' => $text('What it is needed for. Only when the person said so.'),
                ],
                'required' => ['letter_id'],
                'suggest' => fn (Asker $asker, array $input) => $this->suggestions->requestLetter($asker, $input),
            ],
        ];
    }
}

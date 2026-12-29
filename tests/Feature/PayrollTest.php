<?php

namespace Tests\Feature;

use App\Models\EmployeeRecord;
use App\Models\ExpenseClaim;
use App\Models\LeaveQuota;
use App\Models\LeaveType;
use App\Models\Notice;
use App\Models\PayLoan;
use App\Models\Payroll;
use App\Models\Payslip;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\Support\PayrollOffice;
use Tests\TestCase;

/** From salaries and attendance to payslips that were paid. November 2026 has 21 working days. */
class PayrollTest extends TestCase
{
    use PayrollOffice, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openPayroll();
    }

    // ---- what a payslip is made of -----------------------------------------------------------

    public function test_a_payroll_is_worked_out_from_attendance_leave_and_the_rules(): void
    {
        $this->rules(['overtime' => true, 'deduct_absence' => true, 'deduct_late' => true]);
        $this->salary($this->worker, 420_000); // 200.00 a day, 25.00 an hour.
        foreach (range(1, 30) as $day) {
            $date = sprintf('2026-11-%02d', $day);
            if (date('N', strtotime($date)) < 6 && ! in_array($day, [2, 3, 4, 5, 6], true)) {
                $this->attended($this->worker, $date, 480);
            }
        }
        $this->attended($this->worker, '2026-11-02', 600); // Two hours over.
        $this->attended($this->worker, '2026-11-03', 420, ['check_in_at' => '2026-11-03 06:00:00']); // An hour late.
        $this->onLeave($this->worker, '2026-11-04');
        $this->onLeave($this->worker, '2026-11-05', paid: 2);
        // Absent on Friday the 6th; four hours on a Saturday.
        $this->attended($this->worker, '2026-11-07', 240);

        $payroll = $this->draft();
        $this->assertSame(['November 2026', '2026-11-01', '2026-11-30', '2026-11-30', 'draft'], [$payroll['name'], $payroll['period_from'], $payroll['period_to'], $payroll['pay_on'], $payroll['status']]);
        $this->assertSame([
            'basic' => 420_000, 'unpaid-leave' => 20_000, 'absence' => 20_000, 'late' => 2_500, 'overtime-work' => 6_250, 'overtime-off' => 15_000,
        ], $this->linesOf($payroll, $this->worker));
        $this->assertSame(398_750, $this->slipOf($payroll, $this->worker)['totals']['net']);
        $this->assertSame(['Ada Lovelace', 'Grace Hopper', 'Lin Zhao'], $this->as($this->owner, 'GET', 'runs')->json('without_salary'));
    }

    public function test_an_unrecorded_break_at_the_machine_is_neither_overtime_nor_paid_by_the_hour(): void
    {
        $this->workspace->update(['work_end' => '18:00', 'break_allowance_minutes' => 60]);
        $this->rules(['overtime' => true]);
        $this->salary($this->worker, 2_000, ['basis' => 'hourly']);
        $this->salary($this->accountant, 420_000);
        foreach ([$this->worker, $this->accountant] as $person) {
            $this->attended($person, '2026-11-02', 540, ['source' => 'machine', 'filed_at' => now()]);
        }

        $payroll = $this->draft();
        $this->assertSame(['basic' => 16_000], $this->linesOf($payroll, $this->worker));
        $this->assertSame(['basic' => 420_000], $this->linesOf($payroll, $this->accountant));
        $this->rules(['machine_break' => false]);
        $this->assertSame(['basic' => 18_000], $this->linesOf($this->as($this->owner, 'PUT', 'runs/'.$payroll['ref'])->json('payroll'), $this->worker));
    }

    public function test_raises_new_people_and_schedules_decide_who_gets_what(): void
    {
        $this->salary($this->worker, 420_000);
        $this->salary($this->worker, 630_000, ['effective_from' => '2026-11-16']); // 11 of 21 working days.
        $this->salary($this->accountant, 210_000);
        EmployeeRecord::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->accountant->id, 'hired_on' => '2026-11-23']); // 6 of 21.
        $this->salary($this->admin, 100_000, ['effective_from' => '2026-12-01']); // Not yet.
        $weekly = collect($this->as($this->owner, 'POST', 'schedules', ['name' => 'Workshop', 'frequency' => 'weekly', 'anchor' => '2026-11-02', 'pay_after_days' => 3])->assertOk()->json('schedules'))->last();
        $this->salary($this->owner, 520_000, ['pay_schedule_id' => $weekly['id']]);

        $payroll = $this->draft();
        $this->assertSame(200_000 + 330_000, $this->linesOf($payroll, $this->worker)['basic']);
        $this->assertSame(60_000, $this->linesOf($payroll, $this->accountant)['basic']);
        $this->assertCount(2, $payroll['slips']);

        $week = $this->as($this->owner, 'POST', 'runs', ['kind' => 'regular', 'schedule_id' => $weekly['id'], 'date' => '2026-11-11'])->assertCreated()->json('payroll');
        $this->assertSame(['2026-11-09', '2026-11-15', '2026-11-18'], [$week['period_from'], $week['period_to'], $week['pay_on']]);
        // Twelve months over fifty-two weeks.
        $this->assertSame(120_000, $this->linesOf($week, $this->owner)['basic']);
        // One payroll for a period.
        $this->as($this->owner, 'POST', 'runs', ['kind' => 'regular', 'schedule_id' => $weekly['id'], 'date' => '2026-11-15'])->assertUnprocessable();
    }

    public function test_a_past_period_can_be_worked_out_later(): void
    {
        $this->salary($this->worker, 420_000);
        $this->salary($this->accountant, 210_000, ['effective_from' => '2026-10-15']);
        $due = fn () => $this->as($this->owner, 'GET', 'runs')->assertOk()->json('due.0');

        // Without any payroll the month that just ended comes first, not the one that has only begun.
        $this->assertSame(['2026-11-01', '2026-11-30'], [$due()['period_from'], $due()['period_to']]);
        $this->assertCount(12, $due()['past']);
        $this->assertSame([
            ['period_from' => '2026-11-01', 'period_to' => '2026-11-30', 'people' => 2],
            ['period_from' => '2026-10-01', 'period_to' => '2026-10-31', 'people' => 2],
            ['period_from' => '2026-09-01', 'period_to' => '2026-09-30', 'people' => 1],
        ], array_slice($due()['past'], 0, 3));
        $this->assertSame(['period_from' => '2025-12-01', 'period_to' => '2025-12-31', 'people' => 0], $due()['past'][11]);

        // A later payroll does not stand in the way of an older one.
        $this->draft('2026-12-10');
        $september = $this->draft('2026-09-01');
        $this->assertSame(['September 2026', 1], [$september['name'], count($september['slips'])]);
        $this->assertSame(420_000, $this->linesOf($september, $this->worker)['basic']);
        $this->assertNotContains('2026-09-01', array_column($due()['past'], 'period_from'));
        $this->assertSame('2027-01-01', $due()['period_from']);

        // Cancelled, the period is free again.
        $this->step('cancel', $september)->assertOk();
        $this->assertContains('2026-09-01', array_column($due()['past'], 'period_from'));
    }

    public function test_a_deduction_says_which_days_it_is_for(): void
    {
        $this->rules(['deduct_absence' => true, 'deduct_late' => true, 'late_grace' => 10]);
        $this->salary($this->worker, 420_000);
        $this->salary($this->worker, 630_000, ['effective_from' => '2026-11-16']);
        foreach (range(1, 30) as $day) {
            $date = sprintf('2026-11-%02d', $day);
            if (date('N', strtotime($date)) < 6 && ! in_array($day, [3, 4, 6, 18, 20], true)) {
                $this->attended($this->worker, $date, 480);
            }
        }
        $this->attended($this->worker, '2026-11-03', 420, ['check_in_at' => '2026-11-03 06:00:00']);
        $this->attended($this->worker, '2026-11-18', 475, ['check_in_at' => '2026-11-18 05:05:00']); // Within the grace.
        $this->attended($this->worker, '2026-11-20', 450, ['check_in_at' => '2026-11-20 05:30:00']);
        $this->onLeave($this->worker, '2026-11-04');

        $lines = collect($this->slipOf($this->draft(), $this->worker)['lines'])->keyBy('key');
        $this->assertSame([['date' => '2026-11-03', 'minutes' => 60], ['date' => '2026-11-20', 'minutes' => 30]], $lines['late']['days']);
        $this->assertSame([['date' => '2026-11-04', 'units' => 2]], $lines['unpaid-leave']['days']);
        $this->assertSame([['date' => '2026-11-06', 'units' => 2]], $lines['absence']['days']);
        $this->assertArrayNotHasKey('days', $lines['basic']);
    }

    public function test_a_smaller_deduction_can_be_agreed_on_and_its_history_stays(): void
    {
        $this->rules(['deduct_late' => true, 'show_payslips' => 'approved']);
        $tax = collect($this->as($this->owner, 'POST', 'items', ['name' => 'Income tax', 'kind' => 'deduction', 'method' => 'percent', 'everyone' => true, 'config' => ['of' => 'taxable', 'percent' => 10]])->assertOk()->json('items'))->last()['id'];
        $this->salary($this->worker, 420_000);
        $day = $this->attended($this->worker, '2026-11-03', 420, ['check_in_at' => '2026-11-03 06:00:00']); // 25.00 late.
        $payroll = $this->draft();
        $agree = fn (array $payroll, string $line, ?int $amount, ?string $reason = null, ?int $version = null) => $this->as($this->owner, 'POST', "runs/{$payroll['ref']}/slips/{$this->slipOf($payroll, $this->worker)['id']}/agree", ['version' => $version ?? $payroll['version'], 'line' => $line, 'amount' => $amount, 'reason' => $reason]);
        $this->assertSame(['basic' => 420_000, 'late' => 2_500, "item-{$tax}" => 41_750], $this->linesOf($payroll, $this->worker));

        // Never without a reason, never more than it is, not for a tax, not on old figures.
        $agree($payroll, 'late', 1_000)->assertJsonValidationErrors('reason');
        $agree($payroll, 'late', 2_500, 'Same')->assertJsonValidationErrors('amount');
        $agree($payroll, "item-{$tax}", 0, 'No tax')->assertUnprocessable();
        $agree($payroll, 'basic', 0, 'No pay')->assertUnprocessable();
        $agree($payroll, 'late', null)->assertUnprocessable();
        $agree($payroll, 'late', 0, 'Old', 99)->assertConflict();

        $payroll = $agree($payroll, 'late', 1_000, 'The bus broke down')->assertOk()->json('payroll');
        // The tax follows.
        $this->assertSame(['basic' => 420_000, 'late' => 1_000, "item-{$tax}" => 41_900], $this->linesOf($payroll, $this->worker));
        $payroll = $agree($payroll, 'late', null)->assertOk()->json('payroll');
        $this->assertSame(2_500, $this->linesOf($payroll, $this->worker)['late']);
        $payroll = $agree($payroll, 'late', 0, 'Worked it off')->assertOk()->json('payroll');
        $slip = $this->slipOf($payroll, $this->worker);
        $this->assertSame([[2_500, 0, 'Worked it off', 'Ada Lovelace'], [2_500, null, null, 'Ada Lovelace'], [2_500, 1_000, 'The bus broke down', 'Ada Lovelace']], array_map(fn (array $row) => [$row['was'], $row['amount'], $row['reason'], $row['by']], $slip['agreed']));
        $this->assertSame(['agreed', 2_500, 0, 'Worked it off', 'Ada Lovelace'], array_map(fn (string $key) => $slip['changes'][0][$key], ['code', 'before', 'now', 'reason', 'by']));
        $this->assertNotContains('agreed_changed', array_column($slip['problems'], 'code'));
        $this->assertSame(['was' => 2_500, 'reason' => 'Worked it off', 'on' => '2026-12-01'], collect($slip['lines'])->firstWhere('key', 'late')['agreed']);

        // The time was corrected since: what was agreed on is worth another look.
        $day->update(['check_in_at' => '2026-11-03 07:00:00']);
        $payroll = $this->as($this->owner, 'PUT', 'runs/'.$payroll['ref'])->json('payroll');
        $this->assertContains('agreed_changed', array_column($this->slipOf($payroll, $this->worker)['problems'], 'code'));
        $day->update(['check_in_at' => '2026-11-03 06:00:00']);
        $payroll = $this->approved($this->as($this->owner, 'PUT', 'runs/'.$payroll['ref'])->json('payroll'));
        $agree($payroll, 'late', 500, 'Too late')->assertUnprocessable();

        // They read why, and not who.
        $mine = $this->as($this->worker, 'GET', 'mine')->json('payslips.0');
        $late = collect($this->as($this->worker, 'GET', 'payslips/'.$mine['ref'])->json('payslip.lines'))->firstWhere('key', 'late');
        $this->assertSame(['was' => 2_500, 'reason' => 'Worked it off', 'on' => '2026-12-01'], $late['agreed']);
        $this->assertSame([['date' => '2026-11-03', 'minutes' => 60]], $late['days']);

        // On the page of the person, for whoever sees payroll.
        $taken = $this->as($this->owner, 'GET', "people/{$this->worker->id}")->assertOk()->json('deductions');
        $this->assertSame(['November 2026', 'Late arrival', 0, 'Ada Lovelace'], [$taken[0]['name'], $taken[0]['lines'][0]['label'], $taken[0]['lines'][0]['amount'], $taken[0]['lines'][0]['agreed']['by']]);
        $sheet = $this->sheets($this->actingAs($this->owner)->get($this->path("runs/{$payroll['ref']}/export")))->getSheetByName('Lines')->toArray();
        $row = collect($sheet)->firstWhere(2, 'Late arrival');
        $this->assertSame(['3 Nov (1h)', 'Agreed 1 Dec 2026, instead of USD 25.00: Worked it off'], [$row[7], $row[8]]);

        // The next payroll does not take back what was let go.
        $this->as($this->owner, 'GET', "runs/{$this->draft('2026-12-10')['ref']}/corrections")->assertOk()->assertJsonPath('corrections', []);
    }

    public function test_a_smaller_deduction_waits_for_someone_else(): void
    {
        $this->rules(['deduct_late' => true, 'one_person' => true]);
        $this->give([Permissions::PAYROLL_MANAGE, Permissions::PAYROLL_APPROVE, Permissions::PAYROLL_DEDUCTIONS], $this->accountant);
        $this->salary($this->worker, 420_000);
        $this->salary($this->admin, 420_000);
        foreach ([$this->worker, $this->admin] as $person) {
            $this->attended($person, '2026-11-03', 420, ['check_in_at' => '2026-11-03 06:00:00']);
        }
        $payroll = $this->draft(by: $this->accountant);
        $ask = function (User $for, ?int $amount) use (&$payroll): TestResponse {
            return $this->as($this->accountant, 'POST', "runs/{$payroll['ref']}/slips/{$this->slipOf($payroll, $for)['id']}/agree", ['version' => $payroll['version'], 'line' => 'late', 'amount' => $amount, 'reason' => 'Traffic']);
        };
        $decide = fn (User $by, int $id, array $data) => $this->as($by, 'POST', "deductions/{$id}/decide", $data);
        $waiting = fn (User $person) => collect($this->actingAs($person)->getJson("/api/workspaces/{$this->workspace->slug}/approvals")->assertOk()->json('items'))->where('kind', 'deduction')->pluck('data.user.name')->all();

        $payroll = $ask($this->worker, 0)->assertOk()->json('payroll');
        $first = $this->slipOf($payroll, $this->worker)['agreed'][0];
        // Nothing is less yet, and the payroll cannot go on as if it were.
        $this->assertSame(['waiting', 2_500], [$first['status'], $this->linesOf($payroll, $this->worker)['late']]);
        $this->step('submit', $payroll, $this->accountant)->assertUnprocessable();
        $ask($this->worker, 500)->assertUnprocessable();
        $payroll = $ask($this->admin, 0)->assertOk()->json('payroll');
        $second = $this->slipOf($payroll, $this->admin)['agreed'][0];

        // Not whoever asked, although they have the permission and may approve payrolls alone; not on one's own pay.
        $this->assertSame([], $waiting($this->accountant));
        $this->assertSame(['Wade Watts'], $waiting($this->admin), 'An admin decides without seeing payroll.');
        $this->assertSame(['Wade Watts', 'Lin Zhao'], $waiting($this->owner));
        $yes = ['approve' => true, 'was' => 2_500];
        $decide($this->accountant, $first['id'], $yes)->assertForbidden();
        $decide($this->admin, $second['id'], $yes)->assertForbidden();
        $decide($this->worker, $first['id'], $yes)->assertForbidden();
        $this->as($this->admin, 'GET', 'runs/'.$payroll['ref'])->assertForbidden();

        $decide($this->admin, $first['id'], ['approve' => true])->assertJsonValidationErrors('was');
        $decide($this->admin, $first['id'], ['approve' => true, 'was' => 2_400])->assertConflict();
        $answer = $decide($this->admin, $first['id'], $yes)->assertOk()->json('deduction');
        $this->assertSame(['approved', 'Late arrival', 'Lin Zhao'], [$answer['status'], $answer['label'], $answer['decided_by']]);
        $this->assertStringNotContainsString('420000', json_encode($answer));
        $decide($this->owner, $first['id'], $yes)->assertConflict();
        $decide($this->owner, $second['id'], ['approve' => false, 'note' => 'Third time'])->assertOk();

        $payroll = $this->as($this->accountant, 'GET', 'runs/'.$payroll['ref'])->json('payroll');
        $this->assertSame([0, 2_500], [$this->linesOf($payroll, $this->worker)['late'], $this->linesOf($payroll, $this->admin)['late']]);
        $row = $this->slipOf($payroll, $this->admin)['agreed'][0];
        $this->assertSame(['declined', 'Third time', 'Grace Hopper', 'Ada Lovelace'], [$row['status'], $row['note'], $row['by'], $row['decided_by']]);
        $this->assertSame(['deduction'], array_column($this->actingAs($this->admin)->getJson("/api/workspaces/{$this->workspace->slug}/approvals?show=decided")->json('items'), 'kind'));
        // Taking all of it again helps nobody, so it needs nobody.
        $payroll = $ask($this->worker, null)->assertOk()->json('payroll');
        $this->assertSame(2_500, $this->linesOf($payroll, $this->worker)['late']);

        // Taken back, or gone with its payroll.
        $payroll = $ask($this->worker, 100)->assertOk()->json('payroll');
        $payroll = $this->as($this->accountant, 'POST', "runs/{$payroll['ref']}/deductions/{$this->slipOf($payroll, $this->worker)['agreed'][0]['id']}/withdraw")->assertOk()->json('payroll');
        $this->assertSame([], $waiting($this->owner));
        $payroll = $ask($this->worker, 200)->assertOk()->json('payroll');
        $last = $this->slipOf($payroll, $this->worker)['agreed'][0]['id'];
        $this->step('cancel', $payroll, $this->accountant)->assertOk();
        $this->assertSame([], $waiting($this->owner));
        $decide($this->owner, $last, $yes)->assertConflict();
    }

    public function test_an_approval_lets_go_of_what_was_approved_and_no_more(): void
    {
        $this->rules(['deduct_late' => true]);
        $this->give([Permissions::PAYROLL_MANAGE], $this->accountant);
        $this->salary($this->worker, 420_000);
        $day = $this->attended($this->worker, '2026-11-03', 420, ['check_in_at' => '2026-11-03 06:00:00']); // 25.00
        $payroll = $this->draft(by: $this->accountant);
        $ask = function (?int $amount, string $why) use (&$payroll): array {
            $payroll = $this->as($this->accountant, 'POST', "runs/{$payroll['ref']}/slips/{$this->slipOf($payroll, $this->worker)['id']}/agree", ['version' => $payroll['version'], 'line' => 'late', 'amount' => $amount, 'reason' => $why])->assertOk()->json('payroll');

            return $this->slipOf($payroll, $this->worker)['agreed'][0];
        };
        $late = function () use (&$payroll): int {
            $payroll = $this->as($this->accountant, 'PUT', 'runs/'.$payroll['ref'])->assertOk()->json('payroll');

            return $this->linesOf($payroll, $this->worker)['late'];
        };
        $this->as($this->admin, 'POST', "deductions/{$ask(1_000, 'Traffic')['id']}/decide", ['approve' => true, 'was' => 2_500])->assertOk();
        $this->assertSame(1_000, $late());

        // Two hours more: 15.00 were let go, and still are.
        $day->update(['check_in_at' => '2026-11-03 08:00:00']);
        $this->assertSame(7_500 - 1_500, $late());
        $this->assertContains('agreed_changed', array_column($this->slipOf($payroll, $this->worker)['problems'], 'code'));
        // The figure of now, or the old one, sent again by whoever prepares it is a request like any other.
        $this->assertSame('waiting', $ask(6_000, 'Same as before')['status']);
        $this->assertSame(6_000, $late());
        $this->as($this->accountant, 'POST', "runs/{$payroll['ref']}/deductions/{$this->slipOf($payroll, $this->worker)['agreed'][0]['id']}/withdraw")->assertOk();
        $late();
        $this->assertSame('waiting', $ask(1_000, 'As agreed')['status']);
        $this->as($this->owner, 'POST', "deductions/{$this->slipOf($payroll, $this->worker)['agreed'][0]['id']}/decide", ['approve' => false])->assertOk();
        $late();
        // More than is taken now needs nobody.
        $this->assertSame('approved', $ask(7_000, 'Half an hour only')['status']);
        $this->assertSame(7_000, $late());

        // Less than was let go: nothing is taken twice, and nobody gets money for it.
        $day->update(['check_in_at' => '2026-11-03 05:12:00']); // 5.00
        $this->assertSame(500, $late());
    }

    public function test_one_entry_of_an_item_by_the_unit_can_be_removed(): void
    {
        $this->give([Permissions::PAYROLL_MANAGE], $this->accountant);
        $item = collect($this->as($this->owner, 'POST', 'items', ['name' => 'Uniform', 'kind' => 'deduction', 'method' => 'rate', 'everyone' => true, 'config' => ['per' => 'unit', 'amount' => 1_000]])->assertOk()->json('items'))->last()['id'];
        $this->salary($this->worker, 420_000);
        $payroll = $this->entry($this->entry($this->draft(), ['item_id' => $item, 'quantity' => 10]), ['item_id' => $item, 'quantity' => 1]);
        $slip = $this->slipOf($payroll, $this->worker);
        $this->assertSame([11_000, [10_000, 1_000]], [$this->linesOf($payroll, $this->worker)["item-{$item}"], array_column($slip['entries'], 'taken')]);

        // Ten were a mistake for one.
        $payroll = $this->as($this->accountant, 'POST', "runs/{$payroll['ref']}/slips/{$slip['id']}/agree", ['version' => $payroll['version'], 'line' => 'entry-'.$slip['entries'][0]['id'], 'remove' => true, 'reason' => 'Typed ten'])->assertOk()->json('payroll');
        $id = $this->slipOf($payroll, $this->worker)['agreed'][0]['id'];
        $waiting = $this->actingAs($this->admin)->getJson("/api/workspaces/{$this->workspace->slug}/approvals")->json('items.0.data');
        $this->assertSame([10_000, '10 units'], [$waiting['was'], $waiting['how']]);
        $this->as($this->admin, 'POST', "deductions/{$id}/decide", ['approve' => true, 'was' => 10_000])->assertOk();
        $payroll = $this->as($this->owner, 'GET', 'runs/'.$payroll['ref'])->json('payroll');
        $this->assertSame(1_000, $this->linesOf($payroll, $this->worker)["item-{$item}"]);
    }

    public function test_a_request_about_someone_who_was_left_out_does_not_wait_forever(): void
    {
        $this->give([Permissions::PAYROLL_MANAGE], $this->accountant);
        $this->salary($this->worker, 420_000);
        $this->salary($this->admin, 420_000);
        $payroll = $this->entry($this->draft(), ['kind' => 'deduction', 'label' => 'Lost key', 'amount' => 5_000]);
        $slip = $this->slipOf($payroll, $this->worker);
        $payroll = $this->as($this->accountant, 'POST', "runs/{$payroll['ref']}/slips/{$slip['id']}/agree", ['version' => $payroll['version'], 'line' => 'entry-'.$slip['entries'][0]['id'], 'amount' => 0, 'reason' => 'Found'])->assertOk()->json('payroll');
        $payroll = $this->as($this->accountant, 'PUT', "runs/{$payroll['ref']}/slips/{$slip['id']}", ['status' => 'left_out'])->assertOk()->json('payroll');
        $payroll = $this->step('submit', $payroll, $this->accountant)->assertOk()->json('payroll');
        $this->assertSame('withdrawn', $this->slipOf($payroll, $this->worker)['agreed'][0]['status']);
        $this->assertSame(0, Notice::query()->where('tag', 'like', '%deduction%')->whereNull('read_at')->count());
    }

    public function test_the_approver_sees_a_salary_that_was_changed_in_place(): void
    {
        $item = collect($this->as($this->owner, 'POST', 'items', ['name' => 'Rent', 'kind' => 'deduction', 'method' => 'fixed', 'everyone' => true, 'config' => ['amount' => 1_000]])->assertOk()->json('items'))->last()['id'];
        $this->salary($this->worker, 420_000);
        $this->approved($this->draft());
        $codes = fn (array $payroll) => array_column($this->slipOf($payroll, $this->worker)['changes'], 'code');
        $december = $this->draft('2026-12-10');
        $this->assertSame([], $codes($december));

        // The same date again, now without the deduction, and then with other pay.
        $this->salary($this->worker, 420_000, ['items' => [$item => ['off' => true]]]);
        $this->assertSame(['items'], $codes($this->as($this->owner, 'PUT', 'runs/'.$december['ref'])->json('payroll')));
        $this->salary($this->worker, 421_000);
        $this->assertSame(['salary'], $codes($this->as($this->owner, 'PUT', 'runs/'.$december['ref'])->json('payroll')));
    }

    public function test_a_deduction_added_by_hand_is_removed_only_with_an_approval(): void
    {
        $this->give([Permissions::PAYROLL_MANAGE], $this->accountant);
        $this->salary($this->worker, 420_000);
        $payroll = $this->entry($this->draft(), ['kind' => 'deduction', 'label' => 'Lost key', 'amount' => 5_000]);
        $payroll = $this->entry($payroll, ['kind' => 'earning', 'label' => 'Bonus', 'amount' => 1_000]);
        [$key, $bonus] = array_column($this->slipOf($payroll, $this->worker)['entries'], 'id');
        $this->as($this->accountant, 'DELETE', "runs/{$payroll['ref']}/entries/{$key}")->assertUnprocessable();
        $this->as($this->owner, 'DELETE', "runs/{$payroll['ref']}/entries/{$key}")->assertUnprocessable();
        $payroll = $this->as($this->accountant, 'DELETE', "runs/{$payroll['ref']}/entries/{$bonus}")->assertOk()->json('payroll');

        $remove = fn (User $by, array $more) => $this->as($by, 'POST', "runs/{$payroll['ref']}/slips/{$this->slipOf($payroll, $this->worker)['id']}/agree", ['version' => $payroll['version'], 'remove' => true, ...$more]);
        $remove($this->accountant, ['line' => "entry-{$key}"])->assertJsonValidationErrors('reason');
        $remove($this->accountant, ['line' => 'basic', 'reason' => 'x'])->assertUnprocessable();
        $payroll = $remove($this->accountant, ['line' => "entry-{$key}", 'reason' => 'They found it'])->assertOk()->json('payroll');
        $this->assertSame(5_000, $this->linesOf($payroll, $this->worker)["entry-{$key}"]);
        $this->as($this->admin, 'POST', 'deductions/'.$this->slipOf($payroll, $this->worker)['agreed'][0]['id'].'/decide', ['approve' => true, 'was' => 5_000])->assertOk();

        $payroll = $this->as($this->owner, 'GET', 'runs/'.$payroll['ref'])->json('payroll');
        $slip = $this->slipOf($payroll, $this->worker);
        $this->assertSame(['basic' => 420_000], $this->linesOf($payroll, $this->worker));
        $this->assertSame([], $slip['entries']);
        $this->assertSame(['Lost key', true, 5_000, 'They found it', 'Grace Hopper', 'Lin Zhao'], array_map(fn (string $field) => $slip['agreed'][0][$field], ['label', 'removes', 'was', 'reason', 'by', 'decided_by']));
        // Whoever approves the payroll sees what is not in it any more, and so does the page of the person.
        $this->assertSame(['removed', 'Grace Hopper', 'Lin Zhao'], array_map(fn (string $field) => $slip['changes'][0][$field], ['code', 'by', 'approved_by']));
        $this->approved($payroll);
        $line = $this->as($this->owner, 'GET', "people/{$this->worker->id}")->json('deductions.0.lines.0');
        $this->assertSame(['Lost key', 0, 5_000, 'Lin Zhao'], [$line['label'], $line['amount'], $line['agreed']['was'], $line['agreed']['approved_by']]);
    }

    public function test_a_loan_installment_that_was_let_go_stays_on_the_loan(): void
    {
        $this->salary($this->worker, 420_000);
        $loan = PayLoan::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->worker->id, 'kind' => 'loan', 'currency' => 'USD', 'amount' => 60_000, 'installments' => 3, 'status' => PayLoan::APPROVED, 'with_payroll' => false]);
        $loan->payments()->create(['direction' => 'out', 'amount' => 60_000, 'happened_on' => '2026-10-01']);
        $payroll = $this->entry($this->draft(), ['kind' => 'deduction', 'label' => 'Lost key', 'amount' => 5_000, 'happened_on' => '2026-11-12', 'note' => 'Front door']);
        $this->assertSame('12 Nov 2026 · Front door', collect($this->slipOf($payroll, $this->worker)['lines'])->firstWhere('label', 'Lost key')['how']);
        $this->assertSame(20_000, $this->linesOf($payroll, $this->worker)["loan-{$loan->id}"]);

        $payroll = $this->as($this->owner, 'POST', "runs/{$payroll['ref']}/slips/{$this->slipOf($payroll, $this->worker)['id']}/agree", ['version' => $payroll['version'], 'line' => "loan-{$loan->id}", 'amount' => 0, 'reason' => 'Eid'])->assertOk()->json('payroll');
        $this->assertSame(415_000, $this->slipOf($payroll, $this->worker)['totals']['net']);
        $this->approved($payroll);
        $this->assertSame(60_000, $loan->fresh()->balance());
        $this->assertSame(20_000, $this->linesOf($this->draft('2026-12-10'), $this->worker)["loan-{$loan->id}"]);
    }

    public function test_pay_items_apply_to_everyone_or_to_those_who_have_them(): void
    {
        $add = fn (array $item) => collect($this->as($this->owner, 'POST', 'items', $item)->assertOk()->json('items'))->last()['id'];
        $housing = $add(['name' => 'Housing', 'kind' => 'earning', 'method' => 'fixed', 'everyone' => false, 'config' => ['amount' => 50_000, 'taxable' => false]]);
        $tax = $add(['name' => 'Income tax', 'kind' => 'deduction', 'method' => 'bands', 'everyone' => true, 'code' => '2200', 'config' => ['of' => 'taxable', 'bands' => [['up_to' => 200_000, 'percent' => 0], ['up_to' => null, 'percent' => 10]]]]);
        $pension = $add(['name' => 'Pension', 'kind' => 'employer', 'method' => 'percent', 'everyone' => true, 'config' => ['of' => 'basic', 'percent' => 12.5]]);
        $this->salary($this->worker, 400_000, ['items' => [$housing => ['amount' => 70_000]]]);
        $this->salary($this->accountant, 300_000, ['items' => [$housing => [], $tax => ['off' => true]]]);
        $this->salary($this->admin, 100_000);

        $payroll = $this->draft();
        $this->assertSame(['basic' => 400_000, 'item-'.$housing => 70_000, 'item-'.$tax => 20_000, 'item-'.$pension => 50_000], $this->linesOf($payroll, $this->worker));
        $this->assertSame(['basic' => 300_000, 'item-'.$housing => 50_000, 'item-'.$pension => 37_500], $this->linesOf($payroll, $this->accountant));
        $this->assertSame(['basic' => 100_000, 'item-'.$pension => 12_500], $this->linesOf($payroll, $this->admin));
        $this->assertSame(450_000, $this->slipOf($payroll, $this->worker)['totals']['net']);

        // Steps that go down, an earning from gross pay, and an item of another company are refused.
        $this->as($this->owner, 'POST', 'items', ['name' => 'X', 'kind' => 'deduction', 'method' => 'bands', 'everyone' => true, 'config' => ['of' => 'gross', 'bands' => [['up_to' => 500, 'percent' => 1], ['up_to' => 400, 'percent' => 2]]]])->assertUnprocessable();
        $this->as($this->owner, 'POST', 'items', ['name' => 'X', 'kind' => 'earning', 'method' => 'percent', 'everyone' => true, 'config' => ['of' => 'gross', 'percent' => 5]])->assertUnprocessable();
        $this->as($this->owner, 'POST', "people/{$this->worker->id}/terms", ['effective_from' => '2026-01-01', 'pay_schedule_id' => 1, 'currency' => 'USD', 'basis' => 'monthly', 'amount' => 1, 'earns_overtime' => true, 'follows_attendance' => true, 'items' => [999 => []]])->assertUnprocessable();
    }

    public function test_other_currencies_need_a_rate_and_are_added_up_in_the_main_one(): void
    {
        $this->salary($this->worker, 420_000);
        $this->salary($this->accountant, 1_000_000, ['currency' => 'KWD']);
        $payroll = $this->draft();
        $this->assertSame(['KWD'], $payroll['currencies']);
        $this->assertNull($payroll['totals']);
        $this->step('submit', $payroll)->assertUnprocessable();

        $payroll = $this->as($this->owner, 'PUT', 'runs/'.$payroll['ref'], ['rates' => ['KWD' => 3.25]])->assertOk()->json('payroll');
        $this->assertSame(420_000 + 325_000, $payroll['totals']['net']);
        $this->approved($payroll);
        // The rate stays with it, and is offered for the next one.
        $this->assertEquals(['KWD' => 3.25], $this->draft('2026-12-10')['rates']);
        $this->as($this->owner, 'PUT', 'settings', ['currency' => 'EUR'])->assertUnprocessable();
    }

    public function test_problems_are_shown_before_anyone_submits(): void
    {
        $this->salary($this->worker, 420_000);
        $this->attended($this->worker, '2026-11-02', 0, ['missing_checkout' => true, 'check_out_at' => null]);
        $this->attended($this->worker, '2026-11-03', 480, ['needs_review' => true]);
        $payroll = $this->draft();
        $this->assertSame(['missing_checkout', 'needs_review', 'no_account'], array_column($this->slipOf($payroll, $this->worker)['problems'], 'code'));

        $payroll = $this->entry($payroll, ['kind' => 'deduction', 'label' => 'Damage', 'amount' => 500_000]);
        $this->assertSame(-80_000, $this->slipOf($payroll, $this->worker)['totals']['net']);
        $this->step('submit', $payroll)->assertUnprocessable();
        // Left out, there is nobody to pay.
        $payroll = $this->as($this->owner, 'PUT', "runs/{$payroll['ref']}/slips/{$payroll['slips'][0]['id']}", ['status' => 'left_out'])->assertOk()->json('payroll');
        $this->step('submit', $payroll)->assertUnprocessable();
    }

    // ---- from draft to paid ------------------------------------------------------------------

    public function test_one_prepares_another_approves_and_then_it_is_paid(): void
    {
        $this->give([Permissions::PAYROLL_MANAGE, Permissions::PAYROLL_APPROVE], $this->accountant);
        $this->salary($this->worker, 420_000);
        $this->salary($this->admin, 210_000);
        $payroll = $this->draft(by: $this->accountant);

        $submitted = $this->step('submit', $payroll, $this->accountant)->assertOk()->assertJsonPath('payroll.can', ['approve' => false, 'send_back' => true])->json('payroll');
        $this->step('approve', $submitted, $this->accountant)->assertForbidden();
        $this->entryRequest($submitted, ['kind' => 'earning', 'label' => 'Late idea', 'amount' => 1])->assertUnprocessable();

        // Back with a note, changed, and sent again.
        $draft = $this->step('send-back', $submitted, null, ['note' => 'Lin gets a bonus.'])->assertOk()->assertJsonPath('payroll.note', 'Lin gets a bonus.')->json('payroll');
        $draft = $this->entryRequest($draft, ['kind' => 'earning', 'label' => 'Bonus', 'amount' => 50_000], $this->admin->id)->assertOk()->json('payroll');
        $submitted = $this->step('submit', $draft, $this->accountant)->assertOk()->json('payroll');
        $this->step('approve', ['version' => 1] + $submitted)->assertConflict();
        $approved = $this->step('approve', $submitted)->assertOk()->assertJsonPath('payroll.status', 'approved')->json('payroll');
        $this->assertSame('Ada Lovelace', $approved['approved_by']);

        $slip = $this->slipOf($approved, $this->worker);
        $part = $this->step('pay', $approved, $this->accountant, ['paid_on' => '2026-12-01', 'reference' => 'TRX 1', 'slips' => [$slip['id']]])->assertOk()->assertJsonPath('payroll.status', 'approved')->json('payroll');
        // Money has moved: from here it cannot be undone.
        $this->step('reopen', $part)->assertUnprocessable();
        $this->step('cancel', $part)->assertUnprocessable();
        $this->step('pay', $part, $this->accountant, ['paid_on' => '2026-12-01'])->assertOk()->assertJsonPath('payroll.status', 'paid');
        $this->step('cancel', $part)->assertUnprocessable();
    }

    public function test_a_small_company_can_let_one_person_do_both(): void
    {
        $this->give([Permissions::PAYROLL_MANAGE, Permissions::PAYROLL_APPROVE], $this->accountant);
        $this->rules(['one_person' => true]);
        $this->salary($this->worker, 420_000);
        $submitted = $this->step('submit', $this->draft(by: $this->accountant), $this->accountant)->assertOk()->json('payroll');
        $this->step('approve', $submitted, $this->accountant)->assertOk();
    }

    public function test_figures_that_changed_since_are_shown_before_they_are_submitted(): void
    {
        $this->salary($this->worker, 420_000);
        $payroll = $this->draft();
        $this->onLeave($this->worker, '2026-11-04');
        $this->step('submit', $payroll)->assertConflict();
        $now = $this->as($this->owner, 'GET', 'runs/'.$payroll['ref'])->assertJsonPath('payroll.status', 'draft')->json('payroll');
        $this->assertSame(400_000, $now['totals']['net']);
        $this->step('submit', $now)->assertOk();
    }

    public function test_what_was_approved_stays_and_a_later_change_is_suggested_for_the_next_one(): void
    {
        $this->salary($this->worker, 420_000);
        $november = $this->approved($this->draft());
        $this->onLeave($this->worker, '2026-11-04');
        $this->rules(['deduct_unpaid_leave' => false]);
        $this->as($this->owner, 'GET', 'runs/'.$november['ref'])->assertJsonPath('payroll.totals.net', 420_000);

        $december = $this->draft('2026-12-10');
        $found = $this->as($this->owner, 'GET', "runs/{$december['ref']}/corrections")->assertOk()->assertJsonCount(1, 'corrections')->json('corrections.0');
        // By the rules November was made with.
        $this->assertSame(['Correction for November 2026', -20_000], [$found['label'], $found['amount']]);
        $december = $this->entry($december, ['kind' => 'deduction', 'label' => $found['label'], 'amount' => 20_000, 'corrects' => $found['payslip_id']]);
        $this->assertSame(400_000, $december['totals']['net']);
        $this->as($this->owner, 'GET', "runs/{$december['ref']}/corrections")->assertJsonCount(0, 'corrections');
    }

    public function test_the_approver_sees_what_is_not_like_last_time(): void
    {
        $this->give([Permissions::PAYROLL_MANAGE], $this->accountant);
        $this->salary($this->worker, 420_000);
        $this->salary($this->accountant, 210_000);
        $first = $this->draft();
        $this->assertSame([], $this->slipOf($first, $this->worker)['changes']);
        $this->approved($first);

        $this->salary($this->accountant, 300_000, ['effective_from' => '2026-12-01'], $this->accountant);
        $this->as($this->accountant, 'PUT', "people/{$this->worker->id}/account", ['method' => 'bank', 'account_number' => 'AE070331234567890123456'])->assertOk();
        $this->salary($this->admin, 100_000);
        $next = $this->draft('2026-12-10');

        $own = collect($this->slipOf($next, $this->accountant)['changes'])->keyBy('code');
        $this->assertTrue($own['salary']['own']);
        $this->assertSame([210_000, 43], [$own['salary']['before'], $own['net']['percent']]);
        $this->assertSame([['code' => 'account', 'own' => false, 'by' => 'Grace Hopper']], $this->slipOf($next, $this->worker)['changes']);
        $this->assertSame(['new'], array_column($this->slipOf($next, $this->admin)['changes'], 'code'));
    }

    public function test_payslips_come_out_when_the_company_says(): void
    {
        $this->salary($this->worker, 420_000);
        $seen = fn () => count($this->as($this->worker, 'GET', 'mine')->assertOk()->json('payslips'));

        // Once paid, at first.
        $payroll = $this->approved($this->draft());
        $this->assertSame(0, $seen());
        $this->step('pay', $payroll, null, ['paid_on' => '2026-12-01'])->assertOk();
        $this->assertSame(1, $seen());

        $this->rules(['show_payslips' => 'approved']);
        $payroll = $this->approved($this->draft('2026-12-10'));
        $this->assertSame(2, $seen());
        // Opened again, it is hidden again.
        $this->step('reopen', $payroll)->assertOk();
        $this->assertSame(1, $seen());

        $this->rules(['show_payslips' => 'payday']);
        $payroll = $this->as($this->owner, 'GET', 'runs/'.$payroll['ref'])->json('payroll');
        $this->approved($payroll);
        Artisan::call('smackchat:show-payslips');
        $this->assertSame(1, $seen());
        // Midnight of the 31st in Dubai is still the 30th in UTC.
        $this->travelTo('2026-12-30 20:01:00');
        Artisan::call('smackchat:show-payslips');
        $this->assertSame(2, $seen());
    }

    public function test_a_payslip_can_be_held_back_and_paid_later(): void
    {
        $this->salary($this->worker, 420_000);
        $this->salary($this->admin, 210_000);
        $payroll = $this->draft();
        $slip = $this->slipOf($payroll, $this->worker);
        $payroll = $this->as($this->owner, 'PUT', "runs/{$payroll['ref']}/slips/{$slip['id']}", ['status' => 'held'])->assertOk()->json('payroll');
        $payroll = $this->step('pay', $this->approved($payroll), null, ['paid_on' => '2026-12-01'])->assertJsonPath('payroll.status', 'paid')->json('payroll');
        $this->as($this->worker, 'GET', 'mine')->assertJsonCount(0, 'payslips');
        $this->step('pay', $payroll, null, ['paid_on' => '2026-12-05', 'slips' => [$slip['id']]])->assertOk();
        $this->as($this->worker, 'GET', 'mine')->assertJsonPath('payslips.0.paid_on', '2026-12-05');
    }

    public function test_an_extra_payroll_pays_a_bonus_to_a_few(): void
    {
        $this->salary($this->worker, 420_000);
        $this->salary($this->admin, 210_000);
        $payroll = $this->as($this->owner, 'POST', 'runs', ['kind' => 'extra', 'name' => 'Year-end bonus', 'pay_on' => '2026-12-20', 'people' => [$this->worker->id]])->assertCreated()->json('payroll');
        $payroll = $this->entry($payroll, ['kind' => 'earning', 'label' => 'Bonus', 'amount' => 100_000]);
        $this->assertSame([100_000, 1], [$payroll['totals']['net'], $payroll['people']]);
        $this->approved($payroll);
        // It is not in the way of the month.
        $this->draft('2026-12-10');
    }

    // ---- loans and expenses ------------------------------------------------------------------

    public function test_a_loan_is_handed_over_and_taken_back_once(): void
    {
        $this->as($this->worker, 'POST', 'loans', ['kind' => 'loan', 'amount' => 100_000, 'installments' => 3])->assertUnprocessable();
        $this->salary($this->worker, 420_000);
        $loan = $this->as($this->worker, 'POST', 'loans', ['kind' => 'loan', 'amount' => 100_000, 'installments' => 3, 'reason' => 'A new roof'])->assertCreated()->json('loan');
        $this->as($this->owner, 'POST', "loans/{$loan['id']}/decide", ['approve' => true, 'amount' => 100_000, 'installments' => 3, 'with_payroll' => true])->assertOk();
        $this->as($this->owner, 'POST', "loans/{$loan['id']}/decide", ['approve' => false])->assertConflict();

        $november = $this->draft();
        $this->assertSame(['basic' => 420_000, 'advance-'.$loan['id'] => 100_000], $this->linesOf($november, $this->worker));
        $this->approved($november);

        // Both open at once: what one takes, the other does not.
        $december = $this->draft('2026-12-10');
        $january = $this->draft('2027-01-10');
        $february = $this->draft('2027-02-10');
        $this->assertSame([33_334, 33_334, 33_332], array_map(fn (array $payroll) => $this->linesOf($payroll, $this->worker)['loan-'.$loan['id']], [$december, $january, $february]));
        $this->assertSame(0, PayLoan::query()->with('payments')->sole()->balance());

        // Cancelled, it gives the installment back.
        $this->step('cancel', $february)->assertOk();
        $this->assertSame(33_332, PayLoan::query()->with('payments')->sole()->balance());
        $this->as($this->owner, 'POST', "loans/{$loan['id']}/repay", ['amount' => 40_000, 'happened_on' => '2026-12-01'])->assertUnprocessable();
        $this->as($this->owner, 'POST', "loans/{$loan['id']}/repay", ['amount' => 33_332, 'happened_on' => '2026-12-01'])->assertOk();
        $this->assertArrayNotHasKey('loan-'.$loan['id'], $this->linesOf($this->draft('2027-02-10'), $this->worker));
    }

    public function test_an_expense_with_a_receipt_is_paid_back_with_the_next_payslip(): void
    {
        Storage::fake('local');
        $this->salary($this->worker, 420_000);
        $ask = fn (array $with) => $this->actingAs($this->worker)->post("/api/workspaces/{$this->workspace->slug}/payroll/expenses", [
            'category' => 'Travel', 'spent_on' => '2026-11-20', 'currency' => 'USD', 'amount' => 12_345, 'description' => 'Taxi to the client', ...$with,
        ], ['Accept' => 'application/json']);
        $ask([])->assertUnprocessable();
        $ask(['receipt' => UploadedFile::fake()->createWithContent('receipt.pdf', '<html>not a pdf</html>')])->assertUnprocessable();
        $ask(['spent_on' => '2027-01-01', 'receipt' => UploadedFile::fake()->image('r.jpg')])->assertUnprocessable();
        $claim = $ask(['receipt' => UploadedFile::fake()->image('receipt.jpg')])->assertCreated()->json('expense');

        $this->as($this->accountant, 'GET', "expenses/{$claim['id']}/receipt")->assertForbidden();
        $this->as($this->worker, 'GET', "expenses/{$claim['id']}/receipt")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        // Not before it is approved.
        $draft = $this->draft();
        $this->assertSame(['basic' => 420_000], $this->linesOf($draft, $this->worker));
        $this->as($this->owner, 'POST', "expenses/{$claim['id']}/decide", ['approve' => true])->assertOk();
        $draft = $this->as($this->owner, 'PUT', 'runs/'.$draft['ref'])->json('payroll');
        $this->assertSame(432_345, $draft['totals']['net']);
        $this->assertSame(420_000, $draft['totals']['gross']);
        // Once in a payslip, it is in no other.
        $this->assertSame(['basic' => 420_000], $this->linesOf($this->draft('2026-12-10'), $this->worker));
        $this->step('pay', $this->approved($draft), null, ['paid_on' => '2026-12-01'])->assertOk();
        $this->as($this->worker, 'GET', 'mine')->assertJsonPath('expenses.0.status', 'paid');
        $this->as($this->worker, 'DELETE', "expenses/{$claim['id']}")->assertUnprocessable();

        $second = $ask(['receipt' => UploadedFile::fake()->image('receipt.jpg')])->json('expense');
        $this->assertCount(2, Storage::disk('local')->allFiles('receipts'));
        $this->as($this->worker, 'DELETE', "expenses/{$second['id']}")->assertOk();
        $this->assertCount(1, Storage::disk('local')->allFiles('receipts'));
        $this->assertSame(1, ExpenseClaim::query()->count());
    }

    // ---- leaving -----------------------------------------------------------------------------

    public function test_a_final_settlement_pays_everything_that_is_open(): void
    {
        $type = LeaveType::query()->forceCreate(['workspace_id' => $this->workspace->id, 'name' => 'Annual', 'first_year' => 2026]);
        LeaveQuota::query()->forceCreate(['leave_type_id' => $type->id, 'scope_key' => 0, 'from_year' => 2026, 'mode' => 'days', 'units' => 48, 'carry_units' => 0]);
        $this->onLeave($this->worker, '2026-06-01', paid: 2);
        $this->rules(['leave_payout_types' => [$type->id], 'service_pay' => true, 'service_bands' => [['up_to' => null, 'days' => 30]]]);
        EmployeeRecord::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->worker->id, 'hired_on' => '2024-12-16']);
        $this->salary($this->worker, 420_000);
        $loan = $this->as($this->worker, 'POST', 'loans', ['kind' => 'loan', 'amount' => 60_000, 'installments' => 6])->json('loan');
        $this->as($this->owner, 'POST', "loans/{$loan['id']}/decide", ['approve' => true, 'amount' => 60_000, 'installments' => 6, 'with_payroll' => false])->assertOk();
        $this->approved($this->draft());

        // They leave the workspace first. The settlement is still possible.
        $this->actingAs($this->owner)->deleteJson("/api/workspaces/{$this->workspace->slug}/members/{$this->worker->id}")->assertOk();
        $payroll = $this->as($this->owner, 'POST', 'runs', ['kind' => 'settlement', 'user_id' => $this->worker->id, 'last_day' => '2026-12-15'])->assertCreated()->json('payroll');

        $this->assertSame(['2026-12-01', '2026-12-15'], [$payroll['period_from'], $payroll['period_to']]);
        // 349 of 365 days of the year: 22.5 of 24 days earned, less the one taken.
        $this->assertEquals(21.5, $payroll['options']['unused_days']);
        $lines = $this->linesOf($payroll, $this->worker);
        // Eleven of December's twenty-three working days; a day is a thirtieth; two years; and all that is left of the loan.
        $this->assertSame(['basic' => 200_870, 'leave-payout' => 301_000, 'service-pay' => 840_000, 'loan-'.$loan['id'] => 50_000], $lines);
        $this->as($this->owner, 'POST', 'runs', ['kind' => 'settlement', 'user_id' => $this->worker->id, 'last_day' => '2026-12-15'])->assertUnprocessable();

        $payroll = $this->as($this->owner, 'PUT', 'runs/'.$payroll['ref'], ['unused_days' => 0])->json('payroll');
        $this->assertArrayNotHasKey('leave-payout', $this->linesOf($payroll, $this->worker));
        $this->approved($payroll);
        // The month's payroll has nothing more for them.
        $this->salary($this->admin, 210_000);
        $this->assertCount(1, $this->draft('2026-12-10')['slips']);
    }

    // ---- files -------------------------------------------------------------------------------

    public function test_the_excel_file_agrees_with_the_screen_and_its_journal_balances(): void
    {
        $this->as($this->owner, 'POST', 'items', ['name' => 'Tax', 'kind' => 'deduction', 'method' => 'percent', 'everyone' => true, 'code' => '2200', 'config' => ['of' => 'taxable', 'percent' => 10]])->assertOk();
        $this->as($this->owner, 'POST', 'items', ['name' => 'Pension', 'kind' => 'employer', 'method' => 'percent', 'everyone' => true, 'config' => ['of' => 'basic', 'percent' => 5]])->assertOk();
        $this->salary($this->worker, 420_000);
        $this->salary($this->admin, 333_333, ['currency' => 'EUR']);
        $this->onLeave($this->worker, '2026-11-04');
        $payroll = $this->draft();
        $payroll = $this->as($this->owner, 'PUT', 'runs/'.$payroll['ref'], ['rates' => ['EUR' => 1.0837]])->json('payroll');
        $payroll = $this->entry($payroll, ['kind' => 'earning', 'label' => '=1+1', 'amount' => 777]);

        $file = $this->sheets($this->actingAs($this->owner)->get($this->path("runs/{$payroll['ref']}/export")));
        $this->assertSame(['Register', 'Lines', 'By department', 'Journal', 'Guide'], $file->getSheetNames());
        $register = $file->getSheetByName('Register')->toArray(null, false, false);
        $total = collect($register)->firstWhere(0, 'Total');
        $this->assertEquals([$payroll['totals']['net'] / 100, $payroll['totals']['cost'] / 100], [$total[14], $total[15]]);
        $this->assertContains('=1+1', array_column($file->getSheetByName('Lines')->toArray(null, false, false), 2));
        $journal = $file->getSheetByName('Journal')->toArray(null, false, false);
        $rows = collect($journal)->skip(1)->reject(fn (array $row) => $row[0] === 'Total');
        $this->assertEqualsWithDelta($rows->sum(2), $rows->sum(3), 0.001);
        $this->assertContains('2200', $rows->pluck(0)->all());

        $year = $this->as($this->owner, 'GET', 'reports?year=2026')->assertOk();
        $year->assertJsonPath('totals.net', 0);
        $this->approved($payroll);
        $year = $this->as($this->owner, 'GET', 'reports?year=2026')->assertOk();
        $year->assertJsonPath('totals.net', $payroll['totals']['net'])->assertJsonPath('months.10.net', $payroll['totals']['net'])->assertJsonCount(2, 'people');
        $this->assertSame(['Months', 'People', 'Departments', 'Pay items', 'Loans'], $this->sheets($this->actingAs($this->owner)->get($this->path('reports/export?year=2026')))->getSheetNames());
    }

    public function test_the_payment_list_has_the_account_that_was_approved(): void
    {
        $account = fn (string $number) => $this->as($this->owner, 'PUT', "people/{$this->worker->id}/account", ['method' => 'bank', 'account_name' => '=cmd()', 'account_number' => $number])->assertOk();
        $this->salary($this->worker, 420_050);
        $account('AE11');
        $payroll = $this->draft();
        $this->as($this->owner, 'GET', "runs/{$payroll['ref']}/payments")->assertUnprocessable();
        $payroll = $this->approved($payroll);
        $account('AE99');
        $this->rules(['payment_columns' => ['account_number', 'account_name', 'amount', 'currency']]);

        $csv = $this->actingAs($this->owner)->get($this->path("runs/{$payroll['ref']}/payments?format=csv"))->assertOk()->streamedContent();
        $this->assertSame("\"Account number / IBAN\",\"Account name\",Amount,Currency\nAE11,'=cmd(),4200.50,USD\n", substr($csv, 3));
        $this->step('pay', $payroll, null, ['paid_on' => '2026-12-01'])->assertOk();
        // Paid once is enough.
        $this->assertStringNotContainsString('AE11', $this->actingAs($this->owner)->get($this->path("runs/{$payroll['ref']}/payments?format=csv"))->streamedContent());
    }

    public function test_a_payslip_of_any_size_can_be_drawn(): void
    {
        $this->salary($this->worker, 420_000);
        $seen = [];
        View::composer('payslip', function ($view) use (&$seen) {
            $seen = $view->getData();
        });
        $open = function (array $payroll) use (&$seen): array {
            $pdf = $this->actingAs($this->owner)->get($this->path("payslips/{$this->slipOf($payroll, $this->worker)['ref']}/pdf"))->assertOk()->getContent();
            $this->assertStringStartsWith('%PDF', $pdf);

            return $seen;
        };

        // More lines than fit side by side go on on the next page.
        $payroll = $this->draft();
        $this->assertFalse($open($payroll)['stacked']);
        $this->assertNull($seen['calendar']);
        foreach (range(1, 13) as $number) {
            $payroll = $this->entry($payroll, ['kind' => 'deduction', 'label' => 'Item '.$number, 'amount' => 100]);
        }
        $this->assertTrue($open($payroll)['stacked']);
        // A few with long reasons are as high as many.
        $long = $this->draft('2026-10-10');
        foreach (range(1, 6) as $number) {
            $long = $this->entry($long, ['kind' => 'deduction', 'label' => 'Item '.$number, 'amount' => 100, 'note' => str_repeat('Because of this. ', 17)]);
        }
        $this->assertTrue($open($long)['stacked']);

        // Nothing is left to show a share of.
        $payroll = $this->entry($payroll, ['kind' => 'deduction', 'label' => 'All of it', 'amount' => 500_000]);
        $this->assertNull($open($payroll)['bar']);

        $extra = $this->as($this->owner, 'POST', 'runs', ['kind' => 'extra', 'name' => 'Bonus', 'pay_on' => '2026-12-01', 'people' => [$this->worker->id]])->assertCreated()->json('payroll');
        $this->assertArrayNotHasKey('Pay period', $open($extra)['facts']);
    }

    public function test_a_payslip_is_a_pdf(): void
    {
        $this->rules(['show_payslips' => 'approved']);
        $this->salary($this->worker, 420_000);
        $this->entry($payroll = $this->draft(), ['kind' => 'earning', 'label' => '<img src="http://example.test/x.png">', 'amount' => 100]);
        $this->approved($this->as($this->owner, 'GET', 'runs/'.$payroll['ref'])->json('payroll'));
        $slip = $this->as($this->worker, 'GET', 'mine')->json('payslips.0');
        $this->as($this->worker, 'GET', 'payslips/'.$slip['ref'])->assertOk()->assertJsonPath('payslip.totals.net', 420_100);
        $this->assertNotNull(Payslip::query()->sole()->seen_at);
        $pdf = $this->actingAs($this->worker)->get($this->path("payslips/{$slip['ref']}/pdf"))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('no-store', $pdf->headers->get('Cache-Control'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_the_pdf_has_the_figures_and_only_the_end_of_the_account_number(): void
    {
        $this->rules(['deduct_late' => true]);
        $this->salary($this->worker, 420_000);
        $this->as($this->owner, 'PUT', "people/{$this->worker->id}/account", ['method' => 'bank', 'account_name' => 'Wade Watts', 'account_number' => 'AE070331234567890123456', 'bank' => 'First Bank'])->assertOk();
        $this->attended($this->worker, '2026-11-03', 420, ['check_in_at' => '2026-11-03 06:00:00']); // An hour late.
        $this->entry($payroll = $this->draft(), ['kind' => 'deduction', 'label' => 'Łódź <b>trip</b>', 'amount' => 10_000]);
        $seen = [];
        View::composer('payslip', function ($view) use (&$seen) {
            $seen = $view->getData();
        });
        $open = function (array $payroll) use (&$seen): string {
            $this->actingAs($this->owner)->get($this->path("payslips/{$this->slipOf($payroll, $this->worker)['ref']}/pdf"))->assertOk();

            return view('payslip', $seen)->render();
        };

        $payroll = $this->as($this->owner, 'GET', 'runs/'.$payroll['ref'])->json('payroll');
        $this->assertStringContainsString('Draft, not approved yet', $open($payroll));

        $html = $open($this->approved($payroll));
        $this->assertStringNotContainsString('Draft', $html);
        $this->assertStringContainsString('First Bank ••••3456', $html);
        $this->assertStringNotContainsString('0331234', $html);
        $this->assertStringContainsString('Łódź &lt;b&gt;trip&lt;/b&gt;', $html);
        $this->assertSame([['What you earned', 420_000], ['What came off', 12_500]], array_map(fn (array $side) => [$side['title'], $side['total']], $seen['sides']));
        $this->assertSame('USD 4,175.00', $seen['facts']['Gross pay']);
        // What was added, less what was taken, is what is paid, and the bar is the same money.
        $this->assertSame($seen['net'], $seen['sides'][0]['total'] - $seen['sides'][1]['total']);
        $this->assertSame([['To you', 407_500, '97%'], ['Time not worked', 2_500, '0.6%'], ['Deductions', 10_000, '2.4%']], array_map(fn (array $part) => [$part['label'], $part['amount'], $part['share']], $seen['bar']['parts']));
        $this->assertSame(['Your November', ['1h']], [$seen['calendar']['title'], $seen['calendar']['weeks'][1][1]['words']]);
        $this->assertSame(['Days worked' => '1 day', 'Hours worked' => '7h', 'Absent' => '20 days', 'Late' => '1h'], $seen['time']);
    }

    // ---- helpers -----------------------------------------------------------------------------

    private function entryRequest(array $payroll, array $data, ?int $for = null): TestResponse
    {
        return $this->as($this->owner, 'POST', "runs/{$payroll['ref']}/entries", ['people' => [$for ?? $this->worker->id], ...$data]);
    }

    private function entry(array $payroll, array $data): array
    {
        return $this->entryRequest($payroll, $data)->assertOk()->json('payroll');
    }

    private function path(string $path): string
    {
        return "/api/workspaces/{$this->workspace->slug}/payroll/{$path}";
    }

    private function sheets(TestResponse $response): Spreadsheet
    {
        $path = tempnam(sys_get_temp_dir(), 'payroll');
        file_put_contents($path, $response->assertOk()->streamedContent());

        try {
            return IOFactory::load($path);
        } finally {
            unlink($path);
        }
    }
}

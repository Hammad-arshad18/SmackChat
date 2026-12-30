<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\ExpenseClaim;
use App\Models\Notice;
use App\Models\PayAccount;
use App\Models\PayLoan;
use App\Models\PayrollAdjustment;
use App\Models\Payslip;
use App\Models\PayTerm;
use App\Models\User;
use App\Services\AblyPublisher;
use App\Services\Assistant\Toolbox;
use App\Services\NativePushNotifier;
use App\Services\WebPushNotifier;
use App\Services\WorkspaceProvisioner;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\Support\PayrollOffice;
use Tests\TestCase;

/** Who may see and do what in payroll, and where an amount must never turn up. */
class PayrollAccessTest extends TestCase
{
    use PayrollOffice, RefreshDatabase;

    private const SALARY = 7_654_321;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openPayroll();
        $this->salary($this->worker, self::SALARY);
    }

    public function test_each_permission_opens_only_its_own_doors_and_an_admin_has_none_of_them(): void
    {
        $draft = $this->draft();
        $final = $this->approved($this->draft('2026-10-10'));
        $terms = ['effective_from' => '2026-12-01', 'pay_schedule_id' => $this->worker->id, 'currency' => 'USD', 'basis' => 'monthly', 'amount' => 1, 'earns_overtime' => true, 'follows_attendance' => true];
        $loan = PayLoan::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->worker->id, 'kind' => 'loan', 'status' => 'pending', 'currency' => 'USD', 'amount' => 100]);
        // What each needs, and a call that says whether the door is open: anything but 403.
        $doors = [
            [Permissions::PAYROLL_VIEW, 'GET', 'settings'], [Permissions::PAYROLL_VIEW, 'GET', 'runs'], [Permissions::PAYROLL_VIEW, 'GET', 'runs/'.$draft['ref']], [Permissions::PAYROLL_VIEW, 'GET', 'people'],
            [Permissions::PAYROLL_VIEW, 'GET', "people/{$this->worker->id}"], [Permissions::PAYROLL_VIEW, 'GET', 'reports'],
            [Permissions::PAYROLL_MANAGE, 'POST', "people/{$this->worker->id}/terms", $terms], [Permissions::PAYROLL_MANAGE, 'PUT', "people/{$this->worker->id}/account"], [Permissions::PAYROLL_MANAGE, 'POST', 'runs'],
            [Permissions::PAYROLL_MANAGE, 'PUT', 'runs/'.$draft['ref']], [Permissions::PAYROLL_MANAGE, 'POST', "runs/{$draft['ref']}/entries"], [Permissions::PAYROLL_MANAGE, 'POST', "runs/{$draft['ref']}/submit"],
            [Permissions::PAYROLL_MANAGE, 'POST', "runs/{$final['ref']}/pay"], [Permissions::PAYROLL_MANAGE, 'GET', "runs/{$draft['ref']}/corrections"], [Permissions::PAYROLL_MANAGE, 'POST', "loans/{$loan->id}/repay"],
            [Permissions::PAYROLL_APPROVE, 'POST', "runs/{$draft['ref']}/approve"], [Permissions::PAYROLL_APPROVE, 'POST', "runs/{$draft['ref']}/reopen"],
            [Permissions::PAYROLL_EXPORT, 'GET', "runs/{$draft['ref']}/export"], [Permissions::PAYROLL_EXPORT, 'GET', "runs/{$final['ref']}/payments"], [Permissions::PAYROLL_EXPORT, 'GET', 'reports/export'],
            [Permissions::PAYROLL_SETUP, 'PUT', 'settings'], [Permissions::PAYROLL_SETUP, 'POST', 'items'], [Permissions::PAYROLL_SETUP, 'POST', 'schedules'],
            [Permissions::PAYROLL_REQUESTS, 'POST', "loans/{$loan->id}/decide"],
        ];
        $opens = fn (User $user, array $door) => $this->as($user, $door[1], $door[2], $door[3] ?? [])->baseResponse->getStatusCode() !== 403;

        foreach ([$this->accountant, $this->admin] as $person) {
            foreach ([null, ...Permissions::OWNER_GIVES] as $given) {
                Cache::flush(); // The rate limits are not what this is about.
                $this->give($given ? [$given] : [], $person);
                $has = $given ? Permissions::normalize([$given]) : [];
                foreach ($doors as $door) {
                    $this->assertSame(in_array($door[0], $has, true), $opens($person, $door), ($given ?? 'nothing')." and {$door[1]} {$door[2]} for {$person->name}");
                }
            }
        }
    }

    public function test_only_the_submitter_or_an_approver_takes_a_submitted_payroll_back(): void
    {
        $this->give([Permissions::PAYROLL_MANAGE], $this->accountant);
        $this->give([Permissions::PAYROLL_MANAGE], $this->admin);
        $submitted = $this->step('submit', $this->draft(), $this->accountant)->assertOk()->json('payroll');
        $this->as($this->admin, 'GET', 'runs/'.$submitted['ref'])->assertJsonPath('payroll.can.send_back', false);
        $this->step('send-back', $submitted, $this->admin)->assertForbidden();
        $this->step('send-back', $submitted, $this->accountant)->assertOk()->assertJsonPath('payroll.status', 'draft');
    }

    public function test_everyone_else_sees_only_their_own_and_only_once_it_is_out(): void
    {
        $this->salary($this->admin, 111_111);
        $payroll = $this->draft();
        $slips = Payslip::query()->get()->keyBy('user_id');
        $ref = fn (User $user) => $this->slipOf($payroll, $user)['ref'];

        $this->as($this->worker, 'GET', 'payslips/'.$ref($this->worker))->assertNotFound();
        $payroll = $this->approved($payroll);
        $this->as($this->worker, 'GET', 'payslips/'.$ref($this->worker))->assertNotFound();
        $this->step('pay', $payroll, null, ['paid_on' => '2026-12-01'])->assertOk();
        $this->as($this->worker, 'GET', 'payslips/'.$ref($this->worker))->assertOk();
        $this->as($this->worker, 'GET', 'payslips/'.$ref($this->admin))->assertNotFound();
        $this->as($this->admin, 'GET', "payslips/{$ref($this->worker)}/pdf")->assertNotFound();
        $this->as($this->worker, 'GET', 'payslips/'.$slips[$this->worker->id]->id)->assertNotFound();

        // No sign of how it was prepared.
        $slip = $this->as($this->worker, 'GET', 'payslips/'.$ref($this->worker))->json('payslip');
        $this->assertSame([], array_intersect(['problems', 'terms', 'account', 'changes', 'rate'], array_keys($slip)));
    }

    public function test_nobody_but_the_owner_decides_on_their_own_request(): void
    {
        $this->give([Permissions::PAYROLL_REQUESTS], $this->accountant);
        $this->salary($this->accountant, 100_000);
        $this->salary($this->owner, 100_000);
        $ask = fn (User $user) => $this->as($user, 'POST', 'loans', ['kind' => 'advance', 'amount' => 10_000, 'installments' => 1])->assertCreated()->json('loan.id');
        $yes = ['approve' => true, 'amount' => 10_000, 'installments' => 1, 'with_payroll' => true];
        $own = $ask($this->accountant);
        $theirs = $ask($this->worker);
        $owners = $ask($this->owner);

        $this->as($this->accountant, 'POST', "loans/{$own}/decide", $yes)->assertForbidden();
        $list = $this->as($this->accountant, 'GET', 'requests')->assertOk();
        $this->assertSame([$own => false, $theirs => true, $owners => true], collect($list->json('loans'))->pluck('can_decide', 'id')->sortKeys()->all());
        // Deciding does not tell them what anyone earns.
        $this->assertStringNotContainsString((string) self::SALARY, $list->getContent());
        $members = fn (User $user) => $this->actingAs($user)->getJson("/api/workspaces/{$this->workspace->slug}/members")->json('payroll');
        $this->assertSame(['enabled' => true, 'waiting' => 2], $members($this->accountant));
        $this->assertSame(['enabled' => true, 'waiting' => 0], $members($this->worker));
        $this->as($this->accountant, 'POST', "loans/{$theirs}/decide", $yes)->assertOk();
        $this->as($this->owner, 'POST', "loans/{$owners}/decide", $yes)->assertOk();
    }

    public function test_bank_numbers_are_whole_only_for_whoever_prepares_payroll(): void
    {
        $this->as($this->owner, 'PUT', "people/{$this->worker->id}/account", ['method' => 'bank', 'account_number' => 'AE070331234567890123456'])->assertOk();
        $this->give([Permissions::PAYROLL_VIEW], $this->accountant);
        $this->as($this->accountant, 'GET', "people/{$this->worker->id}")->assertJsonPath('account.account_number', '••••3456');
        $this->give([Permissions::PAYROLL_MANAGE], $this->accountant);
        $this->as($this->accountant, 'GET', "people/{$this->worker->id}")->assertJsonPath('account.account_number', 'AE070331234567890123456');
        // Not even the person changes it.
        $this->as($this->worker, 'PUT', "people/{$this->worker->id}/account", ['method' => 'cash'])->assertForbidden();
    }

    public function test_one_company_reaches_nothing_of_another(): void
    {
        $payroll = $this->draft();
        $stranger = User::factory()->create();
        $other = app(WorkspaceProvisioner::class)->create($stranger, 'Southwind', 'Asia/Dubai');
        $url = "/api/workspaces/{$other->slug}/payroll/";
        $this->actingAs($stranger)->getJson($url.'runs')->assertNotFound(); // Off there.
        $this->actingAs($stranger)->putJson($url.'settings', ['enabled' => true])->assertOk();

        foreach (['runs/'.$payroll['ref'], 'payslips/'.$payroll['slips'][0]['ref'], "people/{$this->worker->id}", "runs/{$payroll['ref']}/export"] as $path) {
            $this->actingAs($stranger)->getJson($url.$path)->assertNotFound();
        }
        $this->actingAs($stranger)->postJson($url."people/{$this->worker->id}/terms", [])->assertNotFound();
        $this->actingAs($stranger)->postJson($url."runs/{$payroll['ref']}/submit", ['version' => $payroll['version']])->assertNotFound();
        $this->actingAs($stranger)->postJson($url.'runs', ['kind' => 'extra', 'name' => 'X', 'pay_on' => '2026-12-01', 'people' => [$this->worker->id]])->assertUnprocessable();
        $this->actingAs($stranger)->getJson("/api/workspaces/{$this->workspace->slug}/payroll/runs")->assertForbidden();
    }

    public function test_an_amount_is_in_no_log_push_event_or_readable_column(): void
    {
        $said = new \ArrayObject;
        $listen = fn (string $class, string $method) => $this->partialMock($class, fn (MockInterface $mock) => $mock->shouldReceive($method)->andReturnUsing(function (mixed ...$what) use ($said) {
            $said[] = json_encode($what);
        }));
        $listen(WebPushNotifier::class, 'tell');
        $listen(NativePushNotifier::class, 'tell');
        $listen(AblyPublisher::class, 'announce');
        // The controllers of setUp() still have the real ones.
        collect(Route::getRoutes()->getRoutes())->each->flushController();

        $secret = 'AE070331234567890123456';
        $this->as($this->owner, 'PUT', "people/{$this->worker->id}/account", ['method' => 'bank', 'account_number' => $secret])->assertOk();
        $this->give([Permissions::PAYROLL_MANAGE], $this->accountant);
        $payroll = $this->draft(by: $this->accountant);
        $payroll = $this->as($this->accountant, 'POST', "runs/{$payroll['ref']}/entries", ['people' => [$this->worker->id], 'kind' => 'earning', 'label' => 'Secret bonus', 'amount' => 98_765, 'note' => 'Because of the merger'])->json('payroll');
        $payroll = $this->as($this->accountant, 'POST', "runs/{$payroll['ref']}/entries", ['people' => [$this->worker->id], 'kind' => 'deduction', 'label' => 'Broken window', 'amount' => 76_543])->json('payroll');
        $slip = collect($payroll['slips'])->firstWhere('user.id', $this->worker->id);
        $payroll = $this->as($this->accountant, 'POST', "runs/{$payroll['ref']}/slips/{$slip['id']}/agree", ['version' => $payroll['version'], 'line' => collect($slip['lines'])->firstWhere('label', 'Broken window')['key'], 'amount' => 43_219, 'reason' => 'It was the storm'])->assertOk()->json('payroll');
        $this->as($this->owner, 'POST', 'deductions/'.PayrollAdjustment::query()->sole()->id.'/decide', ['approve' => true, 'was' => 76_543, 'note' => 'Insured anyway'])->assertOk();
        $payroll = $this->as($this->accountant, 'GET', 'runs/'.$payroll['ref'])->json('payroll');
        $payroll = $this->step('submit', $payroll, $this->accountant)->json('payroll');
        $this->step('pay', $this->step('approve', $payroll)->json('payroll'), $this->accountant, ['paid_on' => '2026-12-01', 'reference' => 'REF-4711'])->assertOk();
        $this->as($this->worker, 'POST', 'loans', ['kind' => 'loan', 'amount' => 87_654, 'installments' => 1, 'reason' => 'Hospital'])->assertCreated();

        $texts = implode("\n", $said->getArrayCopy());
        $this->assertStringContainsString('Your payslip is ready', $texts);
        $this->assertStringContainsString('payroll.changed', $texts);
        $rows = collect(['pay_terms', 'pay_accounts', 'payrolls', 'payslips', 'payroll_entries', 'payroll_adjustments', 'pay_loans', 'pay_loan_payments'])->map(fn (string $table) => DB::table($table)->get()->toJson())->implode("\n");
        $audit = AuditEvent::query()->get()->toJson();
        $this->assertStringContainsString('payroll.salary_changed', $audit);
        foreach ([(string) self::SALARY, '98765', '7753086', '87654', $secret, 'merger', 'Hospital', 'Secret bonus', 'REF-4711', 'Broken window', '76543', '43219', 'storm', 'Insured'] as $private) {
            foreach (['push or event' => $texts, 'audit log' => $audit, 'database' => $rows] as $where => $text) {
                $this->assertStringNotContainsString($private, $text, "{$private} is in the {$where}");
            }
        }
    }

    public function test_a_submitted_payroll_waits_on_the_approvals_page_of_whoever_may_approve_it(): void
    {
        $this->give([Permissions::PAYROLL_MANAGE, Permissions::PAYROLL_APPROVE], $this->accountant);
        $payroll = $this->step('submit', $this->draft(by: $this->accountant), $this->accountant)->assertOk()->json('payroll');
        $waiting = fn (User $person) => $this->actingAs($person)->getJson("/api/workspaces/{$this->workspace->slug}/approvals")->assertOk()->json('items');

        $this->assertSame([], $waiting($this->accountant), 'Nobody approves what they submitted.');
        $this->assertSame([], $waiting($this->admin), 'An admin does not have payroll by being one.');
        $this->assertSame(['payroll', $payroll['ref']], [$waiting($this->owner)[0]['kind'], $waiting($this->owner)[0]['data']['ref']]);

        $this->step('approve', $payroll)->assertOk();
        $this->assertSame([], $waiting($this->owner));
        $this->assertSame(0, Notice::query()->where('user_id', $this->owner->id)->whereNull('read_at')->count());
    }

    /** What it has of pay is in AssistantModulesTest: one's own payslips and requests. Nothing here reads anyone else's. */
    public function test_the_assistant_has_no_tool_for_payroll_itself(): void
    {
        $source = file_get_contents((new \ReflectionClass(Toolbox::class))->getFileName());
        $this->assertDoesNotMatchRegularExpression('/payroll\.|bank (detail|account)|pay_terms|deduction|settlement|_runs?\b/i', $source);
        preg_match_all("/'((?:get|find|list|suggest)_[a-z_]+)' => \\[/", $source, $tools);
        $this->assertSame(['get_my_pay', 'get_my_payslip', 'suggest_loan_request'], array_values(array_filter($tools[1], fn (string $tool) => preg_match('/pay|loan/', $tool) === 1)));
    }

    public function test_deleting_an_account_leaves_the_payslips_and_takes_the_rest(): void
    {
        Storage::fake('local');
        $this->as($this->owner, 'PUT', "people/{$this->worker->id}/account", ['method' => 'cash'])->assertOk();
        $this->actingAs($this->worker)->post("/api/workspaces/{$this->workspace->slug}/payroll/expenses", [
            'category' => 'Meals', 'spent_on' => '2026-11-20', 'currency' => 'USD', 'amount' => 500, 'receipt' => UploadedFile::fake()->image('r.png'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $payroll = $this->step('pay', $this->approved($this->draft()), null, ['paid_on' => '2026-12-01'])->json('payroll');

        $copy = $this->actingAs($this->worker)->getJson('/api/me/export')->assertOk()->json('payroll');
        $this->assertSame([self::SALARY, self::SALARY, 500], [$copy['salary'][0]['amount'], $copy['payslips'][0]['totals']['net'], $copy['expenses'][0]['amount']]);
        $this->assertNotEmpty(Storage::disk('local')->allFiles('receipts'));

        $this->actingAs($this->worker)->deleteJson('/api/me', ['password' => 'password'])->assertOk();
        $this->assertSame([0, 0, 0], [PayTerm::query()->count(), PayAccount::query()->count(), ExpenseClaim::query()->count()]);
        $this->assertSame([], Storage::disk('local')->allFiles('receipts'));
        $this->as($this->owner, 'GET', 'runs/'.$payroll['ref'])->assertJsonPath('payroll.slips.0.user.name', 'Wade Watts')->assertJsonPath('payroll.totals.net', self::SALARY);
        $this->as($this->owner, 'GET', 'reports?year=2026')->assertJsonPath('people.0.name', 'Wade Watts');
    }

    public function test_nothing_is_reachable_while_payroll_is_off(): void
    {
        $this->as($this->owner, 'PUT', 'settings', ['enabled' => false])->assertOk();
        foreach (['mine', 'runs', 'people', 'requests', 'reports'] as $path) {
            $this->as($this->owner, 'GET', $path)->assertNotFound();
        }
        $this->as($this->worker, 'POST', 'loans', ['kind' => 'loan', 'amount' => 1, 'installments' => 1])->assertNotFound();
        $this->as($this->owner, 'GET', 'settings')->assertOk()->assertJsonPath('enabled', false);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssistantAction;
use App\Models\AssistantSetting;
use App\Models\Letter;
use App\Models\LetterTemplate;
use App\Models\Notice;
use App\Models\PayLoan;
use App\Models\Payslip;
use App\Models\SupplyRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PayrollOffice;
use Tests\Support\ScriptedModel;
use Tests\Support\WatchesTables;
use Tests\TestCase;

/**
 * The assistant and the parts a company turns on: pay, assets, supplies and HR letters. It reads only
 * what is the person's own, suggests only what they could ask for themself, and decides on nothing.
 */
class AssistantModulesTest extends TestCase
{
    use PayrollOffice, RefreshDatabase, WatchesTables;

    private const SALARY = 7_654_321;

    private const OTHER_SALARY = 9_182_736;

    private const PAY = ['get_my_pay', 'get_my_payslip', 'suggest_loan_request'];

    private const ASSETS = ['get_my_assets', 'suggest_asset_problem'];

    private const SUPPLIES = ['get_my_supplies', 'suggest_supplies_request', 'suggest_supplies_received', 'suggest_supplies_cancellation'];

    private const LETTERS = ['get_my_letters', 'suggest_letter_request'];

    private ScriptedModel $model;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Storage::fake('local');
        $this->openPayroll();
        $this->salary($this->worker, self::SALARY);
        $this->salary($this->accountant, self::OTHER_SALARY);
        AssistantSetting::query()->create(['workspace_id' => $this->workspace->id, 'enabled' => true, 'provider' => 'claude', 'model' => 'claude-opus-5-6', 'daily_messages' => 50, 'api_keys' => ['claude' => 'sk-test-verysecretverysecret']]);
        $this->model = ScriptedModel::install();
    }

    /** Adding a tool is a decision about safety. Read Rules.md → Assistant before you change these lists. */
    public function test_the_tools_of_a_part_are_there_only_while_it_is_on(): void
    {
        $of = fn (User $user) => array_values(array_filter($this->offered($user), fn (string $tool) => in_array($tool, [...self::PAY, ...self::ASSETS, ...self::SUPPLIES, ...self::LETTERS], true)));

        $this->assertEqualsCanonicalizing(self::PAY, $of($this->worker));
        $this->turnOn('assets', 'supplies', 'hr');
        $this->assertEqualsCanonicalizing([...self::PAY, ...self::ASSETS, ...self::SUPPLIES, ...self::LETTERS], $of($this->worker));
        // Nobody gets more of these by their role: they are about one's own.
        $this->assertEqualsCanonicalizing($of($this->worker), $of($this->owner));

        $this->as($this->owner, 'PUT', 'settings', ['enabled' => false])->assertOk();
        $this->set('hr/settings', ['features' => ['dashboard']]);
        // The owner has every permission, also of a part that is off.
        $this->assertEqualsCanonicalizing([...self::ASSETS, ...self::SUPPLIES], $of($this->owner));

        $this->look($this->owner, 'get_my_pay');
        $this->assertSame('{"error":"There is no such tool."}', $this->model->lastResult());

        // The whole list, so that a tool nobody wrote down here does not go unseen.
        $this->as($this->owner, 'PUT', 'settings', ['enabled' => true])->assertOk();
        $this->set('hr/settings', ['features' => ['letters']]);
        $all = $this->offered($this->worker);
        $this->as($this->owner, 'PUT', 'settings', ['enabled' => false])->assertOk();
        foreach (['assets', 'supplies', 'hr'] as $part) {
            $this->set("{$part}/settings", ['enabled' => false]);
        }
        $none = $this->offered($this->worker);
        $this->assertCount(16, $none, 'What everyone has is in AssistantTest.');
        $this->assertEqualsCanonicalizing([...self::PAY, ...self::ASSETS, ...self::SUPPLIES, ...self::LETTERS], array_values(array_diff($all, $none)));
    }

    public function test_someone_reads_their_own_pay_and_nobody_elses(): void
    {
        $draft = $this->draft('2026-10-10');
        $this->as($this->owner, 'POST', "runs/{$draft['ref']}/entries", ['people' => [$this->worker->id], 'kind' => 'earning', 'label' => 'Bonus', 'amount' => 1000, 'note' => 'NOTE-PRIVATE'])->assertSuccessful();
        $payroll = $this->approved($this->as($this->owner, 'GET', "runs/{$draft['ref']}")->json('payroll'));
        $this->step('pay', $payroll, null, ['paid_on' => '2026-11-30'])->assertOk();
        $mine = Payslip::query()->where('user_id', $this->worker->id)->sole();
        PayLoan::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->worker->id, 'kind' => 'loan', 'status' => 'pending', 'currency' => 'USD', 'amount' => 120_000, 'installments' => 3, 'reason' => 'REASON-PRIVATE', 'created_by' => $this->worker->id]);
        PayLoan::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->accountant->id, 'kind' => 'loan', 'status' => 'pending', 'currency' => 'USD', 'amount' => 333_300, 'installments' => 1, 'created_by' => $this->accountant->id]);

        $pay = $this->look($this->worker, 'get_my_pay');
        $this->assertCount(1, $pay['payslips']);
        $this->assertSame('USD 76,553.21', $pay['payslips'][0]['net_pay']);
        $this->assertSame(['USD 1,200.00'], array_column($pay['advances_and_loans'], 'amount'));

        $slip = $this->look($this->worker, 'get_my_payslip', ['payslip' => $pay['payslips'][0]['payslip']]);
        $this->assertSame('USD 76,553.21', $slip['totals']['net']);
        $this->assertContains('USD 76,543.21', array_column($slip['lines'], 'amount'));
        // A line someone added by hand: its name and amount, never the note on it.
        $this->assertSame(['USD 10.00'], array_column(array_filter($slip['lines'], fn (array $line) => $line['what'] === 'Bonus'), 'amount'));
        $this->assertStringNotContainsString('NOTE-PRIVATE', $this->model->lastResult());
        $this->assertNull($mine->fresh()->seen_at, 'Asking the assistant is not opening the payslip.');

        // Whoever sees payroll opens anyone's payslip on its page. Not here.
        $told = $this->model->lastResult().json_encode($pay);
        foreach ([$this->owner, $this->accountant] as $other) {
            $this->look($other, 'get_my_payslip', ['payslip' => $pay['payslips'][0]['payslip']]);
            $this->assertStringContainsString('"error"', $this->model->lastResult());
            $this->assertStringNotContainsString('76,5', $this->model->lastResult());
        }
        foreach (['91,827', '3,333', 'REASON-PRIVATE', $this->accountant->name] as $secret) {
            $this->assertStringNotContainsString($secret, $told);
        }
    }

    public function test_an_advance_is_suggested_within_what_the_company_allows(): void
    {
        $this->rules(['loans' => false]);
        $this->look($this->worker, 'suggest_loan_request', ['kind' => 'advance', 'amount' => 500]);
        $this->assertStringContainsString('"error"', $this->model->lastResult(), 'The company does not offer them.');

        $this->rules(['loans' => true, 'loan_max' => 200_000, 'loan_installments' => 6]);
        $this->look($this->worker, 'suggest_loan_request', ['kind' => 'loan', 'amount' => 2000.01, 'installments' => 2]);
        $this->assertStringContainsString('USD 2,000.00', $this->model->lastResult());
        $this->look($this->worker, 'suggest_loan_request', ['kind' => 'loan', 'amount' => 900, 'installments' => 7]);
        $this->assertStringContainsString('"error"', $this->model->lastResult());

        $card = $this->suggested($this->worker, 'suggest_loan_request', ['kind' => 'loan', 'amount' => 1500.5, 'installments' => 3, 'reason' => 'Rent', 'user_id' => $this->accountant->id]);
        $this->assertSame('Ask for a loan', $card['title']);
        $this->assertSame(['Amount' => 'USD 1,500.50', 'Paid back' => 'From 3 payslips, USD 500.17 each', 'Reason' => 'Rent', 'Goes to' => 'Whoever decides on pay requests'], $this->lines($card));
        $this->assertSame(['kind' => 'loan', 'amount' => 150_050, 'installments' => 3, 'reason' => 'Rent'], $card['input']);
        $this->assertSame(0, PayLoan::query()->count());

        $this->as($this->worker, 'POST', 'loans', $card['input'])->assertCreated();
        $this->assertSame([$this->worker->id, 150_050], [PayLoan::query()->sole()->user_id, PayLoan::query()->sole()->amount]);
    }

    public function test_supplies_are_someones_own_from_asking_to_receiving(): void
    {
        $this->turnOn('supplies');
        $this->actingAs($this->accountant)->postJson($this->url('supplies'), ['items' => [['name' => 'SECRET-TONER']]])->assertCreated();

        $card = $this->suggested($this->worker, 'suggest_supplies_request', ['items' => [['name' => 'Coffee', 'quantity' => 5, 'urgency' => 'high', 'remarks' => 'Ground'], ['name' => 'Pens']]]);
        $this->assertSame('Ask for supplies', $card['title']);
        $this->assertSame("5 × Coffee, high urgency (Ground)\n1 × Pens", $this->lines($card)['Items']);
        $this->assertSame($this->owner->name, $this->lines($card)['Goes to']);
        $this->assertSame(1, SupplyRequest::query()->count());
        $ref = $this->actingAs($this->worker)->postJson($this->url('supplies'), $card['input'])->assertCreated()->json('request.ref');

        $mine = $this->look($this->worker, 'get_my_supplies');
        $this->assertSame([$ref], array_column($mine['my_requests'], 'request'));
        $this->assertStringNotContainsString('SECRET-TONER', $this->model->lastResult());

        $theirs = $this->actingAs($this->accountant)->getJson($this->url('supplies'))->json('requests.0.ref');
        foreach ([['suggest_supplies_received', $ref], ['suggest_supplies_cancellation', $theirs], ['suggest_supplies_received', $theirs]] as [$tool, $request]) {
            $this->look($this->worker, $tool, ['request' => $request]);
            $this->assertStringContainsString('"error"', $this->model->lastResult(), "{$tool} {$request}");
            // Also not for the owner, who could do it on the page: here it is about one's own.
            $this->look($this->owner, $tool, ['request' => $ref]);
            $this->assertStringContainsString('"error"', $this->model->lastResult(), "{$tool} for the owner");
        }

        $this->actingAs($this->owner)->postJson($this->url("supplies/{$ref}/decide"), ['approve' => true])->assertOk();
        // Now the owner could cancel it on its page. Not here, where it is about one's own.
        $this->look($this->owner, 'suggest_supplies_cancellation', ['request' => $ref]);
        $this->assertStringContainsString('"error"', $this->model->lastResult());
        $this->assertNotEmpty($this->suggested($this->worker, 'suggest_supplies_cancellation', ['request' => $ref])['input']);
        $this->actingAs($this->owner)->postJson($this->url("supplies/{$ref}/issue"))->assertOk();
        $card = $this->suggested($this->worker, 'suggest_supplies_received', ['request' => $ref]);
        $this->assertSame(['request' => $ref], $card['input']);
        $this->assertSame(SupplyRequest::ISSUED, SupplyRequest::query()->where('user_id', $this->worker->id)->sole()->status);
        $this->actingAs($this->worker)->postJson($this->url("supplies/{$ref}/receive"))->assertOk();
    }

    public function test_a_supplies_request_can_be_cancelled_while_nothing_was_handed_over(): void
    {
        $this->turnOn('supplies');
        $ref = $this->actingAs($this->worker)->postJson($this->url('supplies'), ['items' => [['name' => 'Coffee']]])->assertCreated()->json('request.ref');

        $card = $this->suggested($this->worker, 'suggest_supplies_cancellation', ['request' => $ref]);
        $this->assertSame('Cancel a supplies request', $card['title']);
        $this->assertSame(SupplyRequest::PENDING, SupplyRequest::query()->sole()->status);
        $this->actingAs($this->worker)->postJson($this->url("supplies/{$ref}/cancel"))->assertOk();
    }

    public function test_someone_sees_what_they_have_and_reports_a_problem_with_it(): void
    {
        $this->turnOn('assets');
        $add = fn (User $for, string $name) => $this->actingAs($this->owner)->postJson($this->url('assets'), ['name' => $name, 'serial' => 'SN-'.$for->id, 'supplier' => 'SECRET-SUPPLIER', 'price' => 123_456, 'currency' => 'USD', 'user_id' => $for->id])->assertCreated()->json('asset.ref');
        $mine = $add($this->worker, 'Dell laptop');
        $theirs = $add($this->accountant, 'SECRET-PHONE');

        $items = $this->look($this->worker, 'get_my_assets');
        $this->assertSame([$mine], array_column($items['list'], 'asset'));
        foreach (['SECRET', '1,234', '123456', $this->accountant->name] as $secret) {
            $this->assertStringNotContainsString($secret, $this->model->lastResult());
        }

        // Someone who manages assets can report for anyone on the page. Here only for what they have.
        foreach ([[$this->worker, $theirs], [$this->owner, $mine], [$this->worker, 'v1.nothing']] as [$person, $asset]) {
            $this->look($person, 'suggest_asset_problem', ['asset' => $asset, 'problem' => 'Broken']);
            $this->assertStringContainsString('"error"', $this->model->lastResult());
        }

        $card = $this->suggested($this->worker, 'suggest_asset_problem', ['asset' => $mine, 'problem' => 'The screen flickers']);
        $this->assertSame('Report a problem', $card['title']);
        $this->assertSame('The screen flickers', $this->lines($card)['Problem']);
        $this->assertStringContainsString('Dell laptop', $this->lines($card)['Item']);
        $this->assertNull(Asset::query()->where('user_id', $this->worker->id)->sole()->problem);
        $this->actingAs($this->worker)->postJson($this->url("assets/{$mine}/problem"), ['problem' => $card['input']['problem']])->assertOk();
        $this->assertSame('The screen flickers', Asset::query()->where('user_id', $this->worker->id)->sole()->problem);
    }

    public function test_someone_asks_for_a_letter_and_never_reads_one_here(): void
    {
        $this->turnOn('hr');
        $template = fn (string $name) => LetterTemplate::query()->where('workspace_id', $this->workspace->id)->where('name', $name)->value('id');
        $this->actingAs($this->owner)->postJson($this->url('hr/letters'), ['user_id' => $this->worker->id, 'name' => 'SECRET-INVESTIGATION', 'body' => 'BODY-PRIVATE', 'shared' => false])->assertCreated();
        $this->actingAs($this->owner)->postJson($this->url('hr/letters'), ['user_id' => $this->worker->id, 'name' => 'Experience', 'body' => 'BODY-PRIVATE', 'shared' => true])->assertCreated();
        $this->actingAs($this->worker)->postJson($this->url('hr/letters/ask'), ['template_id' => $template('Salary certificate'), 'purpose' => 'PURPOSE-PRIVATE'])->assertCreated();

        $letters = $this->look($this->worker, 'get_my_letters');
        $this->assertEqualsCanonicalizing(['Experience', 'Salary certificate'], array_column($letters['my_letters'], 'letter'));
        $this->assertContains('Employment certificate', array_column($letters['letters_i_can_ask_for'], 'name'));
        $this->assertNotContains('Warning letter', array_column($letters['letters_i_can_ask_for'], 'name'));
        foreach (['SECRET', 'PRIVATE'] as $secret) {
            $this->assertStringNotContainsString($secret, $this->model->lastResult());
        }

        // One that only HR starts cannot be asked for.
        $this->look($this->worker, 'suggest_letter_request', ['letter_id' => $template('Warning letter')]);
        $this->assertStringContainsString('"error"', $this->model->lastResult());

        $card = $this->suggested($this->worker, 'suggest_letter_request', ['letter_id' => $template('Employment certificate'), 'addressed_to' => 'Emirates NBD', 'purpose' => 'A loan']);
        $this->assertSame(['Letter' => 'Employment certificate', 'Addressed to' => 'Emirates NBD', 'Needed for' => 'A loan', 'Goes to' => 'HR, who write it and tell you when it is ready'], $this->lines($card));
        $this->assertSame(3, Letter::query()->count());
        $this->actingAs($this->worker)->postJson($this->url('hr/letters/ask'), $card['input'])->assertCreated();
    }

    public function test_what_waits_for_someone_is_counted_and_not_told(): void
    {
        $this->turnOn('supplies');
        $this->rules(['loans' => true]);
        $this->as($this->worker, 'POST', 'loans', ['kind' => 'advance', 'amount' => 98_765, 'installments' => 1, 'reason' => 'REASON-PRIVATE'])->assertCreated();
        $this->actingAs($this->worker)->postJson($this->url('supplies'), ['items' => [['name' => 'SECRET-TONER']]])->assertCreated();

        $waiting = $this->look($this->owner, 'get_waiting_for_me');
        $this->assertSame(2, $waiting['waiting_for_my_decision']['count']);
        $this->assertSame(['advances and loans' => 1, 'supplies requests' => 1], $waiting['waiting_for_my_decision']['by_kind']);
        $this->assertGreaterThan(0, $waiting['told_and_not_read_yet']['count']);
        foreach (['SECRET', 'PRIVATE', '987', '98,7'] as $secret) {
            $this->assertStringNotContainsString($secret, $this->model->lastResult());
        }

        // Nothing of the feed goes through the assistant, not even what the bell says about it.
        $before = $this->look($this->worker, 'get_waiting_for_me')['told_and_not_read_yet']['count'];
        Notice::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->worker->id, 'type' => 'feed', 'body' => 'FEED-NOTICE', 'url' => '/x', 'tag' => 'feed-1']);
        $mine = $this->look($this->worker, 'get_waiting_for_me');
        $this->assertSame($before, $mine['told_and_not_read_yet']['count']);
        $this->assertSame(0, $mine['waiting_for_my_decision']['count']);
        $this->assertStringNotContainsString('FEED-NOTICE', $this->model->lastResult());
    }

    public function test_none_of_these_tools_changes_anything(): void
    {
        $this->turnOn('assets', 'supplies', 'hr');
        $this->rules(['loans' => true]);
        $this->step('pay', $this->approved($this->draft('2026-10-10')), null, ['paid_on' => '2026-11-30'])->assertOk();
        $asset = $this->actingAs($this->owner)->postJson($this->url('assets'), ['name' => 'Laptop', 'user_id' => $this->worker->id])->assertCreated()->json('asset.ref');
        $request = $this->actingAs($this->worker)->postJson($this->url('supplies'), ['items' => [['name' => 'Coffee']]])->assertCreated()->json('request.ref');
        $calls = [
            'get_waiting_for_me' => [], 'get_my_pay' => [], 'get_my_payslip' => ['payslip' => $this->actingAs($this->worker)->getJson($this->url('payroll/mine'))->json('payslips.0.ref')],
            'get_my_assets' => [], 'get_my_supplies' => [], 'get_my_letters' => [],
            'suggest_loan_request' => ['kind' => 'advance', 'amount' => 100],
            'suggest_supplies_request' => ['items' => [['name' => 'Pens']]],
            'suggest_supplies_cancellation' => ['request' => $request],
            'suggest_asset_problem' => ['asset' => $asset, 'problem' => 'Broken'],
            'suggest_letter_request' => ['letter_id' => LetterTemplate::query()->where('on_request', true)->value('id')],
        ];
        // The first request marks the person as seen. That is the app's doing, not a tool's.
        $this->actingAs($this->worker)->getJson($this->url('members'))->assertOk();
        $before = $this->everythingElse();

        foreach ($calls as $tool => $input) {
            $this->look($this->worker, $tool, $input);
            $this->assertStringNotContainsString('"error"', $this->model->lastResult(), $tool);
        }

        $this->assertSame($before, $this->everythingElse());
        $this->assertSame(5, AssistantAction::query()->where('status', AssistantAction::PENDING)->count());
    }

    public function test_the_model_is_told_which_pages_this_company_has(): void
    {
        $this->look($this->worker, 'get_my_pay');
        $system = $this->model->asked[0]->system;
        $this->assertStringContainsString("/w/{$this->workspace->slug}/payroll?tab=mine", $system);
        $this->assertStringNotContainsString('/supplies', $system);

        $this->turnOn('supplies');
        $this->look($this->worker, 'get_my_pay');
        $this->assertStringContainsString("/w/{$this->workspace->slug}/supplies", end($this->model->asked)->system);
    }

    // ---- helpers ---------------------------------------------------------------------------------

    private function turnOn(string ...$parts): void
    {
        foreach ($parts as $part) {
            $this->set("{$part}/settings", ['enabled' => true]);
        }
    }

    private function set(string $path, array $data): void
    {
        $this->actingAs($this->owner)->putJson($this->url($path), $data)->assertOk();
    }

    private function url(string $path): string
    {
        return "/api/workspaces/{$this->workspace->slug}/{$path}";
    }

    /** @return list<array<string, mixed>> */
    private function talk(User $user): array
    {
        // Many questions in one test are not what the limit per minute is about.
        $this->withoutMiddleware(ThrottleRequests::class);
        $answer = $this->actingAs($user, 'sanctum')->postJson($this->url('assistant/messages'), ['text' => 'Please'])->assertOk()->streamedContent();

        return array_map(fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), explode("\n", trim($answer)));
    }

    /** @return list<string> */
    private function offered(User $user): array
    {
        $this->model->says('Hello.');
        $this->talk($user);

        return array_column(end($this->model->asked)->tools, 'name');
    }

    /** What the model was given back, or [] when it was refused. */
    private function look(User $user, string $tool, array $input = []): array
    {
        $this->model->calls($tool, $input)->says('Here you are.');
        $this->talk($user);

        return json_decode($this->model->lastResult(), true)['result'] ?? [];
    }

    /** @return array<string, mixed> */
    private function suggested(User $user, string $tool, array $input): array
    {
        $this->model->calls($tool, $input)->says('Ready.');

        return collect($this->talk($user))->firstWhere('type', 'action')['action'];
    }

    /** @return array<string, string> */
    private function lines(array $card): array
    {
        return collect($card['lines'])->pluck('value', 'label')->all();
    }
}

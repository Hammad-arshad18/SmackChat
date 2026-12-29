<?php

namespace Tests\Feature;

use App\Models\AssistantSetting;
use App\Models\AuditEvent;
use App\Models\Departure;
use App\Models\EmployeeDocument;
use App\Models\EmployeeRecord;
use App\Models\HrSetting;
use App\Models\Letter;
use App\Models\LetterTemplate;
use App\Models\Notice;
use App\Models\PayslipDesign;
use App\Models\User;
use App\Services\AblyPublisher;
use App\Services\Assistant\ProviderFailure;
use App\Services\Hr\LetterText;
use App\Services\Hr\LetterWriter;
use App\Services\Paper;
use App\Services\WorkspaceProvisioner;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\Support\PayrollOffice;
use Tests\Support\ScriptedModel;
use Tests\TestCase;

/** HR management, part by part. It is Tuesday 1 December 2026, noon in Dubai. */
class HrTest extends TestCase
{
    use PayrollOffice;
    use RefreshDatabase;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openPayroll();
        $this->hr = User::factory()->create(['name' => 'Nadia Karim', 'title' => 'HR officer']);
        app(WorkspaceProvisioner::class)->admit($this->workspace, $this->hr, 'member');
        $this->give([Permissions::EMPLOYEES_VIEW, Permissions::EMPLOYEES_EDIT, Permissions::HR_DASHBOARD, Permissions::HR_LETTERS, Permissions::HR_OFFBOARDING, Permissions::HR_SETUP], $this->hr);
        $this->set(['enabled' => true])->assertOk();
    }

    // ---- switches --------------------------------------------------------------------------------

    public function test_a_company_starts_without_it_and_turns_each_part_on_by_itself(): void
    {
        $other = app(WorkspaceProvisioner::class)->create($this->owner, 'Chat only', 'UTC');
        $this->actingAs($this->owner)->getJson("/api/workspaces/{$other->slug}")->assertJsonPath('workspace.hr', ['enabled' => false, 'features' => []]);
        $this->actingAs($this->owner)->getJson("/api/workspaces/{$other->slug}/hr/overview")->assertNotFound();

        $parts = ['dashboard' => 'overview', 'reminders' => 'expiries', 'letters' => 'letters', 'offboarding' => 'departures', 'gratuity' => 'gratuity'];
        foreach ($parts as $feature => $path) {
            $this->hr($this->owner, 'GET', $path)->assertOk();
            $this->set(['features' => array_values(array_diff(HrSetting::FEATURES, [$feature]))])->assertOk();
            $this->hr($this->owner, 'GET', $path)->assertNotFound();
            $this->actingAs($this->owner)->getJson($this->url('members'))->assertJsonPath('hr.features', array_values(array_diff(HrSetting::FEATURES, [$feature])));
        }

        $this->set(['features' => HrSetting::FEATURES, 'enabled' => false])->assertOk();
        foreach ($parts as $path) {
            $this->hr($this->owner, 'GET', $path)->assertNotFound();
        }
        // What was chosen is there again when it is turned on.
        $this->set(['enabled' => true])->assertOk()->assertJsonPath('features', HrSetting::FEATURES);
    }

    public function test_turning_it_off_deletes_nothing_and_stops_reminders(): void
    {
        $ref = $this->leaves()->json('departure.ref');
        $this->record($this->worker, ['visa_expires_on' => '2026-12-10']);
        $this->set(['enabled' => false])->assertOk();
        $this->artisan('smackchat:remind-expiries')->assertSuccessful();
        $this->assertSame(0, Notice::query()->where('type', 'hr')->count());
        $this->set(['enabled' => true])->assertOk()->assertJsonPath('kept.departures', 1)->assertJsonCount(count(LetterTemplate::STARTERS), 'templates');
        $this->hr($this->hr, 'GET', "departures/{$ref}")->assertOk();
    }

    public function test_the_gratuity_estimate_is_only_there_with_payroll(): void
    {
        $this->as($this->owner, 'PUT', 'settings', ['enabled' => false])->assertOk();
        $this->hr($this->owner, 'GET', 'gratuity')->assertNotFound();
        $features = $this->actingAs($this->owner)->getJson($this->url('members'))->json('hr.features');
        $this->assertNotContains('gratuity', $features);
    }

    public function test_each_part_asks_for_its_own_permission(): void
    {
        foreach (['overview', 'expiries', 'departures', 'gratuity', 'settings', 'letters?of=all'] as $path) {
            $this->hr($this->worker, 'GET', $path)->assertForbidden();
        }
        $this->hr($this->worker, 'GET', 'letters')->assertOk();
        // HR does not see what people earn, and an admin does not by being one.
        $this->hr($this->hr, 'GET', 'gratuity')->assertForbidden();
        $this->hr($this->admin, 'GET', 'gratuity')->assertForbidden();
        $this->hr($this->hr, 'GET', 'gratuity/'.$this->worker->id)->assertForbidden();
        $this->set(['enabled' => false], $this->accountant)->assertForbidden();
    }

    // ---- gratuity --------------------------------------------------------------------------------

    public function test_the_estimate_is_what_the_final_settlement_pays(): void
    {
        $this->salary($this->worker, 600000);
        $this->record($this->worker, ['hired_on' => '2019-03-15']);
        $this->hr($this->owner, 'GET', 'gratuity')->assertOk()->assertJsonPath('set_up', false)->assertJsonCount(0, 'people');
        // 21 days of pay for each of the first five years, then 30.
        $this->rules(['service_pay' => true, 'service_bands' => [['up_to' => 5, 'days' => 21], ['up_to' => null, 'days' => 30]], 'service_max_months' => 24]);

        $one = $this->hr($this->owner, 'GET', "gratuity/{$this->worker->id}?on=2026-12-31")->assertOk()->json('estimate');
        $days = (int) date_diff(date_create('2019-03-15'), date_create('2026-12-31'))->days + 1;
        $expected = (5 * 21 + ($days / 365 - 5) * 30) * 600000 / 30;
        $this->assertEqualsWithDelta($expected, $one['service']['amount'], 100);
        $all = $this->hr($this->owner, 'GET', 'gratuity?on=2026-12-31')->assertOk();
        $all->assertJsonPath('totals', [['currency' => 'USD', 'amount' => $one['service']['amount']]])->assertJsonCount(1, 'people');
        $this->assertContains('Nadia Karim', $all->json('no_salary'));

        $settlement = $this->as($this->owner, 'POST', 'runs', ['kind' => 'settlement', 'user_id' => $this->worker->id, 'last_day' => '2026-12-31'])->assertCreated()->json('payroll');
        $this->assertSame($one['service']['amount'], $this->linesOf($settlement, $this->worker)['service-pay']);
    }

    public function test_the_estimate_counts_allowances_and_leave_like_the_settlement_does(): void
    {
        $this->as($this->owner, 'POST', 'items', ['name' => 'Housing', 'kind' => 'earning', 'method' => 'fixed', 'config' => ['amount' => 100000, 'in_rates' => true], 'everyone' => true])->assertSuccessful();
        $this->salary($this->worker, 500000);
        $this->record($this->worker, ['hired_on' => '2024-01-01']);
        $this->actingAs($this->owner)->postJson($this->url('leave/types'), ['name' => 'Annual leave', 'counting' => 'working', 'quota_days' => 24, 'carry_days' => 0, 'first_year' => 2026])->assertSuccessful();
        $this->rules(['service_pay' => true, 'service_bands' => [['up_to' => null, 'days' => 21]], 'leaving_counted' => true, 'leave_payout_types' => [DB::table('leave_types')->value('id')]]);

        $one = $this->hr($this->owner, 'GET', "gratuity/{$this->worker->id}?on=2026-12-15")->assertOk()->json('estimate');
        $lines = $this->linesOf($this->as($this->owner, 'POST', 'runs', ['kind' => 'settlement', 'user_id' => $this->worker->id, 'last_day' => '2026-12-15'])->assertCreated()->json('payroll'), $this->worker);
        $this->assertGreaterThan(0, $one['leave']['amount']);
        $this->assertSame([$lines['service-pay'], $lines['leave-payout']], [$one['service']['amount'], $one['leave']['amount']]);
        $this->assertSame($one['service']['amount'] + $one['leave']['amount'], $one['total']);
    }

    // ---- expiries --------------------------------------------------------------------------------

    public function test_people_are_told_once_for_each_step_and_again_for_a_new_date(): void
    {
        $this->record($this->worker, ['visa_expires_on' => '2027-02-24', 'contract_ends_on' => '2030-01-01']); // 85 days.
        $this->remind();
        $this->assertSame([1, 1], [$this->told($this->hr), $this->told($this->worker)]);
        $this->remind();
        $this->assertSame(1, $this->told($this->hr));

        $this->travelTo('2026-12-27 08:00:00'); // 59 days.
        $this->remind();
        $this->assertSame([2, 2], [$this->told($this->hr), $this->told($this->worker)]);
        // Renewed, and expiring again much later.
        $this->record($this->worker, ['visa_expires_on' => '2028-12-01']);
        $this->remind();
        $this->assertSame(2, $this->told($this->hr));
        $this->travelTo('2028-11-15 08:00:00');
        $this->remind();
        $this->assertSame(3, $this->told($this->hr));

        // Nothing of what it is or whose, on a screen others may read.
        $this->assertSame(0, Notice::query()->where('type', 'hr')->where(fn ($any) => $any->where('body', 'like', '%Wade%')->orWhere('body', 'like', '%visa%'))->count());
    }

    public function test_reminders_wait_for_the_morning_of_the_company(): void
    {
        $this->record($this->worker, ['passport_expires_on' => '2026-12-05']);
        $this->travelTo('2026-12-01 03:00:00'); // Seven in Dubai.
        $this->remind();
        $this->assertSame(0, $this->told($this->hr));
        $this->travelTo('2026-12-01 04:00:00');
        $this->remind();
        $this->assertSame(1, $this->told($this->hr));
    }

    public function test_nobody_is_told_about_their_own_contract_and_it_can_be_turned_off(): void
    {
        $this->record($this->worker, ['contract_ends_on' => '2026-12-20', 'probation_ends_on' => '2026-12-21']);
        $this->remind();
        $this->assertSame([1, 0], [$this->told($this->hr), $this->told($this->worker)]);

        $this->set(['remind_people' => false])->assertOk();
        $this->record($this->accountant, ['visa_expires_on' => '2026-12-20']);
        $this->remind();
        $this->assertSame(0, $this->told($this->accountant));
    }

    public function test_documents_are_listed_only_for_who_may_open_them_and_a_renewed_one_is_no_news(): void
    {
        $this->record($this->worker, ['passport_expires_on' => '2031-01-01']);
        $this->document($this->worker, 'passport', '2026-12-10', 'Old passport');
        $this->document($this->worker, 'certificate', '2026-12-11', 'Safety training');

        $this->hr($this->hr, 'GET', 'expiries')->assertOk()->assertJsonCount(0, 'rows')->assertJsonPath('sees_documents', false);
        $this->hr($this->owner, 'GET', 'expiries')->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.label', 'Safety training')->assertJsonPath('rows.0.days', 10);
        $this->remind();
        $this->assertSame([0, 1], [$this->told($this->hr), $this->told($this->admin)]);
    }

    // ---- leaving ---------------------------------------------------------------------------------

    public function test_someone_leaves_from_the_notice_to_the_file_of_a_former_employee(): void
    {
        $this->record($this->worker, ['department' => 'Design', 'passport_number' => 'N1234567']);
        $departure = $this->leaves(['notice_on' => '2026-11-30', 'note' => 'Moves abroad'])->assertCreated()->json('departure');
        $this->assertCount(count(HrSetting::CHECKLIST), $departure['checklist']);
        $this->assertSame('Moves abroad', $departure['note']);
        $this->assertStringNotContainsString('abroad', (string) DB::table('departures')->value('note'));
        $this->leaves()->assertUnprocessable();

        $path = "departures/{$departure['ref']}";
        $this->hr($this->hr, 'PUT', "{$path}/tasks/{$departure['checklist'][0]['id']}", ['done' => true])->assertOk()->assertJsonPath('departure.tasks_done', 1)->assertJsonPath('departure.checklist.0.done_by', 'Nadia Karim');
        $this->hr($this->hr, 'POST', "{$path}/tasks", ['title' => 'Parking card'])->assertOk()->assertJsonPath('departure.tasks', count(HrSetting::CHECKLIST) + 1);

        $file = $this->url('employees/'.$this->worker->id);
        $this->actingAs($this->owner)->deleteJson($this->url('members/'.$this->worker->id))->assertOk();
        $this->hr($this->hr, 'POST', "{$path}/finish")->assertOk()->assertJsonPath('departure.status', 'finished')->assertJsonPath('departure.is_member', false);
        $this->hr($this->hr, 'PUT', "{$path}/tasks/{$departure['checklist'][1]['id']}", ['done' => true])->assertConflict();
        // The visa is often cancelled weeks later.
        $this->hr($this->hr, 'PUT', $path, ['visa_cancelled_on' => '2027-01-20'])->assertOk()->assertJsonPath('departure.visa_cancelled_on', '2027-01-20');

        $this->hr($this->hr, 'GET', 'departures')->assertOk()->assertJsonCount(0, 'open')
            ->assertJsonPath('former.0.user.name', 'Wade Watts')->assertJsonPath('former.0.reason', 'resigned')->assertJsonPath('former.0.left_on', '2026-12-01')->assertJsonPath('former.0.department', 'Design');
        // Out before the last day that was planned: that day counts once it has come.
        $this->hr($this->hr, 'GET', 'overview')->assertJsonPath('movement.left', 1);
        $this->travelTo('2027-01-04 08:00:00');
        $this->hr($this->hr, 'GET', 'departures')->assertJsonPath('former.0.left_on', '2026-12-31');
        $this->travelTo('2026-12-01 08:00:00');
        $this->hr($this->hr, 'GET', 'former/'.OpaqueId::encode($this->worker->id))->assertOk()->assertJsonPath('user.id', $this->worker->id);
        $this->actingAs($this->hr)->getJson($file)->assertOk()->assertJsonPath('employee.passport_number', 'N1234567')->assertJsonPath('former.left_on', '2026-12-01')->assertJsonPath('can.edit_account', false);
        $this->actingAs($this->hr)->putJson($file, ['department' => 'Studio'])->assertOk();
        // The account belongs to them alone now, whatever else changes.
        $this->actingAs($this->owner)->putJson($file, ['name' => 'Someone else'])->assertForbidden();
        $this->actingAs($this->worker)->getJson($file)->assertForbidden();

        $this->set(['features' => ['dashboard']])->assertOk();
        $this->actingAs($this->hr)->getJson($file)->assertNotFound();
    }

    public function test_a_stranger_is_not_a_former_employee(): void
    {
        $stranger = User::factory()->create();
        $this->actingAs($this->hr)->getJson($this->url('employees/'.$stranger->id))->assertNotFound();
        $this->hr($this->hr, 'GET', 'former/'.OpaqueId::encode($stranger->id))->assertNotFound();
        $this->hr($this->hr, 'POST', 'departures', ['user_id' => $stranger->id, 'reason' => 'resigned', 'last_day' => '2026-12-31'])->assertUnprocessable();
        $this->hr($this->hr, 'POST', 'letters', ['user_id' => $stranger->id, 'name' => 'Letter', 'body' => 'Hello', 'shared' => true])->assertUnprocessable();
    }

    public function test_nobody_finds_out_from_hr_that_they_are_leaving(): void
    {
        $departure = $this->leaves(['user_id' => $this->hr->id], $this->owner)->assertCreated()->json('departure.ref');
        $this->hr($this->hr, 'GET', 'departures')->assertOk()->assertJsonCount(0, 'open');
        $this->hr($this->hr, 'GET', "departures/{$departure}")->assertNotFound();
        $this->leaves(['user_id' => $this->hr->id])->assertForbidden();
        $this->hr($this->hr, 'GET', 'overview')->assertJsonPath('leaving', 0);
        $this->leaves(['user_id' => $this->owner->id])->assertUnprocessable();
        // Someone who sees employee details only, sees who left and not who is about to.
        $this->give([Permissions::EMPLOYEES_VIEW], $this->accountant);
        $this->hr($this->accountant, 'GET', 'departures')->assertOk()->assertJsonCount(0, 'open')->assertJsonPath('can.manage', false);
        $this->hr($this->accountant, 'GET', "departures/{$departure}")->assertForbidden();
    }

    public function test_someone_who_comes_back_is_no_former_employee(): void
    {
        $this->actingAs($this->owner)->deleteJson($this->url('members/'.$this->worker->id))->assertOk();
        $this->hr($this->hr, 'GET', 'departures')->assertJsonCount(1, 'former')->assertJsonPath('former.0.left_on', '2026-12-01');
        app(WorkspaceProvisioner::class)->admit($this->workspace, $this->worker, 'member');
        $this->hr($this->hr, 'GET', 'departures')->assertJsonCount(0, 'former');
        $this->assertNull(EmployeeRecord::query()->where('user_id', $this->worker->id)->first()->left_on);

        // Leaving once more, the first time says nothing about it.
        $this->leaves(['last_day' => '2026-12-01']);
        $this->actingAs($this->owner)->deleteJson($this->url('members/'.$this->worker->id))->assertOk();
        app(WorkspaceProvisioner::class)->admit($this->workspace, $this->worker, 'member');
        $this->travelTo('2027-06-01 08:00:00');
        $this->actingAs($this->owner)->deleteJson($this->url('members/'.$this->worker->id))->assertOk();
        $this->hr($this->hr, 'GET', 'departures')->assertJsonCount(0, 'open')->assertJsonPath('former.0.left_on', '2027-06-01')->assertJsonPath('former.0.reason', null);
    }

    public function test_the_settlement_of_someone_who_leaves_is_named_only_to_who_sees_payroll(): void
    {
        $this->salary($this->worker, 500000);
        $ref = $this->leaves()->json('departure.ref');
        $this->hr($this->hr, 'GET', "departures/{$ref}")->assertJsonPath('departure.settlement', null);
        $this->hr($this->owner, 'GET', "departures/{$ref}")->assertJsonPath('departure.settlement.can_make', true);
        $run = $this->as($this->owner, 'POST', 'runs', ['kind' => 'settlement', 'user_id' => $this->worker->id, 'last_day' => '2026-12-31'])->assertCreated()->json('payroll.ref');
        $this->hr($this->owner, 'GET', "departures/{$ref}")->assertJsonPath('departure.settlement', ['ref' => $run, 'status' => 'draft', 'can_make' => false]);
    }

    public function test_someone_who_stays_leaves_nothing_behind(): void
    {
        $ref = $this->leaves()->json('departure.ref');
        $this->hr($this->hr, 'DELETE', "departures/{$ref}")->assertOk();
        $this->assertSame([0, 0], [Departure::query()->count(), DB::table('departure_tasks')->count()]);
        $this->hr($this->hr, 'GET', "departures/{$ref}")->assertNotFound();
    }

    // ---- letters ---------------------------------------------------------------------------------

    public function test_a_letter_goes_from_asking_to_opening_it(): void
    {
        $this->record($this->worker, ['legal_name' => 'Wade Owen Watts', 'hired_on' => '2024-02-01']);
        $this->worker->update(['title' => 'Designer']);
        $ref = $this->ask('Employment certificate', ['addressed_to' => 'City Bank', 'purpose' => 'A loan'])->assertCreated()->assertJsonPath('letter.can.decide', false)->json('letter.ref');
        $this->hr($this->worker, 'GET', "letters/{$ref}/pdf")->assertNotFound();
        $this->assertSame(1, $this->told($this->hr));
        $this->actingAs($this->hr)->getJson($this->url('approvals'))->assertJsonPath('items.0.kind', 'letter')->assertJsonPath('items.0.data.purpose', 'A loan');
        $this->actingAs($this->hr)->getJson($this->url('members'))->assertJsonPath('approvals', ['shown' => true, 'waiting' => 1]);

        $draft = $this->hr($this->hr, 'POST', 'letters/draft', ['letter' => $ref])->assertOk()->assertJsonPath('countersign', false)->assertJsonPath('facts.0', 'name')->json('body');
        $this->assertStringContainsString("To City Bank,\n\nThis is to certify that Wade Owen Watts is employed by Northwind Studio as Designer, and has worked for us since 1 February 2024.", $draft);
        $this->hr($this->hr, 'POST', "letters/{$ref}/decide", ['issue' => true, 'body' => $draft])->assertOk()
            ->assertJsonPath('letter.status', 'issued')->assertJsonPath('letter.number', 'HR-1')->assertJsonPath('letter.signed_by', 'Nadia Karim');
        $this->hr($this->hr, 'POST', "letters/{$ref}/decide", ['issue' => false])->assertConflict();

        $this->assertStringStartsWith('%PDF', $this->hr($this->worker, 'GET', "letters/{$ref}/pdf")->assertOk()->getContent());
        $this->hr($this->accountant, 'GET', "letters/{$ref}/pdf")->assertNotFound();
        // The code on a printed letter finds the one it belongs to.
        $this->hr($this->hr, 'GET', 'letters?of=all&q='.strtolower(Letter::query()->value('code')))->assertOk()->assertJsonCount(1, 'letters');
        $this->hr($this->hr, 'GET', 'letters?of=all&q=2222-2222-2222')->assertOk()->assertJsonCount(0, 'letters');
        $this->hr($this->worker, 'POST', "letters/{$ref}/cancel")->assertForbidden();
        $this->hr($this->hr, 'POST', "letters/{$ref}/cancel")->assertOk()->assertJsonPath('letter.status', 'cancelled');
        $this->hr($this->worker, 'GET', "letters/{$ref}/pdf")->assertOk();

        // Its words are in no readable column, no notice and not in the audit log.
        $row = DB::table('letters')->first();
        $kept = $row->body.$row->purpose.Notice::query()->pluck('body')->implode('|').AuditEvent::query()->pluck('metadata')->toJson();
        $this->assertStringNotContainsString('Watts works', $kept);
        $this->assertStringNotContainsString('loan', $kept);
    }

    public function test_a_letter_with_pay_is_only_for_who_sees_payroll(): void
    {
        $this->as($this->owner, 'POST', 'items', ['name' => 'Housing', 'kind' => 'earning', 'method' => 'fixed', 'config' => ['amount' => 100000], 'everyone' => true])->assertSuccessful();
        $this->salary($this->worker, 500000);
        $this->record($this->worker, ['hired_on' => '2024-02-01']);
        $this->worker->update(['title' => 'Designer']);
        $ref = $this->ask('Salary certificate')->assertCreated()->json('letter.ref');

        $this->assertSame(0, $this->told($this->hr));
        $this->actingAs($this->hr)->getJson($this->url('approvals'))->assertJsonCount(0, 'items');
        $this->hr($this->hr, 'POST', 'letters/draft', ['letter' => $ref])->assertForbidden();
        $this->hr($this->hr, 'POST', "letters/{$ref}/decide", ['issue' => true, 'body' => 'Anything'])->assertForbidden();
        $this->hr($this->hr, 'POST', 'letters/draft', ['user_id' => $this->worker->id, 'template_id' => $this->template('Salary certificate')])->assertForbidden();

        $body = $this->hr($this->owner, 'POST', 'letters/draft', ['letter' => $ref])->assertOk()->json('body');
        $this->assertStringContainsString('The basic pay is USD 5,000.00 a month. Together with the fixed allowances it comes to USD 6,000.00 a month.', str_replace("\u{a0}", ' ', $body));
        $this->hr($this->owner, 'POST', "letters/{$ref}/decide", ['issue' => true, 'body' => $body])->assertOk();
        // HR sees that it is there, and not what is in it.
        $this->hr($this->hr, 'GET', 'letters?of=all')->assertJsonPath('letters.0.can.open', false);
        $this->hr($this->hr, 'GET', "letters/{$ref}/pdf")->assertNotFound();
        $this->hr($this->worker, 'GET', "letters/{$ref}/pdf")->assertOk();
    }

    public function test_a_letter_is_not_issued_with_something_left_to_write(): void
    {
        $draft = fn (string $name) => $this->hr($this->hr, 'POST', 'letters/draft', ['user_id' => $this->worker->id, 'template_id' => $this->template($name)])->assertOk();
        $this->assertStringContainsString('{last_day}', $draft('Resignation accepted')->json('body'));
        $write = fn (string $body) => $this->hr($this->hr, 'POST', 'letters', ['user_id' => $this->worker->id, 'name' => 'Letter', 'body' => $body, 'shared' => true]);
        $write('Your last day is {last_day}.')->assertUnprocessable()->assertJsonValidationErrors('body');
        $write($draft('Warning letter')->json('body'))->assertUnprocessable();
        $write('Your last day is Friday.')->assertCreated()->assertJsonPath('letter.number', 'HR-1');
        $this->leaves();
        $this->assertStringContainsString('31 December 2026', $draft('Resignation accepted')->json('body'));
    }

    public function test_one_that_is_not_shared_is_nowhere_for_the_person_it_is_about(): void
    {
        $this->give([Permissions::HR_LETTERS], $this->worker);
        $ref = $this->hr($this->hr, 'POST', 'letters', ['user_id' => $this->worker->id, 'name' => 'Investigation', 'body' => 'About something', 'shared' => false])->assertCreated()->json('letter.ref');
        $this->assertSame(0, $this->told($this->worker));
        $this->hr($this->worker, 'GET', 'letters')->assertJsonCount(0, 'letters');
        $this->hr($this->worker, 'GET', 'letters?of=all')->assertJsonCount(0, 'letters');
        $this->hr($this->worker, 'GET', "letters/{$ref}/pdf")->assertNotFound();
        $this->assertStringNotContainsString('Investigation', $this->actingAs($this->worker)->getJson('/api/me/export')->assertOk()->getContent());
        $this->hr($this->owner, 'GET', "letters/{$ref}/pdf")->assertOk();
    }

    public function test_nobody_but_the_owner_writes_their_own_letter(): void
    {
        $ref = $this->ask('Employment certificate', [], $this->hr)->assertCreated()->json('letter.ref');
        $this->hr($this->hr, 'POST', "letters/{$ref}/decide", ['issue' => true, 'body' => 'I am great'])->assertForbidden();
        $this->hr($this->hr, 'POST', 'letters', ['user_id' => $this->hr->id, 'name' => 'Letter', 'body' => 'I am great', 'shared' => true])->assertForbidden();
        $this->hr($this->admin, 'POST', "letters/{$ref}/decide", ['issue' => false, 'note' => 'Ask again in March'])->assertOk();
        $this->hr($this->hr, 'GET', 'letters')->assertJsonPath('letters.0.decision_note', 'Ask again in March');
        $this->hr($this->owner, 'POST', 'letters', ['user_id' => $this->owner->id, 'name' => 'Letter', 'body' => 'Fine', 'shared' => true])->assertCreated();
        // Only templates that are for people can be asked for.
        $this->ask('Warning letter')->assertNotFound();
    }

    public function test_a_request_does_not_wait_on_someone_who_left(): void
    {
        $this->ask('Employment certificate')->assertCreated();
        $this->actingAs($this->owner)->deleteJson($this->url('members/'.$this->worker->id))->assertOk();
        $this->assertSame(Letter::CANCELLED, Letter::query()->value('status'));
        $this->actingAs($this->hr)->getJson($this->url('members'))->assertJsonPath('approvals.waiting', 0);
        // A former employee can still be given one.
        $this->hr($this->hr, 'POST', 'letters', ['user_id' => $this->worker->id, 'name' => 'Experience', 'body' => 'They were good.', 'shared' => true])->assertCreated();
    }

    public function test_deleted_templates_do_not_come_back(): void
    {
        foreach (LetterTemplate::query()->pluck('id') as $id) {
            $this->hr($this->hr, 'DELETE', "templates/{$id}")->assertOk();
        }
        $this->set(['enabled' => false]);
        $this->set(['enabled' => true])->assertJsonCount(0, 'templates');
        $this->hr($this->hr, 'POST', 'templates', ['name' => 'Bank letter', 'body' => 'Dear {name}', 'facts' => ['job_title'], 'countersign' => false, 'on_request' => true])->assertCreated()->assertJsonCount(1, 'templates');
        $this->hr($this->worker, 'GET', 'letters')->assertJsonPath('templates.0.name', 'Bank letter');
    }

    public function test_the_app_knows_the_same_parts_and_places(): void
    {
        $words = (string) file_get_contents(resource_path('js/lib/hr.js'));
        $list = function (string $name) use ($words) {
            preg_match('/export const '.$name.' = \[(.*?)\n\];/s', $words, $found);
            preg_match_all("/\\{ value: '([a-z_]+)'/", $found[1], $keys);

            return $keys[1];
        };
        $this->assertSame(HrSetting::FEATURES, $list('HR_FEATURES'));
        $this->assertSame(array_keys(LetterText::PLACES), $list('PLACES'));
        $this->assertSame(Departure::REASONS, $list('REASONS'));
        $this->assertSame(array_values(array_diff(array_keys(LetterWriter::ACTIONS), ['write'])), $list('LETTER_ACTIONS'));
        preg_match_all("/option\\('([a-z_]+)'/", (string) str((string) file_get_contents(resource_path('js/lib/employees.js')))->betweenFirst('DOCUMENT_CATEGORIES = [', '];'), $categories);
        $this->assertSame(EmployeeDocument::CATEGORIES, $categories[1]);
        foreach (LetterTemplate::STARTERS as $starter) {
            $this->assertSame([], array_diff(LetterText::placesIn($starter['body'].$starter['prompt']), array_keys(LetterText::PLACES)));
            $this->assertSame([], array_diff($starter['facts'], LetterText::FACTS));
            // What the AI is asked reads as a sentence, whatever is missing.
            $this->assertSame([], array_diff(LetterText::placesIn($starter['prompt']), ['name', 'addressed_to']));
        }
    }

    public function test_a_letter_prints_in_each_look_and_on_the_letterhead_colour(): void
    {
        foreach (HrSetting::LOOKS as $look) {
            $this->assertStringStartsWith('%PDF', $this->hr($this->owner, 'GET', "letters/sample?look={$look}")->assertOk()->getContent());
            $this->set(['letter_look' => $look])->assertOk()->assertJsonPath('letter_look', $look);
        }
        $this->hr($this->owner, 'GET', 'letters/sample?look=neon')->assertUnprocessable();
        $this->hr($this->worker, 'GET', 'letters/sample?look=plain')->assertForbidden();
        $this->assertSame('#0e7c66', app(Paper::class)->accent($this->workspace));
        PayslipDesign::query()->create(['workspace_id' => $this->workspace->id, 'active' => true, 'disk' => 'local', 'path' => 'x', 'paper' => 'a4', 'design' => ['accent' => '#103a7a']]);
        $this->assertSame('#103a7a', app(Paper::class)->accent($this->workspace));
    }

    public function test_choosing_a_letter_brings_the_prompt_and_asks_only_for_what_is_missing(): void
    {
        $this->record($this->worker, ['legal_name' => 'Wade Owen Watts', 'department' => 'Design']);
        $draft = fn (string $name, User $by) => $this->hr($by, 'POST', 'letters/draft', ['user_id' => $this->worker->id, 'template_id' => $this->template($name), 'addressed_to' => 'City Bank'])->assertOk();
        $answer = $draft('Employment certificate', $this->hr)->json();
        $this->assertStringStartsWith('Write an employment certificate for Wade Owen Watts, addressed to City Bank.', $answer['prompt']);
        $this->assertDoesNotMatchRegularExpression('/[{}\[\]]/', $answer['prompt']);
        $this->assertSame(['name' => 'Wade Owen Watts', 'department' => 'Design'], $answer['known']);
        $this->assertSame(['job_title', 'start_date'], LetterText::placesIn($answer['body']));
        // Pay is known to nobody who may not see it.
        $this->salary($this->worker, 512345);
        $this->assertArrayNotHasKey('basic_pay', $draft('Employment certificate', $this->hr)->json('known'));
        $this->assertArrayHasKey('basic_pay', $draft('Salary certificate', $this->owner)->json('known'));

        // One that was asked for says what it is for.
        $ref = $this->ask('Employment certificate', ['purpose' => 'A visa for Italy'])->json('letter.ref');
        $this->assertStringEndsWith('They need it for this: A visa for Italy', $this->hr($this->hr, 'POST', 'letters/draft', ['letter' => $ref])->json('prompt'));
    }

    public function test_the_page_has_a_table_of_details_and_whom_it_is_to(): void
    {
        $this->record($this->worker, ['legal_name' => 'Wade Owen Watts', 'department' => 'Design']);
        $write = fn (array $with, ?User $by = null) => $this->hr($by ?? $this->hr, 'POST', 'letters', ['user_id' => $this->worker->id, 'name' => 'Letter', 'shared' => true, ...$with]);
        $write(['body' => "Dear Wade,\n\nHello.", 'facts' => [['place' => 'start_date', 'value' => '']]])->assertUnprocessable()->assertJsonPath('errors.body.0', 'Fill in first: Start date.');
        $write(['body' => 'On [Date it happened] you left {company}.'])->assertUnprocessable()->assertJsonPath('errors.body.0', 'Fill in first: Company name, Date it happened.');
        $write(['body' => 'Hello.', 'facts' => [['place' => 'basic_pay', 'value' => '5000']]])->assertForbidden();
        $write(['body' => 'Hello.', 'facts' => [['place' => 'shoe_size', 'value' => '44']]])->assertUnprocessable();

        $write(['body' => "Dear Wade,\n\nHello.", 'facts' => [['place' => 'start_date', 'value' => '1 May 2024']], 'countersign' => true])->assertCreated();
        $letter = Letter::query()->latest('id')->first();
        $this->assertSame(['facts' => [['label' => 'Start date', 'value' => '1 May 2024']], 'to' => ['Wade Owen Watts', 'Design'], 'signs' => 'Wade Owen Watts'], $letter->page);
        $this->assertStringNotContainsString('Watts', (string) DB::table('letters')->latest('id')->value('page'));
        $write(['body' => "Dear Sir or Madam,\n\nWade works here."])->assertCreated();
        $this->assertSame([], Letter::query()->latest('id')->first()->page['to']);
        // Pay in the table keeps the letter from who may not see it, like pay in the text.
        $this->salary($this->worker, 512345);
        $ref = $write(['body' => 'Hello.', 'facts' => [['place' => 'basic_pay', 'value' => 'USD 5,123.45 a month']]], $this->owner)->assertCreated()->json('letter.ref');
        $this->hr($this->hr, 'GET', "letters/{$ref}/pdf")->assertNotFound();
    }

    public function test_a_page_can_be_seen_before_it_is_issued(): void
    {
        $page = ['user_id' => $this->worker->id, 'name' => 'Letter', 'body' => 'Your last day is {last_day}. [What happened]', 'facts' => [['place' => 'last_day', 'value' => null]]];
        $this->assertStringStartsWith('%PDF', $this->hr($this->hr, 'POST', 'letters/preview', $page)->assertOk()->getContent());
        $this->assertSame([0, 1], [Letter::query()->count(), HrSetting::query()->value('next_letter')]);
        $this->hr($this->worker, 'POST', 'letters/preview', $page)->assertForbidden();
        $this->hr($this->hr, 'POST', 'letters/preview', [...$page, 'user_id' => $this->hr->id])->assertForbidden();

        $html = view('hr-letter', [
            'workspace' => $this->workspace, 'letter' => new Letter(['name' => 'Letter', 'body' => $page['body'], 'number' => 'HR-1', 'signer_name' => 'Ada', 'decided_at' => now(), 'page' => ['facts' => [], 'to' => []]]),
            'look' => 'modern', 'serif' => false, 'accent' => '#0e7c66', 'logo' => null, 'letterhead' => null, 'page' => [210, 297], 'margin' => ['top' => 17, 'bottom' => 24, 'left' => 23, 'right' => 23],
            'paragraphs' => [$page['body']], 'wide' => fn () => false,
        ])->render();
        // A gap is a line on the paper, never a bracket.
        $this->assertStringNotContainsString('{last_day}', $html);
        $this->assertStringNotContainsString('[What happened]', $html);
    }

    public function test_the_company_details_stand_at_the_head_of_its_papers(): void
    {
        $this->actingAs($this->hr)->putJson($this->url('paper'), ['phone' => '1'])->assertForbidden();
        $this->actingAs($this->owner)->putJson($this->url('paper'), ['address' => 'Marina Plaza', 'phone' => '+971 4 555 0100', 'email' => 'no address'])->assertUnprocessable();
        $this->actingAs($this->owner)->putJson($this->url('paper'), ['address' => 'Marina Plaza', 'phone' => '+971 4 555 0100', 'email' => null])->assertOk()
            ->assertJsonPath('workspace.paper', ['address' => 'Marina Plaza', 'phone' => '+971 4 555 0100', 'email' => null, 'website' => null, 'registration' => null]);
        $head = view('paper.letterhead', ['workspace' => $this->workspace->fresh(), 'logo' => null, 'wide' => fn () => false])->render();
        $this->assertStringContainsString('Marina Plaza', $head);
        $this->assertStringContainsString('+971 4 555 0100', $head);
    }

    // ---- the company's own AI ----------------------------------------------------------------------

    public function test_the_ai_writes_a_letter_and_never_sees_who_it_is_about(): void
    {
        $model = $this->assistant();
        $this->salary($this->worker, 512345);
        $this->record($this->worker, ['legal_name' => 'Wade Owen Watts', 'hired_on' => '2024-02-01', 'passport_number' => 'N1234567', 'phone' => '+971 50 123 4567', 'date_of_birth' => '1990-05-06']);
        $this->worker->update(['title' => 'Designer']);
        $model->calls('write_letter', ['body' => "Dear {detail_1},\n\n**{name}** earns {basic_pay} at {company} since {start_date}.\n\n\n\nPassport {passport_number}, call {detail_9}."]);

        $answer = $this->assist($this->owner, [
            'user_id' => $this->worker->id, 'action' => 'write', 'name' => 'Salary certificate for Wade', 'addressed_to' => 'City Bank',
            'wish' => 'Wade Owen Watts needs it for City Bank. His phone is +971 50 123 4567, born 6 May 1990.',
            'body' => 'WADE has passport N1234567, works at Northwind Studio as Designer and earns USD 5,123.45 a month. Keep {name}.',
        ])->assertOk()->json();

        $asked = $model->asked[0];
        $said = $asked->system.$asked->history[0]['text'].json_encode($asked->tools);
        foreach (['Wade', 'WADE', 'Watts', 'N1234567', 'Northwind', '5,123.45', '123 4567', '6 May 1990', 'City Bank', 'Designer', $this->worker->email] as $private) {
            $this->assertStringNotContainsString($private, $said);
        }
        foreach (['{passport_number}', '{company}', '{basic_pay}', '{addressed_to}', '{job_title}', 'Keep {name}.'] as $place) {
            $this->assertStringContainsString($place, $asked->history[0]['text']);
        }
        $this->assertStringContainsString('Wade Owen Watts earns USD 5,123.45 a month at Northwind Studio since 1 February 2024.', str_replace("\u{a0}", ' ', $answer['body']));
        $this->assertStringContainsString('Passport N1234567', $answer['body']);
        $this->assertStringNotContainsString('{detail_1}', $answer['body']);
        $this->assertStringNotContainsString("\n\n\n", $answer['body']);
        $this->assertSame(0, Letter::query()->count());
        $this->assertDatabaseHas('assistant_usage', ['user_id' => $this->owner->id, 'messages' => 1, 'input_tokens' => 100]);
    }

    public function test_the_ai_tells_nobody_what_someone_earns(): void
    {
        $model = $this->assistant();
        $this->salary($this->worker, 512345);
        $model->calls('write_letter', ['body' => 'They earn {basic_pay}.']);
        $answer = $this->assist($this->hr, ['user_id' => $this->worker->id, 'action' => 'improve', 'body' => 'They earn USD 5,123.45 a month.'])->assertOk();
        // An amount that HR guessed goes through as it was typed, so nothing says whether it is right.
        $this->assertStringContainsString('5,123.45', $model->asked[0]->history[0]['text']);
        $answer->assertExactJson(['body' => 'They earn {basic_pay}.']);

        // One who sees pay may write it into any letter. Then the letter is only for those who see it.
        $ref = $this->hr($this->owner, 'POST', 'letters', ['user_id' => $this->worker->id, 'name' => 'Letter', 'body' => 'You earn 5123.45 dollars.', 'shared' => true])->assertCreated()->json('letter.ref');
        $this->hr($this->hr, 'GET', "letters/{$ref}/pdf")->assertNotFound();
        $other = $this->hr($this->owner, 'POST', 'letters', ['user_id' => $this->worker->id, 'name' => 'Letter', 'body' => 'You were here for 51 weeks.', 'shared' => true])->json('letter.ref');
        $this->hr($this->hr, 'GET', "letters/{$other}/pdf")->assertOk();
    }

    public function test_the_ai_helps_only_who_writes_letters_and_only_while_it_is_on(): void
    {
        $this->assist($this->owner, ['user_id' => $this->worker->id, 'action' => 'improve', 'body' => 'Text'])->assertUnprocessable();
        $model = $this->assistant();
        $this->assist($this->worker, ['user_id' => $this->worker->id, 'action' => 'improve', 'body' => 'Text'])->assertForbidden();
        $this->assist($this->hr, ['user_id' => $this->hr->id, 'action' => 'improve', 'body' => 'Text'])->assertForbidden();
        $this->assist($this->hr, ['user_id' => $this->worker->id, 'action' => 'write'])->assertUnprocessable()->assertJsonValidationErrors('wish');
        $this->assist($this->hr, ['user_id' => $this->worker->id, 'action' => 'poem', 'body' => 'Text'])->assertUnprocessable();
        $this->assertSame([], $model->asked);

        // A template keeps its places.
        $model->says('Dear {name}, welcome to {company}.');
        $this->assist($this->hr, ['action' => 'write', 'name' => 'Welcome', 'wish' => 'A welcome letter'])->assertOk()->assertJsonPath('body', 'Dear {name}, welcome to {company}.');
        $model->fails(ProviderFailure::fromStatus('Claude', 401));
        $this->assist($this->hr, ['action' => 'improve', 'body' => 'Text'])->assertUnprocessable()->assertJsonPath('message', 'Claude did not accept the API key.');
        AssistantSetting::query()->update(['daily_messages' => 2]);
        $this->assist($this->hr, ['action' => 'improve', 'body' => 'Text'])->assertTooManyRequests();
    }

    // ---- dashboard -------------------------------------------------------------------------------

    public function test_the_dashboard_counts_and_names_nobody(): void
    {
        $this->record($this->worker, ['department' => 'Design', 'hired_on' => '2026-10-05', 'visa_expires_on' => '2026-11-01']);
        $this->record($this->accountant, ['department' => 'Design', 'passport_expires_on' => '2026-12-20']);
        $this->attended($this->worker, '2026-12-01', 480);
        $this->actingAs($this->owner)->deleteJson($this->url('members/'.$this->accountant->id))->assertOk();
        $this->leaves();

        $answer = $this->hr($this->owner, 'GET', 'overview')->assertOk()
            ->assertJsonPath('people.total', 4)
            ->assertJsonPath('movement.left', 1)
            // Nadia came today.
            ->assertJsonPath('movement.months.11', ['month' => '2026-12', 'joined' => 1, 'left' => 1, 'total' => 4])
            ->assertJsonPath('people.departments.0', ['name' => 'Design', 'count' => 1, 'here' => 1, 'away' => 0])
            // The visa ran out, and the last day is in the fifth week.
            ->assertJsonPath('ahead.rows.0', ['kind' => 'visa', 'overdue' => 1, 'weeks' => array_fill(0, 13, 0)])
            ->assertJsonPath('ahead.rows.1.kind', 'leaving')->assertJsonPath('ahead.rows.1.weeks.4', 1)
            ->assertJsonPath('movement.months.9.joined', 1)
            ->assertJsonPath('expiries.expired', 1)
            ->assertJsonPath('expiries.d30', 0)
            ->assertJsonPath('leaving', 1)
            ->assertJsonPath('attendance.here', 1);
        $this->assertStringNotContainsString('Wade', $answer->getContent());

        // HR without attendance and payroll does not get those figures.
        $this->hr($this->hr, 'GET', 'overview')->assertOk()->assertJsonPath('attendance', null)->assertJsonPath('payroll', null)->assertJsonPath('gratuity', null);
    }

    public function test_a_live_event_says_only_that_something_changed(): void
    {
        $heard = [];
        $ably = Mockery::mock(AblyPublisher::class)->shouldIgnoreMissing();
        $ably->shouldReceive('announce')->andReturnUsing(function (...$said) use (&$heard) {
            $heard[] = $said;
        });
        $this->app->instance(AblyPublisher::class, $ably);
        $this->leaves()->assertCreated();
        $this->assertSame([[$this->workspace->id, 'hr.changed']], $heard);
    }

    // ---- helpers ---------------------------------------------------------------------------------

    private function url(string $path): string
    {
        return "/api/workspaces/{$this->workspace->slug}/{$path}";
    }

    private function hr(User $by, string $method, string $path, array $data = []): TestResponse
    {
        return $this->actingAs($by)->json($method, $this->url('hr/'.$path), $data);
    }

    private function set(array $data, ?User $by = null): TestResponse
    {
        return $this->hr($by ?? $this->owner, 'PUT', 'settings', $data);
    }

    private function record(User $user, array $data): void
    {
        EmployeeRecord::query()->updateOrCreate(['workspace_id' => $this->workspace->id, 'user_id' => $user->id], $data);
    }

    private function document(User $user, string $category, string $expires, string $name): void
    {
        EmployeeDocument::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $user->id, 'name' => $name, 'category' => $category, 'expires_on' => $expires, 'disk' => 'local', 'path' => 'x', 'original_name' => 'x.pdf', 'extension' => 'pdf', 'size' => 1]);
    }

    private function leaves(array $with = [], ?User $by = null): TestResponse
    {
        return $this->hr($by ?? $this->hr, 'POST', 'departures', ['user_id' => $this->worker->id, 'reason' => 'resigned', 'last_day' => '2026-12-31', ...$with]);
    }

    private function template(string $name): int
    {
        return LetterTemplate::query()->where('workspace_id', $this->workspace->id)->where('name', $name)->value('id');
    }

    private function ask(string $name, array $with = [], ?User $by = null): TestResponse
    {
        return $this->hr($by ?? $this->worker, 'POST', 'letters/ask', ['template_id' => $this->template($name), ...$with]);
    }

    private function assistant(): ScriptedModel
    {
        AssistantSetting::query()->updateOrCreate(['workspace_id' => $this->workspace->id], ['enabled' => true, 'provider' => 'claude', 'model' => 'claude-haiku-5-5', 'daily_messages' => 50, 'api_keys' => ['claude' => 'sk-test']]);

        return ScriptedModel::install();
    }

    private function assist(User $by, array $data): TestResponse
    {
        return $this->hr($by, 'POST', 'letters/assist', $data);
    }

    private function remind(): void
    {
        $this->artisan('smackchat:remind-expiries')->assertSuccessful();
    }

    private function told(User $user): int
    {
        return Notice::query()->where('user_id', $user->id)->where('type', 'hr')->count();
    }
}

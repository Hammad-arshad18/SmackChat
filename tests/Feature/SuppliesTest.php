<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\EmployeeRecord;
use App\Models\SupplyRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AblyPublisher;
use App\Services\WebPushNotifier;
use App\Services\WorkspaceProvisioner;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\TestCase;

/** Office supplies, from asking to having them. It is Monday 28 December 2026, noon in Dubai. */
class SuppliesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $worker;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-28 08:00:00');
        $this->owner = User::factory()->create(['name' => 'Ada Lovelace']);
        $this->manager = User::factory()->create(['name' => 'Nadia Karim', 'title' => 'Office manager']);
        $this->cashier = User::factory()->create(['name' => 'Omar Said']);
        $this->worker = User::factory()->create(['name' => 'Grace Hopper']);
        $provisioner = app(WorkspaceProvisioner::class);
        $this->workspace = $provisioner->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        foreach ([$this->manager, $this->cashier, $this->worker] as $person) {
            $provisioner->admit($this->workspace, $person, 'member');
        }
        $this->set(['enabled' => true, 'prefix' => 'NW/IOSRF/', 'next_number' => 23, 'currency' => 'AED'])->assertOk();
    }

    public function test_a_request_goes_from_asking_to_having_it(): void
    {
        $this->set(['approver_id' => $this->manager->id])->assertOk()->assertJsonPath('approver', 'Nadia Karim');
        $this->give($this->cashier, [Permissions::SUPPLIES_PAY, Permissions::SUPPLIES_ISSUE]);
        EmployeeRecord::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->worker->id, 'department' => 'HR', 'employee_number' => 'NW-02']);

        $this->as($this->worker)->getJson($this->url('supplies/options'))->assertOk()->assertJsonPath('department', 'HR')->assertJsonPath('approver', 'Nadia Karim')->assertJsonPath('usual_items.0', 'Coffee');
        $ref = $this->ask(['department' => 'HR & Admin'])->assertCreated()
            ->assertJsonPath('request.number', 'NW/IOSRF/23')
            ->assertJsonPath('request.status', 'pending')
            ->assertJsonPath('request.requested_on', '2026-12-28')
            ->assertJsonPath('request.employee_number', 'NW-02')
            ->assertJsonPath('request.items.1.quantity', null)
            ->assertJsonPath('request.approver', 'Nadia Karim')
            ->assertJsonPath('request.can.decide', false)
            ->json('request.ref');
        $this->assertSame([1, 0], [$this->waiting($this->manager), $this->waiting($this->cashier)]);

        $code = $this->step($this->manager, $ref, 'decide', ['approve' => true, 'note' => 'Local brand please'])->assertOk()
            ->assertJsonPath('request.status', 'approved')
            ->assertJsonPath('request.decision.by', 'Nadia Karim')
            ->assertJsonPath('request.decision.title', 'Office manager')
            ->assertJsonPath('request.decision.at', '2026-12-28T08:00:00+00:00')
            ->json('request.decision.code');
        $this->assertMatchesRegularExpression('/^([2-9A-HJKMNP-Z]{4}-){2}[2-9A-HJKMNP-Z]{4}$/', $code);
        $this->assertSame([0, 1], [$this->waiting($this->manager), $this->waiting($this->cashier)]);

        $this->step($this->cashier, $ref, 'release', ['amount' => 12550, 'currency' => 'AED'])->assertOk()->assertJsonPath('request.money.words', 'AED one hundred twenty-five and 50/100 only');
        $this->step($this->cashier, $ref, 'issue')->assertOk()->assertJsonPath('request.status', 'issued')->assertJsonPath('request.can.receive', false);
        $this->assertSame([1, 0], [$this->waiting($this->worker), $this->waiting($this->cashier)]);
        $this->step($this->cashier, $ref, 'receive')->assertConflict();
        $this->step($this->worker, $ref, 'receive')->assertOk()->assertJsonPath('request.status', 'received')->assertJsonPath('request.received.by', 'Grace Hopper');
        $this->assertSame(0, $this->waiting($this->worker));

        // The code on a printed form finds the request it belongs to.
        $this->as($this->manager)->getJson($this->url('supplies?of=all&q='.strtolower($code)))->assertOk()->assertJsonCount(1, 'requests');
        $this->as($this->manager)->getJson($this->url('supplies?of=all&q=2222-2222-2222'))->assertOk()->assertJsonCount(0, 'requests');
    }

    public function test_the_owner_approves_until_someone_is_chosen_and_again_when_they_leave(): void
    {
        $ref = $this->ask()->assertJsonPath('request.approver', 'Ada Lovelace')->json('request.ref');
        $this->step($this->manager, $ref, 'decide', ['approve' => true])->assertNotFound();

        $this->set(['approver_id' => $this->manager->id])->assertOk();
        $this->as($this->worker)->getJson($this->url("supplies/{$ref}"))->assertJsonPath('request.approver', 'Nadia Karim');
        $this->assertSame([1, 0], [$this->waiting($this->manager), $this->waiting($this->owner)]);

        $this->as($this->owner)->deleteJson($this->url("members/{$this->manager->id}"))->assertOk();
        $this->as($this->owner)->getJson($this->url('supplies/settings'))->assertJsonPath('approver_id', null)->assertJsonPath('approver', 'Ada Lovelace');
        $this->assertSame(1, $this->waiting($this->owner));
        $this->step($this->owner, $ref, 'decide', ['approve' => true])->assertOk();

        // Coming back as a member does not bring the approvals back.
        app(WorkspaceProvisioner::class)->admit($this->workspace, $this->manager, 'member');
        $this->as($this->manager)->getJson($this->url('supplies?of=all'))->assertForbidden();
        $this->ask()->assertJsonPath('request.approver', 'Ada Lovelace');
    }

    public function test_nobody_but_the_owner_decides_on_their_own_request(): void
    {
        $this->set(['approver_id' => $this->manager->id])->assertOk();
        $ref = $this->ask(by: $this->manager)->assertJsonPath('request.approver', 'Ada Lovelace')->assertJsonPath('request.can.decide', false)->json('request.ref');
        $this->step($this->manager, $ref, 'decide', ['approve' => true])->assertForbidden();
        $this->step($this->owner, $ref, 'decide', ['approve' => true])->assertOk();

        $own = $this->ask(by: $this->owner)->assertJsonPath('request.approver', 'Nadia Karim')->json('request.ref');
        $this->step($this->owner, $own, 'decide', ['approve' => true])->assertOk();
    }

    public function test_a_request_is_decided_once(): void
    {
        $ref = $this->ask()->json('request.ref');
        $this->step($this->owner, $ref, 'decide', ['approve' => false, 'note' => 'We still have some'])->assertOk()
            ->assertJsonPath('request.status', 'rejected')->assertJsonPath('request.decision.approved', false)->assertJsonPath('request.decision.code', null)->assertJsonPath('request.decision.note', 'We still have some');
        foreach (['decide' => ['approve' => true], 'issue' => [], 'release' => ['amount' => 100, 'currency' => 'AED'], 'cancel' => []] as $step => $data) {
            $this->step($this->owner, $ref, $step, $data)->assertConflict();
        }
    }

    public function test_only_the_owner_chooses_the_approver_and_only_from_the_company(): void
    {
        $this->give($this->manager, [Permissions::SUPPLIES_SETUP]);
        $this->set(['usual_items' => ['Coffee', 'Pens']], $this->manager)->assertOk()->assertJsonPath('usual_items', ['Coffee', 'Pens']);
        $this->set(['approver_id' => $this->manager->id], $this->manager)->assertForbidden();
        $this->set(['approver_id' => User::factory()->create()->id])->assertUnprocessable();
        $this->set(['cashier' => false], $this->worker)->assertForbidden();
        $this->as($this->worker)->getJson($this->url('supplies/settings'))->assertForbidden();
    }

    public function test_each_permission_opens_only_its_own_step(): void
    {
        $ref = $this->ask()->json('request.ref');
        $this->step($this->owner, $ref, 'decide', ['approve' => true])->assertOk();
        $money = ['amount' => 100, 'currency' => 'AED'];

        $this->give($this->cashier, [Permissions::SUPPLIES_VIEW]);
        $this->as($this->cashier)->getJson($this->url('supplies?of=all'))->assertOk()->assertJsonCount(1, 'requests')->assertJsonPath('to_decide', 0);
        $this->step($this->cashier, $ref, 'release', $money)->assertForbidden();
        $this->step($this->cashier, $ref, 'issue')->assertForbidden();

        $this->give($this->cashier, [Permissions::SUPPLIES_ISSUE]);
        $this->step($this->cashier, $ref, 'release', $money)->assertForbidden();
        $this->give($this->cashier, [Permissions::SUPPLIES_PAY]);
        $this->step($this->cashier, $ref, 'issue')->assertForbidden();
        $this->step($this->cashier, $ref, 'release', $money)->assertOk();
        // The person who asked does not hand out money or items to themself.
        $this->step($this->worker, $ref, 'issue')->assertForbidden();
    }

    public function test_money_is_released_once_and_can_be_put_right(): void
    {
        $ref = $this->ask()->json('request.ref');
        $this->step($this->owner, $ref, 'release', ['amount' => 100, 'currency' => 'AED'])->assertConflict();
        $this->step($this->owner, $ref, 'decide', ['approve' => true])->assertOk();
        $this->step($this->owner, $ref, 'release', ['amount' => 0, 'currency' => 'AED'])->assertUnprocessable();
        $this->step($this->owner, $ref, 'release', ['amount' => 100, 'currency' => 'AED', 'correct' => true])->assertConflict();
        $this->step($this->owner, $ref, 'release', ['amount' => 100, 'currency' => 'AED'])->assertOk()->assertJsonPath('request.can.correct', true);
        $this->step($this->owner, $ref, 'release', ['amount' => 200, 'currency' => 'AED'])->assertConflict();
        $this->step($this->owner, $ref, 'release', ['amount' => 200, 'currency' => 'AED', 'correct' => true])->assertOk()->assertJsonPath('request.money.amount', 200);
        // Money is out, so it cannot be cancelled any more.
        $this->step($this->worker, $ref, 'cancel')->assertConflict();
        $this->step($this->owner, $ref, 'issue')->assertOk();
        $this->step($this->worker, $ref, 'receive')->assertOk();
        $this->step($this->owner, $ref, 'release', ['amount' => 300, 'currency' => 'AED', 'correct' => true])->assertOk()->assertJsonPath('request.status', 'received');
    }

    public function test_the_cashier_is_still_asked_when_the_items_were_issued_first(): void
    {
        $this->give($this->cashier, [Permissions::SUPPLIES_PAY]);
        $ref = $this->ask()->json('request.ref');
        $this->step($this->owner, $ref, 'decide', ['approve' => true])->assertOk();
        $this->step($this->owner, $ref, 'issue')->assertOk();
        $this->assertSame(1, $this->waiting($this->cashier));
        $this->step($this->cashier, $ref, 'release', ['amount' => 100, 'currency' => 'AED'])->assertOk()->assertJsonPath('request.status', 'issued');
        $this->assertSame(0, $this->waiting($this->cashier));
    }

    public function test_a_company_without_a_cashier_skips_that_step(): void
    {
        $this->set(['cashier' => false])->assertOk();
        $ref = $this->ask()->json('request.ref');
        $this->step($this->owner, $ref, 'decide', ['approve' => true])->assertOk()->assertJsonPath('request.cashier', false)->assertJsonPath('request.can.release', false);
        $this->step($this->owner, $ref, 'release', ['amount' => 100, 'currency' => 'AED'])->assertConflict();
        $this->step($this->owner, $ref, 'issue')->assertOk();
    }

    public function test_people_see_their_own_requests_only(): void
    {
        $ref = $this->ask()->json('request.ref');
        $this->as($this->cashier)->getJson($this->url("supplies/{$ref}"))->assertNotFound();
        $this->as($this->cashier)->get($this->url("supplies/{$ref}/pdf"))->assertNotFound();
        $this->as($this->cashier)->getJson($this->url('supplies?of=all'))->assertForbidden();
        $this->as($this->cashier)->getJson($this->url('supplies'))->assertOk()->assertJsonCount(0, 'requests')->assertJsonPath('to_decide', 0);
        $this->as($this->worker)->getJson($this->url('supplies'))->assertOk()->assertJsonCount(1, 'requests');
        $this->as($this->worker)->getJson($this->url('supplies/'.SupplyRequest::query()->value('id')))->assertNotFound();

        $stranger = User::factory()->create();
        $elsewhere = app(WorkspaceProvisioner::class)->create($stranger, 'Elsewhere', 'UTC');
        $this->as($stranger)->putJson("/api/workspaces/{$elsewhere->slug}/supplies/settings", ['enabled' => true])->assertOk();
        $this->as($stranger)->getJson("/api/workspaces/{$elsewhere->slug}/supplies/{$ref}")->assertNotFound();
        $this->as($stranger)->postJson("/api/workspaces/{$elsewhere->slug}/supplies/{$ref}/decide", ['approve' => true])->assertNotFound();
    }

    public function test_it_is_off_at_first_and_turning_it_off_loses_nothing(): void
    {
        $new = app(WorkspaceProvisioner::class)->create($this->owner, 'Second office', 'Asia/Dubai');
        $this->as($this->owner)->getJson("/api/workspaces/{$new->slug}/supplies")->assertNotFound();
        $this->as($this->owner)->getJson("/api/workspaces/{$new->slug}/supplies/settings")->assertOk()->assertJsonPath('enabled', false);

        $ref = $this->ask()->json('request.ref');
        $this->set(['enabled' => false])->assertOk()->assertJsonPath('requests', 1);
        $this->as($this->worker)->getJson($this->url("supplies/{$ref}"))->assertNotFound();
        $this->ask()->assertNotFound();
        $this->as($this->worker)->getJson($this->url('members'))->assertJsonPath('supplies', ['enabled' => false, 'waiting' => 0, 'sees_all' => false]);
        $this->set(['enabled' => true])->assertOk();
        $this->as($this->worker)->getJson($this->url("supplies/{$ref}"))->assertOk();
    }

    public function test_numbers_go_on_and_none_is_used_twice(): void
    {
        $number = fn () => $this->ask()->assertCreated()->json('request.number');
        $this->assertSame(['NW/IOSRF/23', 'NW/IOSRF/24'], [$number(), $number()]);
        $this->set(['next_number' => 24])->assertUnprocessable()->assertJsonValidationErrors('next_number');
        // Past the numbers that are taken already.
        $this->set(['next_number' => 22])->assertOk();
        $this->assertSame(['NW/IOSRF/22', 'NW/IOSRF/25'], [$number(), $number()]);
        $this->set(['prefix' => '', 'next_number' => 1])->assertOk()->assertJsonPath('prefix', '');
        $this->assertSame('1', $number());
        $this->set(['prefix' => '<b>'])->assertUnprocessable();
    }

    public function test_what_is_asked_for_is_checked(): void
    {
        $this->ask(['items' => []])->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->ask(['items' => [['name' => '']]])->assertUnprocessable()->assertJsonValidationErrors('items.0.name');
        $this->ask(['items' => [['name' => 'Pens', 'quantity' => 0]]])->assertUnprocessable();
        $this->ask(['items' => [['name' => 'Pens', 'urgency' => 'now']]])->assertUnprocessable();
        $this->assertSame(0, SupplyRequest::query()->count());
    }

    public function test_a_request_can_be_cancelled_until_something_was_handed_over(): void
    {
        $ref = $this->ask()->json('request.ref');
        $this->step($this->owner, $ref, 'cancel')->assertConflict();
        $this->step($this->worker, $ref, 'cancel')->assertOk()->assertJsonPath('request.status', 'cancelled');
        $this->step($this->owner, $ref, 'decide', ['approve' => true])->assertConflict();

        $approved = $this->ask()->json('request.ref');
        $this->step($this->owner, $approved, 'decide', ['approve' => true])->assertOk();
        $this->step($this->owner, $approved, 'cancel')->assertOk()->assertJsonPath('request.status', 'cancelled');
        $this->step($this->owner, $approved, 'issue')->assertConflict();
    }

    public function test_when_someone_leaves_nothing_waits_for_them(): void
    {
        $pending = $this->ask()->json('request.ref');
        $approved = $this->ask()->json('request.ref');
        $this->step($this->owner, $approved, 'decide', ['approve' => true])->assertOk();
        $this->as($this->worker)->getJson('/api/me/export')->assertOk()->assertJsonCount(2, 'supply_requests')->assertJsonPath('supply_requests.0.items.0.name', 'Coffee');
        $this->as($this->worker)->deleteJson('/api/me', ['password' => 'password'])->assertOk();

        $this->as($this->owner)->getJson($this->url("supplies/{$pending}"))->assertOk()->assertJsonPath('request.status', 'cancelled')->assertJsonPath('request.requested_by', 'Grace Hopper');
        $this->step($this->owner, $approved, 'issue')->assertOk()->assertJsonPath('request.can.receive', true);
        $this->step($this->owner, $approved, 'receive')->assertOk()->assertJsonPath('request.received.by', 'Ada Lovelace');
    }

    public function test_it_prints_with_the_signature_only_once_it_is_approved(): void
    {
        $ref = $this->ask()->json('request.ref');
        $page = fn () => view('supply-request', [
            'workspace' => $this->workspace, 'request' => SupplyRequest::query()->with('items')->findOrFail(OpaqueId::decode($ref)),
            'accent' => '#0e7c66', 'logo' => null, 'wide' => fn () => false, 'cashier' => true, 'amount' => null, 'words' => null,
        ])->render();
        $this->assertStringContainsString('Not approved yet', $page());
        $this->assertStringNotContainsString('Digitally approved by', $page());

        $code = $this->step($this->owner, $ref, 'decide', ['approve' => true])->json('request.decision.code');
        $this->assertStringNotContainsString('Not approved yet', $page());
        foreach (['Digitally approved by', 'Ada Lovelace', '28 December 2026, 12:00 (UTC+04:00)', $code, 'NW/IOSRF/23', 'Coffee'] as $text) {
            $this->assertStringContainsString($text, $page());
        }

        $pdf = $this->as($this->worker)->get($this->url("supplies/{$ref}/pdf"))->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename="NW-IOSRF-23.pdf"');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_the_right_people_are_told_and_no_push_event_or_log_says_what_it_is(): void
    {
        $told = [];
        $this->mock(WebPushNotifier::class)->shouldReceive('tell')->andReturnUsing(function (int $id, array $payload) use (&$told) {
            $told[] = [$id, $payload['body']];
        });
        $heard = [];
        $this->app->instance(AblyPublisher::class, Mockery::mock(AblyPublisher::class)->shouldIgnoreMissing()->shouldReceive('announce')->andReturnUsing(function (...$said) use (&$heard) {
            $heard[] = $said;
        })->getMock());
        $this->give($this->cashier, [Permissions::SUPPLIES_PAY]);
        $heard = [];

        $ref = $this->ask()->json('request.ref');
        $this->step($this->owner, $ref, 'decide', ['approve' => true, 'note' => 'Secret note'])->assertOk();
        $this->step($this->owner, $ref, 'release', ['amount' => 98765400, 'currency' => 'AED'])->assertOk();
        $this->step($this->owner, $ref, 'issue')->assertOk();

        $this->assertSame([
            [$this->owner->id, 'Grace Hopper asked for office supplies'],
            [$this->worker->id, 'Your supplies request was approved'],
            [$this->cashier->id, 'Supplies request NW/IOSRF/23 was approved and is ready for the next step'],
            [$this->worker->id, 'Your office supplies were issued. Confirm when you have them.'],
        ], $told);
        $this->assertSame(array_fill(0, 4, [$this->workspace->id, 'supplies.changed']), $heard);
        $log = AuditEvent::query()->where('action', 'like', 'supplies.%')->orderBy('id')->get();
        $this->assertSame(['supplies.settings_changed', 'supplies.requested', 'supplies.approved', 'supplies.money_released', 'supplies.issued'], $log->pluck('action')->all());
        foreach (['98765400', 'Secret note', 'Coffee'] as $private) {
            $this->assertStringNotContainsString($private, $log->toJson());
        }
    }

    /** @param  array<string, mixed>  $data */
    private function set(array $data, ?User $by = null): TestResponse
    {
        return $this->as($by ?? $this->owner)->putJson($this->url('supplies/settings'), $data);
    }

    /** @param  array<string, mixed>  $data */
    private function ask(array $data = [], ?User $by = null): TestResponse
    {
        return $this->as($by ?? $this->worker)->postJson($this->url('supplies'), ['items' => [
            ['name' => 'Coffee', 'quantity' => 5, 'urgency' => 'high', 'remarks' => 'Ground, 500 g'],
            ['name' => 'Cleaning supplies'],
        ], ...$data]);
    }

    /** @param  array<string, mixed>  $data */
    private function step(User $by, string $ref, string $step, array $data = []): TestResponse
    {
        return $this->as($by)->postJson($this->url("supplies/{$ref}/{$step}"), $data);
    }

    private function waiting(User $person): int
    {
        $answer = $this->as($person)->getJson($this->url('members'))->assertOk();

        // Steps for others are approvals; confirming that one's own items arrived is on the Supplies page.
        return $answer->json('approvals.waiting') + $answer->json('supplies.waiting');
    }

    /** @param  list<string>  $permissions */
    private function give(User $person, array $permissions): void
    {
        $this->as($this->owner)->putJson($this->url("members/{$person->id}/permissions"), ['permissions' => $permissions])->assertOk();
    }

    private function as(User $person): static
    {
        return $this->actingAs($person);
    }

    private function url(string $path): string
    {
        return "/api/workspaces/{$this->workspace->slug}/{$path}";
    }
}

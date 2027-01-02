<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\LeaveDay;
use App\Models\LeaveRequest;
use App\Models\PayrollSetting;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\NativePushNotifier;
use App\Services\WebPushNotifier;
use App\Services\WorkspaceProvisioner;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** Leave types and quotas, who decides, and what approved leave does to attendance. */
class LeaveTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private User $lead;

    private User $worker;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        // A Monday. The working week is Monday to Friday, 09:00–17:00.
        $this->travelTo(Carbon::parse('2027-03-01 10:00', 'Asia/Dubai')->utc());
        [$this->owner, $this->admin, $this->lead, $this->worker] = User::factory()->count(4)->create()->all();
        $provisioner = app(WorkspaceProvisioner::class);
        $this->workspace = $provisioner->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        $provisioner->admit($this->workspace, $this->admin, 'admin');
        $provisioner->admit($this->workspace, $this->lead, 'member');
        $provisioner->admit($this->workspace, $this->worker, 'member');
    }

    // ---- quota -------------------------------------------------------------------------------

    public function test_an_approved_request_uses_quota_for_working_days_only(): void
    {
        $type = $this->type(['quota_days' => 20]);
        $this->workspace->holidays()->create(['name' => 'Founders day', 'observed_on' => '2027-03-08']);

        // Thursday to Tuesday, with a weekend and a holiday between.
        $id = $this->ask($type, '2027-03-04', '2027-03-09')->assertCreated()->json('request.id');
        $this->assertBalance(['used' => 0, 'pending' => 3, 'remaining' => 20]);
        $this->assertSame(0, LeaveDay::query()->count());

        $this->approve($id)->assertOk()->assertJsonPath('request.paid_days', 3)->assertJsonPath('request.unpaid_days', 0);
        $this->assertBalance(['used' => 3, 'pending' => 0, 'remaining' => 17]);
    }

    public function test_approved_days_wait_until_they_have_been_and_are_then_used(): void
    {
        $type = $this->type(['quota_days' => 20]);
        $id = $this->ask($type, '2027-03-04', '2027-03-09')->assertCreated()->assertJsonPath('request.days', 4)->json('request.id');
        $this->assertBalance(['taken' => 0, 'upcoming' => 0, 'pending' => 4, 'remaining' => 20]);

        // Approved: off the balance at once, and still to come.
        $this->approve($id)->assertOk()->assertJsonPath('request.days', 4)->assertJsonPath('request.taken_days', 0);
        $this->assertBalance(['taken' => 0, 'upcoming' => 4, 'used' => 4, 'pending' => 0, 'remaining' => 16]);

        // Friday, the second day of it. Today counts as used.
        $this->travelTo(Carbon::parse('2027-03-05 10:00', 'Asia/Dubai')->utc());
        $this->assertBalance(['taken' => 2, 'upcoming' => 2, 'used' => 4, 'remaining' => 16]);
        $this->actingAs($this->worker)->getJson($this->url('leave'))->assertJsonPath('mine.0.taken_days', 2);

        $this->travelTo(Carbon::parse('2027-03-10 10:00', 'Asia/Dubai')->utc());
        $this->assertBalance(['taken' => 4, 'upcoming' => 0, 'used' => 4, 'remaining' => 16]);
    }

    public function test_people_find_their_leave_of_next_year_among_their_requests(): void
    {
        $type = $this->type();
        $this->travelTo(Carbon::parse('2027-12-30 10:00', 'Asia/Dubai')->utc());
        $id = $this->ask($type, '2028-01-10', '2028-01-12')->assertCreated()->json('request.id');

        $this->actingAs($this->worker)->getJson($this->url('leave'))->assertOk()
            ->assertJsonPath('mine.0.id', $id)
            ->assertJsonPath('mine.0.status', 'pending')
            // Its days belong to the year they are in.
            ->assertJsonPath('balances.0.pending', 0);
        $this->actingAs($this->worker)->getJson($this->url('leave?year=2028'))->assertJsonPath('mine.0.id', $id)->assertJsonPath('balances.0.pending', 3);
        $this->actingAs($this->lead)->getJson($this->url('leave'))->assertJsonCount(0, 'mine');
    }

    public function test_a_calendar_type_counts_every_day(): void
    {
        $id = $this->ask($this->type(['counting' => 'calendar']), '2027-03-04', '2027-03-09')->assertCreated()->json('request.id');
        $this->approve($id)->assertOk()->assertJsonPath('request.paid_days', 6);
    }

    public function test_days_past_the_quota_are_unpaid_unless_the_approver_pays_for_them(): void
    {
        $type = $this->type(['quota_days' => 2]);
        $this->actingAs($this->worker)->postJson($this->url('leave/preview'), $this->dates($type, '2027-03-02', '2027-03-04'))
            ->assertOk()->assertJsonPath('quote', ['days' => 3, 'covered_days' => 2, 'over_days' => 1, 'worked_days' => 0]);

        $first = $this->ask($type, '2027-03-02', '2027-03-04')->assertCreated()->json('request.id');
        $this->approve($first, ['over_days' => 1])->assertOk()->assertJsonPath('request.paid_days', 2)->assertJsonPath('request.unpaid_days', 1);

        $second = $this->ask($type, '2027-03-10', '2027-03-10')->assertCreated()->json('request.id');
        $this->approve($second, ['over_days' => 1, 'pay_over_quota' => true])->assertOk()->assertJsonPath('request.paid_days', 1);
        $this->assertBalance(['used' => 3, 'remaining' => -1]);
    }

    public function test_the_approver_says_whether_half_a_day_is_paid(): void
    {
        $type = $this->type(['quota_days' => 10]);
        $this->ask($type, '2027-03-02', '2027-03-03', ['half' => 'morning'])->assertUnprocessable()->assertJsonValidationErrors('half');

        $id = $this->ask($type, '2027-03-02', '2027-03-02', ['half' => 'morning'])->assertCreated()->json('request.id');
        $this->approve($id)->assertUnprocessable()->assertJsonValidationErrors('paid');
        $this->approve($id, ['paid' => true])->assertOk()->assertJsonPath('request.paid_days', 0.5);
        $this->assertBalance(['used' => 0.5, 'remaining' => 9.5]);

        $id = $this->ask($type, '2027-03-03', '2027-03-03', ['half' => 'afternoon'])->assertCreated()->json('request.id');
        $this->approve($id, ['paid' => false])->assertOk()->assertJsonPath('request.unpaid_days', 0.5);
        $this->assertBalance(['used' => 0.5]);
    }

    public function test_unused_days_carry_over_up_to_the_limit(): void
    {
        $type = $this->type(['quota_days' => 20, 'carry_days' => 5, 'first_year' => 2027]);
        $this->travelTo(Carbon::parse('2028-01-10 10:00', 'Asia/Dubai')->utc());
        $this->assertBalance(['quota' => 20, 'carried' => 5, 'remaining' => 25]);

        // A quota changed this year leaves last year's alone.
        $this->actingAs($this->owner)->putJson($this->url("leave/types/{$type}"), $this->typeInput(['quota_days' => 10, 'carry_days' => 5]))->assertOk();
        $this->assertBalance(['quota' => 10, 'carried' => 5, 'remaining' => 15]);
        $this->actingAs($this->worker)->getJson($this->url('leave?year=2027'))->assertJsonPath('balances.0.quota', 20);
    }

    public function test_days_that_next_year_counts_on_are_not_offered_twice(): void
    {
        $type = $this->type(['quota_days' => 4, 'carry_days' => 2]);
        $id = $this->ask($type, '2028-01-03', '2028-01-10')->json('request.id'); // Six working days: four, and two carried.
        $this->approve($id)->assertOk()->assertJsonPath('request.paid_days', 6);
        $this->assertBalance(['used' => 0, 'lent' => 2, 'remaining' => 2]);
    }

    public function test_an_old_type_can_still_be_changed(): void
    {
        $type = $this->type();
        $this->travelTo(Carbon::parse('2034-03-01 10:00', 'Asia/Dubai')->utc());
        $this->actingAs($this->owner)->putJson($this->url("leave/types/{$type}"), $this->typeInput(['active' => false]))->assertOk();
    }

    public function test_a_type_nobody_asked_for_can_be_deleted(): void
    {
        $type = $this->type();
        $sick = $this->actingAs($this->owner)->postJson($this->url('leave/types'), $this->typeInput(['name' => 'Sick']))->assertCreated()->json('types.1.id');
        $this->putJson($this->url("members/{$this->worker->id}/leave-quotas/{$type}"), ['quota_days' => 5])->assertOk();
        PayrollSetting::query()->create(['workspace_id' => $this->workspace->id, 'enabled' => true, 'currency' => 'AED', 'rules' => ['leave_payout_types' => [$type, $sick], 'loans' => true]]);

        $this->deleteJson($this->url("leave/types/{$type}"))->assertOk()->assertJsonCount(1, 'types')->assertJsonPath('types.0.id', $sick);

        $this->assertDatabaseMissing('leave_quotas', ['leave_type_id' => $type]);
        $this->assertDatabaseHas('audit_events', ['action' => 'leave.type_deleted']);
        // Or the payroll settings could not be saved any more.
        $this->assertEquals(['leave_payout_types' => [$sick], 'loans' => true], PayrollSetting::query()->sole()->rules);
        $this->ask($type, '2027-03-02', '2027-03-02')->assertUnprocessable();
        // The name is free again.
        $this->actingAs($this->owner)->postJson($this->url('leave/types'), $this->typeInput())->assertCreated();
    }

    public function test_a_type_someone_asked_for_is_turned_off_and_never_deleted(): void
    {
        $type = $this->type();
        $id = $this->ask($type, '2027-03-02', '2027-03-02')->assertCreated()->json('request.id');
        $this->approve($id)->assertOk();

        $this->actingAs($this->owner)->deleteJson($this->url("leave/types/{$type}"))->assertConflict();
        $this->assertDatabaseHas('leave_types', ['id' => $type]);
        $this->assertSame(1, LeaveDay::query()->count());

        // A withdrawn request is someone's history too.
        $other = $this->postJson($this->url('leave/types'), $this->typeInput(['name' => 'Study']))->assertCreated()->json('types.1.id');
        $withdrawn = $this->ask($other, '2027-03-10', '2027-03-10')->json('request.id');
        $this->postJson($this->url("leave/requests/{$withdrawn}/cancel"))->assertOk();
        $this->actingAs($this->owner)->deleteJson($this->url("leave/types/{$other}"))->assertConflict();

        $this->putJson($this->url("leave/types/{$type}"), $this->typeInput(['active' => false]))->assertOk()->assertJsonPath('types.0.requests', 1);
        $this->ask($type, '2027-03-11', '2027-03-11')->assertUnprocessable();
        $this->assertBalance(['used' => 1]);
    }

    public function test_one_person_can_have_their_own_quota(): void
    {
        $type = $this->type(['quota_days' => 20]);
        $url = $this->url("members/{$this->worker->id}/leave-quotas/{$type}");

        $this->actingAs($this->owner)->putJson($url, [])->assertUnprocessable();
        $this->actingAs($this->owner)->putJson($url, ['inherit' => false])->assertUnprocessable();
        $this->actingAs($this->owner)->putJson($url, ['quota_days' => 0.3])->assertUnprocessable();
        $this->actingAs($this->owner)->putJson($url, ['quota_days' => 25.5])->assertOk();
        $this->assertBalance(['quota' => 25.5]);
        $this->actingAs($this->owner)->putJson($url, ['quota_days' => null])->assertOk();
        $this->assertBalance(['quota' => null, 'remaining' => null]);
        $this->actingAs($this->owner)->putJson($url, ['inherit' => true])->assertOk();
        $this->assertBalance(['quota' => 20]);
    }

    public function test_the_approver_cannot_decide_on_numbers_that_have_changed(): void
    {
        $type = $this->type(['quota_days' => 1]);
        $first = $this->ask($type, '2027-03-02', '2027-03-02')->assertCreated()->json('request.id');
        $second = $this->ask($type, '2027-03-03', '2027-03-03')->assertCreated()->json('request.id');

        // Both showed as covered; only one still is.
        $this->approve($first)->assertOk();
        $this->approve($second)->assertStatus(409);
        $this->approve($second, ['over_days' => 1])->assertOk()->assertJsonPath('request.unpaid_days', 1);
        $this->approve($second, ['over_days' => 1])->assertStatus(409);
        $this->assertSame(2, LeaveDay::query()->count());
    }

    public function test_what_cannot_be_asked_for(): void
    {
        $type = $this->type();
        $this->ask($type, '2027-03-06', '2027-03-07')->assertJsonValidationErrors('start_date'); // A weekend.
        $this->ask($type, '2027-03-05', '2027-03-04')->assertJsonValidationErrors('end_date');
        $this->ask($type, '2026-11-02', '2026-11-02')->assertJsonValidationErrors('start_date');
        $this->ask($type, '2029-01-03', '2029-01-03')->assertJsonValidationErrors('end_date');
        $this->actingAs($this->worker)->postJson($this->url('leave/preview'), $this->dates($type, '9000-01-01', '9000-12-31'))->assertJsonValidationErrors('end_date');

        $this->ask($type, '2027-03-02', '2027-03-04')->assertCreated();
        $this->ask($type, '2027-03-04', '2027-03-05')->assertJsonValidationErrors('start_date');

        $this->actingAs($this->owner)->putJson($this->url("leave/types/{$type}"), $this->typeInput(['active' => false]))->assertOk();
        $this->ask($type, '2027-03-10', '2027-03-10')->assertJsonValidationErrors('leave_type_id');
    }

    // ---- who decides -------------------------------------------------------------------------

    public function test_a_request_goes_to_the_persons_approver_then_the_default_then_the_owner(): void
    {
        $id = $this->ask($this->type(), '2027-03-02', '2027-03-02')->json('request.id');
        $this->assertWaitingFor($this->owner);

        $this->actingAs($this->owner)->putJson($this->url('leave/approver'), ['user_id' => $this->admin->id])->assertOk();
        $this->assertWaitingFor($this->admin);

        $this->actingAs($this->admin)->putJson($this->url("members/{$this->worker->id}/leave-approver"), ['user_id' => $this->lead->id])->assertOk();
        $this->assertWaitingFor($this->lead);

        // The admin is no longer the one; the owner always may, from the list of all requests.
        $this->actingAs($this->owner)->getJson($this->url('leave'))->assertJsonPath('to_decide', [])
            ->assertJsonPath('all.0.can_decide', true)->assertJsonPath('all.0.over_days', 0)->assertJsonPath('all.0.available_days', 20);
        $this->actingAs($this->admin)->getJson($this->url('leave'))->assertJsonPath('all.0.can_decide', false)->assertJsonMissingPath('all.0.over_days');
        $this->approve($id, by: $this->admin)->assertForbidden();
        $this->approve($id, by: $this->worker)->assertForbidden();

        // Someone who leaves is skipped.
        $this->actingAs($this->owner)->deleteJson($this->url("members/{$this->lead->id}"))->assertOk();
        $this->assertWaitingFor($this->admin);
        $this->approve($id, by: $this->owner)->assertOk();
    }

    public function test_nobody_but_the_owner_decides_their_own_leave(): void
    {
        $type = $this->type();
        $this->actingAs($this->owner)->putJson($this->url('leave/approver'), ['user_id' => $this->admin->id])->assertOk();
        $this->actingAs($this->owner)->putJson($this->url("members/{$this->admin->id}/leave-approver"), ['user_id' => $this->admin->id])->assertUnprocessable();

        $own = $this->ask($type, '2027-03-02', '2027-03-02', by: $this->admin)->json('request.id');
        $this->approve($own, by: $this->admin)->assertForbidden();
        $this->assertWaitingFor($this->owner);

        $owners = $this->ask($type, '2027-03-02', '2027-03-02', by: $this->owner)->json('request.id');
        $this->approve($owners, by: $this->owner)->assertOk();
    }

    public function test_leave_settings_need_the_permission_and_approvers_an_owner_or_admin(): void
    {
        $type = $this->type();
        $approver = ['user_id' => $this->lead->id];

        $this->actingAs($this->lead)->getJson($this->url('leave/settings'))->assertForbidden();
        $this->actingAs($this->lead)->postJson($this->url('leave/types'), $this->typeInput(['name' => 'Study']))->assertForbidden();
        $this->actingAs($this->lead)->deleteJson($this->url("leave/types/{$type}"))->assertForbidden();

        $this->member($this->lead)->update(['permissions' => [Permissions::LEAVE_MANAGE]]);
        $this->actingAs($this->lead)->getJson($this->url('leave/settings'))->assertOk();
        $this->actingAs($this->lead)->postJson($this->url('leave/types'), $this->typeInput(['name' => 'Study']))->assertCreated();
        $this->actingAs($this->lead)->putJson($this->url('leave/approver'), $approver)->assertForbidden();
        $this->actingAs($this->lead)->putJson($this->url("members/{$this->worker->id}/leave-approver"), $approver)->assertForbidden();

        // It opens the settings, not other people's requests.
        $id = $this->ask($type, '2027-03-02', '2027-03-02', ['reason' => 'Surgery'])->json('request.id');
        $this->assertStringNotContainsString('Surgery', $this->actingAs($this->lead)->getJson($this->url('leave'))->getContent());
        $this->approve($id, by: $this->lead)->assertForbidden();
    }

    public function test_one_workspace_cannot_reach_the_leave_of_another(): void
    {
        $type = $this->type();
        $id = $this->ask($type, '2027-03-02', '2027-03-02')->json('request.id');
        $stranger = User::factory()->create();
        $other = app(WorkspaceProvisioner::class)->create($stranger, 'Southwind', 'Asia/Dubai');
        $this->actingAs($stranger);

        $this->postJson("/api/workspaces/{$other->slug}/leave/requests/{$id}/decide", ['approve' => true, 'over_days' => 0])->assertNotFound();
        $this->postJson("/api/workspaces/{$other->slug}/leave/requests/{$id}/cancel")->assertNotFound();
        $this->putJson("/api/workspaces/{$other->slug}/leave/types/{$type}", $this->typeInput())->assertNotFound();
        $this->deleteJson("/api/workspaces/{$other->slug}/leave/types/{$type}")->assertNotFound();
        $this->postJson("/api/workspaces/{$other->slug}/leave/requests", $this->dates($type, '2027-03-02', '2027-03-02'))->assertUnprocessable();
        $this->putJson("/api/workspaces/{$other->slug}/leave/approver", ['user_id' => $this->worker->id])->assertUnprocessable();
        $this->putJson("/api/workspaces/{$other->slug}/members/{$this->worker->id}/leave-quotas/{$type}", ['quota_days' => 1])->assertNotFound();
    }

    // ---- privacy -----------------------------------------------------------------------------

    public function test_coworkers_see_the_type_and_dates_but_never_the_reason_or_the_pay(): void
    {
        $id = $this->ask($this->type(['name' => 'Sick']), '2027-03-01', '2027-03-02', ['reason' => 'Surgery'])->json('request.id');
        $this->approve($id, ['note' => 'Rest well'])->assertOk();

        $this->assertStringNotContainsString('Surgery', json_encode(DB::table('leave_requests')->get()));
        $this->assertStringNotContainsString('Surgery', json_encode(DB::table('audit_events')->get()));

        $page = $this->actingAs($this->lead)->getJson($this->url('leave'))->assertOk()
            ->assertJsonPath('away.0', ['user_id' => $this->worker->id, 'type' => 'Sick', 'half' => null, 'from' => '2027-03-01', 'until' => '2027-03-02'])
            ->assertJsonPath('all', []);
        $people = $this->getJson($this->url('members'))->assertOk();
        $this->assertSame(['type' => 'Sick', 'half' => null, 'until' => '2027-03-02'], collect($people->json('members'))->firstWhere('id', $this->worker->id)['on_leave']);
        foreach ([$page, $people] as $response) {
            $this->assertStringNotContainsString('Surgery', $response->getContent());
            $this->assertStringNotContainsString('Rest well', $response->getContent());
        }

        $this->actingAs($this->admin)->getJson($this->url('leave'))->assertJsonPath('all.0.reason', 'Surgery');
        $this->actingAs($this->worker)->getJson($this->url('leave'))->assertJsonPath('mine.0.note', 'Rest well');
        $this->actingAs($this->worker)->getJson('/api/me/export')->assertOk()->assertJsonPath('leave_requests.0.reason', 'Surgery')->assertJsonPath('leave_requests.0.days.0.paid', 1);
    }

    public function test_each_side_is_told_without_the_type_or_the_reason(): void
    {
        $sent = (object) ['pushes' => []];
        foreach ([WebPushNotifier::class, NativePushNotifier::class] as $notifier) {
            $this->mock($notifier)->shouldReceive('tell')->andReturnUsing(function (int $to, array $payload) use ($sent, $notifier) {
                if ($notifier === WebPushNotifier::class) {
                    $sent->pushes[] = [$to, $payload['body']];
                }
                $this->assertStringNotContainsString('Sick', json_encode($payload));
                $this->assertStringNotContainsString('Surgery', json_encode($payload));
            });
        }

        $id = $this->ask($this->type(['name' => 'Sick']), '2027-03-02', '2027-03-02', ['reason' => 'Surgery'])->json('request.id');
        $this->approve($id)->assertOk();
        $this->actingAs($this->worker)->postJson($this->url("leave/requests/{$id}/cancel"))->assertOk();

        $this->assertSame([
            [$this->owner->id, $this->worker->name.' asked for leave'],
            [$this->worker->id, 'Your leave request was approved'],
            [$this->owner->id, $this->worker->name.' cancelled their leave'],
        ], $sent->pushes);
    }

    public function test_an_approver_who_is_no_admin_sees_and_can_end_the_leave_they_approve(): void
    {
        $type = $this->type();
        $this->actingAs($this->owner)->putJson($this->url("members/{$this->worker->id}/leave-approver"), ['user_id' => $this->lead->id])->assertOk();
        $id = $this->ask($type, '2027-03-01', '2027-03-03', ['reason' => 'Surgery'])->json('request.id');
        $this->ask($type, '2027-03-02', '2027-03-02', ['reason' => 'Moving house'], $this->admin)->assertCreated();
        $this->approve($id, by: $this->lead)->assertOk();

        $page = $this->actingAs($this->lead)->getJson($this->url('leave'))->assertJsonCount(1, 'all')->assertJsonPath('all.0.can_cancel', true);
        $this->assertStringNotContainsString('Moving house', $page->getContent());
        $this->postJson($this->url("leave/requests/{$id}/cancel"))->assertOk();
        $this->actingAs($this->worker)->getJson($this->url('leave'))->assertJsonPath('all', []);
    }

    // ---- taking it back ----------------------------------------------------------------------

    public function test_cancelling_returns_the_days_and_once_it_started_only_the_approver_can(): void
    {
        $type = $this->type(['quota_days' => 10]);
        $later = $this->ask($type, '2027-03-02', '2027-03-03')->json('request.id');
        $this->approve($later)->assertOk();
        $this->actingAs($this->lead)->postJson($this->url("leave/requests/{$later}/cancel"))->assertForbidden();
        $this->actingAs($this->worker)->postJson($this->url("leave/requests/{$later}/cancel"))->assertOk()->assertJsonPath('request.status', 'cancelled');
        $this->assertBalance(['used' => 0, 'remaining' => 10]);

        $started = $this->ask($type, '2027-03-01', '2027-03-02')->json('request.id');
        $this->approve($started)->assertOk();
        $this->actingAs($this->worker)->postJson($this->url("leave/requests/{$started}/cancel"))->assertUnprocessable();
        $this->actingAs($this->owner)->postJson($this->url("leave/requests/{$started}/cancel"))->assertOk();
        $this->assertBalance(['used' => 0]);

        $rejected = $this->ask($type, '2027-03-04', '2027-03-04')->json('request.id');
        $this->actingAs($this->owner)->postJson($this->url("leave/requests/{$rejected}/decide"), ['approve' => false, 'note' => 'Launch week'])->assertOk()->assertJsonPath('request.status', 'rejected');
        $this->actingAs($this->owner)->postJson($this->url("leave/requests/{$rejected}/cancel"))->assertUnprocessable();
    }

    public function test_a_holiday_added_later_gives_the_day_back_or_covers_an_unpaid_one(): void
    {
        $type = $this->type(['quota_days' => 2]);
        $id = $this->ask($type, '2027-03-02', '2027-03-04')->json('request.id');
        $this->approve($id, ['over_days' => 1])->assertOk();

        $this->holiday('2027-03-02');
        $this->assertSame([['2027-03-03', 2], ['2027-03-04', 2]], LeaveDay::query()->orderBy('date')->get()->map(fn (LeaveDay $day) => [$day->date->toDateString(), $day->paid_units])->all());
        $this->assertBalance(['used' => 2]);

        $this->holiday('2027-03-04');
        $this->assertBalance(['used' => 1, 'remaining' => 1]);
    }

    public function test_changing_how_a_type_counts_leaves_approved_leave_alone(): void
    {
        $type = $this->type(['counting' => 'calendar']);
        $id = $this->ask($type, '2027-03-04', '2027-03-08')->json('request.id');
        $this->approve($id)->assertOk();
        $this->actingAs($this->owner)->putJson($this->url("leave/types/{$type}"), $this->typeInput(['counting' => 'working']))->assertOk();

        $this->holiday('2027-03-05');
        $this->assertBalance(['used' => 5]);
    }

    public function test_someone_who_leaves_keeps_the_past_and_loses_the_rest(): void
    {
        $type = $this->type();
        $current = $this->ask($type, '2027-03-01', '2027-03-03')->json('request.id');
        $next = $this->ask($type, '2027-03-10', '2027-03-10')->json('request.id');
        $this->approve($current)->assertOk();
        $this->approve($next)->assertOk();
        $waiting = $this->ask($type, '2027-03-15', '2027-03-15')->json('request.id');

        $this->actingAs($this->owner)->deleteJson($this->url("members/{$this->worker->id}"))->assertOk();
        $this->assertSame(['2027-03-01'], LeaveDay::query()->get()->map(fn (LeaveDay $day) => $day->date->toDateString())->all());
        $this->assertSame('approved', LeaveRequest::query()->find($current)->status);
        $this->assertSame(['cancelled', 'cancelled'], LeaveRequest::query()->findMany([$next, $waiting])->pluck('status')->all());

        // Their leave earlier this year does not get in the way of a holiday.
        $this->holiday('2027-03-01');
        $this->assertSame(0, LeaveDay::query()->count());
    }

    // ---- attendance --------------------------------------------------------------------------

    public function test_a_full_day_of_leave_is_a_day_off_even_when_approved_afterwards(): void
    {
        $this->shift('2027-03-01', '09:00', '12:00');
        $this->actingAs($this->owner)->getJson($this->url('attendance?month=2027-03'))
            ->assertJsonPath('rows.0.leave', null)->assertJsonPath('rows.0.regular_minutes', 180);
        $this->actingAs($this->worker)->getJson($this->url('schedule'))->assertJsonPath('schedule.week_expected_minutes', 2400);

        $id = $this->ask($this->type(), '2027-03-01', '2027-03-02')->json('request.id');
        $this->actingAs($this->owner)->getJson($this->url('leave'))->assertJsonPath('to_decide.0.worked_days', 1);
        $this->approve($id)->assertOk();

        $this->actingAs($this->owner)->getJson($this->url('attendance?month=2027-03'))
            ->assertJsonPath('rows.0.leave', ['type' => 'Annual', 'half' => null, 'pay' => 'paid'])
            ->assertJsonPath('rows.0.regular_minutes', 0)
            ->assertJsonPath('rows.0.overtime_minutes', 180)
            ->assertJsonPath('leave.1', ['user_id' => $this->worker->id, 'date' => '2027-03-02', 'type' => 'Annual', 'half' => null, 'pay' => 'paid']);
        $this->actingAs($this->worker)->getJson($this->url('schedule'))->assertJsonPath('schedule.week_expected_minutes', 1440);
        $this->actingAs($this->lead)->getJson($this->url('schedule'))->assertJsonPath('schedule.week_expected_minutes', 2400);
        // Without the permission, only their own.
        $this->actingAs($this->lead)->getJson($this->url('attendance?month=2027-03'))->assertJsonPath('leave', []);

        $this->actingAs($this->owner)->postJson($this->url("leave/requests/{$id}/cancel"))->assertOk();
        $this->actingAs($this->owner)->getJson($this->url('attendance?month=2027-03'))->assertJsonPath('rows.0.overtime_minutes', 0);
    }

    public function test_half_a_day_of_leave_halves_the_day(): void
    {
        $id = $this->ask($this->type(), '2027-03-01', '2027-03-01', ['half' => 'morning'])->json('request.id');
        $this->approve($id, ['paid' => true])->assertOk();
        $this->shift('2027-03-01', '12:00', '17:00');

        $this->actingAs($this->worker)->getJson($this->url('attendance/today'))
            ->assertJsonPath('day.standard_day_minutes', 240)
            ->assertJsonPath('day.regular_minutes', 240)
            ->assertJsonPath('day.overtime_minutes', 60);
        $this->actingAs($this->worker)->getJson($this->url('schedule'))->assertJsonPath('schedule.week_expected_minutes', 2160);
    }

    public function test_the_export_expects_less_of_someone_on_leave(): void
    {
        $type = $this->type(['quota_days' => 1]);
        $id = $this->ask($type, '2027-03-02', '2027-03-03')->json('request.id');
        $this->approve($id, ['over_days' => 1])->assertOk();

        $response = $this->actingAs($this->owner)->get($this->url('attendance/export?month=2027-03'))->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'leave');
        file_put_contents($path, $response->streamedContent());
        $rows = collect(IOFactory::load($path)->getSheetByName('Summary')->toArray(null, false, false))->keyBy(1);
        unlink($path);

        // 23 working days in March 2027.
        $this->assertEquals([184, 0, -184, 0, 0], array_slice($rows[$this->lead->email], 2, 5));
        $this->assertEquals([168, 0, -168, 1, 1], array_slice($rows[$this->worker->email], 2, 5));
    }

    // ---- helpers -----------------------------------------------------------------------------

    private function typeInput(array $with = []): array
    {
        return ['name' => 'Annual', 'counting' => 'working', 'quota_days' => 20, 'carry_days' => 0, 'first_year' => 2027, ...$with];
    }

    private function type(array $with = []): int
    {
        return $this->actingAs($this->owner)->postJson($this->url('leave/types'), $this->typeInput($with))->assertCreated()->json('types.0.id');
    }

    private function dates(int $type, string $from, string $to): array
    {
        return ['leave_type_id' => $type, 'start_date' => $from, 'end_date' => $to];
    }

    private function ask(int $type, string $from, string $to, array $with = [], ?User $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->worker)->postJson($this->url('leave/requests'), [...$this->dates($type, $from, $to), ...$with]);
    }

    private function approve(int $id, array $with = [], ?User $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->owner)->postJson($this->url("leave/requests/{$id}/decide"), ['approve' => true, 'over_days' => 0, ...$with]);
    }

    private function holiday(string $date): void
    {
        $this->actingAs($this->owner)->postJson($this->url('holidays'), ['name' => 'Eid', 'observed_on' => $date])->assertCreated();
    }

    private function assertBalance(array $expected): void
    {
        $balance = $this->actingAs($this->worker)->getJson($this->url('leave'))->assertOk()->json('balances.0');
        $this->assertEquals($expected, array_intersect_key($balance, $expected));
    }

    private function assertWaitingFor(User $approver): void
    {
        Cache::flush();
        foreach ([$this->owner, $this->admin, $this->lead] as $person) {
            if ($this->workspace->members()->where('users.id', $person->id)->exists()) {
                $this->actingAs($person)->getJson($this->url('members'))->assertJsonPath('leave_to_decide', $person->is($approver) ? 1 : 0);
            }
        }
    }

    private function shift(string $date, string $in, string $out): void
    {
        AttendanceDay::query()->create([
            'workspace_id' => $this->workspace->id,
            'user_id' => $this->worker->id,
            'work_date' => $date,
            'check_in_at' => Carbon::parse("{$date} {$in}", 'Asia/Dubai')->utc(),
            'check_out_at' => Carbon::parse("{$date} {$out}", 'Asia/Dubai')->utc(),
            'status' => 'completed',
            'work_minutes' => (int) Carbon::parse($in)->diffInMinutes(Carbon::parse($out)),
            'break_minutes' => 0,
        ]);
    }

    private function member(User $user): WorkspaceMember
    {
        return WorkspaceMember::query()->where('workspace_id', $this->workspace->id)->where('user_id', $user->id)->firstOrFail();
    }

    private function url(string $path): string
    {
        return "/api/workspaces/{$this->workspace->slug}/{$path}";
    }
}

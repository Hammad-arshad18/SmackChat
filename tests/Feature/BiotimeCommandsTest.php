<?php

namespace Tests\Feature;

use App\Models\AttendanceIdentity;
use App\Models\AuditEvent;
use App\Models\BiotimeCommand;
use App\Models\Office;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\WorkspaceProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Changes to who can use the attendance machines: asked for here, made by the office's connector. */
class BiotimeCommandsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $worker;

    private Workspace $workspace;

    private Office $office;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['name' => 'Ada Lovelace']);
        $this->worker = User::factory()->create(['name' => 'Grace Hopper']);
        $this->workspace = app(WorkspaceProvisioner::class)->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        app(WorkspaceProvisioner::class)->admit($this->workspace, $this->worker, 'member');
        $this->office = $this->workspace->offices()->firstOrFail();
        $this->token = $this->connect($this->office, 'A1', 5);
        $this->employees([['code' => '7', 'name' => 'Grace H', 'areas' => [5]], ['code' => '24', 'name' => 'Someone Else', 'areas' => [5]]]);
        $this->identity()->update(['user_id' => $this->worker->id]);
    }

    // ---- leaving and coming back --------------------------------------------------------------

    public function test_removing_someone_blocks_them_and_rejoining_brings_them_back(): void
    {
        $this->remove()->assertJsonPath('machine', 'blocked');
        $command = $this->claim()->json('commands.0');
        $this->assertSame(['block', '7'], [$command['type'], $command['code']]);
        $this->assertNull($this->identity()->blocked_at, 'Not before BioTime has done it.');

        $this->finish($command['id'], ['status' => 'done', 'before' => [5, 9], 'areas' => [1]]);
        $this->assertNotNull($this->identity()->blocked_at);
        $this->assertNull($this->identity()->user_id);

        $this->rejoin();
        $this->assertSame($this->worker->id, $this->identity()->user_id);
        $restore = $this->claim()->json('commands.0');
        $this->assertSame('restore', $restore['type']);
        $this->assertSame([5, 9], $restore['areas'], 'Everything they had, also areas SmackChat does not know.');
        $this->finish($restore['id'], ['status' => 'done', 'before' => [1], 'areas' => [5, 9]]);
        $this->assertNull($this->identity()->blocked_at);
    }

    public function test_rejoining_before_the_office_heard_of_it_leaves_nothing_to_do(): void
    {
        $this->remove();
        $this->rejoin();
        $this->claim()->assertJsonCount(0, 'commands');
        $this->assertSame($this->worker->id, $this->identity()->user_id);
    }

    public function test_a_block_under_way_is_undone_after_it_and_never_before(): void
    {
        $this->remove();
        $block = $this->claim()->json('commands.0.id');
        $this->rejoin();
        $this->claim()->assertJsonCount(0, 'commands');
        $this->finish($block, ['status' => 'done', 'before' => [5], 'areas' => [1]]);
        $this->claim()->assertJsonPath('commands.0.type', 'restore')->assertJsonPath('commands.0.areas', [5]);
    }

    public function test_leaving_again_while_being_brought_back_ends_blocked(): void
    {
        $this->remove();
        $this->finish($this->claim()->json('commands.0.id'), ['status' => 'done', 'before' => [5], 'areas' => [1]]);
        $this->rejoin();
        $restore = $this->claim()->json('commands.0.id');
        $this->remove()->assertJsonPath('machine', 'blocked');
        $this->finish($restore, ['status' => 'done', 'areas' => [5]]);
        $this->claim()->assertJsonPath('commands.0.type', 'block');
    }

    public function test_leaving_by_oneself_and_deleting_the_account_block_as_well(): void
    {
        $this->actingAs($this->worker)->deleteJson($this->url("members/{$this->worker->id}"))->assertOk();
        $this->assertSame('block', BiotimeCommand::query()->sole()->type);

        $other = User::factory()->create(['name' => 'Lin', 'password' => 'password']);
        app(WorkspaceProvisioner::class)->admit($this->workspace, $other, 'member');
        $this->identity('24')->update(['user_id' => $other->id]);
        $this->actingAs($other)->deleteJson('/api/me', ['password' => 'password'])->assertOk();
        $this->assertSame('block', BiotimeCommand::query()->where('code', '24')->sole()->type);
        $this->claim()->assertJsonCount(2, 'commands');
    }

    public function test_the_person_removing_can_leave_the_machine_alone(): void
    {
        $this->actingAs($this->owner)->deleteJson($this->url("members/{$this->worker->id}"), ['block_on_machine' => false])->assertOk();
        $this->assertSame(0, BiotimeCommand::query()->count());
    }

    public function test_nothing_is_asked_for_until_the_office_allows_it(): void
    {
        $this->heartbeat(['changes_allowed' => false]);
        $this->remove()->assertJsonPath('machine', 'by_hand');
        $this->assertSame(0, BiotimeCommand::query()->count());

        // A connector from before this does not say anything, which is a no.
        $this->heartbeat(['changes_allowed' => true]);
        $this->heartbeat([]);
        $this->rejoin();
        $this->remove()->assertJsonPath('machine', 'by_hand');
    }

    public function test_someone_not_on_a_machine_needs_nothing(): void
    {
        $this->identity()->update(['user_id' => null]);
        $this->remove()->assertJsonPath('machine', 'none');
    }

    // ---- the connector ------------------------------------------------------------------------

    public function test_a_change_that_got_no_answer_is_handed_out_again_and_counted_once(): void
    {
        $this->remove();
        $id = $this->claim()->json('commands.0.id');
        $this->claim()->assertJsonCount(0, 'commands');
        $this->travel(6)->minutes();
        $this->assertSame($id, $this->claim()->json('commands.0.id'));
        $this->finish($id, ['status' => 'done', 'before' => [5], 'areas' => [1]]);
        $this->finish($id, ['status' => 'failed', 'error' => 'not_found']);
        $this->assertSame('done', BiotimeCommand::query()->sole()->status);
    }

    public function test_retry_waits_and_failed_can_be_tried_again_by_hand(): void
    {
        $this->remove();
        $id = $this->claim()->json('commands.0.id');
        $this->finish($id, ['status' => 'retry']);
        $this->assertSame($id, $this->claim()->json('commands.0.id'));
        $this->finish($id, ['status' => 'failed', 'error' => 'no_area']);
        $this->claim()->assertJsonCount(0, 'commands');
        $this->actingAs($this->owner)->getJson($this->url('offices'))->assertJsonPath('changes.0.error', 'no_area')->assertJsonPath('changes.0.name', 'Grace H');

        $this->actingAs($this->owner)->postJson($this->url("attendance/changes/$id/retry"))->assertOk();
        $this->assertSame($id, $this->claim()->json('commands.0.id'));
    }

    public function test_an_old_failed_block_cannot_be_run_on_someone_who_is_back(): void
    {
        $this->remove();
        $id = $this->claim()->json('commands.0.id');
        $this->rejoin();
        $this->finish($id, ['status' => 'failed', 'error' => 'refused']);
        $this->actingAs($this->owner)->postJson($this->url("attendance/changes/$id/retry"))->assertUnprocessable();
    }

    public function test_another_office_with_its_own_biotime_gets_nothing(): void
    {
        $floor = Office::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Floor 2', 'attendance_type' => 'machine']);
        $other = $this->connect($floor, 'B1', 5);
        $this->remove();
        $this->claim($other)->assertJsonCount(0, 'commands');
        $id = $this->claim()->json('commands.0.id');
        $this->connector('POST', "commands/$id/result", ['status' => 'done'], $other)->assertNotFound();
    }

    public function test_being_put_back_in_biotime_itself_ends_the_block(): void
    {
        $this->remove();
        $this->finish($this->claim()->json('commands.0.id'), ['status' => 'done', 'before' => [5], 'areas' => [1]]);
        $this->employees([['code' => '7', 'name' => 'Grace H', 'areas' => [1]]]);
        $this->assertNotNull($this->identity()->blocked_at);
        $this->employees([['code' => '7', 'name' => 'Grace H', 'areas' => [5]]]);
        $this->assertNull($this->identity()->blocked_at);
    }

    public function test_an_older_connector_keeps_working(): void
    {
        $this->connector('PUT', 'employees', ['employees' => [['code' => '7', 'name' => 'Grace Hopper', 'department' => 'Lab']]])->assertOk();
        $this->assertSame([5], $this->identity()->areas);
        $this->connector('PUT', 'terminals', ['terminals' => [['serial' => 'A1', 'name' => 'Door', 'area' => 'Main']]])->assertOk();
    }

    // ---- adding and moving --------------------------------------------------------------------

    public function test_adding_someone_suggests_the_next_id_and_matches_them_once_biotime_has_them(): void
    {
        $lin = $this->person('Lin Chen');
        $this->actingAs($this->owner)->getJson($this->url("members/$lin->id/machine"))->assertOk()
            ->assertJsonPath('on_machine', false)
            ->assertJsonPath('offices.0.next_code', '25')
            ->assertJsonPath('offices.0.departments.0.name', 'Sales');

        $this->add($lin, ['code' => '24'])->assertUnprocessable()->assertJsonPath('message', 'Someone in BioTime already has that ID.');
        $this->add($lin, ['code' => 'x1'])->assertUnprocessable();
        $this->add($lin, ['department_id' => 99])->assertUnprocessable();
        $this->add($lin)->assertCreated()->assertJsonPath('change.status', 'waiting');
        $this->add($lin, ['code' => '26'])->assertUnprocessable();
        $this->assertFalse(AttendanceIdentity::query()->where('code', '25')->exists());

        $command = $this->claim()->json('commands.0');
        $this->assertSame(['create', '25', 'Lin Chen', 3, [5]], [$command['type'], $command['code'], $command['name'], $command['department_id'], $command['areas']]);
        // The list of employees can get here first.
        $this->employees([['code' => '25', 'name' => 'Lin Chen', 'areas' => [5]]]);
        $this->finish($command['id'], ['status' => 'done', 'areas' => [5]]);
        $this->assertSame($lin->id, $this->identity('25')->user_id);
    }

    public function test_a_long_id_does_not_push_the_suggestion_up(): void
    {
        $this->employees([['code' => '971501234567', 'name' => 'Phone', 'areas' => [5]]]);
        $this->actingAs($this->owner)->getJson($this->url("members/{$this->worker->id}/machine"))->assertJsonPath('offices.0.next_code', '25');
    }

    public function test_someone_who_leaves_while_being_added_is_blocked_at_once(): void
    {
        $lin = $this->person('Lin Chen');
        $this->add($lin)->assertCreated();
        $id = $this->claim()->json('commands.0.id');
        $this->actingAs($this->owner)->deleteJson($this->url("members/$lin->id"))->assertOk();
        $this->finish($id, ['status' => 'done', 'areas' => [5]]);
        $this->assertNull($this->identity('25')->user_id);
        $this->claim()->assertJsonPath('commands.0.type', 'block')->assertJsonPath('commands.0.code', '25');
    }

    public function test_leaving_before_being_added_adds_nobody(): void
    {
        $lin = $this->person('Lin Chen');
        $this->add($lin)->assertCreated();
        $this->actingAs($this->owner)->deleteJson($this->url("members/$lin->id"))->assertOk();
        $this->claim()->assertJsonCount(0, 'commands');
    }

    public function test_moving_changes_only_areas_that_belong_to_offices(): void
    {
        $floor = $this->secondOffice();
        $this->actingAs($this->owner)->putJson($this->url("members/{$this->worker->id}/machine/offices"), ['office_ids' => [$floor->id]])->assertOk();
        $this->claim()->assertJsonPath('commands.0.type', 'areas')->assertJsonPath('commands.0.add', [6])->assertJsonPath('commands.0.remove', [5]);

        $app = Office::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Remote', 'attendance_type' => 'app']);
        $this->actingAs($this->owner)->putJson($this->url("members/{$this->worker->id}/machine/offices"), ['office_ids' => [$app->id]])->assertUnprocessable();
    }

    public function test_only_people_who_set_up_attendance_can_add_or_move(): void
    {
        $lin = $this->person('Lin Chen');
        $this->actingAs($lin)->getJson($this->url("members/{$this->worker->id}/machine"))->assertForbidden();
        $this->actingAs($lin)->postJson($this->url("members/{$this->worker->id}/machine"), [])->assertForbidden();

        // Enough to know what removing someone will do, and no more.
        WorkspaceMember::query()->where('user_id', $lin->id)->update(['permissions' => json_encode(['people.remove'])]);
        $this->actingAs($lin)->getJson($this->url("members/{$this->worker->id}/machine"))->assertOk()->assertExactJson(['on_machine' => true, 'uses_machines' => true, 'takes_changes' => true]);
        $this->actingAs($lin)->putJson($this->url("members/{$this->worker->id}/machine/offices"), ['office_ids' => [$this->office->id]])->assertForbidden();
    }

    public function test_another_workspace_is_out_of_reach(): void
    {
        $this->remove();
        $id = $this->claim()->json('commands.0.id');
        $this->finish($id, ['status' => 'failed', 'error' => 'refused']);
        $stranger = User::factory()->create();
        $theirs = app(WorkspaceProvisioner::class)->create($stranger, 'Elsewhere', 'UTC');
        $this->actingAs($stranger)->postJson("/api/workspaces/$theirs->slug/attendance/changes/$id/retry")->assertNotFound();
        $this->actingAs($stranger)->getJson("/api/workspaces/$theirs->slug/members/{$this->owner->id}/machine")->assertNotFound();
    }

    // ---- off the machine only -----------------------------------------------------------------

    public function test_anyone_on_the_machine_can_be_taken_off_and_put_back(): void
    {
        $this->takeOff('24')->assertOk();
        $this->takeOff('24')->assertUnprocessable();
        $row = $this->row('24');
        $this->assertSame([false, true, 'block', 'waiting'], [$row['blocked'], $row['takes_changes'], $row['change']['type'], $row['change']['status']]);

        $command = $this->claim()->assertJsonCount(1, 'commands')->json('commands.0');
        $this->assertSame(['id' => $command['id'], 'type' => 'block', 'code' => '24'], $command);
        $this->finish($command['id'], ['status' => 'done', 'before' => [5, 9], 'areas' => [1]]);
        $this->assertSame([true, null], [$this->row('24')['blocked'], $this->row('24')['change']]);
        $this->actingAs($this->owner)->getJson($this->url('offices'))->assertJsonPath('unmatched', 0);
        $this->takeOff('24')->assertUnprocessable();

        $this->putBack('24')->assertOk();
        $this->putBack('24')->assertUnprocessable();
        $restore = $this->claim()->json('commands.0');
        $this->assertSame(['restore', [5, 9]], [$restore['type'], $restore['areas']]);
        $this->finish($restore['id'], ['status' => 'done', 'before' => [1], 'areas' => [5, 9]]);
        $this->assertFalse($this->row('24')['blocked']);
        $this->putBack('24')->assertUnprocessable();
    }

    public function test_changing_ones_mind_before_the_office_heard_of_it_leaves_nothing_to_do(): void
    {
        $this->takeOff('24')->assertOk();
        $this->putBack('24')->assertOk();
        $this->claim()->assertJsonCount(0, 'commands');
        $this->assertNull($this->row('24')['change']);
    }

    public function test_changing_ones_mind_while_the_office_does_it_undoes_it_after(): void
    {
        $this->takeOff('24')->assertOk();
        $block = $this->claim()->json('commands.0.id');
        $this->putBack('24')->assertOk();
        $this->finish($block, ['status' => 'done', 'before' => [5], 'areas' => [1]]);
        $this->claim()->assertJsonPath('commands.0.type', 'restore')->assertJsonPath('commands.0.areas', [5]);
    }

    public function test_someone_taken_off_stays_in_the_workspace_and_off_the_machine_until_put_back(): void
    {
        $this->takeOff('7')->assertOk();
        $this->actingAs($this->owner)->putJson($this->url("members/{$this->worker->id}/machine/offices"), ['office_ids' => [$this->office->id]])->assertUnprocessable();
        $this->finish($this->claim()->json('commands.0.id'), ['status' => 'done', 'before' => [5], 'areas' => [1]]);
        $this->assertSame($this->worker->id, $this->identity()->user_id);
        $this->assertTrue(WorkspaceMember::query()->where('user_id', $this->worker->id)->exists());

        // Leaving and rejoining is not a way back onto the machine.
        $this->remove()->assertJsonPath('machine', 'blocked');
        $this->rejoin();
        $this->claim()->assertJsonCount(0, 'commands');
        $this->assertNotNull($this->identity()->blocked_at);
        $this->assertSame($this->worker->id, $this->identity()->user_id);

        $this->putBack('7')->assertOk();
        $this->claim()->assertJsonPath('commands.0.type', 'restore')->assertJsonPath('commands.0.areas', [5]);
    }

    public function test_leaving_before_the_office_heard_of_it_still_takes_them_off(): void
    {
        $this->takeOff('7')->assertOk();
        $this->remove()->assertJsonPath('machine', 'blocked');
        $this->rejoin();
        $this->claim()->assertJsonCount(1, 'commands')->assertJsonPath('commands.0.type', 'block');
    }

    public function test_blocking_again_after_a_failed_way_back_keeps_what_they_had(): void
    {
        $this->takeOff('24');
        $this->finish($this->claim()->json('commands.0.id'), ['status' => 'done', 'before' => [5], 'areas' => [1]]);
        $this->putBack('24')->assertOk();
        $restore = $this->claim()->json('commands.0.id');
        $this->takeOff('24')->assertOk();
        $this->finish($restore, ['status' => 'failed', 'error' => 'refused']);
        // Already there, so the connector has nothing to say about before.
        $this->finish($this->claim()->json('commands.0.id'), ['status' => 'done', 'areas' => [1]]);
        $this->putBack('24')->assertOk();
        $this->claim()->assertJsonPath('commands.0.areas', [5]);
    }

    public function test_taking_someone_off_needs_the_permission_the_workspace_and_the_connector(): void
    {
        $id = $this->identity('24')->id;
        $this->actingAs($this->worker)->deleteJson($this->url("attendance/employees/$id/machine"))->assertForbidden();
        $this->actingAs($this->worker)->putJson($this->url("attendance/employees/$id/machine"))->assertForbidden();
        $stranger = User::factory()->create();
        $theirs = app(WorkspaceProvisioner::class)->create($stranger, 'Elsewhere', 'UTC');
        $this->actingAs($stranger)->deleteJson("/api/workspaces/$theirs->slug/attendance/employees/$id/machine")->assertNotFound();
        $this->actingAs($stranger)->putJson("/api/workspaces/$theirs->slug/attendance/employees/$id/machine")->assertNotFound();

        $this->heartbeat(['changes_allowed' => false]);
        $this->assertFalse($this->row('24')['takes_changes']);
        $this->takeOff('24')->assertUnprocessable();
        $this->assertSame(0, BiotimeCommand::query()->count());
    }

    // ---- telling the owner --------------------------------------------------------------------

    public function test_the_owner_is_told_once_when_a_block_fails_or_waits_too_long(): void
    {
        $mail = $this->mails();
        $this->remove();
        Artisan::call('smackchat:check-connectors');
        $this->assertCount(0, $mail);
        $this->travel(61)->minutes();
        Artisan::call('smackchat:check-connectors');
        Artisan::call('smackchat:check-connectors');
        $this->assertCount(1, $mail->filter(fn ($subject) => str_contains($subject, 'Grace H may still')));
    }

    public function test_the_owner_is_told_once_when_a_blocked_person_uses_a_machine(): void
    {
        $this->remove();
        $this->finish($this->claim()->json('commands.0.id'), ['status' => 'done', 'before' => [5], 'areas' => [1]]);
        $mail = $this->mails();
        $this->punch('p1', 2);
        $this->assertCount(0, $mail, 'The machine hears of it a little later.');
        $this->travel(30)->minutes();
        $this->punch('p2', 0, 'history');
        $this->assertCount(0, $mail);
        $this->punch('p3', 0);
        $this->punch('p4', 1);
        $this->assertSame(['Grace H used Door A1 after being blocked'], $mail->all());
    }

    public function test_the_audit_log_has_the_id_and_nothing_personal(): void
    {
        $this->remove();
        $event = AuditEvent::query()->where('action', 'machine.block_requested')->sole();
        $this->assertSame(['code' => '7', 'member_id' => $this->worker->id], collect($event->metadata)->sortKeys()->all());
        $this->assertSame($this->owner->id, $event->actor_id);
    }

    public function test_a_machine_is_online_only_while_it_and_the_connector_are_heard_from(): void
    {
        $online = fn () => $this->actingAs($this->owner)->getJson($this->url('offices'))->json('offices.0.terminals.0.online');
        $this->heartbeat(['changes_allowed' => true]);
        $this->assertNull($online());
        $this->heartbeat(['changes_allowed' => true, 'machines' => [['serial' => 'A1', 'last_activity_at' => now()->toIso8601String()]]]);
        $this->assertTrue($online());
        $this->travel(20)->minutes();
        $this->assertNull($online(), 'The connector is quiet, so nobody knows.');
        $this->heartbeat(['changes_allowed' => true, 'machines' => [['serial' => 'A1', 'last_activity_at' => now()->subHour()->toIso8601String()]]]);
        $this->assertFalse($online());
    }

    // ---- helpers ------------------------------------------------------------------------------

    private function url(string $path): string
    {
        return "/api/workspaces/{$this->workspace->slug}/$path";
    }

    private function connect(Office $office, string $serial, int $area, ?string $key = null): string
    {
        $token = $this->actingAs($this->owner)->postJson($this->url("offices/$office->id/token"))->assertCreated()->json('token');
        $this->connector('POST', 'hello', ['computer_name' => 'PC', 'version' => '0.3.0', 'timezone' => 'Asia/Dubai', 'server_key' => $key], $token)->assertOk();
        $this->connector('PUT', 'terminals', ['terminals' => [['serial' => $serial, 'name' => "Door $serial", 'area' => "Area $area", 'area_id' => $area]]], $token)->assertOk();
        $this->connector('PUT', 'departments', ['departments' => [['id' => 3, 'name' => 'Sales']]], $token)->assertOk();
        $this->heartbeat(['changes_allowed' => true], $token);

        return $token;
    }

    private function secondOffice(): Office
    {
        $floor = Office::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Floor 2', 'attendance_type' => 'machine']);
        $this->connect($floor, 'B1', 6, $this->office->connector->server->key);

        return $floor;
    }

    private function connector(string $method, string $path, array $data = [], ?string $token = null): TestResponse
    {
        return $this->json($method, "/api/connector/$path", $data, ['Authorization' => 'Bearer '.($token ?? $this->token), 'X-Connector-Install' => 'pc-one']);
    }

    private function heartbeat(array $data, ?string $token = null): void
    {
        $this->connector('POST', 'heartbeat', ['version' => '0.3.0', 'biotime_ok' => true, 'paused' => false, 'error' => null, ...$data], $token)->assertOk();
    }

    private function employees(array $employees): void
    {
        $this->connector('PUT', 'employees', ['employees' => $employees])->assertOk();
    }

    private function claim(?string $token = null): TestResponse
    {
        return $this->connector('POST', 'commands/claim', [], $token)->assertOk();
    }

    private function finish(int $id, array $result): void
    {
        $this->connector('POST', "commands/$id/result", $result)->assertOk();
    }

    private function punch(string $id, int $minutesAgo, string $mode = 'live'): void
    {
        $this->connector('POST', 'punches', ['mode' => $mode, 'punches' => [[
            'id' => $id, 'employee_code' => '7', 'time' => now('Asia/Dubai')->subMinutes($minutesAgo)->format('Y-m-d\TH:i:s'), 'state' => '0', 'terminal' => 'A1',
        ]]])->assertOk();
    }

    private function remove(): TestResponse
    {
        return $this->actingAs($this->owner)->deleteJson($this->url("members/{$this->worker->id}"))->assertOk();
    }

    private function takeOff(string $code): TestResponse
    {
        return $this->actingAs($this->owner)->deleteJson($this->url("attendance/employees/{$this->identity($code)->id}/machine"));
    }

    private function putBack(string $code): TestResponse
    {
        return $this->actingAs($this->owner)->putJson($this->url("attendance/employees/{$this->identity($code)->id}/machine"));
    }

    private function row(string $code): array
    {
        return collect($this->actingAs($this->owner)->getJson($this->url('attendance/employees'))->assertOk()->json('employees'))->firstWhere('code', $code);
    }

    private function rejoin(): void
    {
        app(WorkspaceProvisioner::class)->admit($this->workspace, $this->worker, 'member');
    }

    private function person(string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        app(WorkspaceProvisioner::class)->admit($this->workspace, $user, 'member');

        return $user;
    }

    private function add(User $user, array $data = []): TestResponse
    {
        return $this->actingAs($this->owner)->postJson($this->url("members/$user->id/machine"), ['office_id' => $this->office->id, 'code' => '25', 'department_id' => 3, ...$data]);
    }

    private function identity(string $code = '7'): AttendanceIdentity
    {
        return AttendanceIdentity::query()->where('code', $code)->firstOrFail();
    }

    /** The subjects of what is mailed from now on. */
    private function mails()
    {
        $subjects = collect();
        $this->app['events']->listen(MessageSending::class, fn ($event) => $subjects->push($event->message->getSubject()));

        return $subjects;
    }
}

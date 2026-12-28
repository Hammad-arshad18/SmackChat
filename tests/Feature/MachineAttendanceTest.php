<?php

namespace Tests\Feature;

use App\Models\AttendanceConnector;
use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\AttendanceIdentity;
use App\Models\AttendancePunch;
use App\Models\AuditEvent;
use App\Models\BiotimeServer;
use App\Models\Message;
use App\Models\Office;
use App\Models\User;
use App\Models\Workspace;
use App\Services\MachineAttendance;
use App\Services\WorkspaceProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** The office's connector sending punches, and the days they become. Dubai is UTC+4. */
class MachineAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-12-23'; // A Wednesday.

    private User $owner;

    private User $worker;

    private Workspace $workspace;

    private Office $office;

    private int $nextPunch = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->at('07:00');
        $this->owner = User::factory()->create(['name' => 'Ada Lovelace']);
        $this->worker = User::factory()->create(['name' => 'Grace Hopper']);
        $this->workspace = app(WorkspaceProvisioner::class)->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        app(WorkspaceProvisioner::class)->admit($this->workspace, $this->worker, 'member');
        $this->office = $this->workspace->offices()->firstOrFail();
    }

    // ---- token -------------------------------------------------------------------------------

    public function test_only_the_owner_makes_a_token_and_it_never_expires(): void
    {
        $admin = User::factory()->create();
        app(WorkspaceProvisioner::class)->admit($this->workspace, $admin, 'admin');
        $this->actingAs($admin)->postJson($this->url("offices/{$this->office->id}/token"))->assertForbidden();
        $this->actingAs($this->worker)->getJson($this->url('offices'))->assertForbidden();

        $token = $this->token();
        $claims = json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
        $this->assertArrayNotHasKey('exp', $claims);
        $this->assertSame('smackchat-connector', $claims['aud']);
        $this->assertSame($this->office->id, $claims['office']);

        $this->hello($token)->assertOk();
        $this->travel(15)->years();
        $this->hello($token)->assertOk()->assertJsonPath('office.name', 'Main office');

        // Shown once: nothing we keep or return later contains it.
        $this->assertStringNotContainsString($token, $this->actingAs($this->owner)->getJson($this->url('offices'))->getContent());
        $this->assertStringNotContainsString($token, AttendanceConnector::query()->get()->toJson());
    }

    public function test_a_cancelled_replaced_or_altered_token_stops_at_once(): void
    {
        $first = $this->token();
        $this->hello($first)->assertOk();
        $second = $this->token();
        $this->hello($first)->assertUnauthorized();
        $this->hello($second)->assertOk();

        [$head, $body, $sign] = explode('.', $second);
        $encode = fn (array $part) => rtrim(strtr(base64_encode(json_encode($part)), '+/', '-_'), '=');
        $claims = json_decode(base64_decode(strtr($body, '-_', '+/')), true);
        $this->hello($head.'.'.$encode(['office' => 999] + $claims).'.'.$sign)->assertUnauthorized();
        $this->hello($encode(['alg' => 'none', 'typ' => 'JWT']).'.'.$body.'.')->assertUnauthorized();
        $this->hello('nonsense')->assertUnauthorized();
        $this->hello('')->assertUnauthorized();

        $this->actingAs($this->owner)->deleteJson($this->url("offices/{$this->office->id}/token"))->assertOk();
        $this->hello($second)->assertUnauthorized();
    }

    public function test_the_token_opens_nothing_else(): void
    {
        $token = $this->token();
        $this->app['auth']->forgetGuards();

        foreach (['/api/me', $this->url('members'), $this->url('attendance'), $this->url('channels')] as $url) {
            $this->withToken($token)->getJson($url)->assertUnauthorized();
        }
    }

    public function test_a_token_locks_to_one_computer_until_the_owner_releases_it(): void
    {
        $token = $this->token();
        $this->hello($token, install: 'pc-one')->assertOk();
        $this->hello($token, install: 'pc-two')->assertConflict();
        $this->actingAs($this->owner)->postJson($this->url("offices/{$this->office->id}/new-computer"))->assertOk();
        $this->hello($token, install: 'pc-two')->assertOk();
        $this->hello($token, install: 'pc-one')->assertConflict();
    }

    public function test_a_new_token_keeps_the_same_biotime_so_old_punches_are_not_doubled(): void
    {
        $token = $this->connect();
        $this->punchAt($token, ['06:00' => 'x1']);
        $again = $this->token();
        $this->hello($again)->assertOk();
        $this->machines($again);
        $this->punchAt($again, ['06:00' => 'x1'])->assertJsonPath('results.0.status', 'duplicate');
        $this->assertSame(1, BiotimeServer::query()->count());
        $this->assertSame(1, AttendancePunch::query()->count());

        // A replaced BioTime counts from one again, so its ids must not look like the old ones.
        $new = $this->token(['new_server' => true]);
        $this->hello($new)->assertOk();
        $this->machines($new);
        $this->punchAt($new, ['06:30' => 'x1'])->assertJsonPath('results.0.status', 'saved');
    }

    // ---- receiving ---------------------------------------------------------------------------

    public function test_punches_are_saved_once_and_kept_in_their_own_office(): void
    {
        $floor2 = $this->workspace->offices()->create(['name' => 'Floor 2']);
        $one = $this->connect();
        $two = $this->token(office: $floor2);
        $key = BiotimeServer::query()->value('key');
        $this->hello($two, key: $key)->assertOk()->assertJsonPath('server_key', $key);
        $this->machines($two, ['B1'])->assertOk();
        $this->machines($two, ['A1'])->assertStatus(423);

        $send = fn (string $token, string $id, ?string $terminal) => $this->connector($token, 'POST', 'punches', ['mode' => 'live', 'punches' => [
            ['id' => $id, 'employee_code' => '7', 'time' => self::DAY.'T06:30:00', 'state' => '0', 'terminal' => $terminal],
        ]])->assertOk()->json('results.0');

        $this->assertSame('saved', $send($one, '1', 'A1')['status']);
        $this->assertSame('duplicate', $send($one, '1', 'A1')['status']);
        $this->assertSame('other_office', $send($one, '2', 'B1')['reason']);
        $this->assertSame('unknown_terminal', $send($one, '3', 'ZZ')['reason']);
        $this->assertSame('unknown_terminal', $send($one, '4', null)['reason']);
        $this->assertSame('saved', $send($two, '2', 'B1')['status']);
        $this->assertSame([$this->office->id, $floor2->id], AttendancePunch::query()->orderBy('id')->pluck('office_id')->all());
    }

    public function test_a_punch_from_a_clock_set_ahead_waits_until_its_time(): void
    {
        $token = $this->connect();
        $this->punchAt($token, ['11:00' => 'f1'])->assertJsonPath('results.0.reason', 'future_time');
        $this->at('11:00');
        $this->punchAt($token, ['11:00' => 'f1'])->assertJsonPath('results.0.status', 'saved');
    }

    public function test_a_full_batch_of_history_is_saved_whole(): void
    {
        $token = $this->connect();
        $this->match('7', $this->worker);
        $punches = collect(range(1, 500))->map(fn (int $n) => [
            'id' => "h$n", 'employee_code' => '7', 'time' => Carbon::parse('2024-01-01 08:00')->addHours($n * 9)->format('Y-m-d\TH:i:s'), 'state' => null, 'terminal' => 'A1',
        ])->all();
        $this->connector($token, 'POST', 'punches', ['mode' => 'history', 'punches' => $punches])->assertOk()->assertJsonCount(500, 'results');
        $this->assertSame(500, AttendancePunch::query()->count());
        $this->connector($token, 'POST', 'punches', ['mode' => 'history', 'punches' => [...$punches, $punches[0]]])->assertUnprocessable();
    }

    // ---- days --------------------------------------------------------------------------------

    public function test_an_office_on_app_saves_punches_but_leaves_days_alone(): void
    {
        $token = $this->connect();
        $this->match('7', $this->worker);
        $this->at('09:00');
        $this->punchAt($token, ['08:55'], live: true);
        $this->assertSame(1, AttendancePunch::query()->count());
        $this->assertSame(0, AttendanceDay::query()->count());
        $this->press('check_in')->assertOk();
    }

    public function test_a_machine_day_follows_the_person_in_and_out(): void
    {
        $token = $this->machineOffice();
        $this->press('check_in')->assertUnprocessable()->assertJsonPath('errors.action.0', 'Your office uses the attendance machine. Punch there instead.');

        $this->at('09:01');
        $this->punchAt($token, ['09:00'], live: true);
        $this->today()->assertJsonPath('day.status', 'open')->assertJsonPath('day.source', 'machine');

        $this->at('13:01');
        $this->punchAt($token, ['13:00'], live: true);
        $this->today()->assertJsonPath('day.status', 'completed')->assertJsonPath('day.provisional', true);

        $this->at('14:01');
        $this->punchAt($token, ['14:00', '14:00:20'], live: true); // Read twice.
        $this->today()->assertJsonPath('day.status', 'open')->assertJsonPath('day.check_out_at', null);

        $this->at('18:01');
        $this->punchAt($token, ['18:00'], live: true);
        $this->today()->assertJsonPath('day.work_minutes', 540)->assertJsonPath('day.break_minutes', 0);

        $this->assertSame(0, $this->timesheets());
        Artisan::call('smackchat:close-days');
        $this->assertSame(0, $this->timesheets());
        $this->at('04:10', '2026-12-24');
        Artisan::call('smackchat:close-days');
        Artisan::call('smackchat:close-days');
        $this->assertSame(1, $this->timesheets());
        $this->assertNotNull(AttendanceDay::query()->sole()->filed_at);

        // A late upload changes the hours, but does not post them again.
        $this->punchAt($token, ['18:30'], 'recheck');
        Artisan::call('smackchat:close-days');
        $this->assertSame(570, AttendanceDay::query()->sole()->work_minutes);
        $this->assertSame(1, $this->timesheets());
    }

    public function test_an_open_machine_day_counts_only_while_the_connector_is_in_touch(): void
    {
        $token = $this->machineOffice();
        $beat = fn (array $data = []) => $this->connector($token, 'POST', 'heartbeat', ['biotime_ok' => true, 'paused' => false, ...$data])->assertOk();
        $this->at('09:01');
        $this->punchAt($token, ['09:00'], live: true);
        $this->today()->assertJsonPath('day.hours_pending', true)->assertJsonPath('day.work_minutes', 0);

        $this->at('15:00');
        $beat();
        $this->today()->assertJsonPath('day.work_minutes', 360);
        $this->actingAs($this->owner)->getJson($this->url('attendance/floor'))->assertJsonPath('rows.0.work_minutes', 360);

        // Out of touch, or in touch and unable to read the machine: the hours stand still.
        $this->at('17:00');
        $this->today()->assertJsonPath('day.work_minutes', 360);
        $beat(['biotime_ok' => false]);
        $beat(['paused' => true]);
        $beat(['error' => 'Upload failed']);
        $this->today()->assertJsonPath('day.work_minutes', 360);

        // The check-out was at 16:00 and only arrives now.
        $this->punchAt($token, ['16:00'], live: true);
        $beat();
        $this->today()->assertJsonPath('day.hours_pending', false)->assertJsonPath('day.work_minutes', 420);
    }

    public function test_a_shift_started_with_the_button_keeps_its_running_clock(): void
    {
        $this->machineOffice('both');
        $this->at('09:00');
        $this->press('check_in')->assertOk();
        $this->at('11:00');
        $this->today()->assertJsonPath('day.hours_pending', false)->assertJsonPath('day.work_minutes', 120);
    }

    public function test_breaks_count_only_when_the_machine_says_break(): void
    {
        $token = $this->machineOffice();
        $this->at('12:31');
        $this->punchAt($token, ['09:00', '12:30' => ['state' => '2']], live: true);
        $this->today()->assertJsonPath('day.status', 'on_break');
        $this->at('17:31');
        $this->punchAt($token, ['13:00' => ['state' => '3'], '17:30'], live: true);
        $this->today()
            ->assertJsonPath('day.status', 'completed')
            ->assertJsonPath('day.break_minutes', 30)
            ->assertJsonPath('day.work_minutes', 480);
    }

    public function test_a_break_the_machine_did_not_record_is_not_overtime(): void
    {
        $this->workspace->update(['work_end' => '18:00', 'break_allowance_minutes' => 60]);
        $token = $this->machineOffice();
        $check = function (array $times, int $worked, int $standard, int $overtime) use ($token) {
            AttendancePunch::query()->delete();
            AttendanceDay::query()->delete();
            $this->at('20:00');
            $this->punchAt($token, $times, live: true);
            $this->today()
                ->assertJsonPath('day.work_minutes', $worked)
                ->assertJsonPath('day.standard_day_minutes', $standard)
                ->assertJsonPath('day.overtime_minutes', $overtime);
        };

        $check(['09:00', '18:00'], 540, 540, 0);
        $check(['09:00', '19:00'], 600, 540, 60);
        // Recorded, in full or in part: only that much is taken off.
        $check(['09:00', '13:00' => ['state' => '2'], '14:00' => ['state' => '3'], '18:00'], 480, 480, 0);
        $check(['09:00', '13:00' => ['state' => '2'], '13:20' => ['state' => '3'], '18:00'], 520, 520, 0);
        // A longer break than allowed does not shorten the day they owe.
        $check(['09:00', '13:00' => ['state' => '2'], '15:00' => ['state' => '3'], '18:00'], 420, 480, 0);

        // Closed that weekday: all of it is overtime, as before.
        $this->workspace->update(['work_days' => [1, 2]]);
        $check(['09:00', '18:00'], 540, 540, 540);
    }

    public function test_a_day_made_with_the_buttons_keeps_the_break_allowance(): void
    {
        $this->workspace->update(['work_end' => '18:00', 'break_allowance_minutes' => 60]);
        $token = $this->machineOffice('both');
        $this->at('09:00');
        $this->press('check_in')->assertOk();
        $this->at('18:30');
        $this->today()->assertJsonPath('day.standard_day_minutes', 480);
        // Out at the machine, which did not see the break.
        $this->punchAt($token, ['18:00'], live: true);
        $this->today()->assertJsonPath('day.work_minutes', 540)->assertJsonPath('day.overtime_minutes', 0);
    }

    public function test_arrival_order_does_not_matter(): void
    {
        $token = $this->machineOffice();
        $this->at('18:01');
        foreach (['18:00', '09:00', '13:00', '14:00'] as $time) {
            $this->punchAt($token, [$time], 'recheck');
        }
        $day = AttendanceDay::query()->sole();
        $this->assertSame([540, 'completed'], [$day->work_minutes, $day->status]);
    }

    public function test_one_punch_all_day_is_flagged_with_no_hours_and_a_manager_can_correct_it(): void
    {
        $token = $this->machineOffice();
        $this->at('09:01');
        $this->punchAt($token, ['09:00'], live: true);
        $this->at('04:10', '2026-12-24');
        Artisan::call('smackchat:close-days');

        $day = AttendanceDay::query()->sole();
        $this->travel(3)->days();
        $this->actingAs($this->owner)->getJson($this->url('attendance?month=2026-12'))
            ->assertJsonPath('rows.0.missing_checkout', true)->assertJsonPath('rows.0.work_minutes', 0)->assertJsonPath('rows.0.status', 'completed');
        $this->assertSame(0, $this->timesheets());

        $fix = fn (User $by, string $in, string $out) => $this->actingAs($by)->putJson($this->url("attendance/days/{$day->id}"), ['check_in_at' => $in, 'check_out_at' => $out]);
        $fix($this->worker, self::DAY.'T09:00:00+04:00', self::DAY.'T17:00:00+04:00')->assertForbidden();
        $fix($this->owner, '2026-12-20T09:00:00+04:00', self::DAY.'T17:00:00+04:00')->assertUnprocessable();
        $fix($this->owner, self::DAY.'T17:00:00+04:00', self::DAY.'T09:00:00+04:00')->assertUnprocessable();
        $fix($this->owner, self::DAY.'T09:00:00+04:00', self::DAY.'T17:00:00+04:00')->assertOk()
            ->assertJsonPath('day.work_minutes', 480)->assertJsonPath('day.corrected', true)->assertJsonPath('day.missing_checkout', false);
        $this->assertSame(1, $this->timesheets());
        $this->assertDatabaseHas('audit_events', ['action' => 'attendance.corrected']);

        // The correction is the last word.
        $this->punchAt($token, ['20:00'], 'recheck');
        $this->assertSame(480, $day->fresh()->work_minutes);
    }

    public function test_a_punch_after_midnight_belongs_to_the_evening_before(): void
    {
        $token = $this->machineOffice();
        $this->at('18:01');
        $this->punchAt($token, ['18:00'], live: true);
        $this->at('02:31', '2026-12-24');
        $this->punchAt($token, ['2026-12-24T02:30:00'], live: true);
        $day = AttendanceDay::query()->sole();
        $this->assertSame([self::DAY, 510], [$day->work_date->toDateString(), $day->work_minutes]);
    }

    public function test_after_working_hours_a_touch_is_a_check_out_and_a_later_one_moves_it(): void
    {
        $token = $this->machineOffice();
        $out = fn () => AttendanceDay::query()->sole()->check_out_at?->timezone('Asia/Dubai')->format('H:i');
        $this->at('09:07');
        $this->punchAt($token, ['09:06'], live: true);

        // Working hours end at 17:00. The evening touch ends the day and the hours stop.
        $this->at('18:06');
        $this->punchAt($token, ['18:05'], live: true);
        $this->today()
            ->assertJsonPath('day.status', 'completed')
            ->assertJsonPath('day.provisional', true)
            ->assertJsonPath('day.hours_pending', false)
            ->assertJsonPath('day.work_minutes', 539);

        // Touching again on the way out is the same check-out, not two more minutes.
        $this->at('18:08');
        $this->punchAt($token, ['18:07'], live: true);
        $this->at('19:00');
        $this->today()->assertJsonPath('day.status', 'completed')->assertJsonPath('day.work_minutes', 539);
        $this->assertSame('18:05', $out());

        // Still at work later: the check-out moves there and the time between is overtime.
        $this->at('20:31');
        $this->punchAt($token, ['20:30'], live: true);
        $this->today()
            ->assertJsonPath('day.status', 'completed')
            ->assertJsonPath('day.work_minutes', 684)
            ->assertJsonPath('day.overtime_minutes', 204);

        // The cutoff settles the same day it showed.
        $this->at('04:10', '2026-12-24');
        Artisan::call('smackchat:close-days');
        $this->assertSame(['20:30', 684], [$out(), AttendanceDay::query()->sole()->work_minutes]);
        $this->assertSame(1, $this->timesheets());
    }

    public function test_with_special_hours_the_day_ends_when_they_do(): void
    {
        $token = $this->machineOffice();
        $this->at('15:10');
        // Out for lunch and never touched back in, then the way home. By the normal hours that is a way back in.
        $this->punchAt($token, ['09:00', '12:00', '15:05']);
        $this->today()->assertJsonPath('day.status', 'open');

        // Set in the middle of it, for today as well.
        $this->actingAs($this->owner)->postJson($this->url('special-hours'), [
            'name' => 'Ramadan', 'starts_on' => self::DAY, 'ends_on' => '2027-01-10', 'work_start' => '09:00', 'work_end' => '15:00', 'break_allowance_minutes' => 0,
        ])->assertCreated();
        app(MachineAttendance::class)->workQueue(5);
        $this->today()->assertJsonPath('day.status', 'completed')->assertJsonPath('day.standard_day_minutes', 360);
        $this->assertSame('15:05', AttendanceDay::query()->sole()->check_out_at->timezone('Asia/Dubai')->format('H:i'));
    }

    public function test_a_second_touch_on_the_way_out_adds_nothing_after_the_cutoff_either(): void
    {
        $token = $this->machineOffice();
        $this->at('04:10', '2026-12-24');
        $this->punchAt($token, ['09:06', '18:05', '18:07'], 'recheck');
        $day = AttendanceDay::query()->sole();
        $this->assertSame(['18:05', 539], [$day->check_out_at->timezone('Asia/Dubai')->format('H:i'), $day->work_minutes]);
    }

    public function test_the_five_minutes_run_from_the_check_out_that_counted(): void
    {
        $token = $this->machineOffice();
        $out = fn () => AttendanceDay::query()->sole()->check_out_at?->timezone('Asia/Dubai')->format('H:i:s');
        $this->at('18:30');
        $this->punchAt($token, ['09:06', '18:05', '18:10'], live: true);
        $this->assertSame('18:05:00', $out());
        $this->punchAt($token, ['18:10:01'], live: true);
        $this->assertSame('18:10:01', $out());

        // 18:14 is the same check-out as 18:10:01. 18:16 is not, though it is close to 18:14.
        $this->punchAt($token, ['18:14', '18:16'], live: true);
        $this->assertSame('18:16:00', $out());
    }

    public function test_working_hours_end_on_the_minute(): void
    {
        $token = $this->machineOffice();
        $this->at('17:01');
        // A minute before the end, someone who was out is back in.
        $this->punchAt($token, ['09:00', '13:00', '16:58:59'], live: true);
        $this->today()->assertJsonPath('day.status', 'open');
        $this->punchAt($token, ['17:00'], live: true);
        $this->today()->assertJsonPath('day.status', 'completed')->assertJsonPath('day.work_minutes', 480);
    }

    public function test_a_day_left_running_by_the_old_rule_is_worked_out_again(): void
    {
        $token = $this->machineOffice();
        $this->at('18:06');
        $this->punchAt($token, ['09:06', '13:00', '18:05'], live: true);

        // As the old rule left it: the evening touch counted as coming back in.
        $day = AttendanceDay::query()->sole();
        $day->allEvents()->where('type', 'check_out')->delete();
        $day->update(['status' => 'open', 'check_out_at' => null]);
        $this->at('22:00');
        $this->today()->assertJsonPath('day.status', 'open');

        (require database_path('migrations/2026_12_25_150000_rebuild_running_machine_days.php'))->up();
        Artisan::call('smackchat:build-attendance');
        $this->today()->assertJsonPath('day.status', 'completed')->assertJsonPath('day.work_minutes', 539);
        $this->assertSame('18:05', $day->fresh()->check_out_at->timezone('Asia/Dubai')->format('H:i'));
    }

    public function test_someone_who_never_touched_back_in_still_checks_out_in_the_evening(): void
    {
        $token = $this->machineOffice();
        $this->at('17:31');
        $this->punchAt($token, ['09:00', '13:00', '17:30'], live: true);
        $this->today()->assertJsonPath('day.status', 'completed')->assertJsonPath('day.work_minutes', 510);

        $this->assertSame('17:30', AttendanceDay::query()->sole()->check_out_at->timezone('Asia/Dubai')->format('H:i'));
    }

    public function test_on_a_day_off_touches_go_on_alternating(): void
    {
        $token = $this->machineOffice();
        $saturday = '2026-12-26';
        $this->at('18:31', $saturday);
        $this->punchAt($token, [$saturday.'T10:00:00', $saturday.'T18:00:00'], live: true);
        $this->today()->assertJsonPath('day.status', 'completed');
        $this->punchAt($token, [$saturday.'T18:30:00'], live: true);
        $this->today()->assertJsonPath('day.status', 'open')->assertJsonPath('day.check_out_at', null);
    }

    public function test_the_day_lists_every_touch_and_what_it_counted_as(): void
    {
        $token = $this->machineOffice();
        $this->at('18:08');
        $this->punchAt($token, ['09:06', '13:00', '14:00', '18:05', '18:07'], live: true);
        $day = AttendanceDay::query()->sole();
        $touches = fn (User $as) => $this->actingAs($as)->getJson($this->url("attendance/days/{$day->id}/touches"));

        $mine = $touches($this->worker)->assertOk()->assertJsonCount(5, 'touches');
        $this->assertSame(['check_in', null, null, 'check_out', null], $mine->json('touches.*.counted'));
        $this->assertSame(
            ['09:06', '13:00', '14:00', '18:05', '18:07'],
            array_map(fn (string $at) => Carbon::parse($at)->timezone('Asia/Dubai')->format('H:i'), $mine->json('touches.*.at')),
        );
        $touches($this->owner)->assertOk()->assertJsonCount(5, 'touches');

        // A coworker does not see them; someone given attendance.view does.
        $coworker = User::factory()->create();
        app(WorkspaceProvisioner::class)->admit($this->workspace, $coworker, 'member');
        $touches($coworker)->assertForbidden();
        $this->actingAs($this->owner)->putJson($this->url("members/{$coworker->id}/permissions"), ['permissions' => ['attendance.view']])->assertOk();
        $touches($coworker)->assertOk();

        // Another workspace's day is not found.
        $stranger = User::factory()->create();
        $elsewhere = app(WorkspaceProvisioner::class)->create($stranger, 'Elsewhere', 'Asia/Dubai');
        $this->actingAs($stranger)->getJson("/api/workspaces/{$elsewhere->slug}/attendance/days/{$day->id}/touches")->assertNotFound();

        // After a manager's correction the touches are still listed, and none of them counts.
        $this->at('04:10', '2026-12-24');
        Artisan::call('smackchat:close-days');
        $this->actingAs($this->owner)->putJson($this->url("attendance/days/{$day->id}"), ['check_in_at' => self::DAY.'T09:00:00+04:00', 'check_out_at' => self::DAY.'T17:00:00+04:00'])->assertOk();
        $this->assertSame([null, null, null, null, null], $touches($this->worker)->assertOk()->json('touches.*.counted'));
    }

    public function test_a_day_across_two_offices_is_one_day(): void
    {
        $floor2 = $this->workspace->offices()->create(['name' => 'Floor 2', 'attendance_type' => 'machine', 'machine_since' => self::DAY]);
        $one = $this->machineOffice();
        $two = $this->token(office: $floor2);
        $this->hello($two, key: BiotimeServer::query()->value('key'))->assertOk();
        $this->machines($two, ['B1']);
        $this->at('17:01');
        $this->punchAt($one, ['09:00'], live: true);
        $this->punchAt($two, ['17:00'], live: true, terminal: 'B1');
        $this->assertSame(480, AttendanceDay::query()->sole()->work_minutes);
    }

    public function test_both_combines_the_button_and_the_machine(): void
    {
        $token = $this->machineOffice('both');
        $this->at('09:00');
        $this->punchAt($token, ['09:00'], live: true);
        $this->at('09:04');
        $this->press('check_in')->assertOk()->assertJsonPath('day.status', 'open');
        $this->today()->assertJsonPath('day.source', 'machine');

        $this->at('12:00');
        $this->press('break_in')->assertOk()->assertJsonPath('day.status', 'on_break');
        $this->at('12:30');
        $this->press('break_out')->assertOk()->assertJsonPath('day.status', 'open');
        $this->at('15:00');
        $this->press('check_out')->assertOk()->assertJsonPath('day.status', 'completed')->assertJsonPath('message', null);
        $this->at('16:00');
        $this->press('check_in')->assertOk()->assertJsonPath('day.status', 'open');
        $this->at('17:31');
        $this->punchAt($token, ['17:30'], live: true);

        $day = AttendanceDay::query()->sole();
        $this->assertSame([480, 30, 'completed'], [$day->work_minutes, $day->break_minutes, $day->status]);
        $this->assertSame(0, $this->timesheets());
        $this->at('04:10', '2026-12-24');
        Artisan::call('smackchat:close-days');
        $this->assertSame(1, $this->timesheets());
    }

    public function test_both_without_a_machine_punch_is_an_ordinary_app_day_posted_after_the_cutoff(): void
    {
        $this->machineOffice('both');
        $this->at('09:00');
        $this->press('check_in')->assertOk();
        $this->at('17:00');
        $this->press('check_out')->assertOk()->assertJsonPath('day.work_minutes', 480);
        $this->at('04:10', '2026-12-24');
        Artisan::call('smackchat:close-days');
        $this->assertSame(480, AttendanceDay::query()->sole()->work_minutes);
        $this->assertSame(1, $this->timesheets());
    }

    public function test_switching_during_the_day_picks_up_the_morning(): void
    {
        $token = $this->connect();
        $this->match('7', $this->worker);
        $this->at('10:00');
        $this->punchAt($token, ['09:00'], live: true);
        $this->actingAs($this->owner)->patchJson($this->url("offices/{$this->office->id}"), ['attendance_type' => 'machine'])->assertOk();
        Artisan::call('smackchat:build-attendance');
        $this->today()->assertJsonPath('day.status', 'open');
    }

    public function test_a_shift_left_open_when_the_office_switches_does_not_run_for_ever(): void
    {
        $this->connect();
        $this->at('09:00');
        $this->press('check_in')->assertOk();
        $this->actingAs($this->owner)->patchJson($this->url("offices/{$this->office->id}"), ['attendance_type' => 'machine'])->assertOk();
        Artisan::call('smackchat:close-days');
        $this->today()->assertJsonPath('day.status', 'open');
        $this->at('04:10', '2026-12-24');
        Artisan::call('smackchat:close-days');
        $day = AttendanceDay::query()->sole();
        $this->assertSame(['completed', true, 0], [$day->status, $day->missing_checkout, $day->work_minutes]);
        $this->today()->assertJsonPath('day', null);
    }

    // ---- matching ----------------------------------------------------------------------------

    public function test_matching_suggests_by_name_and_a_wrong_match_can_be_moved(): void
    {
        $token = $this->machineOffice(match: false);
        $this->connector($token, 'PUT', 'employees', ['employees' => [['code' => '7', 'name' => 'grace  hopper', 'department' => 'Sales']]])->assertOk();
        $this->at('17:01');
        $this->punchAt($token, ['09:00', '17:00'], live: true);
        $this->assertSame(0, AttendanceDay::query()->count());

        $identity = AttendanceIdentity::query()->sole();
        $this->actingAs($this->owner)->getJson($this->url('attendance/employees'))
            ->assertJsonPath('employees.0.suggested_user_id', $this->worker->id)->assertJsonPath('employees.0.punches', 2);

        $match = fn (?int $id) => $this->actingAs($this->owner)->putJson($this->url("attendance/employees/{$identity->id}"), ['user_id' => $id]);
        $match($this->owner->id)->assertOk();
        $this->assertSame([$this->owner->id], AttendanceDay::query()->pluck('user_id')->all());
        $match($this->worker->id)->assertOk();
        $this->assertSame([$this->worker->id], AttendanceDay::query()->pluck('user_id')->all());
        $match(User::factory()->create()->id)->assertUnprocessable();
        $match(null)->assertOk();
        $this->assertSame(0, AttendanceDay::query()->count());
        $this->actingAs($this->worker)->getJson($this->url('attendance/employees'))->assertForbidden();
    }

    // ---- history -----------------------------------------------------------------------------

    public function test_history_builds_old_days_quietly_and_asks_about_clashes(): void
    {
        $token = $this->connect();
        $this->match('7', $this->worker);
        $clash = AttendanceDay::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->worker->id, 'work_date' => '2025-03-04', 'status' => 'completed', 'work_minutes' => 60]);
        $import = fn (bool $done) => $this->connector($token, 'PUT', 'import', ['id' => 'imp-1', 'until' => '2026-12-22', 'done' => $done, 'months' => [['year' => 2025, 'month' => 3, 'done' => $done, 'biotime' => 5, 'smackchat' => 5, 'rejected' => 0]]])->assertOk();
        $import(false);
        $this->punchAt($token, ['2025-03-03T09:00:00', '2025-03-03T17:00:00', '2025-03-04T09:00:00', '2025-03-04T18:00:00', '2025-03-05T09:00:00'], 'history');
        $this->assertSame(1, AttendanceDay::query()->count());
        $import(true);
        Artisan::call('smackchat:build-attendance');
        Artisan::call('smackchat:close-days');

        $days = AttendanceDay::query()->get()->keyBy(fn ($day) => $day->work_date->toDateString());
        $this->assertSame([480, 60, 0], [$days['2025-03-03']->work_minutes, $days['2025-03-04']->work_minutes, $days['2025-03-05']->work_minutes]);
        $this->assertTrue($days['2025-03-04']->needs_review);
        $this->assertTrue($days['2025-03-05']->missing_checkout);
        $this->assertSame(0, $this->timesheets());

        $review = fn (User $by, string $use) => $this->actingAs($by)->postJson($this->url("attendance/days/{$clash->id}/review"), ['use' => $use]);
        $review($this->worker, 'machine')->assertForbidden();
        $review($this->owner, 'machine')->assertOk()->assertJsonPath('day.work_minutes', 540)->assertJsonPath('day.needs_review', false);
        $review($this->owner, 'app')->assertUnprocessable();
        $this->actingAs($this->owner)->getJson($this->url('offices'))->assertJsonPath('offices.0.connector.import.smackchat', 5);
    }

    public function test_keeping_our_day_is_remembered(): void
    {
        $token = $this->connect();
        $this->match('7', $this->worker);
        $day = AttendanceDay::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->worker->id, 'work_date' => '2025-03-04', 'status' => 'completed', 'work_minutes' => 60]);
        foreach (['a', 'b'] as $run) {
            $this->punchAt($token, ['2025-03-04T09:00:00' => 'p1', '2025-03-04T18:00:00' => 'p2'], 'history');
            $this->connector($token, 'PUT', 'import', ['id' => $run, 'until' => '2026-12-22', 'done' => true, 'months' => []])->assertOk();
            Artisan::call('smackchat:build-attendance');
            $this->assertSame($run === 'a', $day->fresh()->needs_review);
            if ($run === 'a') {
                $this->actingAs($this->owner)->postJson($this->url("attendance/days/{$day->id}/review"), ['use' => 'app'])->assertOk();
            }
        }
        $this->assertSame(60, $day->fresh()->work_minutes);
    }

    // ---- around it ---------------------------------------------------------------------------

    public function test_a_quiet_connector_shows_in_settings_and_is_not_mailed(): void
    {
        $token = $this->machineOffice();
        $beat = fn () => $this->connector($token, 'POST', 'heartbeat', ['version' => '0.1.0', 'biotime_ok' => true, 'paused' => false, 'error' => null])->assertOk();
        $status = fn () => $this->actingAs($this->owner)->getJson($this->url('offices'))->json('offices.0.connector.status');
        $sent = fn () => count(app('mailer')->getSymfonyTransport()->messages());
        $beat();
        $this->assertSame('working', $status());
        $before = $sent();
        $this->travel(11)->minutes();
        Artisan::call('smackchat:check-connectors');
        $this->assertSame('silent', $status());
        $this->assertSame($before, $sent());
        $beat();
        $this->assertSame('working', $status());
    }

    public function test_offices_are_the_owners_to_change_and_stay_in_their_workspace(): void
    {
        $other = app(WorkspaceProvisioner::class)->create(User::factory()->create(), 'Elsewhere', 'UTC')->offices()->firstOrFail();
        $this->actingAs($this->worker)->postJson($this->url('offices'), ['name' => 'Mine'])->assertForbidden();
        $this->actingAs($this->owner);
        $this->postJson($this->url('offices'), ['name' => 'Floor 2'])->assertCreated()->assertJsonCount(2, 'offices');
        $this->postJson($this->url('offices'), ['name' => 'Floor 2'])->assertUnprocessable();
        $this->patchJson($this->url("offices/{$other->id}"), ['attendance_type' => 'machine'])->assertNotFound();
        $this->postJson($this->url("offices/{$other->id}/token"))->assertNotFound();
        $this->putJson($this->url("members/{$this->worker->id}/office"), ['office_id' => $other->id])->assertUnprocessable();

        $floor2 = $this->workspace->offices()->where('name', 'Floor 2')->sole();
        $this->putJson($this->url("members/{$this->worker->id}/office"), ['office_id' => $floor2->id])->assertOk();
        $this->patchJson($this->url("offices/{$floor2->id}"), ['attendance_type' => 'machine'])->assertOk();
        $this->getJson($this->url(''))->assertJsonPath('workspace.attendance.type', 'app');
        $this->actingAs($this->worker)->getJson($this->url(''))->assertJsonPath('workspace.attendance.type', 'machine')->assertJsonPath('workspace.attendance.office.name', 'Floor 2');
        $this->actingAs($this->owner)->deleteJson($this->url("offices/{$floor2->id}"))->assertUnprocessable();
    }

    public function test_a_person_who_leaves_takes_no_new_days_and_can_export_their_punches(): void
    {
        $token = $this->machineOffice();
        $this->at('10:00');
        $this->punchAt($token, ['09:00'], live: true);
        $this->actingAs($this->worker)->getJson('/api/me/export')->assertOk()->assertJsonCount(1, 'machine_punches');
        $this->actingAs($this->owner)->deleteJson($this->url("members/{$this->worker->id}"))->assertOk();
        $this->punchAt($token, ['09:59'], live: true);
        $this->assertNull(AttendanceIdentity::query()->sole()->user_id);
        $this->assertSame(1, AttendanceEvent::query()->count());
    }

    // ---- export ------------------------------------------------------------------------------

    public function test_the_machine_export_has_every_punch_as_it_was_recorded(): void
    {
        $this->actingAs($this->owner)->getJson($this->url(''))->assertJsonPath('workspace.attendance.has_machines', false);
        $token = $this->machineOffice();
        $this->actingAs($this->owner)->getJson($this->url(''))->assertJsonPath('workspace.attendance.has_machines', true);
        $export = fn (string $query = 'month=2026-12', ?User $by = null) => $this->actingAs($by ?? $this->owner)->get($this->url('attendance/export/machine?'.$query));
        $refused = fn (string $query) => $this->actingAs($this->owner)->getJson($this->url('attendance/export/machine?'.$query))->assertUnprocessable()->assertJsonValidationErrors('from');
        $refused('month=2026-12');

        $this->at('19:00');
        $this->punchAt($token, ['09:00' => 'p1', '13:00' => ['state' => '2'], '13:40' => ['state' => '3'], '18:05' => 'p4']);
        // Someone the machine knows and SmackChat does not.
        $this->connector($token, 'POST', 'punches', ['mode' => 'live', 'punches' => [
            ['id' => 'p9', 'employee_code' => '9', 'time' => self::DAY.'T08:30:00', 'state' => null, 'terminal' => 'A1'],
        ]])->assertOk();
        $before = AttendancePunch::query()->get()->toArray();

        $response = $export()->assertOk()->assertDownload('attendance-machine-'.$this->workspace->slug.'-2026-12.xlsx');
        $sheets = $this->sheets($response);
        $this->assertSame(['Punches', 'First and last', 'Employees', 'Guide'], array_keys($sheets));

        // In the order they happened, in office time, with the key the machine recorded.
        $this->assertSame([
            ['9', 'Employee 9', null, 'Not matched', null, self::DAY, 'Wednesday', '08:30:00', null, 'A1', 'A1', null, 'Main office', self::DAY, 'p9'],
            ['7', 'Grace Hopper', null, 'Grace Hopper', $this->worker->email, self::DAY, 'Wednesday', '09:00:00', 'Check in', 'A1', 'A1', null, 'Main office', self::DAY, 'p1'],
        ], array_slice($sheets['Punches'], 1, 2));
        $this->assertSame(['Break out', 'Break in', 'Check in'], array_column(array_slice($sheets['Punches'], 3), 8));
        $this->assertCount(6, $sheets['Punches']);

        $daily = collect($sheets['First and last'])->keyBy(0);
        $this->assertEquals(['09:00:00', '18:05:00', 4, 9.08, 'A1'], array_slice($daily['7'], 7, 5));
        // One punch says when someone was seen, not for how long.
        $this->assertEquals(['08:30:00', null, 1, null], array_slice($daily['9'], 7, 4));
        $this->assertEquals([1, 4], array_slice(collect($sheets['Employees'])->keyBy(0)['7'], 5, 2));
        $this->assertEquals([2, 5], array_slice(collect($sheets['Employees'])->keyBy(0)['Total'], 5, 2));
        $this->assertSame('5', collect($sheets['Guide'])->pluck(1, 0)['Punches in this file']);

        // Reading changes nothing.
        $this->assertSame($before, AttendancePunch::query()->get()->toArray());
        $this->assertDatabaseHas('audit_events', ['action' => 'attendance.exported', 'actor_id' => $this->owner->id]);
        $this->assertSame('machine', AuditEvent::query()->where('action', 'attendance.exported')->latest('id')->first()->metadata['kind']);

        // Only the people asked for. A status is about days, so it is not used.
        $chosen = $this->sheets($export("month=2026-12&status=open&people[]={$this->worker->id}"));
        $this->assertSame(['7', '7', '7', '7'], array_column(array_slice($chosen['Punches'], 1), 0));
        $refused("month=2026-12&people[]={$this->owner->id}");
        $refused('month=2026-11');
        $this->assertCount(3, $this->sheets($export('from='.self::DAY.'&to='.self::DAY))['First and last']);

        $export(by: $this->worker)->assertForbidden();
    }

    public function test_the_machine_export_remembers_someone_who_left(): void
    {
        $token = $this->machineOffice();
        $this->at('19:00');
        $this->punchAt($token, ['09:00', '18:00']);
        $this->actingAs($this->owner)->deleteJson($this->url("members/{$this->worker->id}"))->assertOk();

        $sheets = $this->sheets($this->actingAs($this->owner)->get($this->url("attendance/export/machine?month=2026-12&people[]={$this->worker->id}")));

        $this->assertSame('Grace Hopper (left)', $sheets['Punches'][1][3]);
        $this->assertCount(3, $sheets['Punches']);
    }

    // ---- helpers -----------------------------------------------------------------------------

    private function at(string $time, string $date = self::DAY): void
    {
        $this->travelTo(Carbon::parse("$date $time", 'Asia/Dubai')->utc());
    }

    private function url(string $path): string
    {
        return rtrim("/api/workspaces/{$this->workspace->slug}/$path", '/');
    }

    private function token(array $data = [], ?Office $office = null): string
    {
        $office ??= $this->office;

        return $this->actingAs($this->owner)->postJson($this->url("offices/{$office->id}/token"), $data)->assertCreated()->json('token');
    }

    private function connector(string $token, string $method, string $path, array $data, string $install = 'pc-one'): TestResponse
    {
        return $this->json($method, "/api/connector/$path", $data, ['Authorization' => 'Bearer '.$token, 'X-Connector-Install' => $install]);
    }

    private function hello(string $token, string $install = 'pc-one', ?string $key = null): TestResponse
    {
        return $this->connector($token, 'POST', 'hello', ['computer_name' => 'OFFICE-PC', 'version' => '0.1.0', 'timezone' => 'Asia/Dubai', 'server_key' => $key], $install);
    }

    private function machines(string $token, array $serials = ['A1']): TestResponse
    {
        return $this->connector($token, 'PUT', 'terminals', ['terminals' => array_map(fn ($serial) => ['serial' => $serial, 'name' => $serial, 'area' => null], $serials)]);
    }

    private function connect(): string
    {
        $token = $this->token();
        $this->hello($token)->assertOk();
        $this->machines($token)->assertOk();

        return $token;
    }

    private function match(string $code, User $user): void
    {
        AttendanceIdentity::query()->create(['workspace_id' => $this->workspace->id, 'biotime_server_id' => BiotimeServer::query()->value('id'), 'code' => $code, 'name' => $user->name, 'user_id' => $user->id]);
    }

    private function machineOffice(string $type = 'machine', bool $match = true): string
    {
        $token = $this->connect();
        if ($match) {
            $this->match('7', $this->worker);
        }
        $this->actingAs($this->owner)->patchJson($this->url("offices/{$this->office->id}"), ['attendance_type' => $type])->assertOk();

        return $token;
    }

    /** @param  array  $times  '09:00', or '09:00' => 'id', or '09:00' => ['state' => '2'] */
    private function punchAt(string $token, array $times, string $mode = 'live', bool $live = false, string $terminal = 'A1'): TestResponse
    {
        $punches = [];
        foreach ($times as $key => $value) {
            $time = is_int($key) ? $value : $key;
            $punches[] = [
                'id' => is_string($key) && is_string($value) ? $value : 'n'.$this->nextPunch++,
                'employee_code' => '7',
                'time' => str_contains($time, 'T') ? $time : self::DAY.'T'.$time.(strlen($time) === 5 ? ':00' : ''),
                'state' => is_array($value) ? $value['state'] : '0',
                'terminal' => $terminal,
            ];
        }

        return $this->connector($token, 'POST', 'punches', ['mode' => $live ? 'live' : $mode, 'punches' => $punches])->assertOk();
    }

    private function press(string $action): TestResponse
    {
        return $this->actingAs($this->worker)->postJson($this->url('attendance/punch'), ['action' => $action]);
    }

    private function today(): TestResponse
    {
        return $this->actingAs($this->worker)->getJson($this->url('attendance/today'))->assertOk();
    }

    /** @return array<string, list<list<mixed>>> the rows of each sheet of a downloaded file */
    private function sheets(TestResponse $response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'machine');
        file_put_contents($path, $response->assertOk()->streamedContent());

        try {
            $sheets = [];
            foreach (IOFactory::load($path)->getAllSheets() as $sheet) {
                $sheets[$sheet->getTitle()] = $sheet->toArray(null, false, false);
            }

            return $sheets;
        } finally {
            unlink($path);
        }
    }

    private function timesheets(): int
    {
        return Message::query()->where('system_type', 'attendance')->count();
    }
}

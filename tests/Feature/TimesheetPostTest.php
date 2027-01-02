<?php

namespace Tests\Feature;

use App\Models\LeaveDay;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\WorkspaceProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The summary of #timesheets reads these posts back (`resources/js/lib/timesheet.js`). When one of these
 * sentences changes, change what reads it, and its test, with it.
 */
class TimesheetPostTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_filed_day_is_posted_in_the_words_the_summary_reads(): void
    {
        $owner = User::factory()->create(['name' => 'Ada Lovelace']);
        $workspace = app(WorkspaceProvisioner::class)->create($owner, 'Northwind Studio', 'Asia/Dubai');
        $workspace->holidays()->create(['name' => 'New Year', 'observed_on' => '2027-01-01', 'repeats_yearly' => false]);

        $this->shift($workspace, $owner, '2026-12-30', ['08:52', '12:00', '12:30', '17:52']);
        $this->shift($workspace, $owner, '2027-01-01', ['10:00', null, null, '12:00']);
        $this->shift($workspace, $owner, '2027-01-02', ['10:00', null, null, '12:05']);

        $posts = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/channels/timesheets/messages?from=2026-12-01")
            ->assertOk()->json('messages');
        $posts = array_values(array_filter($posts, fn (array $post) => $post['system_type'] === 'attendance'));

        $this->assertMatchesRegularExpression('/^Ada Lovelace checked out on Wed 30 Dec\. In 8:52 AM · out 5:52 PM\. Worked 8h 30m with 30m of breaks\. \d+h?(?: \d+m)?m? of that is overtime, .+ Some of this shift sat outside /u', $posts[0]['text']);
        $this->assertSame('Ada Lovelace checked out on Fri 1 Jan. In 10:00 AM · out 12:00 PM. Worked 2h with 0m of breaks. 2h of that is overtime on an off day. Breaks are not counted. The office clock marks this as a holiday: New Year.', $posts[1]['text']);
        $this->assertSame('Ada Lovelace checked out on Sat 2 Jan. In 10:00 AM · out 12:05 PM. Worked 2h 5m with 0m of breaks. 2h 5m of that is overtime on an off day. Breaks are not counted. This shift landed on a day outside the working week.', $posts[2]['text']);
    }

    public function test_a_shift_on_leave_says_so(): void
    {
        $this->travelTo('2026-12-01 08:00:00');
        $owner = User::factory()->create(['name' => 'Ada Lovelace']);
        $workspace = app(WorkspaceProvisioner::class)->create($owner, 'Northwind Studio', 'Asia/Dubai');
        $type = $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/leave/types", [
            'name' => 'Annual', 'counting' => 'working', 'quota_days' => 20, 'carry_days' => 0, 'first_year' => 2026,
        ])->assertCreated()->json('types.0.id');

        foreach (['2026-12-15' => LeaveDay::FULL, '2026-12-16' => 1] as $date => $units) {
            $request = LeaveRequest::query()->create([
                'workspace_id' => $workspace->id, 'user_id' => $owner->id, 'leave_type_id' => $type, 'start_date' => $date, 'end_date' => $date, 'counting' => 'working', 'status' => 'approved',
            ]);
            LeaveDay::query()->create([
                'leave_request_id' => $request->id, 'workspace_id' => $workspace->id, 'user_id' => $owner->id, 'leave_type_id' => $type, 'date' => $date, 'units' => $units, 'paid_units' => $units,
            ]);
            $this->shift($workspace, $owner, $date, ['10:00', null, null, '12:00']);
        }

        $posts = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/channels/timesheets/messages?from=2026-12-14")
            ->assertOk()->json('messages');
        $this->assertStringEndsWith(' They were on approved leave that day.', $posts[0]['text']);
        $this->assertStringEndsWith(' They were on approved leave for the other half of the day.', $posts[1]['text']);
    }

    /** @param  array{string, ?string, ?string, string}  $times */
    private function shift($workspace, User $user, string $day, array $times): void
    {
        foreach (array_combine(['check_in', 'break_in', 'break_out', 'check_out'], $times) as $action => $time) {
            if ($time) {
                $this->travelTo(Carbon::parse("$day $time", 'Asia/Dubai'));
                app(AttendanceService::class)->punch($workspace, $user, $action);
            }
        }
    }
}

<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\EmployeeRecord;
use App\Models\Holiday;
use App\Models\LeaveDay;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\WorkspaceProvisioner;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/** Attendance for one person, one page of the ledger, and what many days add up to. */
class AttendanceLedgerTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $amal;

    private User $bilal;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['name' => 'Owner']);
        $this->amal = User::factory()->create(['name' => 'Amal']);
        $this->bilal = User::factory()->create(['name' => 'bilal']);
        $this->workspace = app(WorkspaceProvisioner::class)->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        foreach ([$this->amal, $this->bilal] as $person) {
            app(WorkspaceProvisioner::class)->admit($this->workspace, $person, 'member');
        }
    }

    public function test_a_month_is_loaded_for_one_person(): void
    {
        $this->day($this->amal, '2026-11-30', 480);
        $this->day($this->bilal, '2026-11-03', 480);

        $this->read("attendance?month=2026-11&user_id={$this->amal->id}")
            ->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.user_id', $this->amal->id);
        // Without the permission, asking for someone else gives your own.
        $this->read("attendance?month=2026-11&user_id={$this->amal->id}", $this->bilal)
            ->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.user_id', $this->bilal->id);
    }

    public function test_the_ledger_comes_a_page_at_a_time(): void
    {
        foreach (range(1, 24) as $date) {
            $this->day($this->amal, sprintf('2026-11-%02d', $date), 400 + $date);
        }
        foreach (range(1, 6) as $date) {
            $this->day($this->bilal, sprintf('2026-12-%02d', $date), 540 + $date);
        }
        $range = 'from=2026-11-01&to=2026-12-31';

        $first = $this->read("attendance/ledger?{$range}&per_page=10")
            ->assertJsonPath('total', 30)->assertJsonCount(10, 'rows')
            ->assertJsonPath('rows.0.work_date', '2026-12-06')
            ->assertJsonMissingPath('rows.0.check_in_ip')
            ->json('rows');
        $rest = [
            ...$this->read("attendance/ledger?{$range}&per_page=10&page=2")->json('rows'),
            ...$this->read("attendance/ledger?{$range}&per_page=10&page=3")->json('rows'),
        ];
        $this->assertCount(30, collect([...$first, ...$rest])->unique('id'));
        // A page past the end shows the last one.
        $this->read("attendance/ledger?{$range}&per_page=10&page=9")->assertJsonPath('page', 3)->assertJsonCount(10, 'rows');

        $this->read("attendance/ledger?{$range}&sort=person&direction=asc")->assertJsonPath('rows.0.user_name', 'Amal')->assertJsonPath('rows.0.work_date', '2026-11-24');
        $this->read("attendance/ledger?{$range}&sort=worked&direction=asc")->assertJsonPath('rows.0.work_minutes', 401);
        $this->read("attendance/ledger?{$range}&sort=worked&page=2&per_page=10")->assertJsonPath('rows.0.work_minutes', 420);
        // Saturday 5 December is a day off, so all of it is overtime.
        $this->read("attendance/ledger?{$range}&sort=overtime")->assertJsonPath('rows.0.work_date', '2026-12-06')->assertJsonPath('rows.1.work_date', '2026-12-05');
    }

    public function test_the_ledger_filters_by_people_dates_and_status(): void
    {
        $this->day($this->amal, '2026-11-02', 480);
        $this->day($this->amal, '2026-11-30', 0, ['missing_checkout' => true]);
        $this->day($this->bilal, '2026-11-30', 480);
        $this->day($this->owner, '2026-12-01', 480, ['needs_review' => true]);
        $total = fn (string $query, ?User $viewer = null) => $this->read('attendance/ledger?'.$query, $viewer)->json('total');

        $this->assertSame(3, $total('month=2026-11'));
        $this->assertSame(2, $total('from=2026-11-30&to=2026-11-30'));
        $this->assertSame(2, $total("month=2026-11&people[]={$this->amal->id}"));
        $this->assertSame(1, $total("month=2026-11&people[]={$this->amal->id}&people[]={$this->bilal->id}&status=missing_checkout"));
        $this->assertSame(1, $total('from=2026-11-01&to=2026-12-31&status=needs_review'));
        // Stored as completed, but no list calls it that.
        $this->assertSame(2, $total('month=2026-11&status=completed'));
        // Only their own, whoever they ask for.
        $this->assertSame(1, $total("month=2026-11&people[]={$this->amal->id}", $this->bilal));

        $this->ask('attendance/ledger?from=2026-01-01&to=2027-01-01')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->ask('attendance/ledger?from=2026-01-01&to=2026-12-31')->assertOk();
        $this->ask('attendance/ledger?from=2026-02-01&to=2026-01-01')->assertUnprocessable();
        $this->ask('attendance/ledger?month=2026-11&status=anything')->assertUnprocessable();
    }

    public function test_a_summary_adds_up_each_person_and_each_date(): void
    {
        $this->day($this->amal, '2026-11-02', 540);
        $this->day($this->amal, '2026-11-03', 420);
        $this->day($this->bilal, '2026-11-02', 480);
        $this->day($this->bilal, '2026-11-07', 60);
        $this->leave($this->owner, '2026-11-04');

        $summary = $this->read('attendance/summary?month=2026-11')->json();
        $people = collect($summary['people'])->keyBy('user_name');
        $this->assertSame(['Amal', 'bilal', 'Owner'], $people->keys()->all());
        $this->assertSame([2, 960, 60], [$people['Amal']['days'], $people['Amal']['worked'], $people['Amal']['overtime']]);
        // A Saturday: all of it is overtime, and it does not count for an average day.
        $this->assertSame([2, 540, 60], [$people['bilal']['days'], $people['bilal']['worked'], $people['bilal']['overtime']]);
        $this->assertSame([0, 1], [$people['Owner']['days'], $people['Owner']['leave']]);
        $this->assertSame(['date' => '2026-11-02', 'people' => 2, 'worked' => 1020], $summary['dates'][0]);
        $this->assertSame(['worked' => 1500, 'overtime' => 120, 'breaks' => 0, 'leave' => 1, 'dates' => 3, 'average' => 480], $summary['totals']);
        $this->assertSame('2026-11-04', $summary['leave'][0]['date']);

        $this->read('attendance/summary?month=2026-11', $this->bilal)->assertJsonCount(1, 'people')->assertJsonPath('leave', []);
        $this->read('attendance/summary?month=2026-11&status=open')->assertJsonCount(0, 'people');
    }

    public function test_people_who_left_can_still_be_chosen(): void
    {
        $this->day($this->amal, '2026-11-02', 480);
        // Bilal was only ever on leave.
        $this->leave($this->bilal, '2026-11-04');
        WorkspaceMember::query()->whereIn('user_id', [$this->amal->id, $this->bilal->id])->delete();

        $this->read('attendance/former')->assertJsonCount(2, 'people')->assertJsonPath('people.0.name', 'Amal');
        $summary = $this->export('month=2026-11', 'attendance-'.$this->workspace->slug.'-2026-11.xlsx')->getSheetByName('Summary')->toArray(null, false, false);
        $this->assertEquals(1, collect($summary)->keyBy(1)[$this->bilal->email][5] + collect($summary)->keyBy(1)[$this->bilal->email][6]);
        $this->read("attendance/ledger?month=2026-11&people[]={$this->amal->id}")->assertJsonPath('total', 1);

        $member = User::factory()->create();
        app(WorkspaceProvisioner::class)->admit($this->workspace, $member, 'member');
        $this->read('attendance/former', $member)->assertJsonCount(0, 'people');
    }

    public function test_the_export_holds_what_was_filtered(): void
    {
        $this->day($this->amal, '2026-11-02', 480);
        $this->day($this->amal, '2026-11-20', 480);
        $this->day($this->bilal, '2026-11-02', 480);

        $file = $this->export("from=2026-11-01&to=2026-11-07&people[]={$this->amal->id}", 'attendance-'.$this->workspace->slug.'-2026-11-01_2026-11-07.xlsx');
        $this->assertCount(2, $file->getSheetByName('Attendance')->toArray());
        $summary = $file->getSheetByName('Summary')->toArray(null, false, false);
        $this->assertSame(['Dates', '1 Nov 2026 to 7 Nov 2026'], array_slice($summary[0], 0, 2));
        $this->assertSame([$this->amal->email], collect($summary)->pluck(1)->filter(fn ($value) => str_contains((string) $value, '@'))->values()->all());

        $file = $this->export('month=2026-11&status=completed', 'attendance-'.$this->workspace->slug.'-2026-11.xlsx');
        $this->assertCount(4, $file->getSheetByName('Attendance')->toArray());
        $this->assertNull($file->getSheetByName('Summary'));
        $this->assertDatabaseHas('audit_events', ['action' => 'attendance.exported', 'actor_id' => $this->owner->id]);
    }

    public function test_the_export_says_how_each_day_and_each_person_went(): void
    {
        $this->travelTo('2026-12-10 08:00:00');
        WorkspaceMember::query()->where('workspace_id', $this->workspace->id)->update(['created_at' => '2026-10-01 00:00:00']);
        Holiday::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Founders day', 'observed_on' => '2026-11-05']);
        // Twenty minutes after nine in Dubai, and half an hour before five.
        $this->day($this->amal, '2026-11-02', 430, ['check_in_at' => '2026-11-02 05:20:00', 'check_out_at' => '2026-11-02 12:30:00']);
        $this->day($this->amal, '2026-11-03', 0, ['missing_checkout' => true, 'check_out_at' => null]);
        $this->leave($this->amal, '2026-11-04');
        $monday = $this->day($this->bilal, '2026-11-02', 480);
        $monday->allEvents()->createMany([
            ['type' => 'check_in', 'happened_at' => '2026-11-02 05:00:00'],
            ['type' => 'check_out', 'happened_at' => '2026-11-02 13:00:00', 'source' => 'machine'],
        ]);
        $this->day($this->bilal, '2026-11-07', 120);

        $file = $this->export('month=2026-11', 'attendance-'.$this->workspace->slug.'-2026-11.xlsx');
        $this->assertSame(['Summary', 'Attendance', 'Calendar', 'Timeline', 'Leave', 'Absences', 'Guide'], $file->getSheetNames());
        $sheet = fn (string $name) => $file->getSheetByName($name)->toArray(null, false, false);

        $days = collect($sheet('Attendance'))->keyBy(fn (array $row) => $row[1].' '.$row[2]);
        $this->assertSame(['Expected (hours)', 'Difference (hours)', 'Late by (minutes)', 'Left early by (minutes)', 'Breaks taken', 'Day', 'Leave', 'Needs attention'], array_slice($sheet('Attendance')[0], 14, 8));
        // Expected, the difference, late by, left early by.
        $this->assertEquals([8, -0.83, 20, 30], array_slice($days[$this->amal->email.' 2026-11-02'], 14, 4));
        $this->assertSame('Working day', $days[$this->amal->email.' 2026-11-02'][19]);
        // Nobody knows when they left, so nothing is held against them.
        $this->assertSame([null, null, null], array_slice($days[$this->amal->email.' 2026-11-03'], 15, 3));
        $this->assertSame('Missing check-out', $days[$this->amal->email.' 2026-11-03'][21]);
        // A Saturday: nothing was expected, and nobody is late.
        $this->assertEquals([0, 2, null, null], array_slice($days[$this->bilal->email.' 2026-11-07'], 14, 4));
        $this->assertSame('Day off', $days[$this->bilal->email.' 2026-11-07'][19]);

        $summary = collect($sheet('Summary'))->keyBy(1);
        $this->assertSame(['Days present', 'Days absent', 'Late arrivals', 'Late (hours)', 'Left early', 'Left early (hours)', 'Missing check-outs'], array_slice($summary['Email'], 7, 7));
        // Twenty working days: two worked and one on leave.
        $this->assertEquals([2, 17, 1, 0.33, 1, 0.5, 1], array_slice($summary[$this->amal->email], 7, 7));
        // Regular, overtime, breaks, and an average day.
        $this->assertEquals([2, 19, 0, 0, 0, 0, 0, 8, 2, 0, 8], array_slice($summary[$this->bilal->email], 7, 11));
        $this->assertEquals(56, collect($sheet('Summary'))->firstWhere(0, 'Total')[8]);

        $calendar = collect($sheet('Calendar'))->keyBy(0);
        $this->assertSame("Mon\n2", $calendar['Employee'][2]);
        // Sunday, worked, no check-out, leave, the holiday, absent, Saturday.
        $this->assertEquals([null, 7.2, '?', 'L', 'H', 'A', null], array_slice($calendar['Amal'], 1, 7));
        // Worked hours, present, absent, leave.
        $this->assertEquals([7.17, 2, 17, 1], array_slice($calendar['Amal'], 31, 4));

        $this->assertSame([
            ['bilal', $this->bilal->email, '2026-11-02', '2026-11-02 09:00:00', 'Check in', 'SmackChat', null],
            ['bilal', $this->bilal->email, '2026-11-02', '2026-11-02 17:00:00', 'Check out', 'Attendance machine', null],
        ], array_slice($sheet('Timeline'), 1));
        $this->assertSame([['Amal', $this->amal->email, '2026-11-04', 'Wednesday', 'Annual', 'Full day', 'Paid']], array_slice($sheet('Leave'), 1));
        $this->assertCount(57, $sheet('Absences'));
        $this->assertContains([$this->amal->name, $this->amal->email, '2026-11-06', 'Friday', 'The whole day'], $sheet('Absences'));
        $guide = collect($sheet('Guide'))->pluck(1, 0);
        $this->assertSame('5 Nov Founders day', $guide['Holidays in these dates']);
        $this->assertStringContainsString('Asia/Dubai', $guide['Time zone']);
    }

    public function test_a_machine_day_without_a_recorded_break_expects_the_whole_window(): void
    {
        $this->travelTo('2026-12-10 08:00:00');
        $this->workspace->update(['work_end' => '18:00', 'break_allowance_minutes' => 60]);
        $this->day($this->amal, '2026-11-02', 540, ['source' => 'machine', 'filed_at' => now()]);
        $this->day($this->bilal, '2026-11-02', 480, ['break_minutes' => 60]);

        $this->read('attendance/summary?month=2026-11')->assertJsonPath('totals.overtime', 0);
        $file = $this->export('from=2026-11-02&to=2026-11-02', 'attendance-'.$this->workspace->slug.'-2026-11-02_2026-11-02.xlsx');
        $summary = collect($file->getSheetByName('Summary')->toArray(null, false, false))->keyBy(1);
        // Expected, worked, difference.
        $this->assertEquals([9, 9, 0], array_slice($summary[$this->amal->email], 2, 3));
        $this->assertEquals([8, 8, 0], array_slice($summary[$this->bilal->email], 2, 3));
    }

    public function test_the_export_leaves_out_what_does_not_fit(): void
    {
        $this->day($this->amal, '2026-11-02', 480);

        // The days of one status say nothing about a whole period.
        $this->assertSame(['Attendance', 'Timeline', 'Guide'], $this->export('month=2026-11&status=completed', 'attendance-'.$this->workspace->slug.'-2026-11.xlsx')->getSheetNames());
        // A calendar of four months is too wide to read.
        $this->assertSame(
            ['Summary', 'Attendance', 'Timeline', 'Leave', 'Absences', 'Guide'],
            $this->export('from=2026-09-01&to=2026-12-31', 'attendance-'.$this->workspace->slug.'-2026-09-01_2026-12-31.xlsx')->getSheetNames(),
        );
    }

    public function test_employee_numbers_are_exported_only_for_those_who_see_employee_details(): void
    {
        $this->day($this->amal, '2026-11-02', 480);
        EmployeeRecord::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->amal->id, 'employee_number' => 'E-7', 'department' => 'Design']);
        $name = 'attendance-'.$this->workspace->slug.'-2026-11.xlsx';
        $text = fn (Spreadsheet $file) => json_encode(array_map(fn ($sheet) => $sheet->toArray(null, false, false), $file->getAllSheets()));

        $file = $this->export('month=2026-11', $name);
        $this->assertSame(['E-7', 'Design'], array_slice($file->getSheetByName('Attendance')->toArray(null, false, false)[1], 25, 2));
        $this->assertSame(['E-7', 'Design'], array_slice(collect($file->getSheetByName('Summary')->toArray(null, false, false))->keyBy(1)[$this->amal->email], 20, 2));

        WorkspaceMember::query()->where('user_id', $this->bilal->id)->firstOrFail()->update(['permissions' => [Permissions::ATTENDANCE_EXPORT]]);
        $file = $this->export('month=2026-11', $name, $this->bilal);
        $this->assertSame('Job title', collect($file->getSheetByName('Attendance')->toArray(null, false, false)[0])->filter()->last());
        $this->assertStringNotContainsString('E-7', $text($file));
        $this->assertStringNotContainsString('Design', $text($file));
    }

    private function day(User $person, string $date, int $minutes, array $with = []): AttendanceDay
    {
        return AttendanceDay::query()->create([
            'workspace_id' => $this->workspace->id,
            'user_id' => $person->id,
            'work_date' => $date,
            'status' => 'completed',
            'check_in_at' => $date.' 05:00:00',
            'check_out_at' => $date.' 13:00:00',
            'work_minutes' => $minutes,
            'break_minutes' => 0,
            'non_working_day' => in_array(date('N', strtotime($date)), ['6', '7'], true),
            ...$with,
        ]);
    }

    private function leave(User $person, string $date): void
    {
        $type = LeaveType::query()->where('workspace_id', $this->workspace->id)->first()
            ?? LeaveType::query()->forceCreate(['workspace_id' => $this->workspace->id, 'name' => 'Annual', 'first_year' => 2026]);
        $request = LeaveRequest::query()->forceCreate([
            'workspace_id' => $this->workspace->id, 'user_id' => $person->id, 'leave_type_id' => $type->id,
            'start_date' => $date, 'end_date' => $date, 'status' => 'approved',
        ]);
        LeaveDay::query()->forceCreate([
            'workspace_id' => $this->workspace->id, 'user_id' => $person->id, 'leave_type_id' => $type->id,
            'leave_request_id' => $request->id, 'date' => $date, 'units' => 2, 'paid_units' => 2,
        ]);
    }

    private function ask(string $path, ?User $viewer = null)
    {
        return $this->actingAs($viewer ?? $this->owner)->getJson("/api/workspaces/{$this->workspace->slug}/{$path}");
    }

    private function read(string $path, ?User $viewer = null)
    {
        return $this->ask($path, $viewer)->assertOk();
    }

    private function export(string $query, string $name, ?User $viewer = null): Spreadsheet
    {
        $response = $this->actingAs($viewer ?? $this->owner)->get("/api/workspaces/{$this->workspace->slug}/attendance/export?{$query}")->assertOk()->assertDownload($name);
        $path = tempnam(sys_get_temp_dir(), 'ledger');
        file_put_contents($path, $response->streamedContent());

        try {
            return IOFactory::load($path);
        } finally {
            unlink($path);
        }
    }
}

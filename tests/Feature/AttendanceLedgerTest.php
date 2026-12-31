<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendanceIdentity;
use App\Models\AuditEvent;
use App\Models\BiotimeServer;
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

    public function test_a_month_says_which_days_are_off_a_holiday_short_or_missed(): void
    {
        $this->travelTo('2026-11-12 06:00:00');
        WorkspaceMember::query()->update(['created_at' => '2026-11-03 06:00:00']);
        Holiday::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Founders day', 'observed_on' => '2026-11-05']);
        $this->day($this->amal, '2026-11-04', 470);
        $this->day($this->amal, '2026-11-05', 120, ['holiday_name' => 'Founders day']);
        $this->day($this->amal, '2026-11-07', 60);
        $this->day($this->amal, '2026-11-09', 300);
        $this->day($this->amal, '2026-11-10', 0, ['missing_checkout' => true]);
        $this->day($this->amal, '2026-11-12', 60, ['status' => 'open']);
        $this->leave($this->amal, '2026-11-11');

        $month = $this->read("attendance?month=2026-11&user_id={$this->amal->id}")->assertJsonCount(30, 'calendar')->json();
        // Ten minutes are no short day, and nothing is missing on a day off, a holiday, or before the day is over.
        $this->assertSame(['2026-11-04' => 0, '2026-11-05' => 0, '2026-11-07' => 0, '2026-11-09' => 180, '2026-11-10' => 0, '2026-11-12' => 0], array_column($month['rows'], 'short_minutes', 'work_date'));
        $this->assertSame(['date' => '2026-11-05', 'working' => false, 'holiday' => 'Founders day', 'minutes' => 480], $month['calendar'][4]);
        $this->assertSame([false, null], [$month['calendar'][6]['working'], $month['calendar'][6]['holiday']]);
        // Not the 2nd, before they joined, nor the 11th, on leave, nor what is still to come.
        $this->assertEquals(['2026-11-03' => 1, '2026-11-06' => 1], $month['absent']);

        $summary = $this->read('attendance/summary?month=2026-11')->assertJsonCount(30, 'calendar')->json();
        $this->assertSame(['2026-11-09' => 1], array_filter(array_column($summary['dates'], 'short', 'date')));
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
        $this->assertSame(['date' => '2026-11-02', 'people' => 2, 'worked' => 1020, 'short' => 0], $summary['dates'][0]);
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

    public function test_the_time_card_has_a_row_for_every_date(): void
    {
        $this->travelTo('2026-11-10 08:00:00');
        WorkspaceMember::query()->where('workspace_id', $this->workspace->id)->update(['created_at' => '2026-10-01 00:00:00']);
        Holiday::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Founders day', 'observed_on' => '2026-11-05']);
        $this->amal->update(['name' => 'Amal Taha Hussein Khalil']);
        $this->machineEmployee($this->amal, '10', 'Finance and Accounts');
        $this->machineEmployee($this->bilal, '9', 'Design');
        // Ten past nine in Dubai until seven past six.
        $this->day($this->amal, '2026-11-02', 537, ['check_in_at' => '2026-11-02 05:10:40', 'check_out_at' => '2026-11-02 14:07:40']);
        $this->day($this->amal, '2026-11-03', 0, ['missing_checkout' => true, 'check_out_at' => null]);
        $this->leave($this->amal, '2026-11-04');
        $this->day($this->amal, '2026-11-07', 120);
        $this->day($this->amal, '2026-11-10', 0, ['status' => 'open', 'check_in_at' => '2026-11-10 05:15:00', 'check_out_at' => null]);

        // A status is about days, so it is not used.
        $file = $this->export('month=2026-11&status=open', 'attendance-time-card-'.$this->workspace->slug.'-2026-11.xlsx', path: 'attendance/export/time-card');
        $this->assertSame(['Total Time Card'], $file->getSheetNames());
        $sheet = $file->getActiveSheet();
        $rows = $sheet->toArray();

        $this->assertSame('Total Time Card - November 2026', $rows[0][0]);
        $this->assertSame(['Employee ID', 'First Name', 'Last Name', 'Department', 'Date', 'Weekday', 'Clock In', 'Clock Out', 'Total Time', 'Late', 'Absent', 'Remarks'], $rows[1]);
        // Ten dates each until today, in the order of their IDs, and people without one last.
        $this->assertCount(32, $rows);
        $this->assertSame(['9', '10', null], [$rows[2][0], $rows[12][0], $rows[22][0]]);

        $amal = collect($rows)->where(0, '10')->keyBy(4);
        $this->assertSame(['10', 'Amal Taha Hussein', 'Khalil', 'Finance and Accounts', '2026-11-02', 'Monday', '09:10', '18:07', '08:57', '10.0', null, null], $amal['2026-11-02']);
        $said = fn (string $date) => array_slice($amal[$date], 5);
        $this->assertSame(['Sunday', 'OFF', null, null, null, null, null], $said('2026-11-01'));
        $this->assertSame(['Tuesday', '09:00', null, null, null, null, 'Missing check-out'], $said('2026-11-03'));
        $this->assertSame(['Wednesday', null, null, null, null, null, 'Annual'], $said('2026-11-04'));
        $this->assertSame(['Thursday', null, null, null, null, null, 'Founders day'], $said('2026-11-05'));
        $this->assertSame(['Friday', null, null, null, null, '1.0', null], $said('2026-11-06'));
        // Came in on a day off: nothing was expected, so nobody is late.
        $this->assertSame(['Saturday', '09:00', '17:00', '02:00', null, null, 'Day off'], $said('2026-11-07'));
        $this->assertSame(['Tuesday', '09:15', null, null, '15.0', null, null], $said('2026-11-10'));
        // Today can still be worked, so it is no absence yet.
        $this->assertNull(collect($rows)->where(0, '9')->keyBy(4)['2026-11-10'][10]);

        $merged = $sheet->getMergeCells();
        $this->assertContains('A1:L1', $merged);
        $this->assertContains('G13:L13', $merged);
        $this->assertSame('FFC00000', $sheet->getStyle('F13')->getFont()->getColor()->getARGB());

        $this->assertEquals(['kind' => 'time-card', 'month' => '2026-11', 'from' => '2026-11-01', 'to' => '2026-11-30', 'rows' => 30], AuditEvent::query()->where('action', 'attendance.exported')->sole()->metadata);
        $this->ask('attendance/export/time-card?month=2026-12')->assertUnprocessable()->assertJsonValidationErrors('from');
    }

    public function test_the_time_card_is_for_who_was_chosen_and_shows_records_only_to_those_who_see_them(): void
    {
        $this->travelTo('2026-12-10 08:00:00');
        $this->day($this->amal, '2026-11-02', 480);
        EmployeeRecord::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->amal->id, 'employee_number' => 'E-7', 'department' => 'Design']);
        WorkspaceMember::query()->where('user_id', $this->amal->id)->delete();
        $card = fn (?User $viewer = null) => $this->export("from=2026-11-02&to=2026-11-03&people[]={$this->amal->id}", 'attendance-time-card-'.$this->workspace->slug.'-2026-11-02_2026-11-03.xlsx', $viewer, 'attendance/export/time-card')->getActiveSheet()->toArray();

        $rows = $card();
        $this->assertSame('Total Time Card - 2 Nov 2026 to 3 Nov 2026', $rows[0][0]);
        $this->assertCount(4, $rows);
        $this->assertSame(['E-7', 'Amal', null, 'Design'], array_slice($rows[2], 0, 4));
        // Nobody knows whether someone who left was expected.
        $this->assertNull($rows[3][10]);

        WorkspaceMember::query()->where('user_id', $this->bilal->id)->firstOrFail()->update(['permissions' => [Permissions::ATTENDANCE_EXPORT]]);
        $this->assertSame([null, 'Amal', null, null], array_slice($card($this->bilal)[2], 0, 4));
    }

    private function machineEmployee(User $person, string $code, string $department): void
    {
        $server = BiotimeServer::query()->firstOrCreate(['workspace_id' => $this->workspace->id], ['key' => 'office', 'timezone' => 'Asia/Dubai']);
        AttendanceIdentity::query()->create(['workspace_id' => $this->workspace->id, 'biotime_server_id' => $server->id, 'user_id' => $person->id, 'code' => $code, 'name' => $person->name, 'department' => $department]);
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

    private function export(string $query, string $name, ?User $viewer = null, string $path = 'attendance/export'): Spreadsheet
    {
        $response = $this->actingAs($viewer ?? $this->owner)->get("/api/workspaces/{$this->workspace->slug}/{$path}?{$query}")->assertOk()->assertDownload($name);
        $path = tempnam(sys_get_temp_dir(), 'ledger');
        file_put_contents($path, $response->streamedContent());

        try {
            return IOFactory::load($path);
        } finally {
            unlink($path);
        }
    }
}

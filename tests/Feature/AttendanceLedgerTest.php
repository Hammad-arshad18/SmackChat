<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\LeaveDay;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\WorkspaceProvisioner;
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

    private function export(string $query, string $name): Spreadsheet
    {
        $response = $this->actingAs($this->owner)->get("/api/workspaces/{$this->workspace->slug}/attendance/export?{$query}")->assertOk()->assertDownload($name);
        $path = tempnam(sys_get_temp_dir(), 'ledger');
        file_put_contents($path, $response->streamedContent());

        try {
            return IOFactory::load($path);
        } finally {
            unlink($path);
        }
    }
}

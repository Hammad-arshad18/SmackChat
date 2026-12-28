<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AuditEvent;
use App\Models\Holiday;
use App\Models\SpecialHours;
use App\Models\User;
use App\Services\WorkspaceProvisioner;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\PayrollOffice;
use Tests\TestCase;

/** Office hours that are different for a while, such as in Ramadan. Normally 09:00 to 17:00; here 09:00 to 15:00 from 9 to 20 November. */
class SpecialHoursTest extends TestCase
{
    use PayrollOffice, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openPayroll();
    }

    public function test_days_inside_are_measured_by_them_and_days_outside_are_not(): void
    {
        $this->attended($this->worker, '2026-11-06', 480, ['check_out_at' => '2026-11-06 12:30:00']);
        $this->attended($this->worker, '2026-11-09', 480, ['check_out_at' => '2026-11-09 12:30:00']);
        $this->attended($this->worker, '2026-11-20', 300, ['check_out_at' => '2026-11-20 12:30:00']);
        $this->attended($this->worker, '2026-11-23', 480, ['check_out_at' => '2026-11-23 12:30:00']);
        $this->assertSame([0, 0, 0, 0], $this->overtime());

        // Days that were already worked follow too, and go back when it is taken away.
        $id = $this->add()->assertCreated()->json('special_hours.id');
        $this->assertSame([0, 120, 0, 0], $this->overtime());
        $this->assertSame([false, true, true, false], $this->outside(), 'Checked out at 16:30, after closing.');
        $this->edit($id, ['ends_on' => '2026-11-19'])->assertOk();
        $this->assertSame([false, true, false, false], $this->outside());

        $this->actingAs($this->owner)->deleteJson($this->url("special-hours/$id"))->assertOk();
        $this->assertSame([0, 0, 0, 0], $this->overtime());
        $this->assertSame([false, false, false, false], $this->outside());
        $this->assertSame(['special_hours.added', 'special_hours.changed', 'special_hours.removed'], AuditEvent::query()->where('action', 'like', 'special_hours%')->orderBy('id')->pluck('action')->all());
    }

    public function test_the_schedule_and_the_workspace_say_what_applies_today(): void
    {
        $this->add(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-02', 'break_allowance_minutes' => 60])->assertCreated();
        // Tuesday and Wednesday are five hours; the other three days eight.
        $this->actingAs($this->worker)->getJson($this->url('schedule'))->assertOk()
            ->assertJsonPath('schedule.work_end', '17:00')
            ->assertJsonPath('schedule.today.work_end', '15:00')
            ->assertJsonPath('schedule.today.hours_name', 'Ramadan')
            ->assertJsonPath('schedule.week_expected_minutes', 3 * 480 + 2 * 300)
            ->assertJsonPath('schedule.special_hours.0.starts_on', '2026-12-01');
        $path = "/api/workspaces/{$this->workspace->slug}";
        $this->getJson($path)->assertJsonPath('workspace.work_end', '15:00')->assertJsonPath('workspace.standard_day_minutes', 300)
            ->assertJsonPath('workspace.break_allowance_minutes', 60)->assertJsonPath('workspace.hours_name', 'Ramadan');

        $this->travelTo('2026-12-03 08:00:00');
        $this->getJson($path)->assertJsonPath('workspace.work_end', '17:00')->assertJsonPath('workspace.standard_day_minutes', 480)->assertJsonPath('workspace.hours_name', null);
    }

    public function test_pay_keeps_the_month_and_counts_overtime_past_the_shorter_day(): void
    {
        $this->rules(['overtime' => true, 'deduct_late' => true, 'deduct_early' => true]);
        $this->salary($this->worker, 420_000); // 25.00 an hour, as in any other month.
        $this->add()->assertCreated();
        $this->attended($this->worker, '2026-11-09', 360, ['check_out_at' => '2026-11-09 11:00:00']); // To 15:00: a full day, not two hours early.
        $this->attended($this->worker, '2026-11-10', 480); // To 17:00: two hours over.

        $this->assertSame(['basic' => 420_000, 'overtime-work' => 6_250], $this->linesOf($this->draft(), $this->worker));
    }

    public function test_paid_days_off_of_someone_paid_by_the_hour_have_the_hours_of_that_day(): void
    {
        $this->salary($this->worker, 1_000, ['basis' => 'hourly']);
        $this->onLeave($this->worker, '2026-11-03', paid: 2); // Eight hours.
        $this->onLeave($this->worker, '2026-11-10', paid: 2); // Six.
        Holiday::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Day', 'observed_on' => '2026-11-11', 'repeats_yearly' => false]); // Six.
        $this->add()->assertCreated();

        $this->assertSame(['basic' => 20_000], $this->linesOf($this->draft(), $this->worker));
    }

    public function test_the_excel_file_expects_the_hours_of_each_day(): void
    {
        $this->add()->assertCreated();
        $this->attended($this->worker, '2026-11-09', 480);
        $path = tempnam(sys_get_temp_dir(), 'special');
        file_put_contents($path, $this->actingAs($this->owner)->get($this->url('attendance/export?month=2026-11'))->assertOk()->streamedContent());
        $book = IOFactory::load($path);
        unlink($path);

        $facts = collect($book->getSheetByName('Summary')->toArray(null, false, false))->take(6)->pluck(1, 0);
        $this->assertSame('09:00–17:00', $facts['Office hours']);
        $this->assertSame('Ramadan, 9 Nov to 20 Nov 2026: 09:00–15:00', $facts['Special hours']);
        // Eleven days of eight hours and ten of six.
        $this->assertEquals(148, $facts['Expected hours each']);
        $day = array_combine(...array_slice($book->getSheetByName('Attendance')->toArray(null, false, false), 0, 2));
        $this->assertEquals([6, 2, 2], [$day['Expected (hours)'], $day['Difference (hours)'], $day['Overtime']]);
    }

    public function test_dates_cannot_overlap_and_have_to_make_sense(): void
    {
        $id = $this->add()->json('special_hours.id');
        $this->add(['name' => 'Summer', 'starts_on' => '2026-11-20', 'ends_on' => '2026-11-30'])->assertUnprocessable()->assertJsonPath('errors.starts_on.0', 'These dates overlap with Ramadan.');
        $this->add(['name' => 'Summer', 'starts_on' => '2026-11-21', 'ends_on' => '2026-11-30'])->assertCreated();
        $this->edit($id, ['ends_on' => '2026-11-21'])->assertUnprocessable();
        $this->edit($id, ['work_end' => '14:00'])->assertOk()->assertJsonPath('special_hours.work_end', '14:00');

        foreach ([['ends_on' => '2027-02-01'], ['work_end' => '08:00'], ['break_allowance_minutes' => 360], ['name' => '']] as $wrong) {
            $this->add(['starts_on' => '2027-02-08', 'ends_on' => '2027-03-09', ...$wrong])->assertUnprocessable();
        }
    }

    public function test_only_people_who_manage_the_schedule_change_them_and_only_their_own(): void
    {
        $id = $this->add()->json('special_hours.id');
        $this->add([], $this->worker)->assertForbidden();
        $this->edit($id, [], $this->worker)->assertForbidden();
        $this->actingAs($this->worker)->deleteJson($this->url("special-hours/$id"))->assertForbidden();

        $this->give([Permissions::SCHEDULE_MANAGE], $this->worker);
        $this->edit($id, [], $this->worker)->assertOk();

        $stranger = User::factory()->create();
        $theirs = app(WorkspaceProvisioner::class)->create($stranger, 'Elsewhere', 'UTC');
        $this->actingAs($stranger)->putJson("/api/workspaces/$theirs->slug/special-hours/$id", $this->hours())->assertNotFound();
        $this->actingAs($stranger)->deleteJson("/api/workspaces/$theirs->slug/special-hours/$id")->assertNotFound();
        $this->assertTrue(SpecialHours::query()->whereKey($id)->exists());
    }

    // ---- helpers -----------------------------------------------------------------------------

    private function hours(array $with = []): array
    {
        return ['name' => 'Ramadan', 'starts_on' => '2026-11-09', 'ends_on' => '2026-11-20', 'work_start' => '09:00', 'work_end' => '15:00', 'break_allowance_minutes' => 0, ...$with];
    }

    private function add(array $with = [], ?User $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->owner)->postJson($this->url('special-hours'), $this->hours($with));
    }

    private function edit(int $id, array $with = [], ?User $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->owner)->putJson($this->url("special-hours/$id"), $this->hours($with));
    }

    private function url(string $path): string
    {
        return "/api/workspaces/{$this->workspace->slug}/$path";
    }

    /** @return list<int> of the worker's November days, oldest first */
    private function overtime(): array
    {
        $rows = $this->actingAs($this->worker)->getJson($this->url('attendance?month=2026-11&mine=1'))->assertOk()->json('rows');

        return collect($rows)->sortBy('work_date')->pluck('overtime_minutes')->values()->all();
    }

    /** @return list<bool> */
    private function outside(): array
    {
        return AttendanceDay::query()->orderBy('work_date')->get()->pluck('outside_hours')->map(fn ($value) => (bool) $value)->all();
    }
}

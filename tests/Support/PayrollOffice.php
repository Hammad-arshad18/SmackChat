<?php

namespace Tests\Support;

use App\Models\AttendanceDay;
use App\Models\LeaveDay;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PaySchedule;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\WorkspaceProvisioner;
use Illuminate\Testing\TestResponse;

/** A company with payroll on: an owner, an admin, an accountant and a worker. It is 1 December 2026; November has 21 working days. */
trait PayrollOffice
{
    private User $owner;

    private User $admin;

    private User $accountant;

    private User $worker;

    private Workspace $workspace;

    private function openPayroll(): void
    {
        $this->travelTo('2026-12-01 08:00:00');
        $this->owner = User::factory()->create(['name' => 'Ada Lovelace']);
        $this->admin = User::factory()->create(['name' => 'Lin Zhao']);
        $this->accountant = User::factory()->create(['name' => 'Grace Hopper']);
        $this->worker = User::factory()->create(['name' => 'Wade Watts']);
        $provisioner = app(WorkspaceProvisioner::class);
        $this->workspace = $provisioner->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        $provisioner->admit($this->workspace, $this->admin, 'admin');
        $provisioner->admit($this->workspace, $this->accountant, 'member');
        $provisioner->admit($this->workspace, $this->worker, 'member');
        WorkspaceMember::query()->update(['created_at' => '2026-01-01 00:00:00']);
        $this->as($this->owner, 'PUT', 'settings', ['enabled' => true, 'currency' => 'USD'])->assertOk();
    }

    private function as(User $user, string $method, string $path, array $data = []): TestResponse
    {
        return $this->actingAs($user)->json($method, "/api/workspaces/{$this->workspace->slug}/payroll/{$path}", $data);
    }

    /** @param  array<int, string>  $permissions */
    private function give(array $permissions, User $to): void
    {
        $this->actingAs($this->owner)->putJson("/api/workspaces/{$this->workspace->slug}/members/{$to->id}/permissions", ['permissions' => $permissions])->assertOk();
    }

    /** @param  array<string, mixed>  $rules */
    private function rules(array $rules): void
    {
        $this->as($this->owner, 'PUT', 'settings', ['rules' => $rules])->assertOk();
    }

    private function salary(User $user, int $amount, array $with = [], ?User $by = null): TestResponse
    {
        return $this->as($by ?? $this->owner, 'POST', "people/{$user->id}/terms", [
            'effective_from' => '2026-01-01', 'pay_schedule_id' => PaySchedule::query()->where('workspace_id', $this->workspace->id)->value('id'),
            'currency' => 'USD', 'basis' => 'monthly', 'amount' => $amount, 'earns_overtime' => true, 'follows_attendance' => true, ...$with,
        ])->assertOk();
    }

    /** The regular payroll of a month, as the answer gives it. */
    private function draft(string $date = '2026-11-10', ?User $by = null): array
    {
        return $this->as($by ?? $this->owner, 'POST', 'runs', [
            'kind' => 'regular', 'schedule_id' => PaySchedule::query()->where('workspace_id', $this->workspace->id)->value('id'), 'date' => $date,
        ])->assertCreated()->json('payroll');
    }

    /** What can be done to a payroll: submit, approve, pay… with the version it has now. */
    private function step(string $step, array $payroll, ?User $by = null, array $data = []): TestResponse
    {
        return $this->as($by ?? $this->owner, 'POST', "runs/{$payroll['ref']}/{$step}", ['version' => $payroll['version'], ...$data]);
    }

    /** All the way to approved, by the owner. */
    private function approved(array $payroll): array
    {
        return $this->step('approve', $this->step('submit', $payroll)->assertOk()->json('payroll'))->assertOk()->json('payroll');
    }

    private function slipOf(array $payroll, User $user): array
    {
        return collect($payroll['slips'])->firstWhere('user.id', $user->id);
    }

    /** @return array<string, int> amounts by the key of their line */
    private function linesOf(array $payroll, User $user): array
    {
        return collect($this->slipOf($payroll, $user)['lines'])->pluck('amount', 'key')->all();
    }

    private function attended(User $user, string $date, int $minutes, array $with = []): AttendanceDay
    {
        return AttendanceDay::query()->create([
            'workspace_id' => $this->workspace->id, 'user_id' => $user->id, 'work_date' => $date, 'status' => 'completed',
            'check_in_at' => $date.' 05:00:00', 'check_out_at' => $date.' 13:00:00', 'work_minutes' => $minutes, 'break_minutes' => 0,
            'non_working_day' => in_array(date('N', strtotime($date)), ['6', '7'], true), ...$with,
        ]);
    }

    private function onLeave(User $user, string $date, int $paid = 0): void
    {
        $type = LeaveType::query()->where('workspace_id', $this->workspace->id)->first()
            ?? LeaveType::query()->forceCreate(['workspace_id' => $this->workspace->id, 'name' => 'Annual', 'first_year' => 2026]);
        $request = LeaveRequest::query()->forceCreate(['workspace_id' => $this->workspace->id, 'user_id' => $user->id, 'leave_type_id' => $type->id, 'start_date' => $date, 'end_date' => $date, 'status' => 'approved']);
        LeaveDay::query()->forceCreate(['workspace_id' => $this->workspace->id, 'user_id' => $user->id, 'leave_type_id' => $type->id, 'leave_request_id' => $request->id, 'date' => $date, 'units' => 2, 'paid_units' => $paid]);
    }
}

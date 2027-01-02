<?php

namespace App\Services;

use App\Models\LeaveDay;
use App\Models\LeaveQuota;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Support\LeaveLedger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Worked out from the quotas and the approved days each time, so nothing has to roll over on 1 January. */
class LeaveBalances
{
    public function __construct(private LeavePlanner $planner) {}

    public function ledger(Workspace $workspace, LeaveType $type, User $user): LeaveLedger
    {
        $type->loadMissing('quotas');
        $joined = WorkspaceMember::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $user->id)
            ->first()?->created_at?->copy()->timezone($workspace->timezone)->year;
        $used = LeaveDay::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $user->id)
            ->where('leave_type_id', $type->id)
            ->get(['date', 'paid_units'])
            ->groupBy(fn (LeaveDay $day) => $day->date->year)
            ->map(fn (Collection $days) => (int) $days->sum('paid_units'))
            ->all();

        return new LeaveLedger(
            fn (int $year) => $this->quota($type, $user->id, $year)?->units,
            fn (int $year) => $this->quota($type, 0, $year)?->carry_units ?? 0,
            max($type->first_year, $joined ?? 0),
            $used,
        );
    }

    /** What applies to someone in a year: their own quota, or everyone's. */
    public function quota(LeaveType $type, int $userId, int $year): ?LeaveQuota
    {
        $rows = $type->quotas->sortByDesc('from_year');
        $own = $userId ? $rows->first(fn (LeaveQuota $row) => $row->scope_key === $userId && $row->from_year <= $year) : null;

        if ($own && $own->mode !== LeaveQuota::DEFAULT) {
            return $own;
        }

        $everyone = $rows->where('scope_key', 0);

        // A year before the first quota was set gets that first one.
        return $everyone->first(fn (LeaveQuota $row) => $row->from_year <= $year) ?? $everyone->last();
    }

    /** @return array<int, array<string, mixed>> in days; null for no limit */
    public function summary(Workspace $workspace, User $user, int $year): array
    {
        $types = $workspace->leaveTypes()->with('quotas')->orderBy('name')->get();
        $pending = LeaveRequest::query()
            ->with('type')
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $user->id)
            ->where('status', LeaveRequest::PENDING)
            ->get()
            ->groupBy('leave_type_id');
        // Approved, but still to come: these days are promised and not yet taken.
        $upcoming = LeaveDay::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $user->id)
            ->where('date', '>=', max($this->today($workspace)->addDay()->toDateString(), $year.'-01-01'))
            ->where('date', '<', ($year + 1).'-01-01')
            ->get(['leave_type_id', 'paid_units'])
            ->groupBy('leave_type_id')
            ->map(fn (Collection $days) => (int) $days->sum('paid_units'));

        return $types
            ->map(function (LeaveType $type) use ($workspace, $user, $year, $pending, $upcoming) {
                $ledger = $this->ledger($workspace, $type, $user);
                // A type that was turned off is only worth showing to someone who used it.
                if (! $type->active && ! $ledger->used($year) && ! $pending->has($type->id)) {
                    return null;
                }
                $quota = $ledger->quota($year);
                $waiting = $pending->get($type->id, collect())->sum(
                    fn (LeaveRequest $request) => collect($this->planner->days($workspace, $type, $request->start_date, $request->end_date, $request->half))
                        ->filter(fn (int $units, string $date) => str_starts_with($date, $year.'-'))
                        ->sum()
                );

                return [
                    'type_id' => $type->id,
                    'name' => $type->name,
                    'quota' => $quota === null ? null : $quota / 2,
                    'carried' => $quota === null ? 0 : $ledger->carried($year) / 2,
                    'used' => $ledger->used($year) / 2,
                    // The two parts of `used`: days that have been, today included, and days that are still to come.
                    'taken' => ($ledger->used($year) - $upcoming->get($type->id, 0)) / 2,
                    'upcoming' => $upcoming->get($type->id, 0) / 2,
                    'pending' => $waiting / 2,
                    'lent' => $ledger->lent($year) / 2,
                    'remaining' => $quota === null ? null : ($ledger->remaining($year) - $ledger->lent($year)) / 2,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /** Days that can still be paid for in a year; null for no limit. */
    public function available(Workspace $workspace, LeaveType $type, User $user, int $year): int|float|null
    {
        $available = $this->ledger($workspace, $type, $user)->available($year);

        return $available === null ? null : $available / 2;
    }

    public function year(Workspace $workspace): int
    {
        return $this->today($workspace)->year;
    }

    /** By the company's clock. */
    public function today(Workspace $workspace): Carbon
    {
        return Carbon::now()->timezone($workspace->timezone);
    }
}

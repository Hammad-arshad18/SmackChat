<?php

namespace App\Services\Payroll;

use App\Models\EmployeeRecord;
use App\Models\LeaveDay;
use App\Models\Payroll;
use App\Models\PayrollSetting;
use App\Models\PayTerm;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What people would get for leaving on a day: end-of-service pay by the company's own steps, and unused
 * leave. It only says what a final settlement would, and saves nothing.
 */
class LeavingEstimate
{
    public function __construct(private PayrollBuilder $builder) {}

    /**
     * End-of-service pay of everyone who works here and has a salary.
     *
     * @return array{people: Collection<int, array<string, mixed>>, totals: Collection<int, array{currency: string, amount: int}>, no_salary: list<string>}
     */
    public function everyone(Workspace $workspace, string $on): array
    {
        $members = $workspace->members()->orderBy('name')->get();
        $ids = $members->modelKeys();
        $terms = $this->terms($workspace, $ids);
        $hired = EmployeeRecord::query()->where('workspace_id', $workspace->id)->whereIn('user_id', $ids)->get(['user_id', 'hired_on'])->keyBy('user_id');
        $joined = WorkspaceMember::query()->where('workspace_id', $workspace->id)->get(['user_id', 'created_at'])->keyBy('user_id');
        $context = $this->builder->context($workspace);
        $rates = $this->rates($workspace);
        $none = [];

        $people = $members->map(function (User $person) use ($terms, $hired, $joined, $context, $rates, $on, &$none) {
            $current = $this->current($terms->get($person->id, collect()), $on);
            if (! $current) {
                $none[] = $person->name;

                return null;
            }
            // As in PayrollBuilder::serviceSince, without asking for each person.
            $since = $hired->get($person->id)?->hired_on?->toDateString() ?? $joined->get($person->id)?->created_at?->toDateString() ?? $terms[$person->id]->first()->effective_from->toDateString();

            return [
                ...$this->basis($person, $current, $since, (bool) $hired->get($person->id)?->hired_on, $on),
                'service' => $this->line($this->builder->imagined($context, $rates, $current, $on, ['unused_units' => 0, 'service_days' => $this->days($since, $on)]), 'service-pay'),
            ];
        })->filter()->values();

        return [
            'people' => $people,
            'totals' => $people->groupBy('currency')->map(fn (Collection $group, string $currency) => ['currency' => $currency, 'amount' => (int) $group->sum(fn (array $row) => $row['service']['amount'] ?? 0)])->values(),
            'no_salary' => $none,
        ];
    }

    /** @return array<string, mixed>|null null without a salary */
    public function one(Workspace $workspace, User $person, string $on): ?array
    {
        $terms = $this->current($this->terms($workspace, [$person->id])->get($person->id, collect()), $on);
        if (! $terms) {
            return null;
        }
        $since = $this->builder->serviceSince($workspace, $person->id);
        $unused = $since > $on ? 0 : $this->builder->unusedLeave($workspace, $person, $on, $since);
        $result = $this->builder->imagined($this->builder->context($workspace), $this->rates($workspace), $terms, $on, [
            'unused_units' => (int) round($unused * LeaveDay::FULL), 'service_days' => $this->days($since, $on),
        ]);
        $hired = EmployeeRecord::query()->where('workspace_id', $workspace->id)->where('user_id', $person->id)->first()?->hired_on !== null;
        $lines = [$this->line($result, 'service-pay'), $this->line($result, 'leave-payout')];

        return [
            ...$this->basis($person, $terms, $since, $hired, $on),
            'service' => $lines[0],
            'leave' => $lines[1],
            'unused_days' => $unused,
            'total' => array_sum(array_column(array_filter($lines), 'amount')),
        ];
    }

    /** Whether the company said how end-of-service pay is worked out. No country's rules are built in. */
    public function isSetUp(Workspace $workspace): bool
    {
        $rules = PayrollSetting::for($workspace)->allRules();

        return $rules['service_pay'] && $rules['service_bands'] !== [];
    }

    /** @return array<string, mixed> */
    private function basis(User $person, PayTerm $terms, string $since, bool $hired, string $on): array
    {
        return [
            'user_id' => $person->id,
            'name' => $person->name,
            'since' => $since,
            // Without a start date in their details the day they joined SmackChat stands in for it.
            'since_known' => $hired,
            'years' => round($this->days($since, $on) / 365, 2),
            'currency' => $terms->currency,
            'basis' => $terms->basis,
            'amount' => $terms->amount,
        ];
    }

    private function days(string $since, string $on): int
    {
        return $since > $on ? 0 : (int) Carbon::parse($since)->diffInDays(Carbon::parse($on)) + 1;
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Collection<int, PayTerm>> by user id, oldest first
     */
    private function terms(Workspace $workspace, array $ids): Collection
    {
        return PayTerm::query()->where('workspace_id', $workspace->id)->whereIn('user_id', $ids)->orderBy('effective_from')->get()->groupBy('user_id')->toBase();
    }

    /** @param  Collection<int, PayTerm>  $terms */
    private function current(Collection $terms, string $on): ?PayTerm
    {
        return $terms->last(fn (PayTerm $term) => $term->effective_from->toDateString() <= $on);
    }

    /** @return array<string, float|int> those of the last payroll, like a new one starts with */
    private function rates(Workspace $workspace): array
    {
        $last = Payroll::query()->where('workspace_id', $workspace->id)->whereNotNull('rates')->latest('id')->first();

        return $last?->currency === PayrollSetting::for($workspace)->currency ? $last->rates : [];
    }

    /** @return array{amount: int, how: ?string}|null */
    private function line(array $result, string $key): ?array
    {
        $line = collect($result['lines'])->firstWhere('key', $key);

        return $line ? ['amount' => $line['amount'], 'how' => $line['how'] ?? null] : null;
    }
}

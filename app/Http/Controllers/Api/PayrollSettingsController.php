<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RunsPayroll;
use App\Models\PayItem;
use App\Models\Payroll;
use App\Models\PaySchedule;
use App\Services\AuditLogger;
use App\Services\Payroll\PayrollNotices;
use App\Services\Payroll\PayrollWorkbook;
use App\Support\Money;
use App\Support\PayPeriods;
use App\Support\PayrollRules;
use App\Support\Permissions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The rules of a company's payroll. Each change answers with all of them, like the leave settings. */
class PayrollSettingsController extends ApiController
{
    use RunsPayroll;

    public function __construct(private AuditLogger $audit, private PayrollNotices $notices) {}

    public function show(Request $request)
    {
        // Whoever sets a salary has to know the schedules and pay items.
        $this->requirePermission($request, Permissions::PAYROLL_VIEW);
        $workspace = $this->workspace($request);
        $settings = $this->settings($request);

        return response()->json([
            'enabled' => $settings->enabled,
            'currency' => $settings->currency,
            // What was counted in it cannot be read in another one.
            'currency_fixed' => $this->used($request),
            'rules' => $settings->allRules(),
            'schedules' => PaySchedule::query()->where('workspace_id', $workspace->id)->orderBy('id')->get()
                ->map(fn (PaySchedule $schedule) => [...$schedule->present(), 'people' => $schedule->terms()->distinct()->count('user_id')]),
            'items' => PayItem::query()->where('workspace_id', $workspace->id)->orderBy('position')->orderBy('id')->get()->map(fn (PayItem $item) => $item->present()),
            'leave_types' => $workspace->leaveTypes()->orderBy('name')->get(['id', 'name']),
            'payment_columns' => PayrollWorkbook::PAYMENT_COLUMNS,
        ]);
    }

    public function update(Request $request)
    {
        $this->requirePermission($request, Permissions::PAYROLL_SETUP);
        $workspace = $this->workspace($request);
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'currency' => ['sometimes', ...$this->currency()],
            'rules' => ['sometimes', 'array'],
            ...$this->ruleChecks($workspace->leaveTypes()->pluck('id')->all()),
        ]);
        $settings = $this->settings($request);
        if (isset($data['currency']) && $data['currency'] !== $settings->currency && $this->used($request)) {
            throw ValidationException::withMessages(['currency' => 'There are payrolls in '.$settings->currency.' already, so the main currency stays.']);
        }

        // Laravel leaves out a list that is empty, and emptying one is a change too.
        $emptied = array_filter((array) $request->input('rules', []), fn (mixed $value) => $value === []);
        $rules = array_intersect_key([...($data['rules'] ?? []), ...$emptied], PayrollRules::DEFAULTS);
        $before = $settings->allRules();
        $settings->fill([
            'enabled' => $data['enabled'] ?? $settings->enabled,
            'currency' => $data['currency'] ?? $settings->currency,
            'rules' => [...($settings->rules ?? []), ...$rules],
        ])->save();
        // A first schedule, so that someone can be given a salary at once.
        if ($settings->enabled && ! PaySchedule::query()->where('workspace_id', $workspace->id)->exists()) {
            PaySchedule::query()->create(['workspace_id' => $workspace->id, 'name' => 'Monthly', 'frequency' => PayPeriods::MONTHLY]);
        }

        $changed = array_keys(array_filter($rules, fn (mixed $value, string $key) => $value != $before[$key], ARRAY_FILTER_USE_BOTH));
        $this->changed($request, 'payroll.settings_changed', array_filter(['enabled' => $data['enabled'] ?? null, 'currency' => $data['currency'] ?? null, 'rules' => $changed], fn ($value) => $value !== null));

        return $this->show($request);
    }

    // ---- schedules ---------------------------------------------------------------------------

    public function storeSchedule(Request $request)
    {
        $this->allowed($request, Permissions::PAYROLL_SETUP);
        $schedule = PaySchedule::query()->create(['workspace_id' => $this->workspace($request)->id, ...$this->scheduleInput($request)]);
        $this->changed($request, 'payroll.schedule_saved', ['schedule' => $schedule->name]);

        return $this->show($request);
    }

    public function updateSchedule(Request $request, string $workspace, PaySchedule $schedule)
    {
        $this->allowed($request, Permissions::PAYROLL_SETUP);
        abort_unless($schedule->workspace_id === $this->workspace($request)->id, 404);
        $data = $this->scheduleInput($request);
        $open = $schedule->payrolls()->whereIn('status', [Payroll::DRAFT, Payroll::SUBMITTED, Payroll::APPROVED])->exists();
        if ($open && collect(['frequency', 'start_day'])->contains(fn (string $key) => $data[$key] != $schedule->{$key})) {
            throw ValidationException::withMessages(['frequency' => 'Finish or cancel the open payroll of this schedule first.']);
        }
        $schedule->update($data);
        $this->changed($request, 'payroll.schedule_saved', ['schedule' => $schedule->name]);

        return $this->show($request);
    }

    public function destroySchedule(Request $request, string $workspace, PaySchedule $schedule)
    {
        $this->allowed($request, Permissions::PAYROLL_SETUP);
        abort_unless($schedule->workspace_id === $this->workspace($request)->id, 404);
        abort_if($schedule->terms()->exists() || $schedule->payrolls()->exists(), 422, 'This schedule is in use. Turn it off instead.');
        $schedule->delete();
        $this->changed($request, 'payroll.schedule_deleted', ['schedule' => $schedule->name]);

        return $this->show($request);
    }

    private function scheduleInput(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'frequency' => ['required', Rule::in(PayPeriods::ALL)],
            'start_day' => ['nullable', 'integer', 'between:1,28'],
            'anchor' => ['nullable', 'date_format:Y-m-d', Rule::requiredIf(in_array($request->input('frequency'), [PayPeriods::WEEKLY, PayPeriods::TWO_WEEKS], true))],
            'pay_after_days' => ['nullable', 'integer', 'between:-15,31'],
            'active' => ['sometimes', 'boolean'],
        ]);

        return [...$data, 'start_day' => $data['start_day'] ?? 1, 'pay_after_days' => $data['pay_after_days'] ?? 0];
    }

    // ---- pay items ---------------------------------------------------------------------------

    public function storeItem(Request $request)
    {
        $this->allowed($request, Permissions::PAYROLL_SETUP);
        $workspace = $this->workspace($request);
        $item = PayItem::query()->create([
            'workspace_id' => $workspace->id,
            'position' => (int) PayItem::query()->where('workspace_id', $workspace->id)->max('position') + 1,
            ...$this->itemInput($request),
        ]);
        $this->changed($request, 'payroll.item_saved', ['item' => $item->name]);

        return $this->show($request);
    }

    public function updateItem(Request $request, string $workspace, PayItem $item)
    {
        $this->allowed($request, Permissions::PAYROLL_SETUP);
        abort_unless($item->workspace_id === $this->workspace($request)->id, 404);
        $item->update($this->itemInput($request, $item));
        $this->changed($request, 'payroll.item_saved', ['item' => $item->name]);

        return $this->show($request);
    }

    public function destroyItem(Request $request, string $workspace, PayItem $item)
    {
        $this->allowed($request, Permissions::PAYROLL_SETUP);
        abort_unless($item->workspace_id === $this->workspace($request)->id, 404);
        abort_if(Payroll::query()->where('workspace_id', $item->workspace_id)->where('created_at', '>=', $item->created_at)->exists(), 422, 'This pay item may be in a payroll already. Turn it off instead.');
        $item->delete();
        $this->changed($request, 'payroll.item_deleted', ['item' => $item->name]);

        return $this->show($request);
    }

    /** The order they are worked out and shown in. */
    public function orderItems(Request $request)
    {
        $this->allowed($request, Permissions::PAYROLL_SETUP);
        $items = PayItem::query()->where('workspace_id', $this->workspace($request)->id)->get()->keyBy('id');
        $ids = $request->validate(['items' => ['required', 'array'], 'items.*' => ['integer', 'distinct', Rule::in($items->keys())]])['items'];
        foreach ($ids as $position => $id) {
            $items[$id]->update(['position' => $position + 1]);
        }
        $this->changed($request, 'payroll.items_ordered');

        return $this->show($request);
    }

    private function itemInput(Request $request, ?PayItem $item = null): array
    {
        $kind = (string) $request->input('kind');
        $method = (string) $request->input('method');
        $others = PayItem::query()->where('workspace_id', $this->workspace($request)->id)->when($item, fn ($query) => $query->whereKeyNot($item->id))->pluck('id')->all();
        // Gross and taxable pay are only known once the earnings are.
        $bases = $kind === PayItem::EARNING ? ['basic', 'items'] : ($kind === PayItem::DEDUCTION && $request->boolean('config.before_tax') ? ['basic', 'items', 'gross'] : ['basic', 'items', 'gross', 'taxable']);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'kind' => ['required', Rule::in(PayItem::KINDS)],
            'method' => ['required', Rule::in($kind === PayItem::EARNING ? ['fixed', 'percent', 'rate'] : PayItem::METHODS)],
            'everyone' => ['required', 'boolean'],
            'active' => ['sometimes', 'boolean'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', ...($request->input('starts_on') ? ['after_or_equal:starts_on'] : [])],
            'code' => ['nullable', 'string', 'max:40'],
            'config' => ['required', 'array'],
            'config.amount' => $this->amount(in_array($method, ['fixed', 'rate'], true)),
            'config.percent' => [Rule::requiredIf($method === 'percent'), 'nullable', 'numeric', 'between:0,1000', 'decimal:0,3'],
            'config.of' => [Rule::requiredIf(in_array($method, ['percent', 'bands'], true)), 'nullable', Rule::in($bases)],
            'config.items' => [Rule::requiredIf($request->input('config.of') === 'items'), 'nullable', 'array'],
            'config.items.*' => [Rule::in(['basic', ...$others])],
            'config.per' => [Rule::requiredIf($method === 'rate'), 'nullable', Rule::in(['hour', 'day', 'unit'])],
            'config.spread' => ['nullable', Rule::in(['month', 'year'])],
            'config.bands' => [Rule::requiredIf($method === 'bands'), 'nullable', 'array', 'max:20', $this->bands('percent')],
            'config.bands.*.up_to' => $this->amount(false, 1),
            'config.bands.*.percent' => [Rule::requiredIf($method === 'bands'), 'numeric', 'between:0,100', 'decimal:0,3'],
            'config.min' => $this->amount(false),
            'config.max' => $this->amount(false),
            'config.taxable' => ['nullable', 'boolean'],
            'config.before_tax' => ['nullable', 'boolean'],
            'config.prorated' => ['nullable', 'boolean'],
            'config.in_rates' => ['nullable', 'boolean'],
        ]);
        // Only what this method uses, so that nothing left over from another one is applied.
        $keys = ['min', 'max', ...match ($method) {
            'fixed' => ['amount', 'prorated', 'in_rates'],
            'percent' => ['percent', 'of', 'items'],
            'rate' => ['amount', 'per'],
            default => ['of', 'items', 'bands', 'spread'],
        }, $kind === PayItem::EARNING ? 'taxable' : 'before_tax'];
        $data['config'] = array_filter(array_intersect_key($data['config'], array_flip($keys)), fn ($value) => $value !== null);

        return $data;
    }

    // ---- checks ------------------------------------------------------------------------------

    /**
     * @param  list<int>  $leaveTypes
     * @return array<string, list<mixed>>
     */
    private function ruleChecks(array $leaveTypes): array
    {
        $switch = ['sometimes', 'boolean'];
        $minutes = ['sometimes', 'integer', 'between:0,480'];
        $times = ['sometimes', 'numeric', 'between:0,10', 'decimal:0,2'];

        return [
            'rules.show_payslips' => ['sometimes', Rule::in(['approved', 'payday', 'paid'])],
            'rules.change_percent' => ['sometimes', 'integer', 'between:1,100'],
            'rules.day_basis' => ['sometimes', Rule::in(['working', 'calendar', 'fixed'])],
            'rules.fixed_days' => ['sometimes', 'integer', 'between:1,31'],
            'rules.month_hours' => ['sometimes', 'nullable', 'numeric', 'between:1,744', 'decimal:0,2'],
            ...array_fill_keys(array_map(fn (string $key) => 'rules.'.$key, [
                'one_person', 'round_net', 'deduct_unpaid_leave', 'deduct_absence', 'deduct_late', 'deduct_early', 'machine_break', 'holidays_paid', 'overtime',
                'loans', 'expenses', 'receipt_required', 'leaving_counted', 'leaving_taxable', 'leave_payout_earned', 'service_pay',
            ]), $switch),
            'rules.late_grace' => $minutes,
            'rules.early_grace' => $minutes,
            'rules.overtime_minimum' => $minutes,
            'rules.overtime_step' => ['sometimes', 'integer', 'between:1,60'],
            'rules.overtime_max_hours' => ['sometimes', 'nullable', 'numeric', 'between:0,400'],
            'rules.overtime_work' => $times,
            'rules.overtime_off' => $times,
            'rules.overtime_holiday' => $times,
            'rules.loan_max' => ['sometimes', ...$this->amount(false, 1)],
            'rules.loan_installments' => ['sometimes', 'integer', 'between:1,120'],
            'rules.expense_categories' => ['sometimes', 'array', 'min:1', 'max:30'],
            'rules.expense_categories.*' => ['string', 'max:60', 'distinct'],
            'rules.leaving_days' => ['sometimes', 'integer', 'between:1,31'],
            'rules.leave_payout_types' => ['sometimes', 'array'],
            'rules.leave_payout_types.*' => ['integer', Rule::in($leaveTypes)],
            'rules.service_min_years' => ['sometimes', 'numeric', 'between:0,40'],
            'rules.service_bands' => ['sometimes', 'array', 'max:10', $this->bands('days')],
            'rules.service_bands.*.up_to' => ['nullable', 'numeric', 'between:0.5,60'],
            'rules.service_bands.*.days' => ['required', 'numeric', 'between:0,366'],
            'rules.service_max_months' => ['sometimes', 'nullable', 'numeric', 'between:0,120'],
            'rules.payment_columns' => ['sometimes', 'array', 'min:1'],
            'rules.payment_columns.*' => ['distinct', Rule::in(array_keys(PayrollWorkbook::PAYMENT_COLUMNS))],
        ];
    }

    /** Steps have to go up, and only the last one may be without an end. */
    private function bands(string $value): Closure
    {
        return function (string $attribute, mixed $bands, Closure $fail) use ($value) {
            $before = 0;
            foreach (array_values((array) $bands) as $index => $band) {
                $to = $band['up_to'] ?? null;
                if (! is_array($band) || ! isset($band[$value])) {
                    return $fail('Every step needs a number.');
                }
                if ($to === null ? $index !== count($bands) - 1 : $to <= $before) {
                    return $fail('Each step has to end higher than the one before, and only the last can be open.');
                }
                $before = $to ?? Money::MAX;
            }
        };
    }

    private function used(Request $request): bool
    {
        return Payroll::query()->where('workspace_id', $this->workspace($request)->id)->where('status', '!=', Payroll::CANCELLED)->exists();
    }

    private function changed(Request $request, string $action, array $what = []): void
    {
        $this->audit->record($action, $this->workspace($request), $request->user(), $what, null, $request);
        $this->notices->changed($this->workspace($request));
    }
}

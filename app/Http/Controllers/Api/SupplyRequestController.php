<?php

namespace App\Http\Controllers\Api;

use App\Models\EmployeeRecord;
use App\Models\SupplyRequest;
use App\Models\SupplySetting;
use App\Models\User;
use App\Services\Supplies\SupplyPresenter;
use App\Services\Supplies\SupplyRequestPdf;
use App\Services\Supplies\SupplyRequests;
use App\Support\Money;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Office supplies: everyone asks, the approver decides, and the cashier and the store do the rest. */
class SupplyRequestController extends ApiController
{
    private const PER_PAGE = 25;

    private const ITEMS_EACH = 50;

    public function __construct(private SupplyRequests $requests, private SupplyPresenter $presenter) {}

    public function index(Request $request)
    {
        $settings = $this->settings($request);
        $data = $request->validate([
            'of' => ['nullable', Rule::in(['mine', 'all'])],
            'show' => ['nullable', Rule::in(['open', 'done'])],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $all = ($data['of'] ?? 'mine') === 'all';
        abort_if($all && ! $this->requests->seesAll($settings, $this->membership($request)), 403, 'You do not have permission to do that.');
        $page = SupplyRequest::query()->with('items')->where('workspace_id', $this->workspace($request)->id)
            ->when(! $all, fn ($query) => $query->where('user_id', $request->user()->id))
            ->when($data['show'] ?? null, fn ($query, string $show) => $show === 'open' ? $query->whereIn('status', SupplyRequest::OPEN) : $query->whereNotIn('status', SupplyRequest::OPEN))
            ->when($data['q'] ?? null, function ($query, string $words) {
                // `!` escapes: SQLite has no escape of its own and MySQL's is a backslash.
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $words).'%';
                $query->where(function ($any) use ($like, $words) {
                    foreach (['number', 'requester_name', 'department'] as $column) {
                        $any->orWhereRaw($column." like ? escape '!'", [$like]);
                    }
                    // The code on a printed form, to see whether it is real.
                    $any->orWhere('approval_code', strtoupper(trim($words)))
                        ->orWhereHas('items', fn ($item) => $item->whereRaw("name like ? escape '!'", [$like]));
                });
            })
            ->orderByDesc('id')->paginate(self::PER_PAGE);

        return response()->json([
            // They are on the Approvals page. Here it only says how many.
            'to_decide' => $this->requests->waitingFor($this->workspace($request), $settings, $this->membership($request))->count(),
            'requests' => collect($page->items())->map($this->presenter->row(...)),
            'total' => $page->total(),
            'per_page' => self::PER_PAGE,
        ]);
    }

    /** What the form starts with. */
    public function options(Request $request)
    {
        $settings = $this->settings($request);
        $workspace = $this->workspace($request);

        return response()->json([
            ...$this->employment($request),
            'approver' => User::query()->whereKey($this->requests->approverId($workspace, $settings, $request->user()->id))->value('name'),
            'usual_items' => $settings->usualItems(),
        ]);
    }

    public function store(Request $request)
    {
        $this->settings($request);
        $data = $request->validate([
            'department' => ['nullable', 'string', 'max:80'],
            'items' => ['required', 'array', 'min:1', 'max:'.self::ITEMS_EACH],
            'items.*.name' => ['required', 'string', 'max:120'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:99999'],
            'items.*.urgency' => ['nullable', Rule::in(SupplyRequest::URGENCIES)],
            'items.*.remarks' => ['nullable', 'string', 'max:200'],
        ], ['items.required' => 'Add at least one item.', 'items.*.name.required' => 'Say what each item is.']);
        $supply = $this->requests->submit($this->workspace($request), $request->user(), [
            'department' => $data['department'] ?? null,
            // From their record, so nobody types someone else's.
            'employee_number' => $this->employment($request)['employee_number'],
        ], array_values($data['items']));

        return $this->present($request, $supply, 201);
    }

    public function show(Request $request, string $workspace, string $supply)
    {
        return $this->present($request, $this->supply($request, $supply));
    }

    public function decide(Request $request, string $workspace, string $supply)
    {
        $row = $this->supply($request, $supply);
        $data = $request->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:500']]);
        $step = $data['approve'] ? $this->requests->approve(...) : $this->requests->reject(...);

        return $this->present($request, $step($this->workspace($request), $row, $this->membership($request), $request->user(), $data['note'] ?? null));
    }

    public function release(Request $request, string $workspace, string $supply)
    {
        $row = $this->supply($request, $supply);
        $this->requirePermission($request, Permissions::SUPPLIES_PAY);
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:'.Money::MAX],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'correct' => ['sometimes', 'boolean'],
        ]);

        return $this->present($request, $this->requests->release($this->workspace($request), $row, $this->membership($request), $request->user(), (int) $data['amount'], $data['currency'], (bool) ($data['correct'] ?? false)));
    }

    public function issue(Request $request, string $workspace, string $supply)
    {
        $row = $this->supply($request, $supply);
        $this->requirePermission($request, Permissions::SUPPLIES_ISSUE);

        return $this->present($request, $this->requests->issue($this->workspace($request), $row, $this->membership($request), $request->user()));
    }

    public function receive(Request $request, string $workspace, string $supply)
    {
        return $this->present($request, $this->requests->receive($this->workspace($request), $this->supply($request, $supply), $this->membership($request), $request->user()));
    }

    public function cancel(Request $request, string $workspace, string $supply)
    {
        return $this->present($request, $this->requests->cancel($this->workspace($request), $this->supply($request, $supply), $this->membership($request), $request->user()));
    }

    public function pdf(Request $request, string $workspace, string $supply, SupplyRequestPdf $paper)
    {
        $row = $this->supply($request, $supply);

        return response($paper->render($this->workspace($request), $row), 200, [
            'Content-Type' => 'application/pdf',
            // A number may have slashes in it.
            'Content-Disposition' => 'inline; filename="'.trim(preg_replace('/[^A-Za-z0-9.-]+/', '-', $row->number), '-').'.pdf"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** Nothing about supplies is reachable while they are off, apart from the settings. */
    private function settings(Request $request): SupplySetting
    {
        $settings = SupplySetting::for($this->workspace($request));
        abort_unless($settings->enabled, 404, 'Supplies requests are not turned on.');

        return $settings;
    }

    /** One's own, or any for those who see them all. For everyone else it is not there. */
    private function supply(Request $request, string $ref): SupplyRequest
    {
        $settings = $this->settings($request);
        $row = SupplyRequest::query()->where('workspace_id', $this->workspace($request)->id)->findOrFail(OpaqueId::decode($ref) ?? 0);
        abort_unless($row->user_id === $request->user()->id || $this->requests->seesAll($settings, $this->membership($request)), 404);

        return $row;
    }

    /** @return array{department: ?string, employee_number: ?string} */
    private function employment(Request $request): array
    {
        $record = EmployeeRecord::query()->where('workspace_id', $this->workspace($request)->id)->where('user_id', $request->user()->id)->first();

        return ['department' => $record?->department, 'employee_number' => $record?->employee_number];
    }

    private function present(Request $request, SupplyRequest $supply, int $status = 200)
    {
        return response()->json(['request' => $this->presenter->full($this->workspace($request), $this->settings($request), $this->membership($request), $supply->fresh('items'))], $status);
    }
}

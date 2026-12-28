<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\HandlesAssets;
use App\Models\Asset;
use App\Models\GatePass;
use App\Models\GatePassItem;
use App\Models\Office;
use App\Services\Assets\AssetPresenter;
use App\Services\Assets\GatePasses;
use App\Services\Assets\GatePassPdf;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Assets leaving the office and coming back. Read with `assets.view`, made and received with `assets.passes`. */
class GatePassController extends ApiController
{
    use HandlesAssets;

    private const PER_PAGE = 25;

    private const ITEMS_EACH = 50;

    public function __construct(private GatePasses $passes, private AssetPresenter $presenter) {}

    public function index(Request $request)
    {
        $this->allowed($request, Permissions::ASSETS_VIEW);
        $data = $request->validate([
            'show' => ['nullable', Rule::in(['out', 'done'])],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $today = $this->today($request);
        $all = fn () => GatePass::query()->where('workspace_id', $this->workspace($request)->id);
        $open = fn ($query) => $query->whereNull('closed_at')->whereNull('cancelled_at');
        $page = $all()->with('items.asset')
            ->when(($data['show'] ?? 'out') === 'out',
                // The most overdue first, and those without a date last.
                fn ($query) => $open($query)->orderByRaw('expected_on is null')->orderBy('expected_on')->orderBy('id'),
                fn ($query) => $query->where(fn ($done) => $done->whereNotNull('closed_at')->orWhereNotNull('cancelled_at'))->orderByDesc('id'))
            ->when($data['q'] ?? null, fn ($query, string $words) => $query->where(fn ($any) => $this->orContains($any, ['destination', 'carried_by'], $words)
                ->when(preg_match('/^(?:gp-?)?0*(\d{1,9})$/i', trim($words), $found), fn ($number) => $number->orWhere('number', (int) $found[1]))
                ->orWhereHas('items.asset', fn ($asset) => $asset->where(fn ($any) => $this->orContains($any, ['name', 'tag', 'serial'], $words)))))
            ->paginate(self::PER_PAGE);

        return response()->json([
            'passes' => collect($page->items())->map(fn (GatePass $pass) => $this->presenter->passRow($pass, $today)),
            'total' => $page->total(),
            'per_page' => self::PER_PAGE,
            'counts' => ['out' => $open($all())->count(), 'late' => $open($all())->whereDate('expected_on', '<', $today)->count()],
        ]);
    }

    public function store(Request $request)
    {
        $this->allowed($request, Permissions::ASSETS_PASSES);
        $workspace = $this->workspace($request);
        $data = $request->validate([
            'assets' => ['required', 'array', 'min:1', 'max:'.self::ITEMS_EACH],
            'assets.*' => ['required', 'string', 'distinct'],
            'reason' => ['required', Rule::in(GatePass::REASONS)],
            'to_office_id' => ['nullable', 'required_if:reason,'.GatePass::TRANSFER, ...$this->officeRule($request)],
            'destination' => ['nullable', 'required_unless:reason,'.GatePass::TRANSFER, 'string', 'max:120'],
            'contact' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
            'carried_by' => ['required', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:1000'],
            'issued_on' => ['required', ...$this->pastDay($request)],
            'comes_back' => ['nullable', 'boolean'],
            'expected_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issued_on', 'before:2100-01-01'],
        ], [
            'assets.required' => 'Choose what is leaving.',
            'to_office_id.required_if' => 'Choose the office it goes to.',
            'destination.required_unless' => 'Say where it is going.',
            'expected_on.after_or_equal' => 'It cannot be back before it left.',
        ]);
        $assets = Asset::query()->where('workspace_id', $workspace->id)->whereKey(array_map(fn (string $ref) => OpaqueId::decode($ref) ?? 0, $data['assets']))->orderBy('id')->get();
        if ($assets->count() !== count($data['assets'])) {
            throw ValidationException::withMessages(['assets' => 'One of these assets no longer exists.']);
        }
        unset($data['assets']);
        if ($data['reason'] === GatePass::TRANSFER) {
            $data['destination'] = Office::query()->findOrFail($data['to_office_id'])->name;
        } else {
            $data['to_office_id'] = null;
        }
        $data['comes_back'] = GatePass::comesBack($data['reason'], isset($data['comes_back']) ? (bool) $data['comes_back'] : null);

        return $this->present($request, $this->passes->issue($workspace, $request->user(), $data, $assets), 201);
    }

    public function show(Request $request, string $workspace, string $pass)
    {
        $this->allowed($request, Permissions::ASSETS_VIEW);

        return $this->present($request, $this->pass($request, $pass));
    }

    public function update(Request $request, string $workspace, string $pass)
    {
        $this->allowed($request, Permissions::ASSETS_PASSES);
        $row = $this->pass($request, $pass);
        $data = $request->validate([
            'contact' => ['sometimes', 'nullable', 'string', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'expected_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.$row->issued_on->toDateString(), 'before:2100-01-01'],
        ], ['expected_on.after_or_equal' => 'It cannot be back before it left.']);

        return $this->present($request, $this->passes->update($this->workspace($request), $row, $request->user(), $data));
    }

    public function note(Request $request, string $workspace, string $pass)
    {
        $this->allowed($request, Permissions::ASSETS_PASSES);
        $row = $this->pass($request, $pass);
        $this->passes->note($this->workspace($request), $row, $request->user(), $request->validate(['note' => ['required', 'string', 'max:1000']])['note']);

        return $this->present($request, $row, 201);
    }

    public function receive(Request $request, string $workspace, string $pass)
    {
        $this->allowed($request, Permissions::ASSETS_PASSES);
        $row = $this->pass($request, $pass);
        $data = $request->validate([
            'on' => ['required', ...$this->pastDay($request), 'after_or_equal:'.$row->issued_on->toDateString()],
            'items' => ['required', 'array', 'min:1', 'max:'.self::ITEMS_EACH],
            'items.*.id' => ['required', 'integer', 'distinct'],
            'items.*.outcome' => ['required', Rule::in(GatePassItem::outcomesFor($row->reason))],
            'items.*.user_id' => ['nullable', ...$this->memberRule($request)],
            'items.*.office_id' => ['nullable', ...$this->officeRule($request)],
            'items.*.cost' => $this->amountRule(),
            'items.*.currency' => $this->currencyRule('items.*.cost'),
            'items.*.note' => ['nullable', 'string', 'max:500'],
        ], ['items.required' => 'Choose what came back.', 'on.after_or_equal' => 'It cannot be back before it left.']);
        $this->requirePricesFor($request, collect($data['items'])->contains(fn (array $item) => isset($item['cost'])));
        // Back to whoever had it is part of receiving. To someone else is handing it out.
        $holders = $row->items()->pluck('user_id', 'id');
        $others = collect($data['items'])->contains(fn (array $item) => isset($item['user_id']) && (int) $item['user_id'] !== $holders->get((int) $item['id']));
        abort_if($others && ! $this->may($request, Permissions::ASSETS_ASSIGN), 403, 'You cannot give assets to people. Put it into stock, or back to whoever had it.');
        $received = collect($data['items'])->mapWithKeys(fn (array $item) => [(int) $item['id'] => [
            'outcome' => $item['outcome'],
            'to' => $this->memberOrNull($item['user_id'] ?? null),
            'office' => $this->officeOrNull($item['office_id'] ?? null),
            'cost' => $item['cost'] ?? null,
            'currency' => $item['currency'] ?? null,
            'note' => $item['note'] ?? null,
        ]]);

        return $this->present($request, $this->passes->receive($this->workspace($request), $row, $request->user(), $data['on'], $received));
    }

    public function cancel(Request $request, string $workspace, string $pass)
    {
        $this->allowed($request, Permissions::ASSETS_PASSES);

        return $this->present($request, $this->passes->cancel($this->workspace($request), $this->pass($request, $pass), $request->user()));
    }

    public function pdf(Request $request, string $workspace, string $pass, GatePassPdf $paper)
    {
        $this->allowed($request, Permissions::ASSETS_VIEW);
        $row = $this->pass($request, $pass);

        return response($paper->render($this->workspace($request), $row), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.GatePass::label($row->number).'.pdf"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function pass(Request $request, string $ref): GatePass
    {
        return GatePass::query()->where('workspace_id', $this->workspace($request)->id)->findOrFail(OpaqueId::decode($ref) ?? 0);
    }

    private function present(Request $request, GatePass $pass, int $status = 200)
    {
        return response()->json(['pass' => $this->presenter->pass($this->workspace($request), $pass->fresh(), $this->today($request), $this->may($request, Permissions::ASSETS_PRICES))], $status);
    }
}

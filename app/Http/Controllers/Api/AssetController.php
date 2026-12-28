<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\HandlesAssets;
use App\Http\Controllers\Api\Concerns\ReceivesUploads;
use App\Models\Asset;
use App\Models\AssetFile;
use App\Models\AssetSetting;
use App\Models\GatePass;
use App\Models\Office;
use App\Models\User;
use App\Services\Assets\AssetPresenter;
use App\Services\Assets\AssetService;
use App\Services\Assets\GatePasses;
use App\Services\FileStore;
use App\Support\OpaqueId;
use App\Support\Permissions;
use App\Support\UploadRules;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** What the company owns and who has it. Everyone sees their own; the `assets.*` permissions open the rest, each its own part. */
class AssetController extends ApiController
{
    use HandlesAssets;
    use ReceivesUploads;

    private const PER_PAGE = 50;

    /** Kilobytes (10 MB), like employee documents. */
    private const MAX_KILOBYTES = 10240;

    private const FILES_EACH = 20;

    public function __construct(private AssetService $assets, private AssetPresenter $presenter) {}

    public function index(Request $request)
    {
        $this->allowed($request, Permissions::ASSETS_VIEW);
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            // `here` is what a gate pass can take: in stock or in use.
            'show' => ['nullable', Rule::in([...Asset::STATUSES, 'problem', 'to_return', 'here'])],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $workspace = $this->workspace($request);
        $all = fn () => Asset::query()->where('assets.workspace_id', $workspace->id);
        $here = [Asset::STOCK, Asset::IN_USE];
        $show = $data['show'] ?? null;
        $page = $all()->with(['holder', 'office', 'passItems.pass'])
            ->when($data['q'] ?? null, fn ($query, string $words) => $query->where(fn ($any) => $this->orContains($any, ['name', 'tag', 'serial', 'category', 'supplier', 'holder_name'], $words)))
            ->when(in_array($show, Asset::STATUSES, true), fn ($query) => $query->where('status', $show))
            // What is retired is there when it is asked for.
            ->when($show === null, fn ($query) => $query->where('status', '!=', Asset::RETIRED))
            ->when($show === 'here', fn ($query) => $query->whereIn('status', $here))
            ->when($show === 'problem', fn ($query) => $query->whereNotNull('problem')->whereIn('status', $here))
            ->when($show === 'to_return', fn ($query) => $query->toReturn())
            ->orderBy('name')->orderBy('id')->paginate(self::PER_PAGE);
        $counts = $all()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $memberIds = GatePasses::memberIds($workspace);

        return response()->json([
            'assets' => collect($page->items())->map(fn (Asset $asset) => $this->presenter->row($asset, $memberIds)),
            'total' => $page->total(),
            'per_page' => self::PER_PAGE,
            'counts' => [
                ...collect(Asset::STATUSES)->mapWithKeys(fn (string $status) => [$status => (int) ($counts[$status] ?? 0)]),
                'problem' => $all()->whereNotNull('problem')->whereIn('status', $here)->count(),
                'to_return' => $all()->toReturn()->count(),
            ],
        ]);
    }

    /** What the forms offer: earlier words, the next tag, and the places things were sent to before. */
    public function options(Request $request)
    {
        $this->allowed($request, Permissions::ASSETS_VIEW);
        $workspace = $this->workspace($request);
        $used = fn (string $column) => Asset::query()->where('workspace_id', $workspace->id)->whereNotNull($column)->distinct()->orderBy($column)->limit(200)->pluck($column);
        $places = GatePass::query()->where('workspace_id', $workspace->id)->whereNull('to_office_id')->latest('id')->limit(200)->get(['destination', 'contact', 'phone']);

        return response()->json([
            'next_tag' => $this->assets->nextTag($workspace),
            'currency' => AssetSetting::for($workspace)->currency,
            'categories' => $used('category'),
            'suppliers' => $used('supplier'),
            'offices' => Office::query()->where('workspace_id', $workspace->id)->orderBy('id')->get(['id', 'name']),
            'places' => $places->unique('destination')->take(50)->values()->map(fn (GatePass $pass) => $pass->only(['destination', 'contact', 'phone'])),
        ]);
    }

    public function mine(Request $request)
    {
        $this->requireOn($request);

        return response()->json(['assets' => $this->heldBy($request, $request->user())->map($this->presenter->mine(...))]);
    }

    /** What someone has, for whoever is about to remove them, and on their page. */
    public function ofMember(Request $request, string $workspace, User $user)
    {
        abort_unless($user->id === $request->user()->id || $this->may($request, Permissions::ASSETS_VIEW) || $this->may($request, Permissions::PEOPLE_REMOVE), 403, 'You do not have permission to do that.');

        // Asked before removing anyone, also in a company that does not keep assets here.
        $on = AssetSetting::for($this->workspace($request))->enabled;

        return response()->json(['assets' => $on ? $this->heldBy($request, $user)->map($this->presenter->mine(...)) : []]);
    }

    public function store(Request $request)
    {
        $this->allowed($request, Permissions::ASSETS_MANAGE);
        $this->requirePricesFor($request, $request->hasAny(['price', 'currency']));
        abort_if($request->filled('user_id') && ! $this->may($request, Permissions::ASSETS_ASSIGN), 403, 'You cannot give assets to people.');
        $data = $request->validate([...$this->rules($request), 'user_id' => ['nullable', ...$this->memberRule($request)]]);
        $holder = $this->memberOrNull($data['user_id'] ?? null);
        unset($data['user_id']);

        return $this->show($request, '', OpaqueId::encode($this->assets->add($this->workspace($request), $request->user(), $data, $holder)->id), 201);
    }

    public function show(Request $request, string $workspace, string $asset, int $status = 200)
    {
        $this->allowed($request, Permissions::ASSETS_VIEW);

        return response()->json(['asset' => $this->presenter->asset($this->workspace($request), $this->asset($request, $asset), $this->may($request, Permissions::ASSETS_PRICES))], $status);
    }

    public function update(Request $request, string $workspace, string $asset)
    {
        $this->requirePricesFor($request, $request->hasAny(['price', 'currency']));

        return $this->change($request, Permissions::ASSETS_MANAGE, $asset, $this->rules($request, true), fn (Asset $row, array $data) => $this->assets->update($this->workspace($request), $row, $request->user(), $data));
    }

    public function destroy(Request $request, string $workspace, string $asset, FileStore $store)
    {
        $this->allowed($request, Permissions::ASSETS_MANAGE);
        $files = $this->assets->delete($this->workspace($request), $this->asset($request, $asset), $request->user());
        foreach ($files as [$disk, $path]) {
            $store->eraseOrRemember($disk, $path, $this->workspace($request)->id);
        }

        return response()->json(['ok' => true]);
    }

    public function give(Request $request, string $workspace, string $asset)
    {
        return $this->change($request, Permissions::ASSETS_ASSIGN, $asset, [
            'user_id' => ['required', ...$this->memberRule($request)],
            'on' => ['required', ...$this->pastDay($request)],
            'note' => ['nullable', 'string', 'max:500'],
        ], fn (Asset $row, array $data) => $this->assets->give($this->workspace($request), $row, $this->memberOrNull($data['user_id']), $request->user(), $data['on'], $data['note'] ?? null));
    }

    public function takeBack(Request $request, string $workspace, string $asset)
    {
        return $this->change($request, Permissions::ASSETS_ASSIGN, $asset, [
            'office_id' => ['nullable', ...$this->officeRule($request)],
            'on' => ['required', ...$this->pastDay($request)],
            'note' => ['nullable', 'string', 'max:500'],
        ], fn (Asset $row, array $data) => $this->assets->takeBack($this->workspace($request), $row, $this->officeOrNull($data['office_id'] ?? null), $request->user(), $data['on'], $data['note'] ?? null));
    }

    /** By whoever has it, with a photo when that says it better. */
    public function report(Request $request, string $workspace, string $asset, FileStore $store)
    {
        $this->requireOn($request);
        $row = $this->asset($request, $asset);
        // To anyone else it does not exist.
        abort_unless($this->may($request, Permissions::ASSETS_MANAGE) || $row->user_id === $request->user()->id, 404);
        $data = $request->validate(['problem' => ['required', 'string', 'max:500'], 'file' => ['nullable', 'file']]);
        $report = fn () => $this->assets->report($this->workspace($request), $row, $request->user(), $data['problem']);
        if ($request->hasFile('file')) {
            $this->keep($request, $row, AssetFile::PHOTO, $store, $report);
        } else {
            $report();
        }

        return response()->json(['asset' => $this->presenter->mine($row->fresh()->load('passItems.pass'))]);
    }

    public function solve(Request $request, string $workspace, string $asset)
    {
        return $this->change($request, Permissions::ASSETS_MANAGE, $asset, ['note' => ['nullable', 'string', 'max:500']],
            fn (Asset $row, array $data) => $this->assets->solve($this->workspace($request), $row, $request->user(), $data['note'] ?? null));
    }

    public function retire(Request $request, string $workspace, string $asset)
    {
        return $this->change($request, Permissions::ASSETS_MANAGE, $asset, [
            'reason' => ['required', Rule::in(Asset::RETIRED_REASONS)],
            'on' => ['required', ...$this->pastDay($request)],
            'note' => ['nullable', 'string', 'max:500'],
        ], fn (Asset $row, array $data) => $this->assets->retire($this->workspace($request), $row, $request->user(), $data['reason'], $data['on'], $data['note'] ?? null));
    }

    public function restore(Request $request, string $workspace, string $asset)
    {
        return $this->change($request, Permissions::ASSETS_MANAGE, $asset, [], fn (Asset $row) => $this->assets->restore($this->workspace($request), $row, $request->user()));
    }

    public function storeFile(Request $request, string $workspace, string $asset, FileStore $store)
    {
        $this->allowed($request, Permissions::ASSETS_MANAGE);
        $row = $this->asset($request, $asset);
        $data = $request->validate(['kind' => ['required', Rule::in([AssetFile::PHOTO, AssetFile::PAPER])]]);
        $this->requirePricesFor($request, $data['kind'] === AssetFile::PAPER);
        $this->keep($request, $row, $data['kind'], $store);

        return $this->show($request, $workspace, $asset, 201);
    }

    public function file(Request $request, string $workspace, string $asset, string $file, FileStore $store)
    {
        $this->requireOn($request);
        $row = $this->asset($request, $asset);
        $found = $this->findFile($row, $file);
        abort_unless($found->kind === AssetFile::PAPER
            ? $this->may($request, Permissions::ASSETS_PRICES)
            : $this->may($request, Permissions::ASSETS_VIEW) || $row->user_id === $request->user()->id, 404);

        return $store->response($found->disk, $found->path, $found->original_name, ['Content-Type' => $found->mime(), 'Cache-Control' => 'no-store, private']);
    }

    public function destroyFile(Request $request, string $workspace, string $asset, string $file, FileStore $store)
    {
        $this->allowed($request, Permissions::ASSETS_MANAGE);
        $found = $this->findFile($this->asset($request, $asset), $file);
        $this->requirePricesFor($request, $found->kind === AssetFile::PAPER);
        // The file first. Again only when it was moved to another bucket at the same moment.
        for ($copy = $found; $copy; $copy = $copy->fresh()) {
            abort_unless($store->erase($copy->disk, $copy->path), 503, 'That file could not be deleted. Try again in a moment.');
            AssetFile::query()->whereKey($copy->id)->where('path', $copy->path)->delete();
        }

        return $this->show($request, $workspace, $asset);
    }

    /** @param  array<string, mixed>  $rules */
    private function change(Request $request, string $permission, string $ref, array $rules, Closure $work)
    {
        $this->allowed($request, $permission);
        $asset = $this->asset($request, $ref);
        $work($asset, $rules === [] ? [] : $request->validate($rules));

        return $this->show($request, '', $ref);
    }

    private function keep(Request $request, Asset $asset, string $kind, FileStore $store, ?Closure $also = null): void
    {
        $this->requireUpload($request);
        $request->validate(['file' => ['file', 'max:'.self::MAX_KILOBYTES]], ['file.max' => 'A file can be up to 10 MB.']);
        /** @var UploadedFile $upload */
        $upload = $request->file('file');
        $extension = strtolower($upload->getClientOriginalExtension());
        $head = (string) file_get_contents($upload->getRealPath(), length: UploadRules::HEAD_BYTES);
        $allowed = isset(AssetFile::TYPES[$extension]) && ($kind === AssetFile::PAPER || $extension !== 'pdf');
        if (! $allowed || ! UploadRules::matches($extension, $head)) {
            throw ValidationException::withMessages(['file' => $kind === AssetFile::PHOTO ? 'Use a JPG, PNG or WebP photo.' : 'Use a PDF or a photo.']);
        }
        if ($asset->files()->count() >= self::FILES_EACH) {
            throw ValidationException::withMessages(['file' => 'An asset can have '.self::FILES_EACH.' files. Delete one first.']);
        }
        $file = new AssetFile([
            'workspace_id' => $asset->workspace_id, 'asset_id' => $asset->id, 'uploaded_by' => $request->user()->id, 'kind' => $kind,
            'disk' => $store->diskFor($this->workspace($request)), 'original_name' => mb_substr($upload->getClientOriginalName(), -180), 'extension' => $extension, 'size' => $upload->getSize(),
        ]);
        $file->path = FileStore::newPath($file->folder(), $extension);
        $store->keep($file->disk, $file->path, $upload, $file->mime(), function () use ($file, $also) {
            if ($also) {
                $also();
            }
            $file->save();
        });
    }

    private function findFile(Asset $asset, string $ref): AssetFile
    {
        return $asset->files()->findOrFail(OpaqueId::decode($ref) ?? 0);
    }

    private function heldBy(Request $request, User $user)
    {
        return Asset::query()->with('passItems.pass')->where('workspace_id', $this->workspace($request)->id)->where('user_id', $user->id)
            ->where('status', '!=', Asset::RETIRED)->orderBy('name')->get();
    }

    /** @return array<string, mixed> */
    private function rules(Request $request, bool $change = false): array
    {
        $text = fn (int $max) => ['sometimes', 'nullable', 'string', 'max:'.$max];
        $day = ['sometimes', 'nullable', 'date_format:Y-m-d', 'after:1950-01-01', 'before:2100-01-01'];

        return [
            'name' => [...($change ? ['sometimes'] : []), 'required', 'string', 'max:120'],
            'tag' => ['sometimes', $change ? 'required' : 'nullable', 'string', 'max:40'],
            'category' => $text(60),
            'serial' => $text(120),
            'supplier' => $text(120),
            'price' => ['sometimes', ...$this->amountRule()],
            'currency' => $this->currencyRule('price'),
            'bought_on' => $day,
            'warranty_until' => $day,
            'note' => $text(1000),
            'office_id' => ['sometimes', 'nullable', ...$this->officeRule($request)],
        ];
    }
}

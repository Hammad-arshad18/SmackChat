<?php

namespace App\Services\Assets;

use App\Models\Asset;
use App\Models\AssetEvent;
use App\Models\AssetFile;
use App\Models\GatePass;
use App\Models\GatePassItem;
use App\Models\User;
use App\Models\Workspace;
use App\Support\OpaqueId;
use Illuminate\Support\Collection;

/** The JSON of assets and gate passes. `mine` is for the person who has one: no price, no supplier, and not where it is. Without `$prices` an amount is null and an invoice is not listed. */
class AssetPresenter
{
    /** @return array<string, mixed> a line of the register */
    public function row(Asset $asset, Collection $memberIds): array
    {
        return [
            'ref' => OpaqueId::encode($asset->id),
            'tag' => $asset->tag,
            'name' => $asset->name,
            'category' => $asset->category,
            'serial' => $asset->serial,
            'status' => $asset->status,
            'problem' => $asset->problem,
            'office' => $asset->office?->name,
            'holder' => $this->person($asset->holder, $asset->holder_name, $memberIds),
            'held_since' => $asset->held_since?->toDateString(),
            'retired_reason' => $asset->retired_reason,
            'out' => $this->out($asset),
        ];
    }

    /** @return array<string, mixed> for the person who has it */
    public function mine(Asset $asset): array
    {
        $out = $this->out($asset);

        return [
            'ref' => OpaqueId::encode($asset->id),
            'tag' => $asset->tag,
            'name' => $asset->name,
            'category' => $asset->category,
            'serial' => $asset->serial,
            'status' => $asset->status,
            'problem' => $asset->problem,
            'held_since' => $asset->held_since?->toDateString(),
            'out' => $out ? array_intersect_key($out, array_flip(['reason', 'expected_on'])) : null,
        ];
    }

    /** @return array<string, mixed> */
    public function asset(Workspace $workspace, Asset $asset, bool $prices): array
    {
        $memberIds = GatePasses::memberIds($workspace);
        $items = $asset->passItems()->with('pass')->get();
        $events = AssetEvent::query()->with('pass:id,number')
            ->where('asset_id', $asset->id)
            ->orWhere(fn ($notes) => $notes->where('type', AssetEvent::NOTE)->whereIn('gate_pass_id', $items->pluck('gate_pass_id')))
            ->orderByDesc('happened_on')->orderByDesc('id')->get();

        return [
            ...$this->row($asset, $memberIds),
            'office_id' => $asset->office_id,
            'supplier' => $asset->supplier,
            'price' => $prices ? $asset->price : null,
            'currency' => $prices ? $asset->currency : null,
            'bought_on' => $asset->bought_on?->toDateString(),
            'warranty_until' => $asset->warranty_until?->toDateString(),
            'note' => $asset->note,
            'retired_on' => $asset->retired_on?->toDateString(),
            // What was spent on it since, one sum for each currency.
            'spent' => ! $prices ? [] : $items->whereNotNull('cost')->groupBy('currency')->map(fn (Collection $rows, string $currency) => ['currency' => $currency, 'amount' => $rows->sum('cost')])->values(),
            'files' => $asset->files()->when(! $prices, fn ($files) => $files->where('kind', AssetFile::PHOTO))->orderBy('id')->get()->map(fn (AssetFile $file) => $file->present()),
            'events' => $events->map($this->event(...)),
            'passes' => $items->sortByDesc('gate_pass_id')->map(fn (GatePassItem $item) => $this->passOf($item, $prices))->values(),
            'can_delete' => $items->isEmpty() && ! $events->contains('type', AssetEvent::GIVEN),
        ];
    }

    /** @return array<string, mixed> a gate pass as one of its assets saw it: the others on it can still be out */
    private function passOf(GatePassItem $item, bool $prices): array
    {
        $pass = $item->pass;

        return [
            'ref' => OpaqueId::encode($pass->id),
            'number' => GatePass::label($pass->number),
            'reason' => $pass->reason,
            'destination' => $pass->destination,
            'carried_by' => $pass->carried_by,
            'issued_by' => $pass->issuer_name,
            'issued_on' => $pass->issued_on->toDateString(),
            'expected_on' => $pass->expected_on?->toDateString(),
            'comes_back' => $pass->comes_back,
            'status' => $pass->status(),
            'note' => $pass->note,
            'outcome' => $item->outcome,
            'settled_on' => $item->settled_on?->toDateString(),
            'cost' => $prices ? $item->cost : null,
            'currency' => $prices ? $item->currency : null,
            'outcome_note' => $item->note,
        ];
    }

    /** @return array<string, mixed> a line of the list of gate passes */
    public function passRow(GatePass $pass, string $today): array
    {
        return [
            'ref' => OpaqueId::encode($pass->id),
            'number' => GatePass::label($pass->number),
            'reason' => $pass->reason,
            'destination' => $pass->destination,
            'carried_by' => $pass->carried_by,
            'issued_on' => $pass->issued_on->toDateString(),
            'expected_on' => $pass->expected_on?->toDateString(),
            'comes_back' => $pass->comes_back,
            'status' => $pass->status(),
            'late' => $pass->isLate($today),
            'assets' => $pass->items->map(fn (GatePassItem $item) => ['name' => $item->asset->name, 'tag' => $item->asset->tag, 'open' => $pass->isOpen() && $item->outcome === null])->values(),
        ];
    }

    /** @return array<string, mixed> */
    public function pass(Workspace $workspace, GatePass $pass, string $today, bool $prices): array
    {
        $pass->load(['items.asset.office', 'items.asset.holder']);
        $memberIds = GatePasses::memberIds($workspace);

        return [
            ...$this->passRow($pass, $today),
            'to_office_id' => $pass->to_office_id,
            'contact' => $pass->contact,
            'phone' => $pass->phone,
            'note' => $pass->note,
            'issued_by' => $pass->issuer_name,
            'outcomes' => GatePassItem::outcomesFor($pass->reason),
            'can_cancel' => $pass->cancelled_at === null && $pass->items->every(fn (GatePassItem $item) => $item->outcome === null
                && $item->asset->status === ($pass->comes_back ? Asset::OUT : Asset::RETIRED)),
            'items' => $pass->items->map(fn (GatePassItem $item) => [
                'id' => $item->id,
                'asset' => $this->assetOf($item, $memberIds),
                'outcome' => $item->outcome,
                'settled_on' => $item->settled_on?->toDateString(),
                'cost' => $prices ? $item->cost : null,
                'currency' => $prices ? $item->currency : null,
                'note' => $item->note,
            ])->values(),
            'notes' => $pass->events()->where('type', AssetEvent::NOTE)->orderByDesc('id')->get()->map($this->event(...)),
        ];
    }

    /** @return array<string, mixed> */
    private function assetOf(GatePassItem $item, Collection $memberIds): array
    {
        $asset = $item->asset;

        return [
            'ref' => OpaqueId::encode($asset->id), 'tag' => $asset->tag, 'name' => $asset->name, 'serial' => $asset->serial, 'problem' => $asset->problem,
            'office_id' => $asset->office_id,
            'warranty_until' => $asset->warranty_until?->toDateString(),
            // Who had it when it left. The account may be gone since.
            'holder' => $this->person($item->user_id ? User::query()->find($item->user_id) : null, $item->holder_name, $memberIds),
        ];
    }

    /** @return array<string, mixed> */
    private function event(AssetEvent $event): array
    {
        return [
            'id' => $event->id,
            'type' => $event->type,
            'on' => $event->happened_on->toDateString(),
            'person' => $event->person_name,
            'place' => $event->place,
            'detail' => $event->detail,
            'note' => $event->note,
            'by' => $event->author_name,
            'at' => $event->created_at?->toIso8601String(),
            'pass' => $event->pass ? ['ref' => OpaqueId::encode($event->pass->id), 'number' => GatePass::label($event->pass->number)] : null,
        ];
    }

    /** @return array<string, mixed>|null */
    private function person(?User $user, ?string $name, Collection $memberIds): ?array
    {
        if ($name === null) {
            return null;
        }

        return [
            'id' => $user?->id,
            'name' => $user?->name ?? $name,
            'avatar_url' => $user?->avatarUrl(),
            'avatar_color' => $user?->avatar_color,
            // Someone who left still has to bring it back.
            'here' => $user !== null && $memberIds->contains($user->id),
        ];
    }

    /** @return array<string, mixed>|null the gate pass it is out on */
    private function out(Asset $asset): ?array
    {
        $pass = $asset->status === Asset::OUT ? $asset->passItems->last(fn (GatePassItem $item) => $item->outcome === null && $item->pass->isOpen())?->pass : null;

        return $pass ? [
            'ref' => OpaqueId::encode($pass->id),
            'number' => GatePass::label($pass->number),
            'reason' => $pass->reason,
            'destination' => $pass->destination,
            'expected_on' => $pass->expected_on?->toDateString(),
        ] : null;
    }
}

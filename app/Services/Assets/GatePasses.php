<?php

namespace App\Services\Assets;

use App\Models\Asset;
use App\Models\AssetEvent;
use App\Models\GatePass;
use App\Models\GatePassItem;
use App\Models\Office;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AuditLogger;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Illuminate\Support\Collection;

/** Assets leaving the office, following up on them, and receiving them back. */
class GatePasses
{
    /** Nobody is woken up for a late laptop. */
    private const REMIND_FROM_HOUR = 8;

    public function __construct(private AssetService $assets, private AssetNotices $notices, private AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  Collection<int, Asset>  $assets
     */
    public function issue(Workspace $workspace, User $by, array $data, Collection $assets): GatePass
    {
        $pass = $this->assets->locked($workspace, function () use ($workspace, $by, $data, $assets) {
            $on = $data['issued_on'];
            $pass = GatePass::query()->create([
                ...$data,
                'workspace_id' => $workspace->id,
                'number' => (int) GatePass::query()->where('workspace_id', $workspace->id)->max('number') + 1,
                'issued_by' => $by->id,
                'issuer_name' => $by->name,
                'expected_on' => $data['comes_back'] ? $data['expected_on'] ?? null : null,
                'closed_at' => $data['comes_back'] ? null : now(),
            ]);
            foreach ($assets as $asset) {
                $asset = $this->assets->here($asset);
                $pass->items()->create(['asset_id' => $asset->id, 'user_id' => $asset->user_id, 'holder_name' => $asset->holder_name]);
                $this->assets->record($asset, AssetEvent::WENT_OUT, $by, $on, ['place' => $pass->destination, 'detail' => $pass->reason, 'note' => $pass->note], $pass);
                if ($pass->comes_back) {
                    // Whoever has it keeps it: it goes back to them.
                    $asset->update(['status' => Asset::OUT]);
                } else {
                    $this->assets->end($asset, $by, $pass->reason, $on, null, $pass);
                }
            }

            return $pass;
        });
        $this->audit->record('gate_pass.issued', $workspace, $by, ['pass' => GatePass::label($pass->number), 'reason' => $pass->reason, 'assets' => $assets->pluck('tag')->all()], $pass);
        $this->notices->changed($workspace);

        return $pass;
    }

    /** Where it is and when it should be back. What left, and why, stays as it was printed. */
    public function update(Workspace $workspace, GatePass $pass, User $by, array $data): GatePass
    {
        $pass = $this->assets->locked($workspace, function () use ($pass, $data) {
            $pass = $this->open($pass);
            $pass->fill($data);
            if ($pass->isDirty('expected_on')) {
                $pass->reminded_at = null;
            }
            $pass->save();

            return $pass;
        });
        if ($pass->wasChanged()) {
            $this->audit->record('gate_pass.updated', $workspace, $by, ['pass' => GatePass::label($pass->number), 'fields' => array_values(array_diff(array_keys($pass->getChanges()), ['updated_at', 'reminded_at']))], $pass);
            $this->notices->changed($workspace);
        }

        return $pass;
    }

    /** What the repair shop said, and the like. */
    public function note(Workspace $workspace, GatePass $pass, User $by, string $note): void
    {
        AssetEvent::query()->create([
            'workspace_id' => $workspace->id, 'gate_pass_id' => $pass->id, 'type' => AssetEvent::NOTE, 'happened_on' => $this->assets->today($workspace),
            'note' => $note, 'created_by' => $by->id, 'author_name' => $by->name,
        ]);
        $this->notices->changed($workspace);
    }

    /**
     * Some or all of what is out. The pass closes with the last one.
     *
     * @param  Collection<int, array{outcome: string, to: ?User, office: ?Office, cost: ?int, currency: ?string, note: ?string}>  $received  by the id of the pass item
     */
    public function receive(Workspace $workspace, GatePass $pass, User $by, string $on, Collection $received): GatePass
    {
        $given = collect();
        $pass = $this->assets->locked($workspace, function () use ($pass, $by, $on, $received, $given) {
            $pass = $this->open($pass);
            $items = $pass->items()->with('asset')->whereNull('outcome')->get()->keyBy('id');
            foreach ($received as $id => $row) {
                $item = $items->pull($id) ?? abort(409, 'Something on this gate pass was received already. Look at it again.');
                $item->update(['outcome' => $row['outcome'], 'settled_on' => $on, 'cost' => $row['cost'], 'currency' => $row['cost'] === null ? null : $row['currency'], 'note' => $row['note']]);
                if (in_array($row['outcome'], GatePassItem::GONE, true)) {
                    $this->assets->end($item->asset, $by, $row['outcome'], $on, $row['note'], $pass);

                    continue;
                }
                if ($this->arrive($pass, $item, $by, $on, $row)) {
                    $given->push([$item->asset, $row['to']]);
                }
            }
            if ($items->isEmpty()) {
                $pass->update(['closed_at' => now()]);
            }

            return $pass;
        });
        $this->audit->record('gate_pass.received', $workspace, $by, ['pass' => GatePass::label($pass->number), 'items' => $received->count(), 'closed' => ! $pass->isOpen()], $pass);
        $this->notices->changed($workspace);
        foreach ($given as [$asset, $person]) {
            $this->notices->tell($workspace, [$person->id], 'given', '?tab=mine', 'given-'.$asset->id, $by->name, $by);
        }

        return $pass;
    }

    /** Made by mistake: nothing left after all. */
    public function cancel(Workspace $workspace, GatePass $pass, User $by): GatePass
    {
        $pass = $this->assets->locked($workspace, function () use ($workspace, $pass, $by) {
            $pass = $pass->fresh() ?? abort(404);
            abort_if($pass->cancelled_at !== null, 409, 'This gate pass was cancelled already.');
            $items = $pass->items()->with('asset')->get();
            abort_if($items->contains(fn (GatePassItem $item) => $item->outcome !== null), 409, 'Something on this gate pass came back already, so it cannot be cancelled.');
            foreach ($items as $item) {
                $asset = $item->asset;
                abort_unless($asset->status === ($pass->comes_back ? Asset::OUT : Asset::RETIRED), 409, $asset->name.' was changed since, so this gate pass cannot be cancelled.');
                $asset->update([
                    'status' => $item->holder_name === null ? Asset::STOCK : Asset::IN_USE,
                    'user_id' => $item->user_id, 'holder_name' => $item->holder_name, 'retired_reason' => null, 'retired_on' => null,
                ]);
                $this->assets->record($asset, AssetEvent::PASS_CANCELLED, $by, $this->assets->today($workspace), [], $pass);
            }
            $pass->update(['cancelled_at' => now(), 'closed_at' => null]);

            return $pass;
        });
        $this->audit->record('gate_pass.cancelled', $workspace, $by, ['pass' => GatePass::label($pass->number)], $pass);
        $this->notices->changed($workspace);

        return $pass;
    }

    /** Once for each date that was promised, on the day after it. */
    public function remind(GatePass $pass): void
    {
        $workspace = $pass->workspace;
        $now = now()->timezone($workspace->timezone);
        if ($now->hour < self::REMIND_FROM_HOUR || ! $pass->isLate($now->toDateString())) {
            return;
        }
        $pass->update(['reminded_at' => now()]);
        $this->notices->changed($workspace);
        $this->notices->tell($workspace, $this->notices->holders($workspace, Permissions::ASSETS_PASSES), 'late', '/passes/'.OpaqueId::encode($pass->id), 'pass-'.$pass->id, GatePass::label($pass->number));
    }

    /**
     * Back in the office: to a person, or into stock.
     *
     * @param  array<string, mixed>  $row
     * @return bool whether someone got it who did not have it before
     */
    private function arrive(GatePass $pass, GatePassItem $item, User $by, string $on, array $row): bool
    {
        $asset = $item->asset;
        $office = $row['office'] ?? ($pass->reason === GatePass::TRANSFER ? Office::query()->find($pass->to_office_id) : null);
        $this->assets->record($asset, AssetEvent::CAME_BACK, $by, $on, ['place' => $office?->name ?? $asset->office()->value('name'), 'detail' => $row['outcome'], 'note' => $row['note']], $pass);
        $asset->update([
            'status' => $asset->isHeld() ? Asset::IN_USE : Asset::STOCK,
            ...($office ? ['office_id' => $office->id] : []),
            ...match ($row['outcome']) {
                GatePassItem::FIXED => ['problem' => null],
                GatePassItem::NOT_FIXED => ['problem' => $asset->problem ?? $row['note'] ?? 'Came back from repair and is not fixed.'],
                default => [],
            },
        ]);
        if (! $row['to']) {
            $this->assets->release($asset, $office, $by, $on, null, $pass);

            return false;
        }
        if ($asset->user_id === $row['to']->id) {
            return false;
        }
        $this->assets->hand($asset, $row['to'], $by, $on, null, $pass);

        return true;
    }

    private function open(GatePass $pass): GatePass
    {
        $pass = $pass->fresh() ?? abort(404);
        abort_unless($pass->isOpen(), 409, 'This gate pass is closed.');

        return $pass;
    }

    /** @return Collection<int, int> the people in the company now */
    public static function memberIds(Workspace $workspace): Collection
    {
        return WorkspaceMember::query()->where('workspace_id', $workspace->id)->pluck('user_id');
    }
}

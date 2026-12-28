<?php

namespace App\Services\Assets;

use App\Models\Asset;
use App\Models\AssetEvent;
use App\Models\AssetSetting;
use App\Models\GatePass;
use App\Models\Office;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AuditLogger;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Adding an asset, who has it, what is wrong with it, and the end of it. Leaving the office is GatePasses. */
class AssetService
{
    private const TAG = 'A-';

    public function __construct(private AssetNotices $notices, private AuditLogger $audit) {}

    /**
     * One change to a company's assets at a time: two people must not hand out the same laptop,
     * or make two gate passes with one number.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function locked(Workspace $workspace, Closure $work): mixed
    {
        return DB::transaction(function () use ($workspace, $work) {
            Workspace::query()->whereKey($workspace->id)->lockForUpdate()->value('id');

            return $work();
        });
    }

    /** The next free number, A-0001 and up. Tags people typed themselves are left out of the count. */
    public function nextTag(Workspace $workspace): string
    {
        $last = Asset::query()->where('workspace_id', $workspace->id)->where('tag', 'like', self::TAG.'%')->pluck('tag')
            ->map(fn (string $tag) => preg_match('/^'.self::TAG.'(\d{1,9})$/', $tag, $found) ? (int) $found[1] : 0)->max() ?? 0;

        return self::TAG.str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
    }

    /** @param  array<string, mixed>  $data */
    public function add(Workspace $workspace, User $by, array $data, ?User $holder): Asset
    {
        $asset = $this->locked($workspace, function () use ($workspace, $by, $data, $holder) {
            $tag = $data['tag'] ?? null ?: $this->nextTag($workspace);
            $this->assertFree($workspace, $tag);
            $asset = Asset::query()->create([...$data, 'tag' => $tag, 'workspace_id' => $workspace->id, 'created_by' => $by->id]);
            $this->record($asset, AssetEvent::ADDED, $by, $this->today($workspace), ['place' => $asset->office?->name]);
            if ($holder) {
                $this->hand($asset, $holder, $by, $this->today($workspace), null);
            }

            return $asset;
        });
        $this->audit->record('asset.added', $workspace, $by, ['tag' => $asset->tag], $asset);
        $this->changed($workspace, $asset, $holder, $by);

        return $asset;
    }

    /** @param  array<string, mixed>  $data */
    public function update(Workspace $workspace, Asset $asset, User $by, array $data): Asset
    {
        [$asset, $fields] = $this->locked($workspace, function () use ($workspace, $asset, $by, $data) {
            $asset = $asset->fresh() ?? abort(404);
            if (isset($data['tag']) && $data['tag'] !== $asset->tag) {
                $this->assertFree($workspace, $data['tag'], $asset->id);
            }
            $asset->fill($data);
            $fields = array_keys($asset->getDirty());
            $asset->save();
            if (in_array('office_id', $fields, true)) {
                $this->record($asset, AssetEvent::MOVED, $by, $this->today($workspace), ['place' => $asset->office()->value('name')]);
            }

            return [$asset, $fields];
        });
        if ($fields !== []) {
            $this->audit->record('asset.updated', $workspace, $by, ['tag' => $asset->tag, 'fields' => $fields], $asset);
            $this->notices->changed($workspace);
        }

        return $asset;
    }

    /** To someone, also straight from the person who had it. */
    public function give(Workspace $workspace, Asset $asset, User $to, User $by, string $on, ?string $note): Asset
    {
        $asset = $this->locked($workspace, function () use ($asset, $to, $by, $on, $note) {
            $asset = $this->here($asset);
            abort_if($asset->user_id === $to->id, 422, $to->name.' already has it.');
            $this->hand($asset, $to, $by, $on, $note);

            return $asset;
        });
        $this->audit->record('asset.given', $workspace, $by, ['tag' => $asset->tag, 'member_id' => $to->id], $asset);
        $this->changed($workspace, $asset, $to, $by);

        return $asset;
    }

    public function takeBack(Workspace $workspace, Asset $asset, ?Office $office, User $by, string $on, ?string $note): Asset
    {
        $asset = $this->locked($workspace, function () use ($asset, $office, $by, $on, $note) {
            $asset = $this->here($asset);
            abort_unless($asset->status === Asset::IN_USE, 409, 'Nobody has it at the moment.');
            $this->release($asset, $office, $by, $on, $note);

            return $asset;
        });
        $this->audit->record('asset.returned', $workspace, $by, ['tag' => $asset->tag], $asset);
        $this->notices->changed($workspace);

        return $asset;
    }

    /** Said by whoever has it, or by someone who manages assets. */
    public function report(Workspace $workspace, Asset $asset, User $by, string $problem): Asset
    {
        $asset = $this->locked($workspace, function () use ($workspace, $asset, $by, $problem) {
            $asset = $this->here($asset);
            $asset->update(['problem' => $problem]);
            $this->record($asset, AssetEvent::PROBLEM, $by, $this->today($workspace), ['note' => $problem]);

            return $asset;
        });
        $this->notices->changed($workspace);
        $this->notices->tell($workspace, $this->notices->holders($workspace, Permissions::ASSETS_MANAGE), 'problem', '/'.OpaqueId::encode($asset->id), 'problem-'.$asset->id, $by->name, $by);

        return $asset;
    }

    /** Settled without the asset leaving the office. */
    public function solve(Workspace $workspace, Asset $asset, User $by, ?string $note): Asset
    {
        $asset = $this->locked($workspace, function () use ($workspace, $asset, $by, $note) {
            $asset = $this->here($asset);
            abort_if($asset->problem === null, 409, 'No problem is reported.');
            $asset->update(['problem' => null]);
            $this->record($asset, AssetEvent::SOLVED, $by, $this->today($workspace), ['note' => $note]);

            return $asset;
        });
        $this->notices->changed($workspace);

        return $asset;
    }

    public function retire(Workspace $workspace, Asset $asset, User $by, string $reason, string $on, ?string $note): Asset
    {
        $asset = $this->locked($workspace, function () use ($asset, $by, $reason, $on, $note) {
            $asset = $this->here($asset);
            $this->end($asset, $by, $reason, $on, $note);

            return $asset;
        });
        $this->audit->record('asset.retired', $workspace, $by, ['tag' => $asset->tag, 'reason' => $reason], $asset);
        $this->notices->changed($workspace);

        return $asset;
    }

    /** Found again, or retired by mistake. */
    public function restore(Workspace $workspace, Asset $asset, User $by): Asset
    {
        $asset = $this->locked($workspace, function () use ($workspace, $asset, $by) {
            $asset = $asset->fresh() ?? abort(404);
            abort_unless($asset->status === Asset::RETIRED, 409, 'It is not retired.');
            $asset->update(['status' => Asset::STOCK, 'retired_reason' => null, 'retired_on' => null]);
            $this->record($asset, AssetEvent::RESTORED, $by, $this->today($workspace), ['place' => $asset->office?->name]);

            return $asset;
        });
        $this->audit->record('asset.restored', $workspace, $by, ['tag' => $asset->tag], $asset);
        $this->notices->changed($workspace);

        return $asset;
    }

    /**
     * Added by mistake. Once it was on a gate pass or with someone it has a history, and is retired instead.
     *
     * @return list<array{string, string}> its files, for the caller to delete
     */
    public function delete(Workspace $workspace, Asset $asset, User $by): array
    {
        $files = $this->locked($workspace, function () use ($asset) {
            $asset = $asset->fresh() ?? abort(404);
            $used = $asset->passItems()->exists() || AssetEvent::query()->where('asset_id', $asset->id)->where('type', AssetEvent::GIVEN)->exists();
            abort_if($used, 422, 'This asset has a history. Retire it instead, and the history is kept.');
            $files = $asset->files()->get(['disk', 'path'])->map(fn ($file) => [$file->disk, $file->path])->all();
            $asset->delete();

            return $files;
        });
        $this->audit->record('asset.deleted', $workspace, $by, ['tag' => $asset->tag], $asset);
        $this->notices->changed($workspace);

        return $files;
    }

    /**
     * What the menu shows: how many this person has, and how many wait for something they may do.
     *
     * @return array{enabled: bool, mine: int, waiting: int}
     */
    public function status(Workspace $workspace, WorkspaceMember $member): array
    {
        if (! AssetSetting::for($workspace)->enabled) {
            return ['enabled' => false, 'mine' => 0, 'waiting' => 0];
        }
        $assets = fn () => Asset::query()->where('workspace_id', $workspace->id);
        $waiting = 0;
        if ($member->allows(Permissions::ASSETS_MANAGE)) {
            $waiting += $assets()->whereNotNull('problem')->whereIn('status', [Asset::STOCK, Asset::IN_USE])->count();
        }
        if ($member->allows(Permissions::ASSETS_ASSIGN)) {
            $waiting += $assets()->toReturn()->where('status', Asset::IN_USE)->count();
        }
        if ($member->allows(Permissions::ASSETS_PASSES)) {
            $waiting += GatePass::query()->where('workspace_id', $workspace->id)->whereNull('closed_at')->whereNull('cancelled_at')->whereDate('expected_on', '<', $this->today($workspace))->count();
        }

        return ['enabled' => true, 'mine' => $assets()->where('user_id', $member->user_id)->where('status', '!=', Asset::RETIRED)->count(), 'waiting' => $waiting];
    }

    // ---- steps, inside the lock. GatePasses uses them too. -----------------------------------------

    /** Someone gets it. */
    public function hand(Asset $asset, User $to, User $by, string $on, ?string $note, ?GatePass $pass = null): void
    {
        $asset->update(['status' => Asset::IN_USE, 'user_id' => $to->id, 'holder_name' => $to->name, 'held_since' => $on]);
        $this->record($asset, AssetEvent::GIVEN, $by, $on, ['user_id' => $to->id, 'person_name' => $to->name, 'note' => $note], $pass);
    }

    /** Whoever had it has it no longer, and it is in stock. */
    public function release(Asset $asset, ?Office $office, User $by, string $on, ?string $note, ?GatePass $pass = null): void
    {
        [$user, $name] = [$asset->user_id, $asset->holder_name];
        $asset->update(['status' => Asset::STOCK, 'user_id' => null, 'holder_name' => null, 'held_since' => null, ...($office ? ['office_id' => $office->id] : [])]);
        if ($name !== null) {
            $this->record($asset, AssetEvent::RETURNED, $by, $on, ['user_id' => $user, 'person_name' => $name, 'place' => $asset->office()->value('name'), 'note' => $note], $pass);
        }
    }

    public function end(Asset $asset, User $by, string $reason, string $on, ?string $note, ?GatePass $pass = null): void
    {
        [$user, $name] = [$asset->user_id, $asset->holder_name];
        $asset->update([
            'status' => Asset::RETIRED, 'retired_reason' => $reason, 'retired_on' => $on,
            'user_id' => null, 'holder_name' => null, 'held_since' => null,
        ]);
        $this->record($asset, AssetEvent::RETIRED, $by, $on, ['user_id' => $user, 'person_name' => $name, 'detail' => $reason, 'note' => $note], $pass);
    }

    /** @param  array<string, mixed>  $more */
    public function record(Asset $asset, string $type, User $by, string $on, array $more = [], ?GatePass $pass = null): void
    {
        AssetEvent::query()->create([
            ...$more, 'workspace_id' => $asset->workspace_id, 'asset_id' => $asset->id, 'gate_pass_id' => $pass?->id,
            'type' => $type, 'happened_on' => $on, 'created_by' => $by->id, 'author_name' => $by->name,
        ]);
    }

    /** As it is now, and neither outside nor gone. */
    public function here(Asset $asset): Asset
    {
        $asset = $asset->fresh() ?? abort(404);
        abort_if($asset->status === Asset::OUT, 409, $asset->name.' ('.$asset->tag.') is out on a gate pass. Receive it back first.');
        abort_if($asset->status === Asset::RETIRED, 409, $asset->name.' ('.$asset->tag.') is retired.');

        return $asset;
    }

    public function today(Workspace $workspace): string
    {
        return now()->timezone($workspace->timezone)->toDateString();
    }

    private function assertFree(Workspace $workspace, string $tag, ?int $except = null): void
    {
        if (Asset::query()->where('workspace_id', $workspace->id)->where('tag', $tag)->when($except, fn ($query) => $query->whereKeyNot($except))->exists()) {
            throw ValidationException::withMessages(['tag' => 'Another asset has the tag '.$tag.'.']);
        }
    }

    private function changed(Workspace $workspace, Asset $asset, ?User $holder, User $by): void
    {
        $this->notices->changed($workspace);
        if ($holder) {
            $this->notices->tell($workspace, [$holder->id], 'given', '?tab=mine', 'given-'.$asset->id, $by->name, $by);
        }
    }
}

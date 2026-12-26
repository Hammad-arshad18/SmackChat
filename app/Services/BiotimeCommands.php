<?php

namespace App\Services;

use App\Models\AttendanceConnector;
use App\Models\AttendanceIdentity;
use App\Models\AttendanceTerminal;
use App\Models\BiotimeCommand;
use App\Models\BiotimeServer;
use App\Models\Office;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Blocks, brings back, adds and moves people on the attendance machines.
 *
 * Nothing here reaches an office. A change waits until the office's connector collects it, makes it
 * in BioTime and says how it went. Being on a machine means being in its BioTime area, so blocking
 * someone is moving them to an area that has no machine, and bringing them back is moving them to
 * the areas they had.
 */
class BiotimeCommands
{
    /** A connector that collected a change and went quiet for this long has lost it. */
    private const LEASE_MINUTES = 5;

    private const AT_ONCE = 10;

    /** Machines hear of a block a little after BioTime does, and their clocks are not exact. */
    private const USE_SLACK_MINUTES = 10;

    public function __construct(
        private MachineAttendance $machine,
        private AuditLogger $audit,
        private AblyPublisher $ably,
    ) {}

    // ---- asking for a change ------------------------------------------------------------------

    /**
     * Someone left. Their BioTime employees stop being theirs, and are blocked where that is allowed.
     * Call it inside the transaction that removes them.
     *
     * @return string blocked: asked for. by_hand: BioTime does not take changes from here. none: not on a machine.
     */
    public function personLeft(Workspace $workspace, User $user, ?User $by, bool $block = true): string
    {
        $creating = BiotimeCommand::query()->open()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->where('type', BiotimeCommand::CREATE);
        (clone $creating)->where('status', BiotimeCommand::WAITING)->update(['status' => BiotimeCommand::CANCELLED, 'finished_at' => now()]);
        // One the connector has already collected is blocked as soon as it is made: see finish().
        $outcome = $creating->exists() ? 'blocked' : 'none';

        $identities = AttendanceIdentity::query()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->lockForUpdate()->get();
        foreach ($identities as $identity) {
            $identity->update(['user_id' => null, 'former_user_id' => $user->id]);
            if ($this->takenOff($identity)) {
                $outcome = $outcome === 'none' ? 'blocked' : $outcome;

                continue;
            }
            $this->cancelWaiting($identity);
            // Blocked already, unless the office is bringing them back at this moment.
            $busy = BiotimeCommand::query()->open()->where('attendance_identity_id', $identity->id)->exists();
            if (! $block) {
                continue;
            }
            if ($identity->blocked_at !== null && ! $busy) {
                $outcome = $outcome === 'none' ? 'blocked' : $outcome;

                continue;
            }
            if ($this->takesChanges($identity->biotime_server_id)) {
                $this->block($identity, $user, $by);
                $outcome = $outcome === 'by_hand' ? $outcome : 'blocked';
            } else {
                $outcome = 'by_hand';
            }
        }

        return $outcome;
    }

    /** Someone is back. They get their BioTime employees again, and the machines they could use. */
    public function personJoined(Workspace $workspace, User $user): void
    {
        $identities = AttendanceIdentity::query()
            ->where('workspace_id', $workspace->id)->where('former_user_id', $user->id)->whereNull('user_id')->lockForUpdate()->get();

        foreach ($identities as $identity) {
            $identity->update(['user_id' => $user->id, 'former_user_id' => null]);
            $this->machine->enqueueIdentity($identity, $user->id);
            // They were off the machine before they left, so coming back does not put them on it.
            if ($this->takenOff($identity)) {
                continue;
            }
            // Not collected yet: there is nothing to undo.
            $this->cancelWaiting($identity);
            if (($this->blocking($identity) || $identity->blocked_at !== null) && $this->takesChanges($identity->biotime_server_id)) {
                $this->restore($identity, $user, null);
            }
        }
    }

    /**
     * Takes one BioTime employee off the machines, whether or not they are anyone here. A person
     * they are matched to stays in the workspace.
     */
    public function takeOff(AttendanceIdentity $identity, User $by): void
    {
        DB::transaction(function () use ($identity, $by) {
            $identity = AttendanceIdentity::query()->lockForUpdate()->findOrFail($identity->id);
            $last = $this->lastBlockOrRestore($identity);
            $open = $last !== null && in_array($last->status, BiotimeCommand::OPEN, true);
            abort_if($open ? $last->type === BiotimeCommand::BLOCK : $identity->blocked_at !== null, 422, $identity->name.' is already off the machine, or being removed.');
            abort_unless($this->takesChanges($identity->biotime_server_id), 422, 'The connector does not let SmackChat change BioTime.');

            $this->cancelWaiting($identity);
            $this->block($identity, $identity->user, $by, true);
        });
    }

    /** Gives a BioTime employee the machines they had before they were blocked. */
    public function putBack(AttendanceIdentity $identity, User $by): void
    {
        DB::transaction(function () use ($identity, $by) {
            $identity = AttendanceIdentity::query()->lockForUpdate()->findOrFail($identity->id);
            $last = $this->lastBlockOrRestore($identity);
            $open = $last !== null && in_array($last->status, BiotimeCommand::OPEN, true);
            abort_if($open ? $last->type === BiotimeCommand::RESTORE : $identity->blocked_at === null, 422, $identity->name.' is already on the machine, or being brought back.');
            abort_unless($this->takesChanges($identity->biotime_server_id), 422, 'The connector does not let SmackChat change BioTime.');

            // Not collected yet: there is nothing to undo.
            $this->cancelWaiting($identity);
            if ($identity->blocked_at !== null || $this->blocking($identity)) {
                $this->restore($identity, $identity->user, $by);
            } else {
                $this->ably->announce($identity->workspace_id, 'attendance.changed');
            }
        });
    }

    /** Puts someone who is not in BioTime there, as an employee of the office's machines. */
    public function add(Workspace $workspace, User $user, Office $office, string $code, int $departmentId, User $by): void
    {
        DB::transaction(function () use ($workspace, $user, $office, $code, $departmentId, $by) {
            // Two people adding someone at once must not both get the same ID.
            $server = BiotimeServer::query()->whereKey($office->connector?->biotime_server_id)->lockForUpdate()->first();
            $areas = $this->areasOf(collect([$office->id]));
            abort_if($server === null || $areas === [], 422, 'That office has no attendance machine connected.');
            abort_unless($this->takesChanges($server->id), 422, 'The connector at that office does not let SmackChat change BioTime.');
            abort_unless(collect($server->departments)->contains('id', $departmentId), 422, 'Choose a department from BioTime.');

            $open = BiotimeCommand::query()->open()->where('biotime_server_id', $server->id)->where('type', BiotimeCommand::CREATE);
            abort_if(
                AttendanceIdentity::query()->where('biotime_server_id', $server->id)->where('user_id', $user->id)->exists()
                    || (clone $open)->where('user_id', $user->id)->exists(),
                422,
                'This person is already on the machine, or being added.'
            );
            abort_if(
                AttendanceIdentity::query()->where('biotime_server_id', $server->id)->where('code', $code)->exists()
                    || (clone $open)->where('code', $code)->exists(),
                422,
                'Someone in BioTime already has that ID.'
            );

            $this->ask($workspace->id, $server->id, null, $user, $by, BiotimeCommand::CREATE, $code, $user->name, [
                'name' => $user->name, 'department_id' => $departmentId, 'areas' => $areas,
            ]);
        });
    }

    /**
     * Sets which offices' machines someone can use. Areas that are no office's stay as they are.
     *
     * @param  array<int, int>  $officeIds
     */
    public function setOffices(Workspace $workspace, User $user, array $officeIds, User $by): void
    {
        DB::transaction(function () use ($workspace, $user, $officeIds, $by) {
            $identities = AttendanceIdentity::query()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->lockForUpdate()->get();
            abort_if($identities->isEmpty(), 422, 'Add this person to the machine first.');

            foreach ($identities as $identity) {
                $offices = $this->officesOn($identity->biotime_server_id);
                $chosen = $this->areasOf($offices->intersect($officeIds));
                abort_if($chosen === [], 422, 'Choose at least one office with a machine. To take someone off every machine, remove them in Settings, Attendance.');
                abort_unless($this->takesChanges($identity->biotime_server_id), 422, 'The connector does not let SmackChat change BioTime.');
                abort_if($identity->blocked_at !== null || $this->blocking($identity), 422, 'This person is blocked in BioTime.');

                $this->cancelWaiting($identity, BiotimeCommand::AREAS);
                $this->ask($workspace->id, $identity->biotime_server_id, $identity, $user, $by, BiotimeCommand::AREAS, $identity->code, $identity->name, [
                    'add' => $chosen,
                    'remove' => array_values(array_diff($this->areasOf($offices), $chosen)),
                ]);
            }
        });
    }

    /** Asks again for a change that failed, unless a newer one took its place. */
    public function retry(BiotimeCommand $command, User $by): void
    {
        DB::transaction(function () use ($command, $by) {
            $command = BiotimeCommand::query()->lockForUpdate()->findOrFail($command->id);
            abort_unless($command->status === BiotimeCommand::FAILED, 422, 'Only a change that failed can be tried again.');
            abort_if($this->newer($command)->exists(), 422, 'A newer change was made for this person.');
            abort_unless($this->takesChanges($command->biotime_server_id), 422, 'The connector does not let SmackChat change BioTime.');
            $command->update(['status' => BiotimeCommand::WAITING, 'error' => null, 'finished_at' => null, 'lease_until' => null, 'warned_at' => null, 'requested_by' => $by->id]);
            $this->record('requested', $command, $by);
        });
    }

    /** Someone at the office allowed it, and the connector still has a valid token. */
    public function takesChanges(?int $serverId): bool
    {
        return $serverId !== null && AttendanceConnector::query()
            ->where('biotime_server_id', $serverId)->whereNull('revoked_at')->where('changes_allowed', true)->exists();
    }

    // ---- the connector ------------------------------------------------------------------------

    /**
     * What to do now, oldest first. One change at a time for each employee, so a block and the
     * restore after it can never swap places.
     *
     * @return Collection<int, BiotimeCommand>
     */
    public function claim(AttendanceConnector $connector): Collection
    {
        if (! $connector->changes_allowed) {
            return collect();
        }

        return DB::transaction(function () use ($connector) {
            BiotimeServer::query()->whereKey($connector->biotime_server_id)->lockForUpdate()->first();
            $commands = BiotimeCommand::query()->open()
                ->where('biotime_server_id', $connector->biotime_server_id)
                ->orderBy('id')->get()
                ->unique('code')
                ->filter(fn (BiotimeCommand $command) => $command->status === BiotimeCommand::WAITING || $command->lease_until?->isPast())
                ->take(self::AT_ONCE)->values();

            foreach ($commands as $command) {
                $command->update([
                    'status' => BiotimeCommand::SENT,
                    'attendance_connector_id' => $connector->id,
                    'lease_until' => now()->addMinutes(self::LEASE_MINUTES),
                    'attempts' => $command->attempts + 1,
                ]);
            }

            return $commands;
        });
    }

    /**
     * @param  array{status: string, error?: ?string, before?: ?array<int, int>, areas?: ?array<int, int>}  $result
     */
    public function finish(AttendanceConnector $connector, int $id, array $result): void
    {
        DB::transaction(function () use ($connector, $id, $result) {
            $command = BiotimeCommand::query()->where('biotime_server_id', $connector->biotime_server_id)->lockForUpdate()->findOrFail($id);
            // The same answer again, after a reply that got lost.
            if ($command->status !== BiotimeCommand::SENT) {
                return;
            }

            if ($result['status'] === 'retry') {
                $command->update(['status' => BiotimeCommand::WAITING, 'lease_until' => null]);

                return;
            }

            $command->update([
                'status' => $result['status'],
                'error' => $result['status'] === BiotimeCommand::FAILED ? ($result['error'] ?? 'unknown') : null,
                'lease_until' => null,
                'finished_at' => now(),
            ]);
            if ($result['status'] === BiotimeCommand::DONE) {
                $this->apply($command, $result);
            }
            $this->record($result['status'], $command, null);
        });

        $this->ably->announce($connector->workspace_id, 'attendance.changed');
    }

    /** Someone put these back on a machine in BioTime itself, so they are not blocked any more. */
    public function noticeUnblocked(int $serverId): void
    {
        $areas = $this->areasOf($this->officesOn($serverId));
        AttendanceIdentity::query()->where('biotime_server_id', $serverId)->whereNotNull('blocked_at')->get()
            ->filter(fn (AttendanceIdentity $identity) => array_intersect($identity->areas ?? [], $areas) !== [])
            ->each(fn (AttendanceIdentity $identity) => $identity->update(['blocked_at' => null, 'blocked_areas' => null, 'use_warned_at' => null]));
    }

    /**
     * A machine that was offline may not know about a block. The owner is told the first time.
     *
     * @param  array<int, array<string, mixed>>  $rows  punches as MachineAttendance saves them
     */
    public static function blockedUses(Collection $identities, array $rows): Collection
    {
        return collect($rows)
            ->map(fn (array $row) => ['identity' => $identities->firstWhere('id', $row['attendance_identity_id']), ...$row])
            ->filter(fn (array $row) => $row['identity']?->blocked_at !== null
                && $row['identity']->use_warned_at === null
                && $row['punched_at']->gt($row['identity']->blocked_at->copy()->addMinutes(self::USE_SLACK_MINUTES)))
            ->unique('attendance_identity_id');
    }

    /** Blocks that failed or that nobody at the office has collected. Each is mailed once. */
    public function warnAboutBlocks(): int
    {
        $late = BiotimeCommand::query()
            ->with('workspace.owner')
            ->where('type', BiotimeCommand::BLOCK)->whereNull('warned_at')
            ->where(fn ($query) => $query
                ->where(fn ($failed) => $failed->where('status', BiotimeCommand::FAILED)->where('finished_at', '>', now()->subDays(7)))
                ->orWhere(fn ($open) => $open->open()->where('created_at', '<', now()->subHour())))
            ->get()
            ->reject(fn (BiotimeCommand $command) => $command->status === BiotimeCommand::FAILED && $this->newer($command)->exists());

        foreach ($late as $command) {
            $command->update(['warned_at' => now()]);
            self::mail(
                $command->workspace,
                $command->name.' may still be able to use the attendance machine',
                'SmackChat was asked to block '.$command->name.' (BioTime ID '.$command->code.') at '.$command->workspace->name.', but '
                .($command->status === BiotimeCommand::FAILED ? 'blocking them in BioTime failed.' : 'the office computer has not blocked them in BioTime yet. Check that it is on and has internet.')
                ."\n\nTo do it by hand, move them in BioTime to an area that has no machine, or resign them with Attendance ticked. SmackChat, Settings, Attendance shows what happened.",
            );
        }

        return $late->count();
    }

    public static function mail(Workspace $workspace, string $subject, string $text): void
    {
        try {
            Mail::raw($text, fn ($mail) => $mail->to($workspace->owner->email)->subject($subject));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    // ---- places -------------------------------------------------------------------------------

    /** @return Collection<int, int> the offices whose machines are in this BioTime */
    public function officesOn(int $serverId): Collection
    {
        return AttendanceConnector::query()->where('biotime_server_id', $serverId)->whereNull('revoked_at')->pluck('office_id')->unique()->values();
    }

    /**
     * @param  Collection<int, int>  $officeIds
     * @return array<int, int> the BioTime areas their machines are in
     */
    public function areasOf(Collection $officeIds): array
    {
        return AttendanceTerminal::query()->whereIn('office_id', $officeIds)->whereNotNull('area_id')
            ->distinct()->orderBy('area_id')->pluck('area_id')->map(fn ($id) => (int) $id)->all();
    }

    // ---- inside -------------------------------------------------------------------------------

    /** @param  bool  $only  only the machine: they did not leave the workspace */
    private function block(AttendanceIdentity $identity, ?User $user, ?User $by, bool $only = false): void
    {
        // What to give back. The connector may correct it with what BioTime says at that moment.
        // Someone who is blocked now is in the area for that, which is nothing to give back.
        if ($identity->blocked_at === null) {
            $identity->update(['blocked_areas' => $identity->areas]);
        }
        $this->ask($identity->workspace_id, $identity->biotime_server_id, $identity, $user, $by, BiotimeCommand::BLOCK, $identity->code, $identity->name, $only ? ['only_machine' => true] : []);
    }

    private function blocking(AttendanceIdentity $identity): bool
    {
        return BiotimeCommand::query()->open()->where('attendance_identity_id', $identity->id)->where('type', BiotimeCommand::BLOCK)->exists();
    }

    private function lastBlockOrRestore(AttendanceIdentity $identity): ?BiotimeCommand
    {
        return BiotimeCommand::query()->where('attendance_identity_id', $identity->id)
            ->whereIn('type', [BiotimeCommand::BLOCK, BiotimeCommand::RESTORE])->where('status', '!=', BiotimeCommand::CANCELLED)
            ->latest('id')->first();
    }

    /** Off the machine because someone said so, not because they left. */
    private function takenOff(AttendanceIdentity $identity): bool
    {
        $last = $this->lastBlockOrRestore($identity);

        return $last?->type === BiotimeCommand::BLOCK && ($last->payload['only_machine'] ?? false)
            && (in_array($last->status, BiotimeCommand::OPEN, true) || ($last->status === BiotimeCommand::DONE && $identity->blocked_at !== null));
    }

    private function restore(AttendanceIdentity $identity, ?User $user, ?User $by): void
    {
        $this->ask($identity->workspace_id, $identity->biotime_server_id, $identity, $user, $by, BiotimeCommand::RESTORE, $identity->code, $identity->name, []);
    }

    /** @param  array<string, mixed>  $payload */
    private function ask(int $workspaceId, int $serverId, ?AttendanceIdentity $identity, ?User $user, ?User $by, string $type, string $code, string $name, array $payload): void
    {
        $command = BiotimeCommand::query()->create([
            'workspace_id' => $workspaceId,
            'biotime_server_id' => $serverId,
            'attendance_identity_id' => $identity?->id,
            'user_id' => $user?->id,
            'requested_by' => $by?->id,
            'type' => $type,
            'code' => $code,
            'name' => $name,
            'payload' => $payload,
            'status' => BiotimeCommand::WAITING,
        ]);
        $this->record('requested', $command, $by);
        DB::afterCommit(fn () => $this->ably->announce($workspaceId, 'attendance.changed'));
    }

    /** What the connector is told. Areas to give back are looked up as late as possible: a block before it may have just reported them. */
    public function instruction(BiotimeCommand $command): array
    {
        // Why someone is blocked is not the connector's concern.
        $payload = $command->type === BiotimeCommand::BLOCK ? [] : $command->payload;
        if ($command->type === BiotimeCommand::RESTORE) {
            $identity = $command->identity;
            $areas = $identity?->blocked_areas ?: [];
            if ($areas === [] && $identity !== null) {
                $offices = $this->officesOn($command->biotime_server_id);
                $own = WorkspaceMember::query()->where('workspace_id', $command->workspace_id)->where('user_id', $command->user_id)->value('office_id');
                $areas = $this->areasOf($own !== null && $offices->contains($own) ? collect([$own]) : $offices->take(1));
            }
            $payload = ['areas' => $areas];
        }

        return ['id' => $command->id, 'type' => $command->type, 'code' => $command->code, ...$payload];
    }

    /** @param  array{before?: ?array<int, int>, areas?: ?array<int, int>}  $result */
    private function apply(BiotimeCommand $command, array $result): void
    {
        $areas = $result['areas'] ?? null;
        if ($command->type === BiotimeCommand::CREATE) {
            $this->created($command, $areas);

            return;
        }

        $identity = $command->identity;
        if ($command->type === BiotimeCommand::BLOCK) {
            $identity->update([
                'blocked_at' => now(),
                'blocked_areas' => ($result['before'] ?? null) ?: $identity->blocked_areas,
                'areas' => $areas,
                'use_warned_at' => null,
            ]);
        } elseif ($command->type === BiotimeCommand::RESTORE) {
            $identity->update(['blocked_at' => null, 'blocked_areas' => null, 'areas' => $areas, 'use_warned_at' => null]);
        } else {
            $identity->update(['areas' => $areas]);
        }
    }

    /** @param  ?array<int, int>  $areas */
    private function created(BiotimeCommand $command, ?array $areas): void
    {
        // The list of employees may have brought them here a moment before this answer.
        $identity = AttendanceIdentity::query()->firstOrCreate(
            ['biotime_server_id' => $command->biotime_server_id, 'code' => $command->code],
            ['workspace_id' => $command->workspace_id, 'name' => $command->name],
        );
        $command->update(['attendance_identity_id' => $identity->id]);
        $identity->update(['areas' => $areas]);
        $user = $command->user_id === null ? null : User::query()->find($command->user_id);
        $here = $user !== null && WorkspaceMember::query()->where('workspace_id', $command->workspace_id)->where('user_id', $user->id)->exists();

        if ($here) {
            if ($identity->user_id === null) {
                $identity->update(['user_id' => $user->id, 'former_user_id' => null]);
                $this->machine->enqueueIdentity($identity, $user->id);
            }

            return;
        }

        // They left while the office was adding them.
        $identity->update(['former_user_id' => $user?->id]);
        $this->block($identity, $user, null);
    }

    private function cancelWaiting(AttendanceIdentity $identity, ?string $type = null): void
    {
        BiotimeCommand::query()->where('attendance_identity_id', $identity->id)->where('status', BiotimeCommand::WAITING)
            ->when($type, fn ($query) => $query->where('type', $type))
            ->update(['status' => BiotimeCommand::CANCELLED, 'finished_at' => now()]);
    }

    private function newer(BiotimeCommand $command)
    {
        return BiotimeCommand::query()->where('biotime_server_id', $command->biotime_server_id)->where('code', $command->code)->where('id', '>', $command->id);
    }

    private function record(string $what, BiotimeCommand $command, ?User $by): void
    {
        $this->audit->record('machine.'.$command->type.'_'.$what, $command->workspace, $by, array_filter([
            'member_id' => $command->user_id,
            'code' => $command->code,
            'error' => $command->error,
        ]), $command);
    }
}

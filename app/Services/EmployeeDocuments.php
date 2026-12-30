<?php

namespace App\Services;

use App\Models\EmployeeDocument;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\Hr\People;
use App\Support\OpaqueId;
use App\Support\Permissions;
use App\Support\PushPayloads;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Documents that wait for approval. What someone adds who may not approve documents is not part of
 * the record until someone who may has looked at it: approved it stays, declined it is deleted, and
 * until then whoever added it can take it back.
 */
class EmployeeDocuments
{
    /** What one person can have waiting in a company. */
    private const WAITING_AT_ONCE = 40;

    public function __construct(private FileStore $files, private Notices $notices, private AblyPublisher $ably, private People $people) {}

    // ---- who may ---------------------------------------------------------------------------------

    /** Whoever approves documents needs nobody to approve their own. */
    public function waits(WorkspaceMember $by): bool
    {
        return ! $by->allows(Permissions::EMPLOYEES_APPROVE);
    }

    /** Nobody but the owner decides on a document about themself. */
    public function mayDecide(WorkspaceMember $member, EmployeeDocument $document): bool
    {
        return $document->isWaiting()
            && $member->allows(Permissions::EMPLOYEES_APPROVE)
            && ($member->role === WorkspaceMember::OWNER || $document->user_id !== $member->user_id);
    }

    public function mayWithdraw(WorkspaceMember $member, EmployeeDocument $document): bool
    {
        return $document->isWaiting() && $document->uploaded_by === $member->user_id;
    }

    /** Everyone reads their own record, whoever put a document into it. */
    public function inOwnRecord(WorkspaceMember $member, EmployeeDocument $document): bool
    {
        return ! $document->isWaiting() && $document->user_id === $member->user_id;
    }

    /** Waiting: whoever added it, and whoever decides. In the record: the people who handle documents, and the person it is about. */
    public function mayOpen(WorkspaceMember $member, EmployeeDocument $document): bool
    {
        return $document->isWaiting()
            ? $this->mayWithdraw($member, $document) || $this->mayDecide($member, $document)
            : $member->allows(Permissions::EMPLOYEES_DOCUMENTS) || $this->inOwnRecord($member, $document);
    }

    /**
     * What a person's page lists for this viewer: the record, with document access or when it is their own,
     * and what they added themself that still waits.
     *
     * @return Builder<EmployeeDocument>
     */
    public function listed(Workspace $workspace, WorkspaceMember $viewer, int $userId): Builder
    {
        $seesRecord = $viewer->allows(Permissions::EMPLOYEES_DOCUMENTS) || $userId === $viewer->user_id;

        return EmployeeDocument::query()->where('workspace_id', $workspace->id)->where('user_id', $userId)
            ->where(fn (Builder $shown) => $shown
                ->where(fn (Builder $own) => $own->where('status', EmployeeDocument::WAITING)->where('uploaded_by', $viewer->user_id))
                ->when($seesRecord, fn (Builder $record) => $record->orWhere('status', EmployeeDocument::APPROVED)));
    }

    /**
     * What waits for this person, the oldest first. One of someone who left waits while their file still opens.
     *
     * @return Collection<int, EmployeeDocument>
     */
    public function waitingFor(Workspace $workspace, WorkspaceMember $member, ?int $userId = null): Collection
    {
        if (! $member->allows(Permissions::EMPLOYEES_APPROVE)) {
            return collect();
        }

        $here = WorkspaceMember::query()->where('workspace_id', $workspace->id)->pluck('user_id')->flip();

        return EmployeeDocument::query()->with(['user', 'uploader:id,name'])->where('workspace_id', $workspace->id)->where('status', EmployeeDocument::WAITING)
            ->when($userId, fn (Builder $query) => $query->where('user_id', $userId))->orderBy('id')->get()->toBase()
            ->filter(fn (EmployeeDocument $document) => $this->mayDecide($member, $document) && ($here->has($document->user_id) || $this->people->opensFormer($workspace, $document->user_id)))
            ->values();
    }

    // ---- changes ---------------------------------------------------------------------------------

    /**
     * The row of a file that FileStore has just kept, and nothing else: when this refuses, FileStore
     * deletes the file again, so it must not fail once the row is saved.
     *
     * @return bool whether nothing else waited in that record
     */
    public function add(Workspace $workspace, EmployeeDocument $document): bool
    {
        return $this->locked($workspace, function () use ($workspace, $document) {
            $waiting = EmployeeDocument::query()->where('workspace_id', $workspace->id)->where('status', EmployeeDocument::WAITING);

            if ($document->isWaiting() && (clone $waiting)->where('uploaded_by', $document->uploaded_by)->count() >= self::WAITING_AT_ONCE) {
                throw ValidationException::withMessages(['file' => 'You have enough documents waiting for approval. Wait until some are decided on.']);
            }

            $first = ! (clone $waiting)->where('user_id', $document->user_id)->exists();
            $document->save();

            return $first;
        });
    }

    /** Tells whoever decides, once for everything that waits in one record: twenty files are not twenty pushes. */
    public function asked(Workspace $workspace, EmployeeDocument $document, bool $first): void
    {
        if (! $document->isWaiting()) {
            return;
        }

        if ($first) {
            $deciders = WorkspaceMember::query()->where('workspace_id', $workspace->id)->withAccess()->get()
                ->filter(fn (WorkspaceMember $member) => $this->mayDecide($member, $document))->pluck('user_id');
            $this->notices->send($workspace, $deciders, $this->notice($workspace, 'asked', $document, $document->uploader?->name), $document->uploaded_by);
        }
        $this->changed($workspace);
    }

    public function approve(Workspace $workspace, WorkspaceMember $by, int $userId, int $id): EmployeeDocument
    {
        $document = DB::transaction(function () use ($workspace, $by, $userId, $id) {
            $document = $this->lockedToDecide($workspace, $by, $userId, $id);
            $document->update(['status' => EmployeeDocument::APPROVED, 'decided_by' => $by->user_id, 'decided_at' => now()]);

            return $document;
        });
        $this->decided($workspace, $document, 'approved', $by);

        return $document;
    }

    /** The file goes, and the row with it. */
    public function decline(Workspace $workspace, WorkspaceMember $by, int $userId, int $id): EmployeeDocument
    {
        $document = DB::transaction(fn () => $this->discard($this->lockedToDecide($workspace, $by, $userId, $id)));
        $this->sweep();
        $this->decided($workspace, $document, 'declined', $by);

        return $document;
    }

    /** By whoever added it, until it is decided on. */
    public function withdraw(Workspace $workspace, WorkspaceMember $by, EmployeeDocument $document): void
    {
        DB::transaction(function () use ($by, $document) {
            $row = EmployeeDocument::query()->whereKey($document->id)->lockForUpdate()->first();
            abort_unless($row && $this->mayWithdraw($by, $row), 409, 'This document was already decided on.');
            $this->discard($row);
        });
        $this->sweep();
        $this->settle($workspace, $document->user_id);
        $this->changed($workspace);
    }

    /** What someone who leaves handed in about themself and nobody looked at yet. What others added about them still waits. */
    public function personLeft(Workspace $workspace, User $person): void
    {
        $theirs = EmployeeDocument::query()->where('workspace_id', $workspace->id)->where('status', EmployeeDocument::WAITING)
            ->where('user_id', $person->id)->where('uploaded_by', $person->id)->lockForUpdate()->get();

        if ($theirs->isEmpty()) {
            return;
        }

        $theirs->each(fn (EmployeeDocument $document) => $this->discard($document));
        $this->sweep();
        $this->settle($workspace, $person->id);
        $this->changed($workspace);
    }

    /** AuthController deletes the rows and the files. This clears what whoever approves was told. */
    public function accountGoing(User $user): void
    {
        $workspaces = EmployeeDocument::query()->where('user_id', $user->id)->where('status', EmployeeDocument::WAITING)->distinct()->pluck('workspace_id');

        foreach (Workspace::query()->whereKey($workspaces)->get() as $workspace) {
            $this->notices->settled($workspace, $this->askedTag($user->id));
        }
    }

    // ---- shown -----------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function present(WorkspaceMember $viewer, EmployeeDocument $document): array
    {
        return [
            ...$document->present(),
            'can' => [
                'open' => $this->mayOpen($viewer, $document),
                'withdraw' => $this->mayWithdraw($viewer, $document),
                'delete' => ! $document->isWaiting() && $viewer->allows(Permissions::EMPLOYEES_DOCUMENTS),
            ],
        ];
    }

    /** @return array<string, mixed> for the Approvals page, with whose record it is */
    public function row(WorkspaceMember $viewer, EmployeeDocument $document): array
    {
        return [
            ...$document->present(),
            'user' => $document->user ? People::present($document->user) : null,
            'decided_at' => $document->decided_at?->toIso8601String(),
            'can' => ['decide' => $this->mayDecide($viewer, $document), 'open' => $this->mayOpen($viewer, $document)],
        ];
    }

    // ---- inside ----------------------------------------------------------------------------------

    /** The row as it is now, under a lock: two people cannot decide on it, and it cannot be taken back meanwhile. */
    private function lockedToDecide(Workspace $workspace, WorkspaceMember $by, int $userId, int $id): EmployeeDocument
    {
        $document = EmployeeDocument::query()->with('uploader:id,name')->where('workspace_id', $workspace->id)->where('user_id', $userId)->whereKey($id)->lockForUpdate()->first();
        abort_unless($document?->isWaiting(), 409, 'This document was already decided on or taken back.');
        abort_unless($this->mayDecide($by, $document), 403, 'Someone else has to decide on a document about you.');

        return $document;
    }

    /** In the transaction that deletes the row, so a file is never left that nothing names. `sweep` deletes it after. */
    private function discard(EmployeeDocument $document): EmployeeDocument
    {
        $this->files->rememberToDelete([[$document->disk, $document->path]]);
        $document->delete();

        return $document;
    }

    private function sweep(): void
    {
        defer(fn () => $this->files->sweep());
    }

    private function decided(Workspace $workspace, EmployeeDocument $document, string $what, WorkspaceMember $by): void
    {
        $this->settle($workspace, $document->user_id);
        // Someone who left has no workspace to read it in.
        if ($document->uploaded_by && $this->people->isMember($workspace, $document->uploaded_by)) {
            $this->notices->send($workspace, [$document->uploaded_by], $this->notice($workspace, $what, $document), $by->user_id);
        }
        $this->changed($workspace);
    }

    /** Read, once nothing waits in that record any more. */
    private function settle(Workspace $workspace, int $userId): void
    {
        if (! EmployeeDocument::query()->where('workspace_id', $workspace->id)->where('user_id', $userId)->where('status', EmployeeDocument::WAITING)->exists()) {
            $this->notices->settled($workspace, $this->askedTag($userId));
        }
    }

    /** Every member hears this, so it carries nothing. */
    private function changed(Workspace $workspace): void
    {
        $this->ably->announce($workspace->id, 'hr.changed');
    }

    /** One for each record and outcome, so a later one takes the place of an unread earlier one. */
    private function tag(string $what, int $userId): string
    {
        return ($what === 'asked' ? 'waiting' : $what).'-'.$userId;
    }

    private function askedTag(int $userId): string
    {
        return PushPayloads::documentTag($this->tag('asked', $userId));
    }

    /** @return array<string, mixed> */
    private function notice(Workspace $workspace, string $what, EmployeeDocument $document, ?string $name = null): array
    {
        return PushPayloads::document($workspace, $what, $this->tag($what, $document->user_id), OpaqueId::encode($document->user_id), $name);
    }

    private function locked(Workspace $workspace, Closure $work): mixed
    {
        return DB::transaction(function () use ($workspace, $work) {
            Workspace::query()->whereKey($workspace->id)->lockForUpdate()->value('id');

            return $work();
        });
    }
}

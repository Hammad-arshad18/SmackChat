<?php

namespace App\Services\Hr;

use App\Models\Departure;
use App\Models\DepartureTask;
use App\Models\HrSetting;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AuditLogger;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Someone leaving, from the notice to the last thing on the checklist. It keeps the dates and what was
 * done. Taking their access away and paying them are done where they always are: People and Payroll.
 */
class Departures
{
    private const TASKS = 60;

    public function __construct(private People $people, private HrNotices $notices, private AuditLogger $audit) {}

    /** @param  array<string, mixed>  $data */
    public function start(Workspace $workspace, User $person, array $data, User $by): Departure
    {
        $departure = $this->locked($workspace, function () use ($workspace, $person, $data, $by) {
            $member = WorkspaceMember::query()->where('workspace_id', $workspace->id)->where('user_id', $person->id)->first();
            if ($member?->role === WorkspaceMember::OWNER) {
                throw ValidationException::withMessages(['user_id' => 'The owner stays with the workspace.']);
            }
            if (Departure::query()->where('workspace_id', $workspace->id)->where('user_id', $person->id)->where('status', Departure::OPEN)->exists()) {
                throw ValidationException::withMessages(['user_id' => $person->name.' is already leaving. Open that one.']);
            }
            $departure = Departure::query()->create([...$data, 'workspace_id' => $workspace->id, 'user_id' => $person->id, 'status' => Departure::OPEN, 'started_by' => $by->id]);
            $departure->tasks()->createMany(array_map(fn (string $title) => ['title' => $title], HrSetting::for($workspace)->checklist()));

            return $departure;
        });

        return $this->said('hr.departure_started', $workspace, $departure, $by);
    }

    /**
     * The dates can still come in after it is finished: a visa is often cancelled weeks later.
     *
     * @param  array<string, mixed>  $data
     */
    public function change(Workspace $workspace, Departure $departure, array $data, User $by): Departure
    {
        $changed = $this->locked($workspace, function () use ($departure, $data) {
            $departure->refresh()->fill($data);
            $changed = array_values(array_filter(array_keys($data), fn (string $key) => $departure->isDirty($key)));
            $departure->save();

            return $changed;
        });

        // Which fields, never what is in the note.
        return $changed === [] ? $departure : $this->said('hr.departure_changed', $workspace, $departure, $by, ['fields' => $changed]);
    }

    public function addTask(Workspace $workspace, Departure $departure, string $title, User $by): Departure
    {
        $this->locked($workspace, function () use ($departure, $title) {
            $this->requireOpen($departure);
            if ($departure->tasks()->count() >= self::TASKS) {
                throw ValidationException::withMessages(['title' => 'There is no room for more on this checklist.']);
            }
            $departure->tasks()->create(['title' => $title]);
        });
        $this->notices->changed($workspace);

        return $departure->refresh();
    }

    public function mark(Workspace $workspace, Departure $departure, DepartureTask $task, bool $done, User $by): Departure
    {
        $this->locked($workspace, function () use ($departure, $task, $done, $by) {
            $this->requireOpen($departure);
            $task->refresh();
            // Whoever did it first stays on it.
            if ($done !== ($task->done_at !== null)) {
                $task->update($done ? ['done_at' => now(), 'done_by' => $by->id, 'done_name' => $by->name] : ['done_at' => null, 'done_by' => null, 'done_name' => null]);
            }
        });
        $this->notices->changed($workspace);

        return $departure->refresh();
    }

    public function removeTask(Workspace $workspace, Departure $departure, DepartureTask $task): Departure
    {
        $this->locked($workspace, function () use ($departure, $task) {
            $this->requireOpen($departure);
            $task->delete();
        });
        $this->notices->changed($workspace);

        return $departure->refresh();
    }

    public function finish(Workspace $workspace, Departure $departure, User $by): Departure
    {
        $this->locked($workspace, function () use ($departure, $by) {
            $this->requireOpen($departure);
            $departure->update(['status' => Departure::FINISHED, 'finished_by' => $by->id, 'finished_at' => now()]);
        });

        return $this->said('hr.departure_finished', $workspace, $departure, $by, ['open_tasks' => $departure->tasks()->whereNull('done_at')->count()]);
    }

    public function reopen(Workspace $workspace, Departure $departure, User $by): Departure
    {
        $this->locked($workspace, function () use ($workspace, $departure) {
            abort_unless($departure->refresh()->status === Departure::FINISHED, 409, 'This one cannot be opened again.');
            abort_if(Departure::query()->where('workspace_id', $workspace->id)->where('user_id', $departure->user_id)->where('status', Departure::OPEN)->exists(), 409, 'There is a newer one for this person.');
            $departure->update(['status' => Departure::OPEN, 'finished_by' => null, 'finished_at' => null]);
        });

        return $this->said('hr.departure_reopened', $workspace, $departure, $by);
    }

    /** They stay after all, or it was made by mistake. */
    public function cancel(Workspace $workspace, Departure $departure, User $by): void
    {
        $this->locked($workspace, function () use ($departure) {
            $this->requireOpen($departure);
            $departure->tasks()->delete();
            $departure->delete();
        });
        $this->said('hr.departure_cancelled', $workspace, $departure, $by);
    }

    private function requireOpen(Departure $departure): void
    {
        // Someone else may have finished it, or cancelled it, meanwhile.
        abort_unless($departure->fresh()?->status === Departure::OPEN, 409, 'This was finished or cancelled meanwhile.');
    }

    /** @param  array<string, mixed>  $facts */
    private function said(string $action, Workspace $workspace, Departure $departure, User $by, array $facts = []): Departure
    {
        $this->audit->record($action, $workspace, $by, ['member_id' => $departure->user_id, ...$facts], $departure);
        $this->notices->changed($workspace);

        return $departure;
    }

    private function locked(Workspace $workspace, Closure $work): mixed
    {
        return DB::transaction(function () use ($workspace, $work) {
            Workspace::query()->whereKey($workspace->id)->lockForUpdate()->value('id');

            return $work();
        });
    }
}

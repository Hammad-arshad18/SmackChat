<?php

namespace App\Services\Hr;

use App\Models\AttendanceDay;
use App\Models\Departure;
use App\Models\EmployeeDocument;
use App\Models\EmployeeRecord;
use App\Models\HrSetting;
use App\Models\PayTerm;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Support\OpaqueId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Who works here, and who did: a former employee is someone who left and whom the company still keeps something about. */
class People
{
    /** What only an employee of this company has. */
    private const KEPT = [EmployeeRecord::class, EmployeeDocument::class, Departure::class, PayTerm::class, AttendanceDay::class];

    public function isMember(Workspace $workspace, int $userId): bool
    {
        return WorkspaceMember::query()->where('workspace_id', $workspace->id)->where('user_id', $userId)->exists();
    }

    public function isFormer(Workspace $workspace, int $userId): bool
    {
        return $this->former($workspace)->whereKey($userId)->exists();
    }

    /** Files of former employees open only while the company uses offboarding. */
    public function opensFormer(Workspace $workspace, int $userId): bool
    {
        return HrSetting::for($workspace)->has(HrSetting::OFFBOARDING) && $this->isFormer($workspace, $userId);
    }

    /** @return Builder<User> */
    public function former(Workspace $workspace): Builder
    {
        return User::query()
            ->whereNotIn('id', WorkspaceMember::query()->where('workspace_id', $workspace->id)->select('user_id'))
            ->where(function (Builder $known) use ($workspace) {
                foreach (self::KEPT as $model) {
                    // A document that still waits for approval is not in anyone's record.
                    $known->orWhereIn('id', $model::query()->where('workspace_id', $workspace->id)->when($model === EmployeeDocument::class, fn (Builder $documents) => $documents->approved())->select('user_id'));
                }
            });
    }

    /**
     * How the people who left did so: the last departure of each, without those of someone who came back since.
     *
     * @param  iterable<int>  $userIds
     * @return Collection<int, Departure> by user id
     */
    public function departures(Workspace $workspace, iterable $userIds): Collection
    {
        return Departure::query()->where('workspace_id', $workspace->id)->whereIn('user_id', $userIds)->where('status', '!=', Departure::RETURNED)->orderBy('id')->get()->keyBy('user_id')->toBase();
    }

    /** The last day someone worked. One that is still to come does not count for someone who is out already. */
    public static function leftOn(?Departure $departure, ?EmployeeRecord $record, string $today): ?string
    {
        $last = $departure?->last_day->toDateString();

        return $last !== null && $last <= $today ? $last : ($record?->left_on?->toDateString() ?? $last);
    }

    /** @return array<string, mixed> */
    public static function present(User $user): array
    {
        return [
            'id' => $user->id,
            'ref' => OpaqueId::encode($user->id),
            'name' => $user->name,
            'title' => $user->title,
            'avatar_color' => $user->avatar_color,
            'avatar_url' => $user->avatarUrl(),
        ];
    }
}

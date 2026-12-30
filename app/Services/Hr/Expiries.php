<?php

namespace App\Services\Hr;

use App\Models\EmployeeDocument;
use App\Models\EmployeeRecord;
use App\Models\HrSetting;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Permissions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Contracts, probations, IDs, passports, visas and documents that run out: the list, and telling people in time. */
class Expiries
{
    /** Hour of the company's day from which people are told. */
    private const FROM_HOUR = 8;

    private const PROBATION = 'probation_ends_on';

    /** The date in the record that says the same as a document of this kind. */
    private const SAME = ['contract' => 'contract_ends_on', 'national_id' => 'national_id_expires_on', 'passport' => 'passport_expires_on', 'visa' => 'visa_expires_on'];

    public function __construct(private HrNotices $notices) {}

    /**
     * Everything with a date, of the people who work here, soonest first.
     *
     * @return Collection<int, array{user_id: int, source: string, label: string, on: string, days: int, own: bool, document: bool}>
     */
    public function all(Workspace $workspace, bool $documents): Collection
    {
        $today = $this->today($workspace);
        $members = $workspace->members()->pluck('users.id')->all();
        $records = EmployeeRecord::query()->where('workspace_id', $workspace->id)->whereIn('user_id', $members)->get()->keyBy('user_id');
        $rows = [];
        $add = function (int $user, string $source, string $label, ?string $on, bool $own, bool $document = false) use (&$rows, $today) {
            if ($on !== null) {
                $rows[] = [
                    'user_id' => $user, 'source' => $source, 'label' => $label, 'on' => $on,
                    'days' => (int) round(Carbon::parse($today)->diffInDays(Carbon::parse($on))), 'own' => $own, 'document' => $document,
                ];
            }
        };

        foreach ($records as $record) {
            foreach (EmployeeRecord::EXPIRIES as $field => $label) {
                $add($record->user_id, $field, $label, $record->{$field}?->toDateString(), $field !== 'contract_ends_on');
            }
            // One that is over is no news.
            if ($record->probation_ends_on?->toDateString() >= $today) {
                $add($record->user_id, self::PROBATION, 'Probation', $record->probation_ends_on->toDateString(), false);
            }
        }

        if ($documents) {
            foreach (EmployeeDocument::query()->approved()->where('workspace_id', $workspace->id)->whereIn('user_id', $members)->whereNotNull('expires_on')->get() as $document) {
                $on = $document->expires_on->toDateString();
                $known = $records->get($document->user_id)?->{self::SAME[$document->category] ?? ''}?->toDateString();
                // The copy of the same passport, or an old one that was renewed since.
                if ($known === null || $known < $on) {
                    $add($document->user_id, 'document:'.$document->id, $document->name, $on, in_array($document->category, EmployeeDocument::OWN_CATEGORIES, true), true);
                }
            }
        }

        return collect($rows)->sortBy([['on', 'asc'], ['user_id', 'asc'], ['source', 'asc']])->values();
    }

    /** Tells whoever looks after employee details, and the people themselves about their own papers. Once for each step. */
    public function remind(Workspace $workspace): void
    {
        $now = now()->timezone($workspace->timezone);
        if ($now->hour < self::FROM_HOUR) {
            return;
        }
        $settings = HrSetting::for($workspace);
        // The day itself always counts. It also catches what had run out before this was turned on.
        $steps = collect($settings->remindDays())->push(0)->unique()->sort()->values();

        $new = $this->all($workspace, true)->filter(function (array $row) use ($workspace, $steps) {
            // Only the closest one, so that turning this on does not send three at once.
            $step = $steps->first(fn (int $days) => $row['days'] <= $days);

            return $step !== null && DB::table('expiry_reminders')->insertOrIgnore([
                'workspace_id' => $workspace->id, 'user_id' => $row['user_id'], 'source' => $row['source'], 'expires_on' => $row['on'], 'days' => $step, 'created_at' => now(),
            ]) === 1;
        });
        if ($new->isEmpty()) {
            return;
        }

        // Someone who may not see documents is not sent to look for one.
        $holders = $new->contains('document', false) ? [Permissions::EMPLOYEES_EDIT, Permissions::EMPLOYEES_DOCUMENTS] : [Permissions::EMPLOYEES_DOCUMENTS];
        $this->notices->tell($workspace, 'expiring', $this->notices->holders($workspace, ...$holders), 'expiries');

        if ($settings->remind_people) {
            foreach (User::query()->whereKey($new->where('own', true)->pluck('user_id')->unique()->all())->get() as $person) {
                $this->notices->tell($workspace, 'yours-expires', [$person->id], 'expiry-'.$person->id, person: People::present($person)['ref']);
            }
        }
        $this->notices->changed($workspace);
    }

    public function today(Workspace $workspace): string
    {
        return now()->timezone($workspace->timezone)->toDateString();
    }
}

<?php

namespace App\Services\Hr;

use App\Models\Departure;
use App\Models\EmployeeRecord;
use App\Models\Payroll;
use App\Models\PayrollSetting;
use App\Models\PayTerm;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Payroll\PayrollBuilder;
use App\Support\Money;
use Closure;

/** Fills the places of a template, such as {name}, with what the company knows about someone. */
class LetterText
{
    /** What can stand in a template. resources/js/lib/hr.js offers the same; HrTest compares them. */
    public const PLACES = [
        'name' => 'Full name',
        'job_title' => 'Job title',
        'department' => 'Department',
        'employee_number' => 'Employee number',
        'nationality' => 'Nationality',
        'passport_number' => 'Passport number',
        'national_id' => 'National ID number',
        'start_date' => 'Start date',
        'probation_end' => 'Probation ends',
        'contract_end' => 'Contract ends',
        'last_day' => 'Last working day',
        'basic_pay' => 'Basic pay',
        'total_pay' => 'Pay with fixed allowances',
        'company' => 'Company name',
        'today' => 'Today’s date',
        'addressed_to' => 'Who it is addressed to',
    ];

    /** What can stand in the table of details on a letter. */
    public const FACTS = [
        'name', 'job_title', 'department', 'employee_number', 'nationality', 'passport_number', 'national_id',
        'start_date', 'probation_end', 'contract_end', 'last_day', 'basic_pay', 'total_pay',
    ];

    /** Only for people who may see what someone earns. */
    public const PAY = ['basic_pay', 'total_pay'];

    public function __construct(private PayrollBuilder $builder) {}

    public static function tellsPay(string $text): bool
    {
        return array_intersect(self::placesIn($text), self::PAY) !== [];
    }

    /** @return list<string> the places a text still has, those we do not know included */
    public static function placesIn(string $text): array
    {
        preg_match_all('/\{([a-z_]+)\}/', $text, $found);

        return array_values(array_unique($found[1]));
    }

    /** @return list<string> what still has to be said, in the words people see: details that are not known, and questions */
    public static function gapsIn(string $text): array
    {
        preg_match_all('/\[([^\]\[\n]{3,80})\]/', $text, $questions);

        return [...array_map(fn (string $place) => self::PLACES[$place] ?? $place, self::placesIn($text)), ...array_values(array_unique($questions[1]))];
    }

    /**
     * What is known about someone, by place. What is not known, or not for whoever asks, is not in it.
     *
     * @return array<string, string>
     */
    public function known(Workspace $workspace, User $person, ?string $addressedTo, bool $seesPay): array
    {
        return array_filter($this->values($workspace, $person, $addressedTo, $seesPay), filled(...));
    }

    /** @param  array<string, string>  $known */
    public static function put(string $text, array $known): string
    {
        return strtr($text, collect($known)->mapWithKeys(fn (string $value, string $place) => ['{'.$place.'}' => $value])->all());
    }

    /**
     * Takes what identifies someone out of a text, and puts it back. What a template has a place for becomes
     * that place; the rest, such as a first name or a phone number, becomes {detail_1} and so on.
     *
     * @return array{hide: Closure(string): string, show: Closure(string): string, known: list<string>}
     */
    public function mask(Workspace $workspace, User $person, ?string $addressedTo, bool $seesPay): array
    {
        $values = collect($this->values($workspace, $person, $addressedTo, $seesPay))->filter(fn (?string $value) => filled($value));
        $record = EmployeeRecord::query()->where('workspace_id', $workspace->id)->where('user_id', $person->id)->first();
        $names = collect([$person->name, $record?->legal_name])->filter();
        $other = $names->concat($names->flatMap(fn (string $name) => preg_split('/\s+/u', $name))->filter(fn (string $part) => mb_strlen($part) > 2))
            ->concat([$person->email, $record?->personal_email, $record?->phone, $record?->address, $record?->visa_number, $record?->emergency_name, $record?->emergency_phone,
                $record?->date_of_birth?->format('j F Y'), $record?->date_of_birth?->toDateString()])
            ->filter(fn (?string $value) => filled($value))->unique()->values();
        // Someone without access to payroll must not learn from this whether an amount they typed is the right one.
        $places = $values->except(['today', 'addressed_to'])->reverse()->mapWithKeys(fn (string $value, string $place) => [$value => '{'.$place.'}'])->all()
            + (filled($addressedTo) ? [$addressedTo => '{addressed_to}'] : [])
            + $other->mapWithKeys(fn (string $value, int $index) => [$value => '{detail_'.($index + 1).'}'])->all();
        // The longest first, or a first name would be taken out of the whole one.
        uksort($places, fn ($a, $b) => mb_strlen((string) $b) <=> mb_strlen((string) $a));
        $details = array_map(strval(...), array_flip(array_filter($places, fn (string $place) => str_starts_with($place, '{detail_'))));

        // In one go, and never inside a place that stands there already.
        $pattern = '/\{[a-z_]+\}'.implode('', array_map(fn ($value) => '|(?<![\pL\pN])'.preg_quote((string) $value, '/').'(?![\pL\pN])', array_keys($places))).'/iu';
        $found = array_combine(array_map(fn ($value) => mb_strtolower((string) $value), array_keys($places)), $places);

        return [
            'hide' => fn (string $text) => (string) preg_replace_callback($pattern, fn (array $match) => $found[mb_strtolower($match[0])] ?? $match[0], $text),
            'show' => fn (string $text) => strtr($text, $details),
            'known' => array_values(array_intersect(array_keys(self::PLACES), $values->keys()->push('addressed_to')->all())),
        ];
    }

    public function nameOf(Workspace $workspace, User $person): string
    {
        return EmployeeRecord::query()->where('workspace_id', $workspace->id)->where('user_id', $person->id)->first()?->legal_name ?: $person->name;
    }

    /** Whether a text says what someone earns, also when nobody used a place for it. */
    public function saysPayOf(Workspace $workspace, User $person, string $text): bool
    {
        $digits = fn (string $written) => preg_replace('/(?<=\d)[,\s\x{a0}](?=\d)/u', '', $written);

        return collect($this->pay($workspace, $person))
            ->map(fn (string $pay) => preg_match('/\d[\d,.]*/', $pay, $found) ? preg_replace('/\.0+$/', '', $digits($found[0])) : null)
            ->filter()
            ->contains(fn (string $amount) => (bool) preg_match('/(?<![\d.])'.preg_quote($amount, '/').'(?!\d)/', $digits($text)));
    }

    /** @return array<string, string|null> */
    private function values(Workspace $workspace, User $person, ?string $addressedTo, bool $withPay): array
    {
        $record = EmployeeRecord::query()->where('workspace_id', $workspace->id)->where('user_id', $person->id)->first();
        $departure = Departure::query()->where('workspace_id', $workspace->id)->where('user_id', $person->id)->where('status', '!=', Departure::RETURNED)->latest('id')->first();
        $day = fn ($date) => $date?->format('j F Y');

        return [
            'name' => $this->nameOf($workspace, $person),
            'job_title' => $person->title,
            'department' => $record?->department,
            'employee_number' => $record?->employee_number,
            'nationality' => $record?->nationality,
            'passport_number' => $record?->passport_number,
            'national_id' => $record?->national_id,
            'start_date' => $day($record?->hired_on),
            'probation_end' => $day($record?->probation_ends_on),
            'contract_end' => $day($record?->contract_ends_on),
            'last_day' => $day($departure?->last_day ?? $record?->left_on),
            'company' => $workspace->name,
            'today' => $day(now()->timezone($workspace->timezone)),
            'addressed_to' => $addressedTo ?: 'whom it may concern',
            ...($withPay ? $this->pay($workspace, $person) : []),
        ];
    }

    /** @return array<string, string> */
    private function pay(Workspace $workspace, User $person): array
    {
        if (! PayrollSetting::for($workspace)->enabled) {
            return [];
        }
        $today = now()->timezone($workspace->timezone)->toDateString();
        $terms = PayTerm::query()->where('workspace_id', $workspace->id)->where('user_id', $person->id)->orderBy('effective_from')->get()
            ->last(fn (PayTerm $term) => $term->effective_from->toDateString() <= $today);
        if (! $terms) {
            return [];
        }
        $each = ['monthly' => 'a month', 'daily' => 'a day', 'hourly' => 'an hour'][$terms->basis];
        $pay = ['basic_pay' => Money::format($terms->amount, $terms->currency).' '.$each];
        // By the day or the hour there is no month that is always the same.
        if ($terms->basis === 'monthly') {
            $rates = Payroll::query()->where('workspace_id', $workspace->id)->whereNotNull('rates')->latest('id')->first()?->rates ?? [];
            $pay['total_pay'] = Money::format($this->builder->imagined($this->builder->context($workspace), $rates, $terms, $today)['totals']['earnings'], $terms->currency).' a month';
        }

        return $pay;
    }
}

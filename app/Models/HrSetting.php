<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Whether a company uses HR management here, which parts of it, and how each is set up. */
class HrSetting extends Model
{
    public const DASHBOARD = 'dashboard';

    public const REMINDERS = 'reminders';

    public const LETTERS = 'letters';

    public const OFFBOARDING = 'offboarding';

    public const GRATUITY = 'gratuity';

    /** Each can be turned on and off by itself. resources/js/lib/hr.js has the words. */
    public const FEATURES = [self::DASHBOARD, self::REMINDERS, self::LETTERS, self::OFFBOARDING, self::GRATUITY];

    /** How a letter is printed: with a strip of colour, centred between lines like a classic one, or with nothing around it. */
    public const LOOKS = ['modern', 'classic', 'plain'];

    /** How many days before a date people are told. The day itself always counts. */
    public const REMIND_DAYS = [90, 60, 30];

    /** What most companies go through when someone leaves, until a company writes its own list. */
    public const CHECKLIST = [
        'Work handed over to the department',
        'Laptop and computer equipment returned',
        'Mobile phone and SIM card returned',
        'Access cards and office keys returned',
        'Uniform and other company property returned',
        'Advances and loans settled',
        'Company accounts and system access closed',
        'Final settlement approved',
    ];

    protected $fillable = ['workspace_id', 'enabled', 'features', 'remind_days', 'remind_people', 'checklist', 'letter_prefix', 'next_letter', 'letter_look', 'templates_made'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean', 'features' => 'array', 'remind_days' => 'array', 'remind_people' => 'boolean',
            'checklist' => 'array', 'next_letter' => 'integer', 'templates_made' => 'boolean',
        ];
    }

    /** What a company has before anyone saved anything: off, and with every part once it is turned on. */
    public static function for(Workspace $workspace): self
    {
        return self::query()->where('workspace_id', $workspace->id)->first() ?? new self([
            'workspace_id' => $workspace->id,
            'enabled' => false,
            'features' => self::FEATURES,
            'remind_people' => true,
            'letter_prefix' => 'HR-',
            'next_letter' => 1,
            'letter_look' => 'modern',
            'templates_made' => false,
        ]);
    }

    public function has(string $feature): bool
    {
        return $this->enabled && in_array($feature, $this->features, true);
    }

    /** @return list<int> most days first */
    public function remindDays(): array
    {
        return $this->remind_days ?? self::REMIND_DAYS;
    }

    /** @return list<string> */
    public function checklist(): array
    {
        return $this->checklist ?? self::CHECKLIST;
    }
}

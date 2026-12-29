<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What one workspace keeps about one employee. Another workspace has its own. */
class EmployeeRecord extends Model
{
    public const EMPLOYMENT_TYPES = ['full_time', 'part_time', 'contract', 'intern'];

    public const GENDERS = ['female', 'male', 'other'];

    public const MARITAL_STATUSES = ['single', 'married', 'divorced', 'widowed'];

    public const DATES = [
        'hired_on', 'probation_ends_on', 'contract_ends_on', 'date_of_birth',
        'national_id_expires_on', 'passport_expires_on', 'visa_expires_on',
    ];

    /** Dates someone has to act on before they pass. */
    public const EXPIRIES = [
        'contract_ends_on' => 'Contract',
        'national_id_expires_on' => 'National ID',
        'passport_expires_on' => 'Passport',
        'visa_expires_on' => 'Visa',
    ];

    public const FIELDS = [
        'employee_number', 'department', 'employment_type', 'manager_id',
        'legal_name', 'gender', 'marital_status', 'nationality',
        'phone', 'personal_email', 'address',
        'emergency_name', 'emergency_relation', 'emergency_phone',
        'national_id', 'passport_number', 'visa_number',
        ...self::DATES,
    ];

    /**
     * What people keep up to date themselves, ID and visa included: they hold the papers and renew
     * them. The rest is what the company agreed with them, their legal name and date of birth, and
     * stays with whoever looks after employee details. A new field is locked until it is added here.
     */
    public const OWN_FIELDS = [
        'gender', 'marital_status', 'nationality',
        'phone', 'personal_email', 'address',
        'emergency_name', 'emergency_relation', 'emergency_phone',
        'national_id', 'passport_number', 'visa_number',
        'national_id_expires_on', 'passport_expires_on', 'visa_expires_on',
    ];

    /** `left_on` is written when someone leaves the workspace and cleared when they are back. It is not a detail to edit. */
    protected $fillable = ['workspace_id', 'user_id', 'left_on', ...self::FIELDS];

    protected function casts(): array
    {
        return [
            'manager_id' => 'integer',
            'address' => 'encrypted',
            'national_id' => 'encrypted',
            'passport_number' => 'encrypted',
            'visa_number' => 'encrypted',
            'left_on' => 'date',
            ...array_fill_keys(self::DATES, 'date'),
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, mixed> */
    public function details(): array
    {
        return collect(self::FIELDS)
            ->mapWithKeys(fn (string $field) => [
                $field => in_array($field, self::DATES, true) ? $this->{$field}?->toDateString() : $this->{$field},
            ])
            ->all();
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One day of approved leave. In half days: `units` off, of which `paid_units` came out of the quota. */
class LeaveDay extends Model
{
    public const FULL = 2;

    public const HALF = 1;

    protected $fillable = ['leave_request_id', 'workspace_id', 'user_id', 'leave_type_id', 'date', 'units', 'paid_units'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'date' => 'date',
            'units' => 'integer',
            'paid_units' => 'integer',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(LeaveRequest::class, 'leave_request_id');
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class, 'leave_type_id');
    }

    /**
     * For attendance, which only the person and whoever may see their attendance read.
     *
     * @return array{type: string, half: ?string, pay: string}
     */
    public function forAttendance(): array
    {
        return [
            'type' => $this->type->name,
            'half' => $this->request->half,
            'pay' => match ($this->paid_units) {
                0 => 'unpaid',
                $this->units => 'paid',
                default => 'half paid',
            },
        ];
    }

    /** What is left of a working day of this many minutes. */
    public static function minutesLeft(int $standard, int $units): int
    {
        return $standard - intdiv($standard * $units, self::FULL);
    }
}

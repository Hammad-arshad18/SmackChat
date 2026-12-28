<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Office hours between two dates, both included, in place of the normal ones. Two never share a date. */
class SpecialHours extends Model
{
    protected $table = 'special_hours';

    protected $fillable = ['workspace_id', 'name', 'starts_on', 'ends_on', 'work_start', 'work_end', 'break_allowance_minutes'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'break_allowance_minutes' => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** Asked for every day of a team's year, so without making dates of the columns. */
    public function covers(string $date): bool
    {
        return substr((string) $this->attributes['starts_on'], 0, 10) <= $date && $date <= substr((string) $this->attributes['ends_on'], 0, 10);
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'starts_on' => $this->starts_on->toDateString(),
            'ends_on' => $this->ends_on->toDateString(),
            'work_start' => substr($this->work_start, 0, 5),
            'work_end' => substr($this->work_end, 0, 5),
            'break_allowance_minutes' => $this->break_allowance_minutes,
        ];
    }
}

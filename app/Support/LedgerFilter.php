<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** Which attendance days someone asked for. `people` null is everyone they may see. */
final readonly class LedgerFilter
{
    /** What `status` can be. The last two are marks on a day, whatever its status. */
    public const STATUSES = ['open', 'on_break', 'completed', 'missing_checkout', 'needs_review'];

    /** @param  list<int>|null  $people */
    public function __construct(
        public Carbon $from,
        public Carbon $to,
        public ?array $people = null,
        public ?string $status = null,
    ) {}

    public function wholeMonth(): bool
    {
        return $this->from->isSameDay($this->from->copy()->startOfMonth()) && $this->to->isSameDay($this->from->copy()->endOfMonth());
    }

    /** `2026-11`, or `2026-11-03_2026-11-09`. */
    public function period(): string
    {
        return $this->wholeMonth() ? $this->from->format('Y-m') : $this->from->toDateString().'_'.$this->to->toDateString();
    }
}

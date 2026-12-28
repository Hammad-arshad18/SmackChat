<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Whether people ask for office supplies here, who approves, and how the requests are numbered. */
class SupplySetting extends Model
{
    /** What most offices ask for, until the company writes its own list. */
    public const USUAL_ITEMS = [
        'Coffee', 'Coffee creamer', 'Black tea', 'Green tea', 'Sugar', 'Sweets', 'Tissue box', 'Kitchen tissue',
        'Hand soap', 'Dish soap', 'Air freshener', 'Garbage bags', 'Cleaning supplies',
    ];

    protected $fillable = ['workspace_id', 'enabled', 'approver_id', 'prefix', 'next_number', 'cashier', 'currency', 'usual_items'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'approver_id' => 'integer', 'next_number' => 'integer', 'cashier' => 'boolean', 'usual_items' => 'array'];
    }

    /** What a company has before anyone saved anything: off, in the currency of its payroll. */
    public static function for(Workspace $workspace): self
    {
        return self::query()->where('workspace_id', $workspace->id)->first() ?? new self([
            'workspace_id' => $workspace->id,
            'enabled' => false,
            'prefix' => 'SR-',
            'next_number' => 1,
            'cashier' => true,
            'currency' => PayrollSetting::for($workspace)->currency,
        ]);
    }

    /** @return list<string> */
    public function usualItems(): array
    {
        return $this->usual_items ?? self::USUAL_ITEMS;
    }
}

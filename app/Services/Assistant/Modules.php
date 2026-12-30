<?php

namespace App\Services\Assistant;

use App\Models\AssetSetting;
use App\Models\HrSetting;
use App\Models\PayrollSetting;
use App\Models\SupplySetting;
use App\Models\Workspace;

/**
 * The parts of SmackChat a company turns on by itself, as far as the assistant has tools for them.
 * A tool of a part that is off does not exist: the owner has every permission also then.
 */
class Modules
{
    public const PAYROLL = 'payroll';

    public const ASSETS = 'assets';

    public const SUPPLIES = 'supplies';

    public const LETTERS = 'letters';

    /** @var array<int, list<string>> */
    private array $on = [];

    public function has(Workspace $workspace, string $module): bool
    {
        return in_array($module, $this->on($workspace), true);
    }

    /** @return list<string> */
    public function on(Workspace $workspace): array
    {
        return $this->on[$workspace->id] ??= array_keys(array_filter([
            self::PAYROLL => PayrollSetting::for($workspace)->enabled,
            self::ASSETS => AssetSetting::for($workspace)->enabled,
            self::SUPPLIES => SupplySetting::for($workspace)->enabled,
            self::LETTERS => HrSetting::for($workspace)->has(HrSetting::LETTERS),
        ]));
    }

    /**
     * Where things are in the app, for an answer to link to. Only pages everyone has, and those of
     * the parts that are on.
     *
     * @return array<string, string>
     */
    public function pages(Workspace $workspace): array
    {
        $at = fn (string $path = '') => "/w/{$workspace->slug}{$path}";
        $names = [self::PAYROLL => 'Your pay', self::ASSETS => 'Your items', self::SUPPLIES => 'Supplies', self::LETTERS => 'HR letters'];
        $pages = [
            'Today' => $at(),
            'Attendance' => $at('/attendance'),
            'Leave' => $at('/leave'),
            'People' => $at('/members'),
            'Approvals' => $at('/approvals'),
            'Settings' => $at('/settings'),
        ];

        foreach ($this->on($workspace) as $module) {
            $pages[$names[$module]] = self::page($workspace, $module);
        }

        return $pages;
    }

    public static function page(Workspace $workspace, string $module): string
    {
        return "/w/{$workspace->slug}".match ($module) {
            self::PAYROLL => '/payroll?tab=mine',
            self::ASSETS => '/assets?tab=mine',
            self::SUPPLIES => '/supplies',
            self::LETTERS => '/hr?tab=letters',
        };
    }
}

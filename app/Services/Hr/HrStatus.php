<?php

namespace App\Services\Hr;

use App\Models\HrSetting;
use App\Models\PayrollSetting;
use App\Models\Workspace;

/** What every open tab knows of HR management: which parts of it are on. */
class HrStatus
{
    /** @return array{enabled: bool, features: list<string>} */
    public function status(Workspace $workspace): array
    {
        $settings = HrSetting::for($workspace);

        return [
            'enabled' => $settings->enabled,
            'features' => array_values(array_filter(
                HrSetting::FEATURES,
                // An estimate needs salaries, and those are in Payroll.
                fn (string $feature) => $settings->has($feature) && ($feature !== HrSetting::GRATUITY || PayrollSetting::for($workspace)->enabled),
            )),
        ];
    }
}

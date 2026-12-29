<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\HandlesHr;
use App\Models\HrSetting;
use App\Models\PayrollSetting;
use App\Models\User;
use App\Services\Hr\Expiries;
use App\Services\Hr\Overview;
use App\Services\Hr\People;
use App\Services\Payroll\LeavingEstimate;
use App\Support\Permissions;
use Illuminate\Http\Request;

/** The pages of HR that only read: the dashboard, what expires, and what leaving would pay. */
class HrController extends ApiController
{
    use HandlesHr;

    public function overview(Request $request, Overview $overview)
    {
        $this->allowed($request, HrSetting::DASHBOARD, Permissions::HR_DASHBOARD);

        return response()->json($overview->of($this->workspace($request), $this->membership($request)));
    }

    public function expiries(Request $request, Expiries $expiries)
    {
        $settings = $this->allowed($request, HrSetting::REMINDERS, Permissions::EMPLOYEES_VIEW);
        $within = (int) ($request->validate(['within' => ['nullable', 'integer', 'between:0,730']])['within'] ?? 90);
        $workspace = $this->workspace($request);
        $documents = $this->membership($request)->allows(Permissions::EMPLOYEES_DOCUMENTS);
        $rows = $expiries->all($workspace, $documents)->filter(fn (array $row) => $row['days'] <= $within)->values();
        $people = User::query()->whereKey($rows->pluck('user_id')->unique()->all())->get()->keyBy('id');

        return response()->json([
            'within' => $within,
            // Otherwise only the dates of their details are here.
            'sees_documents' => $documents,
            'remind_days' => $settings->remindDays(),
            'rows' => $rows->map(fn (array $row) => ['key' => $row['user_id'].'-'.$row['source'], 'user' => People::present($people[$row['user_id']]), 'label' => $row['label'], 'on' => $row['on'], 'days' => $row['days'], 'document' => $row['document']]),
        ]);
    }

    public function gratuity(Request $request, LeavingEstimate $estimate)
    {
        $on = $this->day($request);
        $workspace = $this->workspace($request);
        if (! $estimate->isSetUp($workspace)) {
            return response()->json(['on' => $on, 'set_up' => false, 'people' => [], 'totals' => [], 'no_salary' => []]);
        }
        $all = $estimate->everyone($workspace, $on);
        $users = User::query()->whereKey($all['people']->pluck('user_id')->all())->get()->keyBy('id');

        return response()->json([...$all, 'on' => $on, 'set_up' => true, 'people' => $all['people']->map(fn (array $row) => [...$row, 'user' => People::present($users[$row['user_id']])])]);
    }

    public function gratuityOf(Request $request, string $workspace, User $user, LeavingEstimate $estimate)
    {
        $on = $this->day($request);
        $this->employee($request, $user->id);
        $model = $this->workspace($request);

        return response()->json([
            'on' => $on,
            'set_up' => $estimate->isSetUp($model),
            'user' => People::present($user),
            'estimate' => $estimate->one($model, $user, $on),
        ]);
    }

    /** What people earn is only for those who see payroll, and it is there only while payroll is on. */
    private function day(Request $request): string
    {
        $this->allowed($request, HrSetting::GRATUITY, Permissions::PAYROLL_VIEW);
        abort_unless(PayrollSetting::for($this->workspace($request))->enabled, 404, 'Payroll is not turned on.');

        return $request->validate(['on' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01']])['on']
            ?? now()->timezone($this->workspace($request)->timezone)->toDateString();
    }
}

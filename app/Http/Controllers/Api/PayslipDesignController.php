<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RunsPayroll;
use App\Models\AssistantSetting;
use App\Models\AssistantUsage;
use App\Models\PayslipDesign;
use App\Services\Assistant\ProviderFailure;
use App\Services\AuditLogger;
use App\Services\FileStore;
use App\Services\Payroll\Letterhead;
use App\Services\Payroll\PayrollNotices;
use App\Services\Payroll\PayslipDesigner;
use App\Services\Payroll\PayslipPdf;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** The company's letterhead under its payslips. Nothing changes on a payslip until someone chose to use it. */
class PayslipDesignController extends ApiController
{
    use RunsPayroll;

    public function __construct(private FileStore $files, private AuditLogger $audit, private PayrollNotices $notices) {}

    public function show(Request $request)
    {
        $this->allowed($request, Permissions::PAYROLL_SETUP);
        $setting = AssistantSetting::for($this->workspace($request));

        return response()->json([
            'designs' => $this->mine($request)->orderByDesc('active')->get()->map(fn (PayslipDesign $design) => $design->present()),
            'ai' => [...$setting->status(), 'sees' => (bool) ($setting->modelInfo()['sees'] ?? false)],
        ]);
    }

    /** One page as a picture: the browser makes it from a PDF. It waits next to the one in use. */
    public function store(Request $request, Letterhead $letterhead)
    {
        $this->allowed($request, Permissions::PAYROLL_SETUP);
        $request->validate(['letterhead' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:10240']], ['letterhead.mimes' => 'Use a PDF, JPG or PNG.']);
        $page = $letterhead->read($request->file('letterhead')->getRealPath());
        $workspace = $this->workspace($request);

        $design = new PayslipDesign(['workspace_id' => $workspace->id, 'active' => false, 'paper' => $page['paper'], 'measured' => $page['measured'], 'created_by' => $request->user()->id]);
        $design->design = ['top' => 50, 'bottom' => 28, 'left' => 16, 'right' => 16, 'accent' => $page['accent'], 'font' => 'sans', 'look' => 'filled', 'title' => 'right', 'company' => false];
        $design->design = $design->changed($page['measured'] ?? []);
        $design->fill(['disk' => $this->files->diskFor($workspace), 'path' => FileStore::newPath($design->folder(), 'jpg')]);

        $file = tempnam(sys_get_temp_dir(), 'letterhead');
        try {
            file_put_contents($file, $page['jpeg']);
            $this->files->keep($design->disk, $design->path, new UploadedFile($file, 'letterhead.jpg', 'image/jpeg', null, true), 'image/jpeg', fn () => $design->save());
        } finally {
            unlink($file);
        }
        $this->forget($this->mine($request)->where('active', false)->whereKeyNot($design->id)->get());

        return $this->show($request)->setStatusCode(201);
    }

    /** The company's own AI looks at the letterhead. It counts as one of the person's messages for the day. */
    public function ask(Request $request, string $workspace, PayslipDesign $design, PayslipDesigner $designer)
    {
        $this->allowed($request, Permissions::PAYROLL_SETUP);
        $this->own($request, $design);
        $data = $request->validate(['wish' => ['nullable', 'string', 'max:300']]);
        $model = $this->workspace($request);
        $setting = AssistantSetting::for($model);
        abort_unless($setting->works(), 422, 'Turn on '.config('smackchat.assistant.name').' in Settings first, with your own API key.');

        $lock = Cache::lock("payslip-design:{$model->id}", 200);
        abort_unless($lock->get(), 409, 'A design is being made already.');
        try {
            $usage = AssistantUsage::query()->createOrFirst(['workspace_id' => $model->id, 'user_id' => $request->user()->id, 'day' => now()->timezone($model->timezone)->toDateString()])->refresh();
            abort_unless(AssistantUsage::query()->whereKey($usage->id)->where('messages', '<', $setting->daily_messages)->increment('messages'), 429, "You have used your {$setting->daily_messages} messages for today. You can go on tomorrow.");
            set_time_limit(220);

            // Not saved: whoever asked looks at it first.
            return response()->json(['design' => $designer->design($setting, $usage, $design, $this->picture($design), $data['wish'] ?? null)]);
        } catch (ProviderFailure $failure) {
            abort(422, $failure->getMessage());
        } finally {
            $lock->release();
        }
    }

    /** A made-up payslip, with changes that are not saved yet. */
    public function preview(Request $request, string $workspace, PayslipDesign $design, PayslipPdf $pdf)
    {
        $settings = $this->allowed($request, Permissions::PAYROLL_SETUP);
        $this->own($request, $design);
        $design->design = $design->changed($this->input($request));

        return response($pdf->sample($this->workspace($request), $settings->currency, $design, $this->picture($design)), 200, [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Saves it and uses it for every payslip that is opened from now on. */
    public function activate(Request $request, string $workspace, PayslipDesign $design)
    {
        $this->allowed($request, Permissions::PAYROLL_SETUP);
        $this->own($request, $design);
        $input = $this->input($request);
        $before = DB::transaction(function () use ($request, $design, $input) {
            $this->settings($request)->newQuery()->where('workspace_id', $design->workspace_id)->lockForUpdate()->first();
            $before = $this->mine($request)->where('active', true)->whereKeyNot($design->id)->get();
            PayslipDesign::query()->whereKey($before->modelKeys())->update(['active' => false]);
            $design->update(['active' => true, 'design' => $design->changed($input)]);

            return $before;
        });
        $this->forget($before);
        $this->audit->record('payroll.payslip_design_used', $this->workspace($request), $request->user(), [], $design, $request);
        $this->notices->changed($this->workspace($request));

        return $this->show($request);
    }

    public function destroy(Request $request, string $workspace, PayslipDesign $design)
    {
        $this->allowed($request, Permissions::PAYROLL_SETUP);
        $this->own($request, $design);
        $this->forget([$design]);
        if ($design->active) {
            $this->audit->record('payroll.payslip_design_removed', $this->workspace($request), $request->user(), [], null, $request);
            $this->notices->changed($this->workspace($request));
        }

        return $this->show($request);
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        return $request->validate([
            ...collect(PayslipDesign::MARGINS)->map(fn (array $range) => ['sometimes', 'integer', 'between:'.implode(',', $range)])->all(),
            'accent' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'font' => ['sometimes', Rule::in(PayslipDesign::FONTS)],
            'look' => ['sometimes', Rule::in(PayslipDesign::LOOKS)],
            'title' => ['sometimes', Rule::in(PayslipDesign::TITLES)],
            'company' => ['sometimes', 'boolean'],
        ]);
    }

    private function picture(PayslipDesign $design): string
    {
        return $this->files->contents($design->disk, $design->path) ?? abort(422, 'The letterhead is not there any more. Upload it again.');
    }

    private function mine(Request $request)
    {
        return PayslipDesign::query()->where('workspace_id', $this->workspace($request)->id);
    }

    private function own(Request $request, PayslipDesign $design): void
    {
        abort_unless($design->workspace_id === $this->workspace($request)->id, 404);
    }

    /** @param  iterable<PayslipDesign>  $designs */
    private function forget(iterable $designs): void
    {
        foreach ($designs as $design) {
            $design->delete();
            $this->files->eraseOrRemember($design->disk, $design->path, $design->workspace_id);
        }
    }
}

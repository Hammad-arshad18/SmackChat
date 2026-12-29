<?php

namespace Tests\Feature;

use App\Models\AssistantSetting;
use App\Models\AssistantUsage;
use App\Models\Payslip;
use App\Models\PayslipDesign;
use App\Models\User;
use App\Services\Assistant\ProviderFailure;
use App\Services\WorkspaceProvisioner;
use App\Support\Colour;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Tests\Support\PayrollOffice;
use Tests\Support\ScriptedModel;
use Tests\TestCase;

/** Payslips on the company's letterhead, laid out by hand, by what was measured, or by the company's own AI. */
class PayslipDesignTest extends TestCase
{
    use PayrollOffice, RefreshDatabase;

    private const DESIGN = ['top' => 60, 'bottom' => 30, 'left' => 20, 'right' => 18, 'accent' => '#aa3311', 'font' => 'serif', 'look' => 'lined', 'title' => 'left', 'company' => false];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->openPayroll();
    }

    public function test_the_empty_part_of_a_letterhead_and_its_colour_are_measured(): void
    {
        // A header down to 40 mm, a footer from 280 mm, a bar of 10 mm at the left and a faint watermark.
        $design = $this->upload([[0, 0, 210, 40, 0x103A7A], [0, 280, 210, 297, 0x103A7A], [0, 0, 10, 297, 0x103A7A], [60, 120, 150, 180, 0xEEF2F0]])->assertCreated()->json('designs.0');
        $this->assertFalse($design['active']);
        $this->assertSame('a4', $design['paper']);
        $this->assertEqualsWithDelta(46, $design['design']['top'], 1);
        $this->assertEqualsWithDelta(20, $design['design']['bottom'], 1);
        $this->assertEqualsWithDelta(17, $design['design']['left'], 1);
        $this->assertSame(14, $design['design']['right']);
        [$r, $g, $b] = array_map('hexdec', str_split(ltrim($design['design']['accent'], '#'), 2));
        $this->assertTrue($b > $g && $g > $r, 'Blue, whatever JPEG made of it.');

        $this->upload([], 1700, 2200)->assertJsonPath('designs.0.paper', 'letter');
        // Printed right through the middle: nothing to go by, so it says so to the AI and starts from the usual.
        $this->upload([[20, 60, 190, 70, 0], [20, 150, 190, 160, 0], [20, 230, 190, 240, 0]])->assertJsonPath('designs.0.design.top', 50);
        $this->assertNull(PayslipDesign::query()->sole()->measured);
        $this->assertCount(1, Storage::disk('local')->allFiles('letterheads'), 'Only the newest one waits.');
    }

    public function test_what_is_no_letterhead_is_refused(): void
    {
        $this->upload([], 2000, 1400)->assertUnprocessable()->assertJsonPath('errors.letterhead.0', 'The letterhead has to be one whole upright page, A4 or US Letter.');
        $this->upload([], 210, 297)->assertUnprocessable();
        $this->upload([[0, 0, 210, 297, 0x202020]])->assertUnprocessable()->assertJsonPath('errors.letterhead.0', 'The page has to be light enough to read dark text on.');
        $this->send(UploadedFile::fake()->createWithContent('letterhead.jpg', '<?php echo 1;'))->assertUnprocessable();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_ai_gets_the_letterhead_and_nothing_about_people(): void
    {
        $model = $this->assistant();
        $this->salary($this->worker, 420_000);
        $id = $this->upload([[0, 0, 210, 40, 0x103A7A]])->json('designs.0.id');
        $model->calls('set_design', [...self::DESIGN, 'top' => 10, 'accent' => 'red; }', 'look' => 'neon', 'html' => '<script>']);

        $answer = $this->ask($id, 'Keep it calm')->assertOk()->json('design');
        // Never over what is printed, and nothing that is not one of the choices.
        $this->assertEqualsWithDelta(46, $answer['top'], 1);
        $this->assertSame(['serif', 'filled', 'left'], [$answer['font'], $answer['look'], $answer['title']]);
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $answer['accent']);
        $this->assertArrayNotHasKey('html', $answer);
        $this->assertSame('sans', PayslipDesign::query()->sole()->design['font'], 'Not kept before someone chose it.');

        $asked = $model->asked[0];
        $this->assertCount(1, $asked->history);
        $this->assertStringStartsWith("\xFF\xD8", base64_decode($asked->history[0]['image']));
        $this->assertStringContainsString('Keep it calm', $asked->history[0]['text']);
        $said = $asked->system.$asked->history[0]['text'].json_encode($asked->tools);
        foreach (['Wade', 'Northwind', '420000', '4,200', $this->owner->email] as $private) {
            $this->assertStringNotContainsString($private, $said);
        }
        $this->assertSame([1, 100], AssistantUsage::query()->get(['messages', 'input_tokens'])->map(fn ($usage) => [$usage->messages, $usage->input_tokens])->first());
    }

    public function test_a_model_without_eyes_goes_by_the_measurements(): void
    {
        $model = $this->assistant('opencode', 'deepseek-v4.1-flash');
        $id = $this->upload([[0, 0, 210, 40, 0x103A7A]])->json('designs.0.id');
        $model->calls('set_design', self::DESIGN);
        $this->ask($id)->assertOk()->assertJsonPath('design.top', 60);
        $this->assertArrayNotHasKey('image', $model->asked[0]->history[0]);
        $this->assertStringContainsString('smallest_margins_mm_measured', $model->asked[0]->history[0]['text']);

        // One that should see, on an account that takes no pictures.
        $model = $this->assistant();
        $model->fails(new ProviderFailure('No.', 400))->calls('set_design', self::DESIGN);
        $this->ask($id)->assertOk();
        $this->assertSame([true, false], array_map(fn ($request) => isset($request->history[0]['image']), $model->asked));
    }

    public function test_an_ai_that_fails_is_off_or_used_up_changes_nothing(): void
    {
        $id = $this->upload([])->json('designs.0.id');
        $this->ask($id)->assertUnprocessable();
        $this->as($this->owner, 'GET', 'designs')->assertJsonPath('ai.enabled', false);

        $model = $this->assistant();
        $model->fails(ProviderFailure::fromStatus('Claude', 401))->says('I would rather talk.');
        $this->ask($id)->assertUnprocessable()->assertJsonPath('message', 'Claude did not accept the API key.');
        $this->ask($id)->assertUnprocessable();
        AssistantSetting::query()->update(['daily_messages' => 2]);
        $this->ask($id)->assertTooManyRequests();
    }

    public function test_payslips_are_on_it_once_it_is_chosen_and_plain_after_it_is_removed(): void
    {
        $this->salary($this->worker, 420_000);
        $payroll = $this->draft();
        $seen = [];
        View::composer('payslip', function ($view) use (&$seen) {
            $seen = $view->getData();
        });
        $slip = fn () => $this->actingAs($this->owner)->get($this->path("payslips/{$this->slipOf($payroll, $this->worker)['ref']}/pdf"))->assertOk();

        $id = $this->upload([])->json('designs.0.id');
        $slip();
        $this->assertNull($seen['letterhead']);

        $preview = $this->as($this->owner, 'POST', "designs/$id/preview", self::DESIGN)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $preview->getContent());
        $this->assertSame(['Sample Employee', 60], [$seen['slip']->name, $seen['design']['top']]);
        $this->assertSame($seen['net'], $seen['sides'][0]['total'] - $seen['sides'][1]['total']);
        $this->assertSame(['late', 'unpaid-leave'], array_keys($seen['calendar']['legend']), 'The sample shows the calendar too.');
        $this->assertSame(1, Payslip::query()->count(), 'The sample is nobody.');

        $this->as($this->owner, 'POST', "designs/$id/use", self::DESIGN)->assertOk()->assertJsonPath('designs.0.active', true)->assertJsonPath('designs.0.design', self::DESIGN);
        $slip();
        $this->assertStringStartsWith('data:image/jpeg;base64,', $seen['letterhead']);
        $this->assertSame(['Wade Watts', 'serif'], [$seen['slip']->name, $seen['design']['font']]);

        // A new one waits beside it, and takes its place when it is chosen.
        $next = $this->upload([[0, 0, 210, 20, 0]])->assertJsonCount(2, 'designs')->json('designs.1.id');
        $this->as($this->owner, 'POST', "designs/$next/use", [])->assertJsonCount(1, 'designs')->assertJsonPath('designs.0.id', $next);
        $this->assertCount(1, Storage::disk('local')->allFiles('letterheads'));

        $this->as($this->owner, 'DELETE', "designs/$next")->assertOk()->assertJsonCount(0, 'designs');
        $slip();
        $this->assertNull($seen['letterhead']);
        $this->assertSame([], Storage::disk('local')->allFiles('letterheads'));
    }

    public function test_only_whoever_sets_up_payroll_changes_it_and_only_their_own(): void
    {
        $id = $this->upload([])->json('designs.0.id');
        $this->give([Permissions::PAYROLL_VIEW], $this->accountant);
        foreach ([$this->worker, $this->admin, $this->accountant] as $person) {
            $this->as($person, 'GET', 'designs')->assertForbidden();
            $this->as($person, 'POST', "designs/$id/use")->assertForbidden();
            $this->as($person, 'POST', "designs/$id/preview")->assertForbidden();
            $this->as($person, 'DELETE', "designs/$id")->assertForbidden();
        }

        $stranger = User::factory()->create();
        $theirs = app(WorkspaceProvisioner::class)->create($stranger, 'Elsewhere', 'UTC');
        $address = "/api/workspaces/$theirs->slug/payroll";
        $this->actingAs($stranger)->putJson("$address/settings", ['enabled' => true])->assertOk();
        foreach (['ask', 'preview', 'use'] as $step) {
            $this->postJson("$address/designs/$id/$step")->assertNotFound();
        }
        $this->deleteJson("$address/designs/$id")->assertNotFound();
        $this->as($this->owner, 'POST', "designs/$id/use", ['accent' => 'red; }'])->assertUnprocessable();
        $this->as($this->owner, 'POST', "designs/$id/use", ['top' => 500])->assertUnprocessable();
    }

    public function test_margins_always_leave_room_and_a_light_colour_is_made_readable(): void
    {
        $design = new PayslipDesign(['paper' => 'a4', 'design' => self::DESIGN]);
        $wide = $design->changed(['top' => 150, 'bottom' => 90]);
        $this->assertGreaterThanOrEqual(PayslipDesign::ROOM, 297 - $wide['top'] - $wide['bottom']);
        $this->assertSame(self::DESIGN, $design->changed(['top' => 'many', 'company' => 'yes', 'accent' => ['#ffffff']]));
        $this->assertSame('#103a7a', Colour::readable('#103a7a'));
        $this->assertLessThan(0.19, Colour::luminance(array_map('hexdec', str_split(ltrim(Colour::readable('#ffe066'), '#'), 2))));
    }

    // ---- helpers -----------------------------------------------------------------------------

    /** @param  list<array{int, int, int, int, int}>  $marks  left, top, right and bottom in millimetres of an A4 page, and a colour */
    private function upload(array $marks, int $width = 1050, int $height = 1485): TestResponse
    {
        $page = imagecreatetruecolor($width, $height);
        imagefill($page, 0, 0, 0xFFFFFF);
        foreach ($marks as [$left, $top, $right, $bottom, $colour]) {
            imagefilledrectangle($page, $left * 5, $top * 5, $right * 5, $bottom * 5, $colour);
        }
        ob_start();
        imagepng($page);

        return $this->send(UploadedFile::fake()->createWithContent('letterhead.png', (string) ob_get_clean()));
    }

    private function send(UploadedFile $file): TestResponse
    {
        return $this->actingAs($this->owner)->post($this->path('designs'), ['letterhead' => $file], ['Accept' => 'application/json']);
    }

    private function ask(int $id, ?string $wish = null): TestResponse
    {
        return $this->as($this->owner, 'POST', "designs/$id/ask", ['wish' => $wish]);
    }

    private function assistant(string $provider = 'claude', string $model = 'claude-haiku-5-5'): ScriptedModel
    {
        AssistantSetting::query()->updateOrCreate(['workspace_id' => $this->workspace->id], ['enabled' => true, 'provider' => $provider, 'model' => $model, 'daily_messages' => 50, 'api_keys' => [$provider => 'sk-test']]);

        return ScriptedModel::install();
    }

    private function path(string $path): string
    {
        return "/api/workspaces/{$this->workspace->slug}/payroll/{$path}";
    }
}

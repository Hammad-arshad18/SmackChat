<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetEvent;
use App\Models\AssetFile;
use App\Models\AuditEvent;
use App\Models\GatePass;
use App\Models\Office;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AblyPublisher;
use App\Services\WebPushNotifier;
use App\Services\WorkspaceProvisioner;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\TestCase;

/** Assets, who has them, and the gate passes they leave with. It is Monday 7 December 2026, noon in Dubai. */
class AssetsTest extends TestCase
{
    use RefreshDatabase;

    private const ALL_OF_IT = [Permissions::ASSETS_MANAGE, Permissions::ASSETS_ASSIGN, Permissions::ASSETS_PASSES, Permissions::ASSETS_PRICES];

    private User $owner;

    private User $keeper;

    private User $worker;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo('2026-12-07 08:00:00');
        $this->owner = User::factory()->create(['name' => 'Ada Lovelace']);
        $this->keeper = User::factory()->create(['name' => 'Lin Zhao']);
        $this->worker = User::factory()->create(['name' => 'Grace Hopper']);
        $provisioner = app(WorkspaceProvisioner::class);
        $this->workspace = $provisioner->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        $provisioner->admit($this->workspace, $this->keeper, 'member');
        $provisioner->admit($this->workspace, $this->worker, 'member');
        $this->actingAs($this->owner)->putJson($this->url('assets/settings'), ['enabled' => true, 'currency' => 'AED'])->assertOk()->assertJsonPath('enabled', true);
        $this->give(self::ALL_OF_IT);
    }

    public function test_an_asset_gets_a_tag_and_can_go_to_someone_at_once(): void
    {
        $this->add(['name' => 'Dell laptop', 'user_id' => $this->worker->id, 'price' => 450000, 'currency' => 'AED'])
            ->assertCreated()
            ->assertJsonPath('asset.tag', 'A-0001')
            ->assertJsonPath('asset.status', 'in_use')
            ->assertJsonPath('asset.holder.name', 'Grace Hopper')
            ->assertJsonPath('asset.price', 450000);
        $this->add(['name' => 'Old chair', 'tag' => 'CH-9'])->assertCreated()->assertJsonPath('asset.status', 'stock');
        $this->add(['name' => 'Phone'])->assertCreated()->assertJsonPath('asset.tag', 'A-0002');

        $this->add(['name' => 'Copy', 'tag' => 'CH-9'])->assertUnprocessable()->assertJsonValidationErrors('tag');
        $this->add(['name' => 'No currency', 'price' => 100])->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->add(['name' => 'Stranger', 'user_id' => User::factory()->create()->id])->assertUnprocessable()->assertJsonValidationErrors('user_id');
    }

    public function test_every_handover_stays_in_the_history(): void
    {
        $asset = $this->asset(['user_id' => $this->worker->id]);
        $this->act("assets/{$asset}/give", ['user_id' => $this->worker->id, 'on' => '2026-12-07'])->assertUnprocessable();
        $this->act("assets/{$asset}/give", ['user_id' => $this->owner->id, 'on' => '2026-12-08'])->assertUnprocessable()->assertJsonValidationErrors('on');
        $this->act("assets/{$asset}/give", ['user_id' => $this->owner->id, 'on' => '2026-12-07', 'note' => 'With the charger'])->assertOk()->assertJsonPath('asset.holder.name', 'Ada Lovelace');
        $this->act("assets/{$asset}/take-back", ['on' => '2026-12-07'])->assertOk()->assertJsonPath('asset.status', 'stock')->assertJsonPath('asset.holder', null);
        $this->act("assets/{$asset}/take-back", ['on' => '2026-12-07'])->assertConflict();

        $events = $this->getJson($this->url("assets/{$asset}"))->assertOk()->json('asset.events');
        $this->assertSame(['returned', 'given', 'given', 'added'], array_column($events, 'type'));
        $this->assertSame(['Ada Lovelace', 'Ada Lovelace', 'Grace Hopper', null], array_column($events, 'person'));
    }

    public function test_a_repair_goes_out_is_followed_up_and_comes_back_to_the_same_person(): void
    {
        $asset = $this->asset(['user_id' => $this->worker->id]);
        $this->actingAs($this->worker)->postJson($this->url("assets/{$asset}/problem"), ['problem' => 'The screen is broken'])->assertOk()->assertJsonPath('asset.problem', 'The screen is broken');

        $pass = $this->pass([$asset], ['contact' => 'Omar', 'phone' => '+971 4 000 0000', 'expected_on' => '2026-12-10'])
            ->assertCreated()->assertJsonPath('pass.number', 'GP-0001')->assertJsonPath('pass.status', 'out')->json('pass');
        $this->getJson($this->url("assets/{$asset}"))->assertJsonPath('asset.status', 'out')->assertJsonPath('asset.out.number', 'GP-0001')->assertJsonPath('asset.holder.name', 'Grace Hopper');
        // It cannot be handed out or leave a second time meanwhile.
        $this->act("assets/{$asset}/give", ['user_id' => $this->owner->id, 'on' => '2026-12-07'])->assertConflict();
        $this->pass([$asset])->assertConflict();
        $this->assertSame(1, GatePass::query()->count());
        // Grace sees that it is away, and not where or what it costs.
        $mine = $this->actingAs($this->worker)->getJson($this->url('assets/mine'))->assertOk()->assertJsonPath('assets.0.out', ['reason' => 'repair', 'expected_on' => '2026-12-10']);
        $this->assertStringNotContainsString('ABC Computers', $mine->getContent());

        $this->act("gate-passes/{$pass['ref']}/notes", ['note' => 'Waiting for the part'])->assertCreated()->assertJsonPath('pass.notes.0.note', 'Waiting for the part');
        $this->travelTo('2026-12-09 08:00:00');
        $this->receive($pass, ['outcome' => 'fixed', 'user_id' => $this->worker->id, 'cost' => 35000, 'currency' => 'AED'])
            ->assertOk()->assertJsonPath('pass.status', 'closed')->assertJsonPath('pass.items.0.cost', 35000);
        $this->receive($pass, ['outcome' => 'fixed'])->assertConflict();

        $after = $this->getJson($this->url("assets/{$asset}"))->assertOk()
            ->assertJsonPath('asset.status', 'in_use')
            ->assertJsonPath('asset.holder.name', 'Grace Hopper')
            ->assertJsonPath('asset.problem', null)
            ->assertJsonPath('asset.spent', [['currency' => 'AED', 'amount' => 35000]]);
        $this->assertSame(['came_back', 'note', 'went_out', 'problem', 'given', 'added'], array_column($after->json('asset.events'), 'type'));
    }

    public function test_an_asset_lists_every_gate_pass_as_it_went_for_it(): void
    {
        [$laptop, $chair] = [$this->asset(), $this->asset(['name' => 'Chair'])];
        $both = $this->pass([$laptop, $chair], ['expected_on' => '2026-12-10', 'note' => 'Both at once'])->assertCreated()->json('pass');
        $this->receive($both, ['outcome' => 'fixed', 'cost' => 35000, 'currency' => 'AED', 'note' => 'New screen'])->assertOk()->assertJsonPath('pass.status', 'out');
        $this->pass([$laptop], ['reason' => 'home', 'destination' => 'Home'])->assertCreated();

        $passes = $this->getJson($this->url("assets/{$laptop}"))->assertOk()->json('asset.passes');
        $this->assertSame(['GP-0002', 'GP-0001'], array_column($passes, 'number'));
        $this->assertSame([
            'ref' => $both['ref'], 'number' => 'GP-0001', 'reason' => 'repair', 'destination' => 'ABC Computers', 'carried_by' => 'Omar', 'issued_by' => 'Lin Zhao',
            'issued_on' => '2026-12-07', 'expected_on' => '2026-12-10', 'comes_back' => true, 'status' => 'out', 'note' => 'Both at once',
            'outcome' => 'fixed', 'settled_on' => '2026-12-07', 'cost' => 35000, 'currency' => 'AED', 'outcome_note' => 'New screen',
        ], $passes[1]);
        // The chair is still away on the same one.
        $this->getJson($this->url("assets/{$chair}"))->assertJsonPath('asset.passes.0.outcome', null)->assertJsonPath('asset.passes.0.cost', null);
    }

    public function test_something_that_was_not_fixed_keeps_its_problem_and_can_go_to_stock(): void
    {
        $asset = $this->asset(['user_id' => $this->worker->id]);
        $pass = $this->pass([$asset])->json('pass');
        $this->receive($pass, ['outcome' => 'back'])->assertUnprocessable();
        $this->receive($pass, ['outcome' => 'not_fixed', 'note' => 'No spare part'])->assertOk();

        $this->getJson($this->url("assets/{$asset}"))->assertJsonPath('asset.status', 'stock')->assertJsonPath('asset.holder', null)->assertJsonPath('asset.problem', 'No spare part');
        $this->deleteJson($this->url("assets/{$asset}/problem"))->assertOk()->assertJsonPath('asset.problem', null);
    }

    public function test_a_pass_with_several_assets_closes_with_the_last_one(): void
    {
        $assets = [$this->asset(), $this->asset(['name' => 'Printer']), $this->asset(['name' => 'Camera'])];
        $pass = $this->pass($assets)->assertCreated()->json('pass');
        [$laptop, $printer, $camera] = $pass['items'];

        $this->act("gate-passes/{$pass['ref']}/receive", ['on' => '2026-12-07', 'items' => [['id' => $laptop['id'], 'outcome' => 'fixed'], ['id' => $printer['id'], 'outcome' => 'scrapped', 'note' => 'Beyond repair']]])
            ->assertOk()->assertJsonPath('pass.status', 'out');
        $this->getJson($this->url("assets/{$assets[1]}"))->assertJsonPath('asset.status', 'retired')->assertJsonPath('asset.retired_reason', 'scrapped');
        // One that is back already: nothing of the request is done.
        $this->act("gate-passes/{$pass['ref']}/receive", ['on' => '2026-12-07', 'items' => [['id' => $camera['id'], 'outcome' => 'fixed'], ['id' => $laptop['id'], 'outcome' => 'fixed']]])->assertConflict();
        $this->getJson($this->url("assets/{$assets[2]}"))->assertJsonPath('asset.status', 'out');
        $this->act("gate-passes/{$pass['ref']}/cancel")->assertConflict();
        $this->act("gate-passes/{$pass['ref']}/receive", ['on' => '2026-12-07', 'items' => [['id' => $camera['id'], 'outcome' => 'lost']]])->assertOk()->assertJsonPath('pass.status', 'closed');
    }

    public function test_a_transfer_arrives_at_the_other_office(): void
    {
        $office = Office::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Sharjah']);
        $asset = $this->asset();
        $this->pass([$asset], ['reason' => 'transfer', 'destination' => null])->assertUnprocessable()->assertJsonValidationErrors('to_office_id');
        $pass = $this->pass([$asset], ['reason' => 'transfer', 'destination' => null, 'to_office_id' => $office->id])->assertCreated()->assertJsonPath('pass.destination', 'Sharjah')->json('pass');
        $this->receive($pass, ['outcome' => 'back'])->assertOk();
        $this->getJson($this->url("assets/{$asset}"))->assertJsonPath('asset.office', 'Sharjah')->assertJsonPath('asset.status', 'stock');
    }

    public function test_something_sold_does_not_come_back_unless_the_pass_was_a_mistake(): void
    {
        $asset = $this->asset(['user_id' => $this->worker->id]);
        $pass = $this->pass([$asset], ['reason' => 'sold', 'comes_back' => true, 'expected_on' => '2026-12-20'])
            ->assertCreated()->assertJsonPath('pass.status', 'closed')->assertJsonPath('pass.comes_back', false)->assertJsonPath('pass.expected_on', null)->json('pass');
        $this->getJson($this->url("assets/{$asset}"))->assertJsonPath('asset.status', 'retired')->assertJsonPath('asset.holder', null);
        $this->getJson($this->url('assets'))->assertJsonPath('total', 0);
        $this->getJson($this->url('assets?show=retired'))->assertJsonPath('total', 1);

        $this->act("gate-passes/{$pass['ref']}/cancel")->assertOk()->assertJsonPath('pass.status', 'cancelled');
        $this->getJson($this->url("assets/{$asset}"))->assertJsonPath('asset.status', 'in_use')->assertJsonPath('asset.holder.name', 'Grace Hopper');
        $this->act("gate-passes/{$pass['ref']}/cancel")->assertConflict();
    }

    public function test_nothing_is_there_while_assets_are_off_and_nothing_is_lost(): void
    {
        $asset = $this->asset(['user_id' => $this->worker->id]);
        $pass = $this->pass([$this->asset()], ['expected_on' => '2026-12-07'])->json('pass.ref');
        $this->actingAs($this->keeper)->putJson($this->url('assets/settings'), ['enabled' => false])->assertForbidden();
        $this->actingAs($this->owner)->putJson($this->url('assets/settings'), ['enabled' => false])->assertOk()->assertJsonPath('assets', 2);

        foreach (['assets', 'assets/options', 'assets/mine', "assets/{$asset}", 'gate-passes', "gate-passes/{$pass}", "gate-passes/{$pass}/pdf"] as $path) {
            $this->getJson($this->url($path))->assertNotFound();
        }
        $this->postJson($this->url('assets'), ['name' => 'Chair'])->assertNotFound();
        $this->postJson($this->url("assets/{$asset}/problem"), ['problem' => 'x'])->assertNotFound();
        // Removing someone asks for it in every company.
        $this->getJson($this->url("members/{$this->worker->id}/assets"))->assertOk()->assertJsonPath('assets', []);
        $this->getJson($this->url('members'))->assertJsonPath('assets', ['enabled' => false, 'mine' => 0, 'waiting' => 0]);
        $this->travelTo('2026-12-09 08:00:00');
        $this->artisan('smackchat:remind-gate-passes')->assertSuccessful();
        $this->assertNull(GatePass::query()->sole()->reminded_at);

        $this->putJson($this->url('assets/settings'), ['enabled' => true])->assertOk()->assertJsonPath('currency', 'AED');
        $this->getJson($this->url("assets/{$asset}"))->assertOk()->assertJsonPath('asset.holder.name', 'Grace Hopper');
    }

    public function test_a_new_company_has_assets_off(): void
    {
        $workspace = app(WorkspaceProvisioner::class)->create($this->worker, 'Fresh', 'UTC');
        $this->actingAs($this->worker)->getJson("/api/workspaces/{$workspace->slug}")->assertOk()->assertJsonPath('workspace.assets.enabled', false);
        $this->getJson("/api/workspaces/{$workspace->slug}/assets")->assertNotFound();
    }

    public function test_each_permission_opens_only_its_own_part(): void
    {
        $held = $this->asset(['user_id' => $this->worker->id]);
        $stock = $this->asset(['name' => 'Camera']);
        $out = $this->pass([$this->asset(['name' => 'Printer'])])->json('pass');
        $doors = [
            Permissions::ASSETS_MANAGE => [
                fn () => $this->putJson($this->url("assets/{$stock}"), ['note' => 'Blue']),
                fn () => $this->postJson($this->url('assets'), ['name' => 'Desk']),
            ],
            Permissions::ASSETS_ASSIGN => [
                fn () => $this->postJson($this->url("assets/{$held}/give"), ['user_id' => $this->owner->id, 'on' => '2026-12-07']),
                fn () => $this->postJson($this->url("assets/{$held}/take-back"), ['on' => '2026-12-07']),
            ],
            Permissions::ASSETS_PASSES => [
                fn () => $this->postJson($this->url("gate-passes/{$out['ref']}/notes"), ['note' => 'Called']),
                fn () => $this->postJson($this->url('gate-passes'), ['assets' => [$stock], 'reason' => 'home', 'destination' => 'Home', 'carried_by' => 'Lin', 'issued_on' => '2026-12-07']),
            ],
            Permissions::ASSETS_SETUP => [fn () => $this->putJson($this->url('assets/settings'), ['currency' => 'USD'])],
        ];

        foreach ([Permissions::ASSETS_VIEW, Permissions::ASSETS_PRICES, ...array_keys($doors)] as $given) {
            Cache::flush(); // The rate limits are not what this is about.
            $this->give([$given]);
            $this->actingAs($this->keeper);
            $this->assertSame($given === Permissions::ASSETS_SETUP ? 403 : 200, $this->getJson($this->url('assets'))->status(), $given);
            $this->assertSame($given === Permissions::ASSETS_SETUP ? 403 : 200, $this->getJson($this->url("gate-passes/{$out['ref']}/pdf"))->status(), $given);
            foreach ($doors as $needed => $opens) {
                foreach ($opens as $open) {
                    $given === $needed
                        ? $this->assertContains($open()->status(), [200, 201], "{$given} should open its own door")
                        : $this->assertSame(403, $open()->status(), "{$given} should not open {$needed}");
                }
            }
        }
    }

    public function test_prices_are_neither_shown_nor_changed_without_access_to_them(): void
    {
        $asset = $this->asset(['price' => 450000, 'currency' => 'AED']);
        $this->post($this->url("assets/{$asset}/files"), ['kind' => 'paper', 'file' => UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.4\n%%EOF")], ['Accept' => 'application/json'])->assertCreated();
        $paper = $this->getJson($this->url("assets/{$asset}"))->json('asset.files.0.ref');
        $first = $this->pass([$asset])->json('pass');
        $this->receive($first, ['outcome' => 'fixed', 'cost' => 35000, 'currency' => 'AED'])->assertOk();
        $pass = $this->pass([$asset])->json('pass');

        $this->give([Permissions::ASSETS_MANAGE, Permissions::ASSETS_PASSES]);
        $this->actingAs($this->keeper)->getJson($this->url("assets/{$asset}"))->assertOk()
            ->assertJsonPath('asset.price', null)->assertJsonPath('asset.spent', [])->assertJsonPath('asset.files', [])
            ->assertJsonPath('asset.passes.1.number', 'GP-0001')->assertJsonPath('asset.passes.1.cost', null)->assertJsonPath('asset.passes.1.currency', null);
        $this->getJson($this->url("gate-passes/{$first['ref']}"))->assertOk()->assertJsonPath('pass.items.0.cost', null);
        $this->getJson($this->url("assets/{$asset}/files/{$paper}"))->assertNotFound();
        $this->deleteJson($this->url("assets/{$asset}/files/{$paper}"))->assertForbidden();
        $this->putJson($this->url("assets/{$asset}"), ['price' => null, 'currency' => null])->assertForbidden();
        $this->add(['name' => 'Chair', 'price' => 100, 'currency' => 'AED'])->assertForbidden();
        $this->receive($pass, ['outcome' => 'fixed', 'cost' => 1, 'currency' => 'AED'])->assertForbidden();
        // What else they change leaves the price alone.
        $this->putJson($this->url("assets/{$asset}"), ['note' => 'Blue'])->assertOk();
        $this->assertSame(450000, Asset::query()->find(OpaqueId::decode($asset))->price);
        $this->receive($pass, ['outcome' => 'fixed'])->assertOk();
    }

    public function test_receiving_does_not_allow_handing_out(): void
    {
        $asset = $this->asset(['user_id' => $this->worker->id]);
        $pass = $this->pass([$asset])->json('pass');
        $this->give([Permissions::ASSETS_PASSES, Permissions::ASSETS_MANAGE]);
        $this->receive($pass, ['outcome' => 'fixed', 'user_id' => $this->owner->id])->assertForbidden();
        $this->receive($pass, ['outcome' => 'fixed', 'user_id' => $this->worker->id])->assertOk();
        $this->add(['name' => 'Chair', 'user_id' => $this->owner->id])->assertForbidden();
    }

    public function test_only_people_who_manage_assets_see_more_than_their_own(): void
    {
        $mine = $this->asset(['user_id' => $this->worker->id, 'price' => 450000, 'currency' => 'AED', 'supplier' => 'Best Shop']);
        $other = $this->asset(['name' => 'Camera']);
        $pass = $this->pass([$other])->json('pass.ref');
        $this->actingAs($this->worker);

        foreach (['assets', 'assets/options', "assets/{$mine}", 'gate-passes', "gate-passes/{$pass}", "gate-passes/{$pass}/pdf", "members/{$this->owner->id}/assets"] as $path) {
            $this->getJson($this->url($path))->assertForbidden();
        }
        foreach (['assets', "assets/{$mine}/give", "assets/{$mine}/take-back", "assets/{$mine}/retire", "assets/{$mine}/files", 'gate-passes', "gate-passes/{$pass}/receive", "gate-passes/{$pass}/notes", "gate-passes/{$pass}/cancel"] as $path) {
            $this->postJson($this->url($path))->assertForbidden();
        }
        $this->putJson($this->url("assets/{$mine}"), ['name' => 'Mine'])->assertForbidden();
        $this->postJson($this->url("assets/{$other}/problem"), ['problem' => 'x'])->assertNotFound();

        $answer = $this->getJson($this->url('assets/mine'))->assertOk()->assertJsonCount(1, 'assets')->assertJsonMissingPath('assets.0.price');
        $this->assertStringNotContainsString('Best Shop', $answer->getContent());
        $this->getJson($this->url("members/{$this->worker->id}/assets"))->assertOk()->assertJsonCount(1, 'assets');
        $this->getJson('/api/me/export')->assertOk()->assertJsonPath('assets.0.tag', 'A-0001')->assertJsonMissingPath('assets.0.price');
    }

    public function test_nothing_of_another_company_can_be_reached(): void
    {
        $asset = $this->asset();
        $pass = $this->pass([$asset])->json('pass.ref');
        $stranger = User::factory()->create();
        $theirs = app(WorkspaceProvisioner::class)->create($stranger, 'Other', 'UTC');
        $url = fn (string $path) => "/api/workspaces/{$theirs->slug}/{$path}";
        $this->actingAs($stranger)->putJson($url('assets/settings'), ['enabled' => true])->assertOk();

        $this->getJson($url("assets/{$asset}"))->assertNotFound();
        $this->getJson($url("gate-passes/{$pass}"))->assertNotFound();
        $this->getJson($url('assets'))->assertOk()->assertJsonPath('total', 0);
        $this->postJson($url('gate-passes'), ['assets' => [$asset], 'reason' => 'repair', 'destination' => 'x', 'carried_by' => 'x', 'issued_on' => '2026-12-07'])->assertUnprocessable();
        // A number instead of a token is nobody's.
        $this->actingAs($this->owner)->getJson($this->url('assets/1'))->assertNotFound();
    }

    public function test_photos_are_for_the_holder_too_and_invoices_are_not(): void
    {
        $asset = $this->asset(['user_id' => $this->worker->id]);
        $send = fn (string $kind, UploadedFile $file) => $this->actingAs($this->keeper)->post($this->url("assets/{$asset}/files"), ['kind' => $kind, 'file' => $file], ['Accept' => 'application/json']);
        $send('photo', UploadedFile::fake()->image('laptop.jpg'))->assertCreated();
        $send('paper', UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.4\n%%EOF"))->assertCreated();
        $send('photo', UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.4\n%%EOF"))->assertUnprocessable();
        $send('paper', UploadedFile::fake()->createWithContent('page.pdf', '<html></html>'))->assertUnprocessable();
        [$photo, $paper] = $this->getJson($this->url("assets/{$asset}"))->json('asset.files');

        $this->actingAs($this->worker)->get($this->url("assets/{$asset}/files/{$photo['ref']}"))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->getJson($this->url("assets/{$asset}/files/{$paper['ref']}"))->assertNotFound();
        $this->post($this->url("assets/{$asset}/problem"), ['problem' => 'Cracked', 'file' => UploadedFile::fake()->image('crack.png')], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(3, AssetFile::query()->count());

        $this->actingAs($this->keeper)->deleteJson($this->url("assets/{$asset}/files/{$paper['ref']}"))->assertOk()->assertJsonCount(2, 'asset.files');
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_someone_who_leaves_still_has_to_return_what_they_have(): void
    {
        $asset = $this->asset(['user_id' => $this->worker->id]);
        $this->actingAs($this->owner)->getJson($this->url("members/{$this->worker->id}/assets"))->assertOk()->assertJsonPath('assets.0.tag', 'A-0001');
        $this->deleteJson($this->url("members/{$this->worker->id}"))->assertOk();

        $this->getJson($this->url('assets?show=to_return'))->assertOk()->assertJsonPath('total', 1)->assertJsonPath('assets.0.holder.here', false)->assertJsonPath('counts.to_return', 1);
        $this->getJson($this->url('members'))->assertJsonPath('assets.waiting', 1);

        // The account goes too, and it is still known whom to ask.
        $this->worker->delete();
        $this->getJson($this->url('assets?show=to_return'))->assertJsonPath('assets.0.holder.name', 'Grace Hopper');
        $this->act("assets/{$asset}/take-back", ['on' => '2026-12-07'])->assertOk();
        $this->getJson($this->url('members'))->assertJsonPath('assets.waiting', 0);
    }

    public function test_a_late_gate_pass_is_said_once_and_in_the_morning(): void
    {
        $told = [];
        $this->mock(WebPushNotifier::class)->shouldReceive('tell')->andReturnUsing(function (int $id, array $payload) use (&$told) {
            $told[] = [$id, $payload['body'], $payload['url']];
        });
        $pass = $this->pass([$this->asset()], ['expected_on' => '2026-12-08'])->json('pass');

        $this->travelTo('2026-12-08 10:00:00');
        $this->artisan('smackchat:remind-gate-passes')->assertSuccessful();
        // Midnight has passed in Dubai, and everybody is asleep.
        $this->travelTo('2026-12-08 21:00:00');
        $this->artisan('smackchat:remind-gate-passes')->assertSuccessful();
        $this->assertSame([], $told);

        $this->travelTo('2026-12-09 05:00:00');
        $this->artisan('smackchat:remind-gate-passes')->assertSuccessful();
        $this->artisan('smackchat:remind-gate-passes')->assertSuccessful();
        $this->assertEqualsCanonicalizing([$this->owner->id, $this->keeper->id], array_column($told, 0));
        $this->assertSame("/w/{$this->workspace->slug}/assets/passes/{$pass['ref']}", $told[0][2]);
        $this->getJson($this->url('gate-passes'))->assertJsonPath('passes.0.late', true)->assertJsonPath('counts.late', 1);

        // A new date, a new reminder.
        $this->putJson($this->url("gate-passes/{$pass['ref']}"), ['expected_on' => '2026-12-10'])->assertOk()->assertJsonPath('pass.late', false);
        $this->travelTo('2026-12-11 05:00:00');
        $this->artisan('smackchat:remind-gate-passes')->assertSuccessful();
        $this->assertCount(4, $told);
    }

    public function test_a_gate_pass_prints_without_prices(): void
    {
        $asset = $this->asset(['price' => 98765400, 'currency' => 'AED']);
        $ref = $this->pass([$asset])->json('pass.ref');
        $pdf = $this->get($this->url("gate-passes/{$ref}/pdf"))->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);

        $html = view('gate-pass', ['workspace' => $this->workspace, 'pass' => GatePass::query()->with('items.asset')->sole(), 'number' => 'GP-0001', 'reason' => 'Repair', 'accent' => '#0e7c66', 'logo' => null, 'wide' => fn () => false])->render();
        $this->assertStringContainsString('Dell laptop', $html);
        $this->assertStringContainsString('ABC Computers', $html);
        $this->assertStringNotContainsString('987', $html);
    }

    public function test_only_an_asset_without_a_history_can_be_deleted(): void
    {
        $used = $this->asset(['user_id' => $this->worker->id]);
        $mistake = $this->asset(['name' => 'Twice']);
        $this->deleteJson($this->url("assets/{$used}"))->assertUnprocessable();
        $this->deleteJson($this->url("assets/{$mistake}"))->assertOk();
        $this->assertSame(1, Asset::query()->count());

        $this->act("assets/{$used}/retire", ['reason' => 'lost', 'on' => '2026-12-07'])->assertOk()->assertJsonPath('asset.status', 'retired');
        $this->act("assets/{$used}/give", ['user_id' => $this->owner->id, 'on' => '2026-12-07'])->assertConflict();
        $this->act("assets/{$used}/restore")->assertOk()->assertJsonPath('asset.status', 'stock');
        $this->assertSame('lost', AssetEvent::query()->where('type', 'retired')->sole()->detail);
    }

    public function test_the_register_can_be_searched(): void
    {
        $this->asset(['user_id' => $this->worker->id, 'serial' => 'SN-55']);
        $this->asset(['name' => '100% wool carpet']);
        $total = fn (string $query) => $this->getJson($this->url("assets?{$query}"))->assertOk()->json('total');
        $this->assertSame(1, $total('q=sn-55'));
        $this->assertSame(1, $total('q=Grace'));
        $this->assertSame(1, $total('q=%25'));
        $this->assertSame(1, $total('show=stock'));
        $this->assertSame(2, $total('show=here'));

        $this->pass([OpaqueId::encode(Asset::query()->min('id'))])->assertCreated();
        foreach (['GP-0001', '1', 'laptop', 'ABC'] as $words) {
            $this->getJson($this->url("gate-passes?q={$words}"))->assertJsonPath('total', 1);
        }
        $this->getJson($this->url('gate-passes?show=done'))->assertJsonPath('total', 0);
    }

    public function test_changes_are_announced_without_saying_anything_and_audited(): void
    {
        $heard = [];
        $this->app->instance(AblyPublisher::class, Mockery::mock(AblyPublisher::class)->shouldIgnoreMissing()->shouldReceive('announce')->andReturnUsing(function (...$said) use (&$heard) {
            $heard[] = $said;
        })->getMock());
        $asset = $this->asset(['user_id' => $this->worker->id, 'price' => 98765400, 'currency' => 'AED']);
        $this->pass([$asset])->assertCreated();
        $this->assertSame([[$this->workspace->id, 'assets.changed'], [$this->workspace->id, 'assets.changed']], $heard);

        $this->assertSame(['asset.settings_changed', 'asset.added', 'gate_pass.issued'], AuditEvent::query()->where('action', 'like', '%asset.%')->orWhere('action', 'like', 'gate_pass.%')->orderBy('id')->pluck('action')->all());
        $this->assertStringNotContainsString('98765400', AuditEvent::query()->get()->toJson());
    }

    /** @param  array<int, string>  $permissions */
    private function give(array $permissions): void
    {
        $this->actingAs($this->owner)->putJson($this->url("members/{$this->keeper->id}/permissions"), ['permissions' => $permissions])->assertOk();
    }

    /** @param  array<string, mixed>  $data */
    private function add(array $data): TestResponse
    {
        return $this->actingAs($this->keeper)->postJson($this->url('assets'), $data);
    }

    /** @param  array<string, mixed>  $data */
    private function asset(array $data = []): string
    {
        return $this->add(['name' => 'Dell laptop', ...$data])->assertCreated()->json('asset.ref');
    }

    /**
     * @param  list<string>  $assets
     * @param  array<string, mixed>  $data
     */
    private function pass(array $assets, array $data = []): TestResponse
    {
        return $this->act('gate-passes', ['assets' => $assets, 'reason' => 'repair', 'destination' => 'ABC Computers', 'carried_by' => 'Omar', 'issued_on' => now()->timezone('Asia/Dubai')->toDateString(), ...$data]);
    }

    /**
     * @param  array<string, mixed>  $pass
     * @param  array<string, mixed>  $item
     */
    private function receive(array $pass, array $item): TestResponse
    {
        return $this->act("gate-passes/{$pass['ref']}/receive", ['on' => now()->timezone('Asia/Dubai')->toDateString(), 'items' => [['id' => $pass['items'][0]['id'], ...$item]]]);
    }

    /** @param  array<string, mixed>  $data */
    private function act(string $path, array $data = []): TestResponse
    {
        return $this->actingAs($this->keeper)->postJson($this->url($path), $data);
    }

    private function url(string $path): string
    {
        return "/api/workspaces/{$this->workspace->slug}/{$path}";
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Services\AblyPublisher;
use App\Services\WorkspaceProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\E2eParty;
use Tests\TestCase;

/** What the server says through Ably, so that open tabs do not have to keep asking. */
class RealtimeEventsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $worker;

    private Workspace $workspace;

    private object $bag;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->worker = User::factory()->create();
        $this->workspace = app(WorkspaceProvisioner::class)->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        app(WorkspaceProvisioner::class)->admit($this->workspace, $this->worker, 'member');

        $this->bag = (object) ['events' => []];
        $this->app->instance(AblyPublisher::class, new class($this->bag) extends AblyPublisher
        {
            public function __construct(private object $bag) {}

            public function publishWorkspace(int|string $workspaceId, string $event, array $payload = []): void
            {
                $this->bag->events[] = [(int) $workspaceId, $event, $payload];
            }
        });
    }

    public function test_a_change_to_a_person_reaches_every_open_tab(): void
    {
        Storage::fake('local');
        $id = $this->worker->id;
        $this->actingAs($this->owner);

        $this->hears('member.changed', fn () => $this->putJson($this->url("members/{$id}/permissions"), ['permissions' => ['attendance.view']]));
        $this->hears('member.changed', fn () => $this->patchJson($this->url("members/{$id}"), ['role' => 'admin']));
        $this->hears('member.changed', fn () => $this->putJson($this->url("members/{$id}/office"), ['office_id' => $this->workspace->offices()->value('id')]));
        $this->hears('member.changed', fn () => $this->putJson($this->url("employees/{$id}"), ['title' => 'Engineer']));
        $this->hears('member.changed', fn () => $this->postJson($this->url("employees/{$id}/photo"), ['avatar' => UploadedFile::fake()->image('a.png')]));
        $this->hears('member.changed', fn () => $this->patchJson('/api/me', ['status_text' => 'In a meeting']));
        $this->hears('member.changed', fn () => $this->deleteJson($this->url("members/{$id}")));

        // Private details are nobody else's news.
        $this->hears(null, fn () => $this->putJson($this->url("employees/{$this->owner->id}"), ['passport_number' => 'P1']));
    }

    public function test_a_punch_tells_whoever_watches_the_floor(): void
    {
        $this->actingAs($this->worker);
        $this->hears('attendance.changed', fn () => $this->postJson($this->url('attendance/punch'), ['action' => 'check_in']));
    }

    public function test_a_change_to_a_channel_reaches_the_people_let_into_it(): void
    {
        $this->actingAs($this->owner);
        $slug = $this->postJson($this->url('channels'), ['name' => 'Board', 'private' => true])->assertCreated()->json('slug');

        $this->hears('channel.changed', fn () => $this->putJson($this->url("channels/{$slug}/members"), ['member_ids' => [$this->worker->id]]));
        $this->hears('channel.changed', fn () => $this->patchJson($this->url("channels/{$slug}"), ['topic' => 'Budget']));
    }

    public function test_a_menu_is_arranged_for_oneself_and_nobody_else_hears_it(): void
    {
        $this->bag->events = [];
        $menu = ['people', 'today', 'more', 'payroll'];
        $this->actingAs($this->worker)->patchJson('/api/me', ['menu' => $menu])->assertOk()->assertJsonPath('user.menu', $menu);
        $this->assertSame([], $this->bag->events);
        $this->actingAs($this->worker)->getJson('/api/me')->assertJsonPath('user.menu', $menu);
        $this->actingAs($this->owner)->getJson('/api/me')->assertJsonPath('user.menu', null);

        // Something else that is saved leaves it alone.
        $this->actingAs($this->worker)->patchJson('/api/me', ['status_text' => 'Lunch'])->assertOk()->assertJsonPath('user.menu', $menu);
        foreach ([['today', 'today'], ['<b>'], [['x']], 'today'] as $wrong) {
            $this->actingAs($this->worker)->patchJson('/api/me', ['menu' => $wrong])->assertUnprocessable();
        }
        $this->actingAs($this->worker)->patchJson('/api/me', ['menu' => null])->assertOk()->assertJsonPath('user.menu', null);
    }

    public function test_everyone_is_welcomed_once_and_nobody_else_hears_it(): void
    {
        $this->assertStringContainsString('WELCOME = '.User::WELCOME.';', file_get_contents(resource_path('js/lib/welcome.js')));
        $this->actingAs($this->worker)->getJson('/api/me')->assertJsonPath('user.welcome_seen', 0);

        $this->bag->events = [];
        $this->patchJson('/api/me', ['welcome_seen' => User::WELCOME])->assertOk()->assertJsonPath('user.welcome_seen', User::WELCOME);
        $this->assertSame([], $this->bag->events);
        $this->getJson('/api/me')->assertJsonPath('user.welcome_seen', User::WELCOME);
        $this->actingAs($this->owner)->getJson('/api/me')->assertJsonPath('user.welcome_seen', 0);

        foreach ([0, User::WELCOME + 1, 'yes'] as $wrong) {
            $this->patchJson('/api/me', ['welcome_seen' => $wrong])->assertUnprocessable();
        }
    }

    public function test_a_new_device_asks_for_keys_and_shared_keys_are_announced(): void
    {
        $this->bag->events = [];
        $party = E2eParty::register($this->actingAs($this->worker));
        $this->assertSame([[$this->workspace->id, 'keys.needed', []]], $this->bag->events);

        // The first message makes the conversation's key and hands it out.
        $this->bag->events = [];
        $party->send($this, $this->workspace->slug, 'general', 'Hello')->assertCreated();
        $this->assertContains([$this->workspace->id, 'keys.shared', []], $this->bag->events);
    }

    public function test_the_channel_list_says_which_message_is_the_latest(): void
    {
        $party = E2eParty::register($this->actingAs($this->worker));
        $id = $party->send($this, $this->workspace->slug, 'general', 'Hello')->assertCreated()->json('message.id');

        $channels = collect($this->getJson($this->url('channels'))->assertOk()->json('channels'))->keyBy('slug');
        $this->assertSame($id, $channels['general']['latest_id']);
    }

    /** The event goes out once, and carries nothing: every member hears it. */
    private function hears(?string $event, callable $request): void
    {
        $this->bag->events = [];
        $request()->assertSuccessful();
        $this->assertSame($event ? [[$this->workspace->id, $event, []]] : [], $this->bag->events);
    }

    private function url(string $path): string
    {
        return "/api/workspaces/{$this->workspace->slug}/{$path}";
    }
}

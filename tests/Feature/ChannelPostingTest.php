<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\User;
use App\Models\Workspace;
use App\Services\WorkspaceProvisioner;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\E2eParty;
use Tests\TestCase;

/** A private channel where only chosen people can send; the rest read and react. */
class ChannelPostingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private User $speaker;

    private User $reader;

    private Workspace $workspace;

    private string $slug;

    /** @var array<int, E2eParty> */
    private array $parties = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['smackchat.channel_calls' => true]);
        [$this->owner, $this->admin, $this->speaker, $this->reader] = User::factory()->count(4)->create()->all();
        $provisioner = app(WorkspaceProvisioner::class);
        $this->workspace = $provisioner->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        $provisioner->admit($this->workspace, $this->admin, 'admin');
        $provisioner->admit($this->workspace, $this->speaker, 'member');
        $provisioner->admit($this->workspace, $this->reader, 'member');

        // Every device is known before the channel key is made, so everyone can read it.
        foreach ([$this->owner, $this->admin, $this->speaker, $this->reader] as $person) {
            $this->party($person);
        }

        $this->slug = $this->actingAs($this->owner)->postJson($this->url('channels'), [
            'name' => 'Announcements',
            'private' => true,
            'member_ids' => [$this->admin->id, $this->speaker->id, $this->reader->id],
        ])->assertCreated()->json('slug');
    }

    public function test_everyone_in_a_private_channel_can_send_until_it_is_limited(): void
    {
        $this->assertSame(['everyone', [], true], $this->seenBy($this->reader));
        $this->send($this->reader)->assertCreated();

        $this->limit([$this->speaker->id])
            ->assertJsonPath('posting', 'chosen')
            ->assertJsonPath('poster_ids', [$this->speaker->id]);

        $this->assertSame(['chosen', [$this->speaker->id], false], $this->seenBy($this->reader));
        $this->assertTrue($this->seenBy($this->speaker)[2]);
        $this->assertTrue($this->seenBy($this->admin)[2]);

        $this->send($this->reader)->assertForbidden();
        $this->send($this->speaker)->assertCreated();
        $this->send($this->owner)->assertCreated();
        $this->send($this->admin)->assertCreated();
        $this->assertDatabaseHas('audit_events', ['action' => 'channel.posting_changed', 'actor_id' => $this->owner->id]);

        $this->actingAs($this->owner)->putJson($this->url("channels/{$this->slug}/posting"), ['posting' => 'everyone'])->assertOk();
        $this->send($this->reader)->assertCreated();
        $this->assertDatabaseMissing('channel_user', ['can_post' => true]);
    }

    public function test_others_read_and_react_but_cannot_reply_edit_attach_rename_or_ring(): void
    {
        $own = $this->send($this->reader, clientId: 'phone-outbox-1')->assertCreated()->json('message.id');
        $this->limit([$this->speaker->id]);
        $post = $this->send($this->speaker)->assertCreated()->json('message.id');

        $this->actingAs($this->reader)->getJson($this->url("channels/{$this->slug}/messages"))->assertOk()->assertJsonCount(2, 'messages');
        $this->postJson($this->url("messages/{$post}/reactions"), ['emoji' => '👍'])->assertOk();
        $this->postJson($this->url("messages/{$post}/reactions"), ['emoji' => 'ℹ️'])->assertOk();
        $this->postJson($this->url("messages/{$post}/reactions"), ['emoji' => 'Office is closed'])->assertUnprocessable();
        $this->postJson($this->url("messages/{$post}/reactions"), ['emoji' => 'مغلق'])->assertUnprocessable();

        $this->send($this->reader, ['parent_id' => $post])->assertForbidden();
        $sealed = $this->actingAs($this->reader)->getJson($this->url("channels/{$this->slug}/messages"))->json('messages.0.sealed');
        $this->patchJson($this->url("messages/{$own}"), ['sealed' => $sealed])->assertForbidden();
        $this->postJson($this->url("channels/{$this->slug}/attachments"), ['file' => UploadedFile::fake()->image('a.png')])->assertForbidden();
        $this->postJson($this->url("channels/{$this->slug}/attachments/uploads"), ['name' => 'a.png', 'size' => 10])->assertForbidden();
        $this->patchJson($this->url("channels/{$this->slug}"), ['topic' => 'Mine now'])->assertForbidden();
        $this->postJson($this->url('calls'), ['channel' => $this->slug])->assertForbidden();
        $this->assertDatabaseCount('calls', 0);

        // The phone sends again what already arrived before the limit; it must not look like a failure.
        $this->send($this->reader, clientId: 'phone-outbox-1')->assertOk()->assertJsonPath('replayed', true);
        // Taking back your own words is still allowed.
        $this->deleteJson($this->url("messages/{$own}"))->assertOk();
    }

    public function test_others_can_join_a_huddle_a_chosen_person_started(): void
    {
        $this->limit([$this->speaker->id]);
        $call = $this->actingAs($this->speaker)->postJson($this->url('calls'), ['channel' => $this->slug])->assertCreated()->json('call.id');

        $this->actingAs($this->reader)->postJson($this->url('calls'), ['channel' => $this->slug])
            ->assertCreated()
            ->assertJsonPath('created', false)
            ->assertJsonPath('call.id', $call);
    }

    public function test_only_people_who_run_chat_choose_who_can_send(): void
    {
        $body = ['posting' => 'chosen', 'poster_ids' => [$this->speaker->id]];
        $url = $this->url("channels/{$this->slug}/posting");

        $this->actingAs($this->speaker)->putJson($url, $body)->assertForbidden();
        $this->actingAs($this->speaker)->postJson($this->url('channels'), ['name' => 'Mine', 'private' => true, ...$body])->assertForbidden();
        $this->assertDatabaseMissing('channels', ['name' => 'Mine']);
        $this->actingAs($this->admin)->putJson($url, $body)->assertOk();

        $this->actingAs($this->owner)
            ->putJson($this->url("members/{$this->reader->id}/permissions"), ['permissions' => [Permissions::CHAT_MODERATE]])
            ->assertOk();
        $this->actingAs($this->reader)->putJson($url, $body)->assertOk();
        $this->send($this->reader)->assertCreated();
    }

    public function test_only_a_private_channel_and_the_people_in_it_can_be_limited(): void
    {
        $outsider = User::factory()->create();
        app(WorkspaceProvisioner::class)->admit($this->workspace, $outsider, 'member');

        $this->actingAs($this->owner);
        $this->putJson($this->url('channels/general/posting'), ['posting' => 'chosen', 'poster_ids' => []])->assertUnprocessable();
        $this->putJson($this->url("channels/{$this->slug}/posting"), ['posting' => 'chosen', 'poster_ids' => [$outsider->id]])
            ->assertJsonValidationErrors('poster_ids.0');

        // An admin outside a private channel does not get in this way.
        $hidden = $this->postJson($this->url('channels'), ['name' => 'Board', 'private' => true])->json('slug');
        $this->actingAs($this->admin)->putJson($this->url("channels/{$hidden}/posting"), ['posting' => 'everyone'])->assertForbidden();
    }

    public function test_a_channel_can_start_limited_and_member_changes_keep_the_choice(): void
    {
        $this->slug = $this->actingAs($this->owner)->postJson($this->url('channels'), [
            'name' => 'Policies',
            'private' => true,
            'member_ids' => [$this->speaker->id, $this->reader->id],
            'posting' => 'chosen',
            'poster_ids' => [$this->speaker->id, $this->admin->id],
        ])->assertCreated()->json('slug');
        $this->assertSame(['chosen', [$this->speaker->id], false], $this->seenBy($this->reader));

        $members = fn (array $ids) => $this->actingAs($this->owner)
            ->putJson($this->url("channels/{$this->slug}/members"), ['member_ids' => $ids])->assertOk();

        $members([$this->speaker->id]);
        $this->assertTrue($this->seenBy($this->speaker)[2]);

        // Taken out and let back in, someone starts as a reader.
        $members([$this->reader->id]);
        $members([$this->reader->id, $this->speaker->id]);
        $this->assertSame(['chosen', [], false], $this->seenBy($this->speaker));
    }

    private function limit(array $posterIds)
    {
        return $this->actingAs($this->owner)
            ->putJson($this->url("channels/{$this->slug}/posting"), ['posting' => Channel::POSTING_CHOSEN, 'poster_ids' => $posterIds])
            ->assertOk();
    }

    private function send(User $person, array $extra = [], ?string $clientId = null)
    {
        $party = $this->party($person);

        return $party->send($this, $this->workspace->slug, $this->slug, 'Office closes early', $extra + array_filter(['client_id' => $clientId]));
    }

    /** @return array{string, array<int, int>, bool} */
    private function seenBy(User $person): array
    {
        $channel = collect($this->actingAs($person)->getJson($this->url('channels'))->assertOk()->json('channels'))
            ->firstWhere('slug', $this->slug);

        return [$channel['posting'], $channel['poster_ids'], $channel['can_post']];
    }

    private function party(User $person): E2eParty
    {
        $this->actingAs($person);

        return $this->parties[$person->id] ??= E2eParty::register($this);
    }

    private function url(string $path): string
    {
        return "/api/workspaces/{$this->workspace->slug}/{$path}";
    }
}

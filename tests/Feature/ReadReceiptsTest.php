<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\Message;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AblyPublisher;
use App\Services\WorkspaceProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Who has seen a message: only what was really on someone's screen, and only if they share it. */
class ReadReceiptsTest extends TestCase
{
    use RefreshDatabase;

    private User $ada;

    private User $grace;

    private Workspace $workspace;

    private Channel $dm;

    private object $bag;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ada = User::factory()->create();
        $this->grace = User::factory()->create();
        $this->workspace = app(WorkspaceProvisioner::class)->create($this->ada, 'Northwind Studio', 'Asia/Dubai');
        app(WorkspaceProvisioner::class)->admit($this->workspace, $this->grace, 'member');

        $this->bag = (object) ['reads' => []];
        $this->app->instance(AblyPublisher::class, new class($this->bag) extends AblyPublisher
        {
            public function __construct(private object $bag) {}

            public function publishRead(int $workspaceId, int $channelId, array $payload): void
            {
                $this->bag->reads[] = [$channelId, $payload];
            }
        });

        $slug = $this->actingAs($this->ada)->postJson($this->url('dms'), ['user_id' => $this->grace->id])->json('slug');
        $this->dm = $this->workspace->channels()->where('slug', $slug)->sole();
    }

    public function test_the_sender_learns_how_far_the_other_person_read(): void
    {
        [$first, $second] = [$this->write($this->dm), $this->write($this->dm)];
        $this->assertSame([$this->grace->id => null], $this->places($this->dm));

        $this->see($this->dm, $this->grace, $first);
        $this->assertSame([$this->grace->id => $first], $this->places($this->dm));

        $this->see($this->dm, $this->grace, $second);
        // A second device that is still further up does not take it back.
        $this->see($this->dm, $this->grace, $first);
        $this->assertSame([$this->grace->id => $second], $this->places($this->dm));

        $payload = fn (int $id) => [$this->dm->id, ['user_id' => $this->grace->id, 'message_id' => $id]];
        $this->assertSame([$payload($first), $payload($second)], $this->bag->reads);

        // The slow look says the same as the page.
        $since = $this->actingAs($this->ada)->getJson($this->url("channels/{$this->dm->slug}/messages?since=2020-01-01"))->assertOk();
        $this->assertSame($second, $since->json('receipts.seen.0.message_id'));
    }

    public function test_only_looking_counts_as_seeing(): void
    {
        $general = $this->workspace->channels()->where('slug', 'general')->sole();
        $id = $this->write($general);

        $this->actingAs($this->grace)->getJson($this->url('channels/general/messages?peek=1'))->assertOk();
        $this->actingAs($this->grace)->postJson($this->url('channels/read-all'))->assertOk();
        $this->assertNull($this->places($general)[$this->grace->id]);

        $private = $this->actingAs($this->ada)
            ->postJson($this->url('channels'), ['name' => 'Payroll', 'private' => true, 'member_ids' => [$this->grace->id]])
            ->assertCreated()->json('slug');
        $private = $this->workspace->channels()->where('slug', $private)->sole();
        $this->write($private);
        $this->actingAs($this->ada)->putJson($this->url("channels/{$private->slug}/members"), ['member_ids' => [$this->grace->id]])->assertOk();
        $this->assertNull($this->places($private)[$this->grace->id]);

        // An app that does not say `peek` shows what it loads.
        $this->actingAs($this->grace)->getJson($this->url('channels/general/messages'))->assertOk();
        $this->assertSame($id, $this->places($general)[$this->grace->id]);
        // In a channel everyone would hear about everyone.
        $this->assertSame([], $this->bag->reads);
    }

    public function test_an_app_that_names_no_message_has_seen_the_newest_and_no_reply_counts(): void
    {
        $id = $this->write($this->dm);
        $reply = $this->write($this->dm, $id);

        $this->see($this->dm, $this->grace, $reply);
        $this->assertSame($id, $this->places($this->dm)[$this->grace->id]);

        $newest = $this->write($this->dm);
        $this->see($this->dm, $this->grace);
        $this->assertSame($newest, $this->places($this->dm)[$this->grace->id]);
        // A number from the future does not cover what is still to come.
        $this->see($this->dm, $this->grace, $newest + 1000);
        $this->assertSame($newest, $this->places($this->dm)[$this->grace->id]);
    }

    public function test_someone_who_turns_receipts_off_shows_nothing_and_sees_nothing(): void
    {
        $id = $this->write($this->dm);
        $this->actingAs($this->grace)->patchJson('/api/me', ['read_receipts' => false])
            ->assertOk()->assertJsonPath('user.read_receipts', false);
        $this->grace->refresh();

        $this->see($this->dm, $this->grace, $id);
        $this->assertSame(['seen' => [], 'hidden' => [$this->grace->id]], $this->receipts($this->dm, $this->ada));
        $this->assertNull($this->receipts($this->dm, $this->grace));

        // What was read meanwhile stays private when they are back on.
        $this->actingAs($this->grace)->patchJson('/api/me', ['read_receipts' => true])->assertOk();
        $this->assertSame([$this->grace->id => null], $this->places($this->dm));

        // Neither does the other side hear live what they may not see.
        $this->ada->update(['read_receipts' => false]);
        $this->see($this->dm, $this->grace->refresh(), $id);
        $this->assertSame([], $this->bag->reads);
    }

    private function write(Channel $channel, ?int $parent = null): int
    {
        return Message::query()->create([
            'channel_id' => $channel->id,
            'user_id' => $this->ada->id,
            'parent_id' => $parent,
            'ciphertext' => 'sealed',
            'cipher' => 'e2e',
        ])->id;
    }

    private function see(Channel $channel, User $reader, ?int $message = null): void
    {
        $this->actingAs($reader)
            ->postJson($this->url("channels/{$channel->slug}/read"), $message ? ['message_id' => $message] : [])
            ->assertOk();
    }

    private function receipts(Channel $channel, User $viewer): ?array
    {
        return $this->actingAs($viewer)->getJson($this->url("channels/{$channel->slug}/messages?peek=1"))->assertOk()->json('receipts');
    }

    /** @return array<int, int|null> how far each of the others read, as Ada hears it */
    private function places(Channel $channel): array
    {
        return array_column($this->receipts($channel, $this->ada)['seen'], 'message_id', 'user_id');
    }

    private function url(string $path): string
    {
        return "/api/workspaces/{$this->workspace->slug}/{$path}";
    }
}

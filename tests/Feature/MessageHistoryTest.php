<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\Message;
use App\Models\User;
use App\Services\WorkspaceProvisioner;
use App\Support\OpaqueId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\E2eParty;
use Tests\TestCase;

/** Reading a conversation a piece at a time, and catching up on it. */
class MessageHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $worker;

    private Channel $general;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $workspace = app(WorkspaceProvisioner::class)->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        $this->worker = User::factory()->create();
        app(WorkspaceProvisioner::class)->admit($workspace, $this->worker, 'member');
        $this->general = $workspace->channels()->where('slug', 'general')->sole();
        // Without the welcome post the counts below are the ones written here.
        $this->general->messages()->delete();
        $this->url = "/api/workspaces/{$workspace->slug}/channels/general/messages";
    }

    public function test_history_pages_back_and_forward_without_gaps(): void
    {
        $ids = $this->write(130);

        $latest = $this->read();
        $this->assertSame(array_slice($ids, -40), $this->ids($latest));
        $this->assertTrue($latest['has_more']);
        $this->assertFalse($latest['has_newer']);

        $older = $this->read(['before' => $latest['messages'][0]['id']]);
        $this->assertSame(array_slice($ids, 50, 40), $this->ids($older));

        // A link to an old message opens around it, and the present can be reached from there.
        $around = $this->read(['focus' => OpaqueId::encode($ids[5])]);
        $this->assertSame(array_slice($ids, 0, 86), $this->ids($around));
        $this->assertSame([$ids[5], false, true], [$around['focus_id'], $around['has_more'], $around['has_newer']]);
        $forward = $this->read(['after' => $ids[85]]);
        $this->assertSame(array_slice($ids, 86), $this->ids($forward));
        $this->assertFalse($forward['has_newer']);
        $this->assertTrue($this->read(['after' => $ids[0]])['has_newer']);
    }

    public function test_a_thread_pages_and_opens_around_an_old_reply(): void
    {
        [$parent, $other] = $this->write(2);
        $replies = $this->write(110, $parent);
        $this->write(1, $other);

        $latest = $this->read(['parent_id' => $parent]);
        $this->assertSame(array_slice($replies, -40), $this->ids($latest));
        $this->assertTrue($latest['has_more']);

        $around = $this->read(['parent_id' => $parent, 'focus' => OpaqueId::encode($replies[3])]);
        $this->assertSame($replies[3], $around['focus_id']);
        $this->assertTrue($around['has_newer']);

        // A message of another thread is not found in this one.
        $this->assertArrayNotHasKey('focus_id', $this->read(['parent_id' => $parent, 'focus' => OpaqueId::encode($other)]));
    }

    public function test_catching_up_brings_everything_that_changed(): void
    {
        $party = E2eParty::register($this->actingAs($this->worker, 'sanctum'));
        $slug = $this->general->workspace->slug;
        $send = fn (string $text, array $extra = []) => $party->send($this->actingAs($this->worker, 'sanctum'), $slug, 'general', $text, $extra)->assertCreated()->json('message.id');
        [$quiet, $deleted, $liked, $parent] = [$send('One'), $send('Two'), $send('Three'), $send('Four')];
        $reply = $send('Five', ['parent_id' => $parent]);

        $this->travel(5)->minutes();
        $synced = $this->read()['synced_at'];
        $this->assertSame([], $this->ids($this->read(['since' => $synced])));

        $this->travel(5)->minutes();
        $this->actingAs($this->worker, 'sanctum')->deleteJson("/api/workspaces/{$slug}/messages/{$deleted}")->assertOk();
        $this->postJson("/api/workspaces/{$slug}/messages/{$liked}/reactions", ['emoji' => '👍'])->assertOk();
        $this->deleteJson("/api/workspaces/{$slug}/messages/{$reply}")->assertOk()->assertJsonPath('parent.reply_count', 0);
        $new = $send('Six');

        $changes = $this->read(['since' => $synced]);
        $this->assertSame([$deleted, $liked, $parent, $reply, $new], $this->ids($changes));
        $this->assertFalse($changes['reset']);
        $this->assertTrue($changes['messages'][0]['deleted']);
        $this->assertSame('👍', $changes['messages'][1]['reactions'][0]['emoji']);
        $this->assertSame(0, $changes['messages'][2]['reply_count']);
        $this->assertNotContains($quiet, $this->ids($changes));
        $this->assertStringNotContainsString('Six', json_encode($changes));

        $this->write(201);
        $this->assertSame([true, []], [$this->read(['since' => $synced])['reset'], $this->read(['since' => $synced])['messages']]);
    }

    public function test_a_peek_says_where_reading_stopped_and_leaves_it_there(): void
    {
        $this->write(1);
        $this->assertNull($this->read()['first_unread_id']);

        $this->travel(1)->minutes();
        $own = $this->write(1, null, $this->owner);
        [$first] = $this->write(3);
        $this->assertSame($first, $this->read(['peek' => 1])['first_unread_id']);
        $this->assertSame($first, $this->read(['peek' => 1])['first_unread_id']);
        $this->assertNotSame($own[0], $first);
        $this->assertSame(OpaqueId::encode($first), $this->read(['peek' => 1])['first_unread_ref']);

        // Clients that do not say `peek` mark it read by loading it, as before.
        $this->assertSame($first, $this->read()['first_unread_id']);
        $this->assertNull($this->read()['first_unread_id']);
    }

    public function test_a_period_is_read_by_itself_and_marks_nothing_as_read(): void
    {
        $this->travelTo('2026-12-30 08:00:00');
        $before = $this->write(3);
        $this->read();
        $this->travelTo('2026-12-31 08:00:00');
        $day = $this->write(205);
        $this->travelTo('2027-01-01 08:00:00');
        $after = $this->write(2);
        // A deleted message has nothing to read.
        Message::query()->whereKey($day[204])->update(['deleted_at' => now()]);
        $read = fn () => $this->general->members()->whereKey($this->owner->id)->first()->pivot->last_read_at;
        $was = $read();

        // The day of someone in Dubai, as their browser says it.
        $span = ['from' => '2026-12-30T20:00:00.000Z', 'to' => '2026-12-31T20:00:00.000Z'];
        $newest = $this->read($span);
        $this->assertSame(array_slice($day, 4, 200), $this->ids($newest));
        $this->assertTrue($newest['has_more']);
        $rest = $this->read([...$span, 'before' => $newest['messages'][0]['id']]);
        $this->assertSame(array_slice($day, 0, 4), $this->ids($rest));
        $this->assertFalse($rest['has_more']);

        // From a message on, as what is new since someone last read.
        $this->assertSame([$day[203], ...$after], $this->ids($this->read(['from_id' => $day[203]])));
        $this->assertSame([$before[2], $day[0]], $this->ids($this->read(['from_id' => $before[2], 'before' => $day[1]])));
        $this->assertEquals($was, $read());
    }

    public function test_someone_outside_a_private_channel_cannot_catch_up_on_it(): void
    {
        $slug = $this->general->workspace->slug;
        $private = $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/workspaces/{$slug}/channels", ['name' => 'Payroll', 'private' => true, 'member_ids' => []])
            ->assertCreated()->json('slug');

        $this->actingAs($this->worker, 'sanctum')
            ->getJson("/api/workspaces/{$slug}/channels/{$private}/messages?since=2020-01-01")
            ->assertForbidden();
        $this->getJson("/api/workspaces/{$slug}/channels/{$private}/messages?from=2020-01-01")->assertForbidden();
    }

    public function test_a_message_kept_by_one_person_is_not_sent_as_another(): void
    {
        $party = E2eParty::register($this->actingAs($this->worker, 'sanctum'));
        $slug = $this->general->workspace->slug;
        $party->send($this, $slug, 'general', 'Mine.', ['sender_id' => $this->owner->id])->assertUnauthorized();
        $this->assertSame(0, $this->general->messages()->count());
        $party->send($this, $slug, 'general', 'Mine.', ['sender_id' => $this->worker->id])->assertCreated();
    }

    /** @return list<int> */
    private function write(int $count, ?int $parent = null, ?User $author = null): array
    {
        return collect(range(1, $count))->map(fn () => Message::query()->create([
            'channel_id' => $this->general->id,
            'user_id' => ($author ?? $this->worker)->id,
            'parent_id' => $parent,
            'ciphertext' => 'sealed',
            'cipher' => 'e2e',
        ])->id)->all();
    }

    private function read(array $params = []): array
    {
        return $this->actingAs($this->owner, 'sanctum')->getJson($this->url.'?'.http_build_query($params))->assertOk()->json();
    }

    private function ids(array $answer): array
    {
        return array_column($answer['messages'], 'id');
    }
}

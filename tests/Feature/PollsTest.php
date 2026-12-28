<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\Message;
use App\Models\Poll;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AblyPublisher;
use App\Services\WorkspaceProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\E2eParty;
use Tests\TestCase;

/** Polls in channels: who may vote, and who may see what of the count. */
class PollsTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'option-aaaa';

    private const B = 'option-bbbb';

    private const C = 'option-cccc';

    private User $owner;

    private User $author;

    private User $voter;

    private Workspace $workspace;

    private E2eParty $party;

    private object $bag;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->owner, $this->author, $this->voter] = User::factory()->count(3)->create()->all();
        $provisioner = app(WorkspaceProvisioner::class);
        $this->workspace = $provisioner->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        $provisioner->admit($this->workspace, $this->author, 'member');
        $provisioner->admit($this->workspace, $this->voter, 'member');
        $this->party = E2eParty::register($this->actingAs($this->author));

        // What really goes out, after everything the publisher does to it.
        $this->bag = (object) ['sent' => []];
        $this->app->instance(AblyPublisher::class, new class($this->bag) extends AblyPublisher
        {
            public function __construct(private object $bag) {}

            protected function send(int|string $workspaceId, string $channel, string $event, array $payload): void
            {
                $this->bag->sent[] = $payload;
            }
        });
    }

    public function test_the_server_counts_votes_without_knowing_the_question(): void
    {
        $sent = $this->ask(text: 'Where do we eat on Friday?')->assertCreated()
            ->assertJsonPath('message.poll.voters', 0)
            ->assertJsonPath('message.poll.options.0', ['key' => self::A, 'sealed' => null, 'added_by' => null, 'votes' => 0, 'mine' => false]);
        $id = $sent->json('message.id');

        $this->assertStringNotContainsString('Friday', $sent->getContent());
        $this->assertStringNotContainsString('Friday', json_encode([DB::table('messages')->get(), DB::table('polls')->get(), DB::table('poll_options')->get()]));

        $this->vote($this->voter, $id, [self::B])->assertOk()
            ->assertJsonPath('event', 'poll.changed')
            ->assertJsonPath('message.poll.voters', 1)
            ->assertJsonPath('message.poll.options.1.votes', 1)
            ->assertJsonPath('message.poll.options.1.mine', true);
        $this->actingAs($this->owner)->getJson($this->url('channels/general/messages'))
            ->assertJsonPath('messages.1.poll.options.1.votes', 1)
            ->assertJsonPath('messages.1.poll.options.1.mine', false);
    }

    public function test_a_vote_can_be_repeated_changed_and_taken_back(): void
    {
        $id = $this->ask()->json('message.id');

        $this->vote($this->voter, $id, [self::A])->assertOk();
        $this->vote($this->voter, $id, [self::A])->assertOk()->assertJsonPath('message.poll.options.0.votes', 1);
        $this->vote($this->voter, $id, [self::C])->assertOk()
            ->assertJsonPath('message.poll.options.0.votes', 0)
            ->assertJsonPath('message.poll.options.2.votes', 1);
        $this->vote($this->voter, $id, [])->assertOk()->assertJsonPath('message.poll.voters', 0);
        $this->assertDatabaseCount('poll_votes', 0);
    }

    public function test_nobody_chooses_more_than_the_poll_allows(): void
    {
        $one = $this->ask()->json('message.id');
        $two = $this->ask(['max_choices' => 2])->json('message.id');
        $any = $this->ask(['max_choices' => 0])->json('message.id');

        $this->vote($this->voter, $one, [self::A, self::B])->assertUnprocessable();
        $this->vote($this->voter, $two, [self::A, self::B])->assertOk()->assertJsonPath('message.poll.voters', 1);
        $this->vote($this->voter, $two, [self::A, self::B, self::C])->assertUnprocessable();
        $this->vote($this->voter, $any, [self::A, self::B, self::C])->assertOk();
        $this->vote($this->voter, $any, ['option-of-another'])->assertUnprocessable();
    }

    public function test_an_anonymous_poll_tells_nobody_who_voted(): void
    {
        $id = $this->ask(['anonymous' => true, 'allow_add' => true])->json('message.id');
        $this->bag->sent = [];
        $this->vote($this->voter, $id, [self::A])->assertOk();

        foreach ([$this->owner, $this->author] as $person) {
            $this->actingAs($person)->getJson($this->url("messages/{$id}/poll/votes"))->assertForbidden();
        }
        $this->assertCount(1, $this->bag->sent);
        $this->assertArrayNotHasKey('actor_id', $this->bag->sent[0]);
        $this->assertStringNotContainsString($this->voter->name, json_encode($this->bag->sent));

        $this->addOption($this->voter, $id)->assertCreated()->assertJsonPath('message.poll.options.3.added_by', null);
    }

    public function test_the_names_are_there_for_a_poll_that_is_not_anonymous(): void
    {
        $id = $this->ask()->json('message.id');
        $this->vote($this->voter, $id, [self::B]);

        $this->actingAs($this->owner)->getJson($this->url("messages/{$id}/poll/votes"))->assertOk()
            ->assertJsonCount(0, 'votes.'.self::A)
            ->assertJsonPath('votes.'.self::B.'.0.name', $this->voter->name);
    }

    public function test_results_after_voting_are_not_shown_before_it(): void
    {
        $id = $this->ask(['results' => 'voted'])->json('message.id');
        $this->bag->sent = [];
        $this->vote($this->voter, $id, [self::A])->assertOk()
            ->assertJsonPath('message.poll.results_shown', true)
            ->assertJsonPath('message.poll.options.0.votes', 1);

        // Everyone hears that someone voted, not what the count is.
        $heard = $this->bag->sent[0]['message']['poll'];
        $this->assertFalse($heard['results_shown']);
        $this->assertSame(1, $heard['voters']);
        $this->assertSame([null], array_values(array_unique(array_column($heard['options'], 'votes'))));
        $this->assertSame([null], array_values(array_unique(array_column($heard['options'], 'mine'))));

        // Not to the person who asked either, and not through the names.
        $this->actingAs($this->author)->getJson($this->url('channels/general/messages'))
            ->assertJsonPath('messages.1.poll.results_shown', false)
            ->assertJsonPath('messages.1.poll.options.0.votes', null);
        $this->getJson($this->url("messages/{$id}/poll/votes"))->assertForbidden();

        // A reaction carries the message again, seen by someone who may know the count.
        $this->bag->sent = [];
        $this->actingAs($this->voter)->postJson($this->url("messages/{$id}/reactions"), ['emoji' => '👍'])->assertOk();
        $this->assertNull($this->bag->sent[0]['message']['poll']['options'][0]['votes']);
    }

    public function test_results_at_the_end_open_when_the_poll_closes(): void
    {
        $id = $this->ask(['results' => 'closed'])->json('message.id');
        $this->vote($this->voter, $id, [self::A])->assertOk()->assertJsonPath('message.poll.options.0.votes', null);

        $this->actingAs($this->voter)->postJson($this->url("messages/{$id}/poll/close"))->assertForbidden();
        $this->bag->sent = [];
        $this->actingAs($this->author)->postJson($this->url("messages/{$id}/poll/close"))->assertOk()
            ->assertJsonPath('message.poll.closed', true)
            ->assertJsonPath('message.poll.options.0.votes', 1);
        $this->assertSame(1, $this->bag->sent[0]['message']['poll']['options'][0]['votes']);

        $this->vote($this->voter, $id, [self::B])->assertUnprocessable();
        $this->assertDatabaseMissing('audit_events', ['action' => 'poll.closed_by_manager']);
    }

    public function test_an_admin_closing_someone_elses_poll_is_in_the_audit_log(): void
    {
        $id = $this->ask()->json('message.id');

        $this->actingAs($this->owner)->postJson($this->url("messages/{$id}/poll/close"))->assertOk();
        $this->assertDatabaseHas('audit_events', ['action' => 'poll.closed_by_manager', 'actor_id' => $this->owner->id]);
    }

    public function test_a_poll_closes_by_itself_and_open_chats_hear_the_result(): void
    {
        $closes = now()->addHour()->startOfSecond();
        // The browser says it in its own time zone.
        $id = $this->ask(['results' => 'closed', 'closes_at' => $closes->copy()->setTimezone('Asia/Dubai')->toIso8601String()])
            ->assertCreated()->json('message.id');
        $this->assertTrue($closes->equalTo(Poll::query()->sole()->closes_at));
        $this->vote($this->voter, $id, [self::A])->assertOk();

        $this->artisan('smackchat:close-polls')->assertSuccessful();
        $this->assertNull(Poll::query()->sole()->closed_at);

        $this->travelTo($closes->copy()->addSeconds(5));
        $this->vote($this->voter, $id, [self::B])->assertUnprocessable();

        $this->bag->sent = [];
        $since = now()->toIso8601String();
        $this->artisan('smackchat:close-polls')->assertSuccessful();
        $this->artisan('smackchat:close-polls')->assertSuccessful();
        $this->assertCount(1, $this->bag->sent);
        $this->assertSame(1, $this->bag->sent[0]['message']['poll']['options'][0]['votes']);
        $this->actingAs($this->voter)->getJson($this->url('channels/general/messages?since='.urlencode($since)))
            ->assertJsonPath('messages.0.poll.closed', true);
    }

    public function test_a_resent_poll_is_not_refused_because_its_time_has_passed(): void
    {
        $settings = ['closes_at' => now()->addMinute()->toIso8601String()];
        $this->ask($settings, ['client_id' => 'outbox-poll-1'])->assertCreated();

        $this->travel(10)->minutes();
        $this->ask($settings, ['client_id' => 'outbox-poll-1'])->assertOk()->assertJsonPath('replayed', true);
        $this->ask($settings, ['client_id' => 'outbox-poll-2'])->assertUnprocessable();
        $this->assertDatabaseCount('polls', 1);
    }

    public function test_people_add_options_only_where_the_poll_takes_them(): void
    {
        $fixed = $this->ask()->json('message.id');
        $open = $this->ask(['allow_add' => true])->json('message.id');

        $this->addOption($this->voter, $fixed)->assertForbidden();
        $this->addOption($this->voter, $open)->assertCreated()
            ->assertJsonPath('message.poll.options.3.key', 'option-added')
            ->assertJsonPath('message.poll.options.3.added_by', $this->voter->id);
        // The answer got lost and the browser asks again.
        $this->addOption($this->voter, $open)->assertCreated()->assertJsonCount(4, 'message.poll.options');
        $this->addOption($this->owner, $open)->assertConflict();
        $this->vote($this->owner, $open, ['option-added'])->assertOk();

        foreach (range(5, 20) as $number) {
            $this->addOption($this->voter, $open, "option-number-{$number}")->assertCreated();
        }
        $this->addOption($this->voter, $open, 'option-too-many')->assertUnprocessable();
    }

    public function test_a_poll_is_for_channels_and_not_for_threads(): void
    {
        $parent = $this->party->send($this->actingAs($this->author), $this->workspace->slug, 'general', 'Hello')->json('message.id');
        $this->ask([], ['parent_id' => $parent])->assertUnprocessable();

        $dm = $this->actingAs($this->author)->postJson($this->url('dms'), ['user_id' => $this->voter->id])->assertOk()->json('slug');
        $this->ask(channel: $dm)->assertUnprocessable();
        $this->ask(['options' => [self::A]])->assertUnprocessable();
        $this->ask(['options' => [self::A, self::A]])->assertUnprocessable();
        $this->assertDatabaseCount('polls', 0);
    }

    public function test_outsiders_cannot_vote_and_readers_can(): void
    {
        $slug = $this->actingAs($this->owner)->postJson($this->url('channels'), [
            'name' => 'Board', 'private' => true, 'member_ids' => [$this->author->id],
        ])->assertCreated()->json('slug');
        $id = $this->ask(['allow_add' => true], channel: $slug)->assertCreated()->json('message.id');

        $this->vote($this->voter, $id, [self::A])->assertForbidden();
        $this->actingAs($this->voter)->getJson($this->url("messages/{$id}/poll/votes"))->assertForbidden();
        $this->addOption($this->voter, $id)->assertForbidden();

        // In the channel, but only the owner sends there now: voting stays open, adding text does not.
        Channel::query()->where('slug', $slug)->sole()->members()->syncWithoutDetaching([$this->voter->id]);
        $this->actingAs($this->owner)->putJson($this->url("channels/{$slug}/posting"), ['posting' => 'chosen', 'poster_ids' => []])->assertOk();
        $this->vote($this->voter, $id, [self::A])->assertOk();
        $this->addOption($this->voter, $id)->assertForbidden();
        $this->ask(channel: $slug)->assertForbidden();
    }

    public function test_a_poll_is_not_edited_and_goes_with_its_message(): void
    {
        $sent = $this->ask()->json('message');
        $this->vote($this->voter, $sent['id'], [self::A])->assertOk();

        $this->actingAs($this->author)->patchJson($this->url("messages/{$sent['id']}"), ['sealed' => $sent['sealed']])->assertUnprocessable();
        $this->deleteJson($this->url("messages/{$sent['id']}"))->assertOk()->assertJsonPath('message.poll', null);
        $this->assertDatabaseCount('polls', 0);
        $this->assertDatabaseCount('poll_votes', 0);
        $this->vote($this->voter, $sent['id'], [self::A])->assertUnprocessable();
    }

    public function test_an_export_has_your_own_votes(): void
    {
        $id = $this->ask()->json('message.id');
        $this->vote($this->voter, $id, [self::B]);

        $this->actingAs($this->voter)->getJson('/api/me/export')->assertOk()->assertJsonPath('poll_votes.0.option', self::B);
        $this->actingAs($this->owner)->getJson('/api/me/export')->assertOk()->assertJsonCount(0, 'poll_votes');
    }

    private function ask(array $poll = [], array $extra = [], string $channel = 'general', string $text = 'Which one?'): TestResponse
    {
        return $this->party->send($this->actingAs($this->author), $this->workspace->slug, $channel, $text, [
            'poll' => ['options' => [self::A, self::B, self::C], ...$poll],
            ...$extra,
        ]);
    }

    /** @param  array<int, string>  $keys */
    private function vote(User $person, int $message, array $keys): TestResponse
    {
        return $this->actingAs($person)->putJson($this->url("messages/{$message}/poll/votes"), ['options' => $keys]);
    }

    /** Any sealed text will do: the server cannot tell. */
    private function addOption(User $person, int $message, string $key = 'option-added'): TestResponse
    {
        return $this->actingAs($person)->postJson($this->url("messages/{$message}/poll/options"), [
            'key' => $key,
            'sealed' => Message::query()->findOrFail($message)->ciphertext,
        ]);
    }

    private function url(string $path): string
    {
        return "/api/workspaces/{$this->workspace->slug}/{$path}";
    }
}

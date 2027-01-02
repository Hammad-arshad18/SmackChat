<?php

namespace Tests\Feature;

use App\Models\AssistantSetting;
use App\Models\AuditEvent;
use App\Models\FeedComment;
use App\Models\FeedFile;
use App\Models\FeedPost;
use App\Models\FeedReaction;
use App\Models\FeedUpload;
use App\Models\StaleFile;
use App\Models\StorageBucket;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AblyPublisher;
use App\Services\Feed\FeedWriter;
use App\Services\WebPushNotifier;
use App\Services\WorkspaceProvisioner;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\Support\ScriptedModel;
use Tests\Support\TestPictures;
use Tests\TestCase;

/** The company feed: posts of pictures and documents, comments, reactions, and where its files are kept. */
class FeedTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $lin;

    private User $grace;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo('2026-12-28 08:00:00');
        $this->owner = User::factory()->create(['name' => 'Ada Lovelace']);
        $this->lin = User::factory()->create(['name' => 'Lin Chen']);
        $this->grace = User::factory()->create(['name' => 'Grace Hopper']);
        $provisioner = app(WorkspaceProvisioner::class);
        $this->workspace = $provisioner->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        $provisioner->admit($this->workspace, $this->lin, 'member');
        $provisioner->admit($this->workspace, $this->grace, 'member');
        $this->set(['enabled' => true])->assertOk();
    }

    public function test_everything_but_the_settings_is_missing_while_the_feed_is_off_and_nothing_is_deleted(): void
    {
        $post = $this->share($this->grace, [$this->upload($this->grace)], 'Team lunch')->assertCreated()->json('post.ref');
        $this->as($this->lin)->getJson($this->url('members'))->assertJsonPath('feed.enabled', true)->assertJsonPath('feed.can_post', true)->assertJsonPath('feed.unseen', 1);

        $this->set(['enabled' => false])->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('posts', 1);
        foreach ([['get', 'feed'], ['get', 'feed/changes?since=2026-12-28T00:00:00Z'], ['get', "feed/posts/{$post}"], ['get', "feed/posts/{$post}/comments"]] as [$method, $path]) {
            $this->as($this->grace)->json($method, $this->url($path))->assertNotFound();
        }
        $this->share($this->grace, [], 'x')->assertNotFound();
        $this->as($this->grace)->post($this->url('feed/files'), ['file' => $this->png()])->assertNotFound();
        $this->as($this->lin)->getJson($this->url('members'))->assertJsonPath('feed.enabled', false)->assertJsonPath('feed.unseen', 0);
        $this->as($this->lin)->getJson($this->url(''))->assertJsonPath('workspace.feed.enabled', false);
        // A member cannot look at the settings, on or off.
        $this->as($this->lin)->getJson($this->url('feed/settings'))->assertForbidden();

        $this->set(['enabled' => true])->assertOk();
        $this->as($this->lin)->getJson($this->url('feed'))->assertOk()->assertJsonPath('posts.0.text', 'Team lunch')->assertJsonCount(1, 'posts.0.files');
    }

    public function test_a_post_is_words_or_files_or_both_and_no_more_files_than_the_company_allows(): void
    {
        // Nothing at all is not a post, and neither are spaces.
        $this->share($this->grace, [])->assertUnprocessable()->assertJsonPath('errors.document.0', 'Write something, or add a picture or a document.');
        $this->share($this->grace, [], '   ')->assertUnprocessable();
        $this->as($this->grace)->postJson($this->url('feed/posts'), [])->assertUnprocessable();

        // Words alone are a post.
        $this->share($this->grace, [], 'Welcome to the team, everyone')->assertCreated()
            ->assertJsonPath('post.text', 'Welcome to the team, everyone')->assertJsonPath('post.files', [])
            ->assertJsonPath('post.document.content.0.content.0.text', 'Welcome to the team, everyone');

        $this->set(['max_files' => 2])->assertOk();
        $files = [$this->upload($this->grace), $this->upload($this->grace), $this->upload($this->grace)];
        $this->share($this->grace, $files)->assertUnprocessable()->assertJsonPath('errors.files.0', 'A post takes 2 files at most.');
        $this->set(['max_files' => 11])->assertUnprocessable();

        // Pictures alone are a post too.
        $made = $this->share($this->grace, array_slice($files, 0, 2))->assertCreated();
        $made->assertJsonPath('post.text', null)->assertJsonPath('post.document', null)->assertJsonPath('post.files.0.ref', $files[0])->assertJsonPath('post.files.1.ref', $files[1])
            ->assertJsonPath('post.files.0.kind', 'image')->assertJsonPath('post.files.0.width', 40)->assertJsonPath('post.author.name', 'Grace Hopper')
            ->assertJsonPath('post.can', ['edit' => true, 'delete' => true, 'pin' => false]);
        $this->assertNull(FeedPost::query()->latest('id')->first()->body);

        // The words of a post with pictures can be taken away again. Those of a post without cannot.
        $this->as($this->grace)->patchJson($this->url('feed/posts/'.$made->json('post.ref')), ['document' => $this->words('Now with words')])->assertOk()->assertJsonPath('post.text', 'Now with words');
        $this->as($this->grace)->patchJson($this->url('feed/posts/'.$made->json('post.ref')), ['document' => null])->assertOk()->assertJsonPath('post.document', null);
        $only = $this->share($this->grace, [], 'Only words')->json('post.ref');
        $this->as($this->grace)->patchJson($this->url("feed/posts/{$only}"), ['document' => null])->assertUnprocessable()->assertJsonPath('errors.document.0', 'A post without pictures or documents needs words.');
    }

    public function test_what_a_post_says_is_kept_as_the_editor_made_it_and_nothing_else(): void
    {
        $document = ['type' => 'doc', 'content' => [
            ['type' => 'heading', 'attrs' => ['level' => 1, 'onclick' => 'steal()'], 'content' => [['type' => 'text', 'text' => 'Offsite']]],
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'Bold', 'marks' => [['type' => 'bold'], ['type' => 'blink']]],
                ['type' => 'text', 'text' => ' see ', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]],
                ['type' => 'text', 'text' => 'the plan', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.com/plan', 'target' => '_top']]]],
                ['type' => 'mention', 'attrs' => ['id' => $this->lin->id, 'label' => 'Someone Else']],
                ['type' => 'mention', 'attrs' => ['id' => 999, 'label' => 'Nobody Here']],
            ]],
            ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'One']]]]]]],
            ['type' => 'image', 'attrs' => ['src' => 'https://evil.example/pixel.gif']],
            ['type' => 'iframe', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Kept words']]]]],
        ]];

        $post = $this->as($this->grace)->postJson($this->url('feed/posts'), ['document' => $document])->assertCreated()->json('post');

        $this->assertSame(['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Offsite']]], $post['document']['content'][0]);
        $this->assertSame([
            ['type' => 'text', 'text' => 'Bold', 'marks' => [['type' => 'bold']]],
            ['type' => 'text', 'text' => ' see '],
            ['type' => 'text', 'text' => 'the plan', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.com/plan']]]],
            // Named as they are called now, whatever the app said. Someone who is not here is only words.
            ['type' => 'mention', 'attrs' => ['id' => $this->lin->id, 'label' => 'Lin Chen']],
            ['type' => 'text', 'text' => '@Nobody Here'],
        ], $post['document']['content'][1]['content']);
        $this->assertSame(['heading', 'paragraph', 'bulletList', 'paragraph'], array_column($post['document']['content'], 'type'));
        $this->assertSame([['id' => $this->lin->id, 'name' => 'Lin Chen']], $post['mentions']);
        $this->assertStringNotContainsString('evil.example', json_encode($post));
        $this->assertStringNotContainsString('steal', json_encode($post));

        // Not a document, or too long, is refused.
        $this->as($this->grace)->postJson($this->url('feed/posts'), ['document' => ['type' => 'paragraph']])->assertUnprocessable();
        $this->share($this->grace, [], str_repeat('a', 5001))->assertUnprocessable()->assertJsonPath('errors.document.0', 'A post is limited to 5,000 characters.');
        $this->share($this->grace, [], str_repeat('a', 5000))->assertCreated();
    }

    public function test_tock_writes_a_post_without_the_names_of_colleagues_and_saves_nothing(): void
    {
        AssistantSetting::query()->updateOrCreate(['workspace_id' => $this->workspace->id], ['enabled' => true, 'provider' => 'claude', 'model' => 'claude-haiku-5-5', 'daily_messages' => 2, 'api_keys' => ['claude' => 'sk-test']]);
        $model = ScriptedModel::install();
        $model->calls('write_post', ['body' => "```\nA warm welcome to @{person_3}!\n\n\n\n- Desk next to {person_2}\n```"]);
        $assist = fn (array $data, ?User $by = null) => $this->as($by ?? $this->grace)->postJson($this->url('feed/assist'), $data);

        $names = User::query()->whereKey([$this->owner->id, $this->lin->id, $this->grace->id])->pluck('name')->sortByDesc(fn ($name) => mb_strlen($name))->values();
        $answer = $assist(['action' => 'write', 'wish' => 'Welcome Lin Chen, who sits next to Ada Lovelace', 'text' => 'Draft by Grace Hopper'])->assertOk()->json('text');
        $asked = $model->asked[0]->history[0]['text'];
        foreach (['Lin Chen', 'Ada Lovelace', 'Grace Hopper'] as $name) {
            $this->assertStringNotContainsString($name, $asked.$model->asked[0]->system);
        }
        $this->assertStringContainsString('{person_', $asked);
        // What comes home has the names again, without the fence a model likes to put around it.
        $this->assertSame('A warm welcome to @'.$names[2]."!\n\n- Desk next to ".$names[1], $answer);
        $this->assertSame(0, FeedPost::query()->count());

        // Only for people who may post, with something to work on, and within the day's messages.
        $assist(['action' => 'write'])->assertUnprocessable()->assertJsonValidationErrors('wish');
        $assist(['action' => 'improve'])->assertUnprocessable()->assertJsonValidationErrors('text');
        $assist(['action' => 'poem', 'text' => 'x'])->assertUnprocessable();
        $model->calls('write_post', ['body' => 'Better.']);
        $assist(['action' => 'improve', 'text' => 'Good.'])->assertOk()->assertExactJson(['text' => 'Better.']);
        $assist(['action' => 'improve', 'text' => 'Good.'])->assertStatus(429);
        $this->set(['posting' => 'chosen'])->assertOk();
        $assist(['action' => 'improve', 'text' => 'Good.'], $this->lin)->assertForbidden();

        // The app offers what the server knows.
        preg_match_all("/\\{ value: '([a-z_]+)'/", (string) str((string) file_get_contents(resource_path('js/lib/feed.js')))->betweenFirst('POST_AI_ACTIONS = [', '];'), $keys);
        $this->assertSame(array_values(array_diff(array_keys(FeedWriter::ACTIONS), ['write'])), $keys[1]);
    }

    public function test_without_tock_the_feed_asks_no_provider(): void
    {
        $this->as($this->grace)->postJson($this->url('feed/assist'), ['action' => 'improve', 'text' => 'Good.'])->assertUnprocessable()->assertJsonPath('message', 'Tock is not turned on for this company.');
    }

    public function test_only_pictures_and_documents_are_taken_and_the_first_bytes_must_fit(): void
    {
        $send = fn (UploadedFile $file) => $this->as($this->grace)->post($this->url('feed/files'), ['file' => $file], ['Accept' => 'application/json']);

        $send(UploadedFile::fake()->createWithContent('clip.mp4', "\0\0\0\x18ftypmp42"))->assertUnprocessable()
            ->assertJsonPath('errors.file.0', 'The feed takes pictures, PDFs, Word, Excel and PowerPoint documents, and text and CSV files.');
        $send(UploadedFile::fake()->createWithContent('all.zip', "PK\x03\x04zip"))->assertUnprocessable();
        $send(UploadedFile::fake()->createWithContent('photo.jpg', 'not a picture at all'))->assertUnprocessable()->assertJsonPath('errors.file.0', 'That file is not a real .jpg file.');
        $send(UploadedFile::fake()->createWithContent('empty.pdf', ''))->assertUnprocessable();

        $send(UploadedFile::fake()->createWithContent('plan.pdf', "%PDF-1.4\n1 0 obj"))->assertCreated()->assertJsonPath('attachment.kind', 'file')->assertJsonPath('attachment.extension', 'pdf');
        $send(UploadedFile::fake()->createWithContent('Deck.pptx', "PK\x03\x04slides"))->assertCreated()->assertJsonPath('attachment.name', 'Deck.pptx');
        $send(UploadedFile::fake()->createWithContent('old.ppt', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1slides"))->assertCreated();
        $send(UploadedFile::fake()->createWithContent('notes.docx', "PK\x03\x04words"))->assertCreated();

        // What the person called it is shown, and is never part of where it is kept.
        $file = FeedFile::query()->where('extension', 'pptx')->sole();
        $this->assertMatchesRegularExpression('#^feed/'.$this->workspace->id.'/[0-9a-f-]{36}\.enc[0-9a-f]{40}\.pptx$#', $file->path);
        Storage::disk('local')->assertExists($file->path);
        // Chat still takes what it took, and nothing new.
        $this->assertArrayNotHasKey('pptx', config('smackchat.uploads.types'));
    }

    public function test_a_file_is_posted_once_and_only_by_whoever_uploaded_it(): void
    {
        $file = $this->upload($this->grace);

        // Until it is posted it is there for nobody else.
        $this->as($this->lin)->get($this->url("feed/files/{$file}"))->assertNotFound();
        $this->as($this->grace)->get($this->url("feed/files/{$file}"))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->share($this->lin, [$file], 'Mine now')->assertUnprocessable()->assertJsonPath('errors.files.0', 'One of the files is no longer waiting to be posted. Add it again.');
        $this->assertSame(0, FeedPost::query()->count());

        $this->share($this->grace, [$file])->assertCreated();
        $this->share($this->grace, [$file])->assertUnprocessable();
        $this->as($this->lin)->get($this->url("feed/files/{$file}"))->assertOk()->assertHeader('Cache-Control', 'immutable, max-age=604800, private');
        $this->as($this->grace)->deleteJson($this->url("feed/files/{$file}"))->assertStatus(409);
        // A number is never an address.
        $this->as($this->lin)->get($this->url('feed/files/'.FeedFile::query()->sole()->id))->assertNotFound();
    }

    public function test_another_company_opens_nothing_of_this_feed(): void
    {
        $file = $this->upload($this->grace);
        $post = $this->share($this->grace, [$file], 'Ours')->json('post.ref');
        $comment = $this->comment($this->lin, $post, 'Nice')->json('comment.ref');

        $stranger = User::factory()->create();
        $other = app(WorkspaceProvisioner::class)->create($stranger, 'Elsewhere', 'UTC');
        $this->as($stranger)->putJson("/api/workspaces/{$other->slug}/feed/settings", ['enabled' => true])->assertOk();
        $there = fn (string $path) => "/api/workspaces/{$other->slug}/{$path}";

        $this->as($stranger)->getJson($this->url('feed'))->assertForbidden();
        $this->as($stranger)->getJson($there('feed'))->assertOk()->assertJsonCount(0, 'posts');
        $this->as($stranger)->getJson($there("feed/posts/{$post}"))->assertNotFound();
        $this->as($stranger)->get($there("feed/files/{$file}"))->assertNotFound();
        $this->as($stranger)->getJson($there("feed/files/{$file}/link"))->assertNotFound();
        $this->as($stranger)->putJson($there("feed/posts/{$post}/reactions"), ['emoji' => '👍', 'on' => true])->assertNotFound();
        $this->as($stranger)->deleteJson($there("feed/comments/{$comment}"))->assertNotFound();
        $this->as($stranger)->postJson($there('feed/seen'), ['post_id' => OpaqueId::decode($post)])->assertUnprocessable();
    }

    public function test_sending_the_same_post_or_comment_again_makes_it_once(): void
    {
        $files = [$this->upload($this->grace)];
        $first = $this->share($this->grace, $files, 'Once', ['client_id' => 'post-0001'])->assertCreated()->assertJsonPath('replayed', false);
        $this->share($this->grace, $files, 'Once', ['client_id' => 'post-0001'])->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('post.id', $first->json('post.id'));
        $this->assertSame(1, FeedPost::query()->count());

        $ref = $first->json('post.ref');
        $this->comment($this->lin, $ref, 'Well done', ['client_id' => 'comment-01'])->assertCreated();
        $this->comment($this->lin, $ref, 'Well done', ['client_id' => 'comment-01'])->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('comments_count', 1);
        $this->share($this->grace, $files, 'x', ['client_id' => 'no'])->assertUnprocessable();
    }

    public function test_captions_and_comments_are_not_readable_in_the_database(): void
    {
        $ref = $this->share($this->grace, [$this->upload($this->grace)], 'The Marrakesh offsite')->json('post.ref');
        $this->comment($this->lin, $ref, 'Count me in for Marrakesh')->assertCreated()->assertJsonPath('comment.text', 'Count me in for Marrakesh');

        $stored = json_encode([DB::table('feed_posts')->get(), DB::table('feed_comments')->get()]);
        $this->assertStringNotContainsString('Marrakesh', $stored);
        $this->as($this->lin)->getJson($this->url("feed/posts/{$ref}/comments"))->assertOk()
            ->assertJsonPath('comments.0.text', 'Count me in for Marrakesh')->assertJsonPath('comments.0.author.name', 'Lin Chen')->assertJsonPath('comments.0.can.delete', true);
    }

    public function test_only_chosen_people_post_when_the_company_says_so_and_everyone_still_reads(): void
    {
        $this->set(['posting' => 'chosen'])->assertOk()->assertJsonPath('posters', ['Ada Lovelace']);
        $this->as($this->grace)->post($this->url('feed/files'), ['file' => $this->png()], ['Accept' => 'application/json'])->assertForbidden();
        $this->as($this->grace)->getJson($this->url('members'))->assertJsonPath('feed.can_post', false);

        $ref = $this->share($this->owner, [$this->upload($this->owner)], 'From the top')->assertCreated()->json('post.ref');
        $this->as($this->grace)->getJson($this->url('feed'))->assertOk()->assertJsonPath('posts.0.text', 'From the top');
        $this->comment($this->grace, $ref, 'Read it')->assertCreated();
        $this->react($this->grace, $ref, '👍')->assertOk();

        $this->give($this->grace, [Permissions::FEED_POST]);
        $this->as($this->grace)->getJson($this->url('members'))->assertJsonPath('feed.can_post', true);
        $this->share($this->grace, [$this->upload($this->grace)])->assertCreated();
        $this->set(['posting' => 'anyone'])->assertUnprocessable();
    }

    public function test_only_the_author_edits_and_a_moderator_deletes_and_pins(): void
    {
        $ref = $this->share($this->grace, [$this->upload($this->grace)], 'Frist day')->json('post.ref');

        $this->as($this->lin)->patchJson($this->url("feed/posts/{$ref}"), ['document' => $this->words('Hacked')])->assertForbidden();
        $this->as($this->owner)->patchJson($this->url("feed/posts/{$ref}"), ['document' => $this->words('Hacked')])->assertForbidden();
        $this->as($this->lin)->deleteJson($this->url("feed/posts/{$ref}"))->assertForbidden();
        $this->as($this->lin)->putJson($this->url("feed/posts/{$ref}/pin"))->assertForbidden();
        $this->as($this->grace)->patchJson($this->url("feed/posts/{$ref}"), ['document' => $this->words('First day')])->assertOk()->assertJsonPath('post.text', 'First day')->assertJsonPath('post.edited_at', now()->toIso8601String());

        $this->give($this->lin, [Permissions::FEED_MODERATE]);
        $this->as($this->lin)->getJson($this->url('feed'))->assertJsonPath('posts.0.can', ['edit' => false, 'delete' => true, 'pin' => true]);
        $this->as($this->lin)->putJson($this->url("feed/posts/{$ref}/pin"))->assertOk()->assertJsonPath('post.pinned_at', now()->toIso8601String());
        // Pinned posts come apart from the others, with the first page only.
        $this->as($this->grace)->getJson($this->url('feed'))->assertJsonCount(1, 'pinned')->assertJsonCount(0, 'posts');

        $more = collect(range(1, 3))->map(fn () => $this->share($this->grace, [$this->upload($this->grace)])->json('post.ref'));
        $this->as($this->lin)->putJson($this->url("feed/posts/{$more[0]}/pin"))->assertOk();
        $this->as($this->lin)->putJson($this->url("feed/posts/{$more[1]}/pin"))->assertOk();
        $this->as($this->lin)->putJson($this->url("feed/posts/{$more[2]}/pin"))->assertUnprocessable()->assertJsonPath('errors.post.0', 'Only 3 posts can be pinned. Unpin one first.');
        $this->as($this->lin)->deleteJson($this->url("feed/posts/{$ref}/pin"))->assertOk()->assertJsonPath('post.pinned_at', null);

        $comment = $this->comment($this->grace, $ref, 'A comment of my own')->json('comment.ref');
        $this->as($this->owner)->getJson($this->url("feed/posts/{$ref}/comments"))->assertJsonPath('comments.0.can.delete', true);
        $this->as($this->lin)->deleteJson($this->url("feed/comments/{$comment}"))->assertOk()->assertJsonPath('comments_count', 0);
        $this->as($this->lin)->deleteJson($this->url("feed/posts/{$ref}"))->assertOk();
        $this->as($this->grace)->getJson($this->url("feed/posts/{$ref}"))->assertNotFound();

        // What a moderator took down is written down, without a word of it.
        $log = AuditEvent::query()->where('action', 'like', 'feed.%')->orderBy('id')->get();
        $this->assertSame(['feed.settings_changed', 'feed.comment_deleted_by_moderator', 'feed.post_deleted_by_moderator'], $log->pluck('action')->all());
        $this->assertStringNotContainsString('First day', $log->toJson());
        $this->assertStringNotContainsString('comment of my own', $log->toJson());
    }

    public function test_reactions_are_set_and_not_toggled(): void
    {
        $ref = $this->share($this->grace, [$this->upload($this->grace)])->json('post.ref');

        $this->react($this->lin, $ref, '👍')->assertOk();
        $this->react($this->lin, $ref, '👍')->assertOk()->assertJsonPath('post.reactions', [['emoji' => '👍', 'count' => 1, 'mine' => true, 'user_ids' => [$this->lin->id]]]);
        // Two different ones from the same person are two.
        $this->react($this->lin, $ref, '🎉')->assertOk()->assertJsonCount(2, 'post.reactions');
        $this->react($this->owner, $ref, '👍')->assertOk()->assertJsonPath('post.reactions.0.count', 2);
        $this->as($this->grace)->getJson($this->url('feed'))->assertJsonPath('posts.0.reactions.0.mine', false)->assertJsonPath('posts.0.reactions.0.count', 2);

        $this->react($this->lin, $ref, '👍', false)->assertOk()->assertJsonPath('post.reactions.0.count', 1);
        $this->react($this->lin, $ref, '👍', false)->assertOk();
        $this->assertSame(2, FeedReaction::query()->count());

        // Nobody writes with a reaction.
        $this->react($this->lin, $ref, 'hi')->assertUnprocessable();
        $this->as($this->lin)->putJson($this->url("feed/posts/{$ref}/reactions"), ['emoji' => '👍'])->assertUnprocessable();
    }

    public function test_comments_and_reactions_stop_when_they_are_turned_off_and_what_is_there_stays(): void
    {
        $ref = $this->share($this->grace, [$this->upload($this->grace)])->json('post.ref');
        $comment = $this->comment($this->lin, $ref, 'Before')->json('comment.ref');
        $this->react($this->lin, $ref, '👍')->assertOk();

        $this->set(['comments' => false, 'reactions' => false])->assertOk();
        $this->as($this->lin)->getJson($this->url('members'))->assertJsonPath('feed.comments', false)->assertJsonPath('feed.reactions', false);
        $this->comment($this->lin, $ref, 'After')->assertForbidden();
        $this->react($this->owner, $ref, '👍')->assertForbidden();

        $this->as($this->grace)->getJson($this->url("feed/posts/{$ref}/comments"))->assertOk()->assertJsonPath('comments.0.text', 'Before');
        $this->as($this->grace)->getJson($this->url("feed/posts/{$ref}"))->assertJsonPath('post.reactions.0.count', 1)->assertJsonPath('post.comments_count', 1);
        // Taking back one's own still works.
        $this->react($this->lin, $ref, '👍', false)->assertOk()->assertJsonPath('post.reactions', []);
        $this->as($this->lin)->deleteJson($this->url("feed/comments/{$comment}"))->assertOk();
    }

    public function test_the_few_people_it_is_for_are_told_without_a_word_of_it_and_nobody_of_a_new_post(): void
    {
        $told = [];
        $this->mock(WebPushNotifier::class)->shouldReceive('tell')->andReturnUsing(function (int $id, array $payload) use (&$told) {
            $told[] = [$id, $payload['body'], $payload['url']];
        });

        $ref = $this->as($this->grace)->postJson($this->url('feed/posts'), ['files' => [$this->upload($this->grace)], 'document' => $this->words('Secret launch with @Lin Chen and @Nobody Here and @Ada Lovelace', ['Lin Chen' => $this->lin->id, 'Nobody Here' => 999])])
            ->assertCreated()->assertJsonPath('post.mentions', [['id' => $this->lin->id, 'name' => 'Lin Chen']])->json('post.ref');
        $link = "/w/{$this->workspace->slug}/feed?post={$ref}";
        // The owner's name is only typed, not chosen, and nobody else hears of a new post.
        $this->assertSame([[$this->lin->id, 'Grace Hopper mentioned you in a post', $link]], $told);

        $told = [];
        $this->comment($this->lin, $ref, 'Private thought')->assertCreated();
        $this->comment($this->owner, $ref, 'Ask @Grace Hopper and @Lin Chen', ['mentions' => [$this->grace->id, $this->lin->id]])->assertCreated();
        // Her own comment on her own post tells nobody.
        $this->comment($this->grace, $ref, 'Thanks all')->assertCreated();
        $this->assertEqualsCanonicalizing([
            [$this->grace->id, 'Lin Chen commented on your post', $link],
            [$this->grace->id, 'Ada Lovelace mentioned you in a comment', $link],
            [$this->lin->id, 'Ada Lovelace mentioned you in a comment', $link],
        ], $told);

        $told = [];
        $this->react($this->lin, $ref, '👍')->assertOk();
        $this->react($this->lin, $ref, '🎉')->assertOk();
        $this->react($this->owner, $ref, '👍')->assertOk();
        $this->react($this->grace, $ref, '👍')->assertOk();
        // Once, until she has looked.
        $this->assertSame([[$this->grace->id, 'Lin Chen reacted to your post', $link]], $told);

        $bell = $this->as($this->grace)->getJson($this->url('notices'))->assertOk();
        foreach (['Secret launch', 'Private thought', 'Thanks all'] as $private) {
            $this->assertStringNotContainsString($private, $bell->getContent().json_encode($told));
        }

        // Editing tells only who is newly named, and a deleted post leaves nothing to look at.
        $told = [];
        $this->as($this->grace)->patchJson($this->url("feed/posts/{$ref}"), ['document' => $this->words('Now with @Lin Chen and @Ada Lovelace', ['Lin Chen' => $this->lin->id, 'Ada Lovelace' => $this->owner->id])])->assertOk();
        $this->assertSame([[$this->owner->id, 'Grace Hopper mentioned you in a post', $link]], $told);
        $this->as($this->grace)->deleteJson($this->url("feed/posts/{$ref}"))->assertOk();
        $this->as($this->lin)->getJson($this->url('members'))->assertJsonPath('notices.unread', 0);
    }

    public function test_the_count_of_new_posts_leaves_out_ones_own_and_only_goes_down_by_looking(): void
    {
        $unseen = fn (User $person) => $this->as($person)->getJson($this->url('members'))->json('feed.unseen');
        $first = $this->share($this->grace, [$this->upload($this->grace)])->json('post.id');
        $second = $this->share($this->grace, [$this->upload($this->grace)])->json('post.id');
        $this->share($this->lin, [$this->upload($this->lin)])->assertCreated();

        $this->assertSame(2, $unseen($this->lin));
        $this->assertSame(1, $unseen($this->grace));
        $this->assertSame(3, $unseen($this->owner));

        $this->as($this->lin)->postJson($this->url('feed/seen'), ['post_id' => $second])->assertOk();
        $this->assertSame(0, $unseen($this->lin));
        // An older tab does not bring them back.
        $this->as($this->lin)->postJson($this->url('feed/seen'), ['post_id' => $first])->assertOk();
        $this->assertSame(0, $unseen($this->lin));
        $this->as($this->lin)->postJson($this->url('feed/seen'), ['post_id' => 99999])->assertUnprocessable();

        // Someone who joins later has nothing to catch up on, and a deleted post is not counted.
        $late = User::factory()->create();
        $this->travel(1)->hours();
        app(WorkspaceProvisioner::class)->admit($this->workspace, $late, 'member');
        $this->assertSame(0, $unseen($late));
        $new = $this->share($this->grace, [$this->upload($this->grace)])->json('post.ref');
        $this->assertSame(1, $unseen($late));
        $this->as($this->grace)->deleteJson($this->url("feed/posts/{$new}"))->assertOk();
        $this->assertSame(0, $unseen($late));
    }

    public function test_a_page_has_ten_posts_and_an_open_page_is_told_what_changed_and_what_is_gone(): void
    {
        $refs = collect(range(1, 12))->map(fn (int $number) => $this->share($this->grace, [$this->upload($this->grace)], 'Post '.$number)->json('post'));

        $page = $this->as($this->lin)->getJson($this->url('feed'))->assertOk()->assertJsonCount(10, 'posts')->assertJsonPath('has_more', true)
            ->assertJsonPath('posts.0.text', 'Post 12')->assertJsonPath('uploads.direct', false)->assertJsonPath('pinned', []);
        $this->assertArrayHasKey('pptx', $page->json('uploads.types'));
        $older = $this->as($this->lin)->getJson($this->url('feed?before='.$page->json('posts.9.id')))->assertOk()->assertJsonCount(2, 'posts')->assertJsonPath('has_more', false);
        $this->assertArrayNotHasKey('pinned', $older->json());

        $this->as($this->lin)->getJson($this->url('feed/changes?since='.urlencode($page->json('synced_at'))))->assertOk()->assertJsonCount(12, 'posts')->assertJsonPath('removed', []);

        $this->travel(1)->minutes();
        $since = urlencode(now()->toIso8601String());
        $this->travel(1)->minutes();
        $this->react($this->lin, $refs[0]['ref'], '👍')->assertOk();
        $this->comment($this->lin, $refs[1]['ref'], 'Hello')->assertCreated();
        $this->as($this->grace)->deleteJson($this->url('feed/posts/'.$refs[2]['ref']))->assertOk();
        $this->as($this->owner)->putJson($this->url('feed/posts/'.$refs[3]['ref'].'/pin'))->assertOk();

        $changes = $this->as($this->owner)->getJson($this->url("feed/changes?since={$since}"))->assertOk()->assertJsonPath('reset', false)->assertJsonPath('removed', [$refs[2]['id']]);
        $this->assertEqualsCanonicalizing([$refs[0]['id'], $refs[1]['id'], $refs[3]['id']], array_column($changes->json('posts'), 'id'));
        $byId = collect($changes->json('posts'))->keyBy('id');
        $this->assertSame(1, $byId[$refs[1]['id']]['comments_count']);
        $this->assertFalse($byId[$refs[0]['id']]['reactions'][0]['mine']);
        $this->assertNotNull($byId[$refs[3]['id']]['pinned_at']);

        // Nothing since: nothing to do. Too long ago, or too much: start over.
        $this->travel(1)->minutes();
        $this->as($this->owner)->getJson($this->url('feed/changes?since='.urlencode(now()->toIso8601String())))->assertJsonPath('posts', [])->assertJsonPath('removed', []);
        $this->as($this->owner)->getJson($this->url('feed/changes?since='.urlencode(now()->subDays(8)->toIso8601String())))->assertJsonPath('reset', true);
        FeedPost::query()->update(['updated_at' => now()]);
        collect(range(1, 20))->each(fn () => FeedPost::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->grace->id, 'author_name' => 'Grace Hopper']));
        $this->as($this->owner)->getJson($this->url('feed/changes?since='.urlencode(now()->toIso8601String())))->assertJsonPath('reset', true);
        $this->as($this->owner)->getJson($this->url('feed/changes'))->assertUnprocessable();
    }

    public function test_a_picture_is_made_smaller_before_it_is_kept_whichever_way_it_came(): void
    {
        // What is stored is looked at here.
        $this->storeFilesAsTheyAre();
        $photo = TestPictures::withPart(TestPictures::jpeg(95), 0xE1, TestPictures::exif(6));
        $send = function (string $contents) {
            $this->as($this->grace)->post($this->url('feed/files'), ['file' => UploadedFile::fake()->createWithContent('Offsite.jpg', $contents)], ['Accept' => 'application/json'])->assertCreated();

            return FeedFile::query()->latest('id')->firstOrFail();
        };

        // Through this server. The picture is turned for real, so the row has its sides as they are shown.
        $through = $send($photo);
        $kept = Storage::disk($through->disk)->get($through->path);
        $this->assertLessThan(strlen($photo) * 0.9, strlen($kept));
        $this->assertSame([strlen($kept), 200, 320], [$through->size, $through->width, $through->height]);

        // The web app writes its JPEGs at 86 before it sends them: that is close enough, and they stay as they are.
        $own = TestPictures::jpeg(86);
        $asis = $send($own);
        $this->assertSame($own, Storage::disk($asis->disk)->get($asis->path));

        // Straight to the bucket.
        $disk = $this->bucket();
        $link = $this->as($this->grace)->postJson($this->url('feed/files/uploads'), ['name' => 'Offsite.jpg', 'size' => strlen($photo)])->assertCreated()->json('upload');
        Storage::disk($disk)->put(FeedUpload::query()->sole()->path, $photo);
        $this->as($this->grace)->postJson($this->url("feed/files/uploads/{$link}"))->assertCreated();
        $direct = FeedFile::query()->latest('id')->firstOrFail();
        $this->assertSame($kept, Storage::disk($disk)->get($direct->path));
        $this->assertSame([strlen($kept), 200, 320], [$direct->size, $direct->width, $direct->height]);
    }

    public function test_with_a_bucket_the_app_uploads_and_loads_pictures_itself(): void
    {
        $this->storeFilesAsTheyAre();
        $disk = $this->bucket();
        $png = UploadedFile::fake()->image('Offsite.png', 400, 300)->getContent();

        $link = $this->as($this->grace)->postJson($this->url('feed/files/uploads'), ['name' => 'Offsite.png', 'size' => strlen($png)])->assertCreated()
            ->assertJsonPath('method', 'PUT')->assertJsonPath('headers.Content-Type', 'image/png');
        $upload = FeedUpload::query()->sole();
        $this->assertStringNotContainsString('Offsite', $upload->path);
        // Somebody else cannot finish it, and nothing is believed before it was looked at.
        $this->as($this->lin)->postJson($this->url('feed/files/uploads/'.$link->json('upload')))->assertNotFound();
        $this->as($this->grace)->postJson($this->url('feed/files/uploads/'.$link->json('upload')))->assertUnprocessable()->assertJsonPath('errors.file.0', 'The file did not arrive. Try the upload again.');

        Storage::disk($disk)->put($upload->path, $png);
        $file = $this->as($this->grace)->postJson($this->url('feed/files/uploads/'.$link->json('upload')))->assertCreated()
            ->assertJsonPath('attachment.width', 400)->assertJsonPath('attachment.direct', true)->assertJsonPath('attachment.thumb', null)->json('attachment.ref');
        // Asked twice, it is the same file, and it is no longer where the link can reach it.
        $this->as($this->grace)->postJson($this->url('feed/files/uploads/'.$link->json('upload')))->assertCreated()->assertJsonPath('attachment.ref', $file);
        $model = FeedFile::query()->sole();
        $this->assertNotSame($upload->path, $model->path);
        Storage::disk($disk)->assertMissing($upload->path);
        Storage::disk($disk)->assertExists($model->path);

        // The small copy: a small JPEG or WebP of the same shape, from whoever uploaded the picture.
        $thumb = fn (UploadedFile $picture, ?User $by = null) => $this->as($by ?? $this->grace)->post($this->url("feed/files/{$file}/thumb"), ['file' => $picture], ['Accept' => 'application/json']);
        $thumb(UploadedFile::fake()->image('t.jpg', 200, 150), $this->lin)->assertNotFound();
        $thumb(UploadedFile::fake()->image('t.png', 200, 150))->assertUnprocessable()->assertJsonPath('errors.file.0', 'That small copy is not a picture this server takes.');
        $thumb(UploadedFile::fake()->image('t.jpg', 200, 200))->assertUnprocessable()->assertJsonPath('errors.file.0', 'That small copy does not fit its picture.');
        $thumb(UploadedFile::fake()->image('t.jpg', 1600, 1200))->assertUnprocessable();
        $thumb(UploadedFile::fake()->image('t.jpg', 200, 150))->assertCreated();
        $model->refresh();
        $this->assertMatchesRegularExpression('#^feed/'.$this->workspace->id.'/thumbs/[0-9a-f-]{36}\.jpg$#', $model->thumb_path);
        Storage::disk($disk)->assertExists($model->thumb_path);
        // A second one changes nothing.
        $thumb(UploadedFile::fake()->image('t.jpg', 200, 150))->assertCreated();
        $this->assertSame($model->thumb_path, $model->fresh()->thumb_path);

        // The page brings a link to the small copy, and the picture itself has one for when it is opened.
        $ref = $this->share($this->grace, [$file], 'In the bucket')->assertCreated()->json('post.ref');
        $thumb(UploadedFile::fake()->image('t.jpg', 200, 150))->assertStatus(409);
        $picture = $this->as($this->lin)->getJson($this->url('feed'))->assertOk()->assertJsonPath('uploads.direct', true)->json('posts.0.files.0.thumb');
        $this->assertStringContainsString(basename($model->thumb_path), $picture['url']);
        $this->assertNotNull($picture['expires_at']);
        $whole = $this->as($this->lin)->getJson($this->url("feed/files/{$file}/link"))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('url');
        $this->assertStringContainsString(basename($model->path), $whole);
        $this->as($this->lin)->get($this->url("feed/files/{$file}?size=thumb"))->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        // A link that was handed out can be given back at any stage, until the file is posted.
        $again = fn () => $this->as($this->grace)->postJson($this->url('feed/files/uploads'), ['name' => 'Second.png', 'size' => strlen($png)])->assertCreated()->json('upload');
        $unused = $again();
        $staged = FeedUpload::query()->latest('id')->first();
        Storage::disk($disk)->put($staged->path, $png);
        $this->as($this->lin)->deleteJson($this->url("feed/files/uploads/{$unused}"))->assertNotFound();
        $this->as($this->grace)->deleteJson($this->url("feed/files/uploads/{$unused}"))->assertOk();
        Storage::disk($disk)->assertMissing($staged->path);
        $checked = $again();
        Storage::disk($disk)->put(FeedUpload::query()->latest('id')->first()->path, $png);
        $this->as($this->grace)->postJson($this->url("feed/files/uploads/{$checked}"))->assertCreated();
        $this->as($this->grace)->deleteJson($this->url("feed/files/uploads/{$checked}"))->assertOk();
        $this->assertSame(1, FeedFile::query()->count());
        $this->as($this->grace)->deleteJson($this->url('feed/files/uploads/'.$link->json('upload')))->assertStatus(409);
        // The rows of the links stay until the links are long dead, and go at night.
        $this->assertSame(3, FeedUpload::query()->count());
        $this->travel(2)->hours();
        $this->artisan('smackchat:prune-history')->assertSuccessful();
        $this->assertSame(0, FeedUpload::query()->count());
        $this->assertSame(1, FeedFile::query()->count());

        // What arrives is checked there, whatever its name says.
        $fake = $this->as($this->grace)->postJson($this->url('feed/files/uploads'), ['name' => 'virus.jpg', 'size' => 9])->assertCreated()->json('upload');
        Storage::disk($disk)->put(FeedUpload::query()->latest('id')->first()->path, 'MZ-binary');
        $this->as($this->grace)->postJson($this->url("feed/files/uploads/{$fake}"))->assertUnprocessable()->assertJsonPath('errors.file.0', 'That file is not a real .jpg file.');
        $this->assertSame(1, FeedFile::query()->count());
        $this->as($this->grace)->postJson($this->url('feed/files/uploads'), ['name' => 'clip.mp4', 'size' => 9])->assertUnprocessable();

        // Deleting the post takes the picture and its small copy out of the bucket.
        $this->as($this->grace)->deleteJson($this->url("feed/posts/{$ref}"))->assertOk();
        $this->assertSame(0, FeedFile::query()->count());
        Storage::disk($disk)->assertMissing($model->path);
        Storage::disk($disk)->assertMissing($model->thumb_path);
    }

    public function test_without_a_bucket_browsers_can_reach_files_come_through_this_server(): void
    {
        $this->as($this->grace)->postJson($this->url('feed/files/uploads'), ['name' => 'a.png', 'size' => 10])->assertStatus(409);
        $file = $this->upload($this->grace);
        $this->share($this->grace, [$file])->assertCreated()->assertJsonPath('post.files.0.direct', false)->assertJsonPath('post.files.0.thumb', ['url' => null, 'expires_at' => null]);
        $this->as($this->lin)->getJson($this->url("feed/files/{$file}/link"))->assertOk()->assertJsonPath('url', null);
        // Without a small copy the picture itself is the small copy.
        $this->as($this->lin)->get($this->url("feed/files/{$file}?size=thumb"))->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_a_file_that_was_not_posted_can_be_taken_back_and_is_swept_otherwise(): void
    {
        $taken = $this->upload($this->grace);
        $path = FeedFile::query()->sole()->path;
        $this->as($this->lin)->deleteJson($this->url("feed/files/{$taken}"))->assertNotFound();
        $this->as($this->grace)->deleteJson($this->url("feed/files/{$taken}"))->assertOk();
        Storage::disk('local')->assertMissing($path);

        $left = FeedFile::query()->findOrFail(OpaqueId::decode($this->upload($this->grace)));
        $posted = $this->upload($this->grace);
        $ref = $this->share($this->grace, [$posted], 'Stays')->json('post.ref');
        $this->travel(2)->hours();
        $this->artisan('smackchat:prune-history')->assertSuccessful();
        $this->assertModelExists($left);

        // Posts are never pruned, on any plan: only what was uploaded and not posted goes.
        $this->travel(200)->days();
        $this->artisan('smackchat:prune-history')->assertSuccessful();
        $this->assertModelMissing($left);
        Storage::disk('local')->assertMissing($left->path);
        $this->as($this->lin)->getJson($this->url('feed'))->assertJsonPath('posts.0.text', 'Stays')->assertJsonCount(1, 'posts.0.files');

        // A deleted post is a mark for a month, and then it is gone too.
        $this->as($this->grace)->deleteJson($this->url("feed/posts/{$ref}"))->assertOk();
        $this->assertSame(1, FeedPost::query()->count());
        $this->travel(31)->days();
        $this->artisan('smackchat:prune-history')->assertSuccessful();
        $this->assertSame(0, FeedPost::query()->count());
    }

    public function test_nobody_collects_files_without_posting_them_and_links_count_too(): void
    {
        config(['smackchat.feed.unsent_most' => 3]);
        $this->storeFilesAsTheyAre();
        $this->bucket();
        $this->upload($this->grace);
        $this->upload($this->grace);
        // A link that was asked for is a file on its way.
        $this->as($this->grace)->postJson($this->url('feed/files/uploads'), ['name' => 'a.png', 'size' => 10])->assertCreated();
        $this->as($this->grace)->postJson($this->url('feed/files/uploads'), ['name' => 'b.png', 'size' => 10])->assertUnprocessable()
            ->assertJsonPath('errors.file.0', 'You have many files that were not posted yet. Post or remove them first, or try again tomorrow.');
        $this->as($this->grace)->post($this->url('feed/files'), ['file' => $this->png()], ['Accept' => 'application/json'])->assertUnprocessable();
        // It is each person's own count.
        $this->upload($this->lin);
    }

    public function test_comments_come_a_page_at_a_time_and_are_no_longer_than_allowed(): void
    {
        $ref = $this->share($this->grace, [$this->upload($this->grace)], 'Read the comments')->assertCreated()->json('post.ref');
        $this->comment($this->lin, $ref, str_repeat('b', 1001))->assertUnprocessable();
        foreach (range(1, 5) as $number) {
            $this->comment($this->lin, $ref, 'Comment '.$number)->assertCreated();
        }

        $page = $this->as($this->grace)->getJson($this->url("feed/posts/{$ref}/comments?limit=2"))->assertOk()->assertJsonPath('has_more', true)->assertJsonPath('comments_count', 5);
        $this->assertSame(['Comment 4', 'Comment 5'], array_column($page->json('comments'), 'text'));
        $earlier = $this->as($this->grace)->getJson($this->url("feed/posts/{$ref}/comments?limit=3&before=".$page->json('comments.0.id')))->assertOk()->assertJsonPath('has_more', false);
        $this->assertSame(['Comment 1', 'Comment 2', 'Comment 3'], array_column($earlier->json('comments'), 'text'));

        // A post that is gone takes no more words.
        $this->as($this->grace)->deleteJson($this->url("feed/posts/{$ref}"))->assertOk();
        $this->comment($this->lin, $ref, 'Too late')->assertNotFound();
        $this->as($this->grace)->patchJson($this->url("feed/posts/{$ref}"), ['document' => $this->words('Back again')])->assertNotFound();
    }

    public function test_someone_who_leaves_keeps_their_posts_under_their_name_and_a_deleted_account_takes_them_along(): void
    {
        $file = $this->upload($this->grace);
        $ref = $this->share($this->grace, [$file], 'From Grace')->json('post.ref');
        $linsFile = $this->upload($this->lin);
        $lins = $this->share($this->lin, [$linsFile], 'From Lin')->json('post');
        $this->comment($this->grace, $lins['ref'], 'A comment by Grace')->assertCreated();
        $this->react($this->grace, $lins['ref'], '👍')->assertOk();
        $unposted = FeedFile::query()->findOrFail(OpaqueId::decode($this->upload($this->grace)));

        $export = $this->as($this->grace)->getJson('/api/me/export')->assertOk();
        $export->assertJsonPath('feed_posts.0.text', 'From Grace')->assertJsonPath('feed_posts.0.files', ['team.png'])->assertJsonPath('feed_comments.0.text', 'A comment by Grace');

        // Removed from the company: what she posted stays, under the name she posted it with.
        $this->as($this->owner)->deleteJson($this->url("members/{$this->grace->id}"))->assertOk();
        $this->as($this->lin)->getJson($this->url("feed/posts/{$ref}"))->assertOk()
            ->assertJsonPath('post.text', 'From Grace')->assertJsonPath('post.author', ['id' => null, 'name' => 'Grace Hopper', 'avatar_url' => null, 'avatar_color' => null]);
        $this->as($this->lin)->get($this->url("feed/files/{$file}"))->assertOk();

        // The account deleted: her posts, comments, reactions and files go, and the others' stay.
        $gracesFile = FeedFile::query()->findOrFail(OpaqueId::decode($file));
        $this->travel(1)->minutes();
        $since = urlencode(now()->toIso8601String());
        $this->travel(1)->minutes();
        // Lin was told of her comment and of her reaction, and has not looked.
        $this->as($this->lin)->getJson($this->url('members'))->assertJsonPath('notices.unread', 2);
        $this->as($this->grace)->deleteJson('/api/me', ['password' => 'password'])->assertOk();
        // What it was about is gone, so nothing is left to look at.
        $this->as($this->lin)->getJson($this->url('members'))->assertJsonPath('notices.unread', 0);

        $this->assertSame(['From Lin'], FeedPost::query()->shown()->get()->map->text()->all());
        $this->assertSame(0, FeedComment::query()->count() + FeedReaction::query()->count());
        $this->assertSame([OpaqueId::decode($linsFile)], FeedFile::query()->pluck('id')->all());
        Storage::disk('local')->assertMissing($gracesFile->path);
        Storage::disk('local')->assertMissing($unposted->path);
        $this->assertSame(0, StaleFile::query()->count());
        // Nothing of her stays on the mark, and an open page is told that the post is gone and the comment too.
        $this->assertSame('', FeedPost::query()->whereNotNull('deleted_at')->sole()->author_name);
        $this->as($this->lin)->getJson($this->url("feed/changes?since={$since}"))->assertOk()
            ->assertJsonPath('removed', [OpaqueId::decode($ref)])->assertJsonPath('posts.0.id', $lins['id'])->assertJsonPath('posts.0.comments_count', 0)->assertJsonPath('posts.0.reactions', []);
    }

    public function test_events_of_the_feed_say_nothing_and_a_burst_is_said_once(): void
    {
        $heard = [];
        $this->app->instance(AblyPublisher::class, Mockery::mock(AblyPublisher::class)->shouldIgnoreMissing()->shouldReceive('announce')->andReturnUsing(function (...$said) use (&$heard) {
            $heard[] = $said;
        })->getMock());

        $ref = $this->share($this->grace, [$this->upload($this->grace)], 'Quiet')->json('post.ref');
        $this->assertSame([[$this->workspace->id, 'feed.posted']], $heard);

        $heard = [];
        $this->react($this->lin, $ref, '👍')->assertOk();
        $this->react($this->owner, $ref, '👍')->assertOk();
        $this->comment($this->lin, $ref, 'One')->assertCreated();
        // The same request again changes nothing, and says nothing.
        $this->travel(5)->seconds();
        $this->react($this->lin, $ref, '👍')->assertOk();
        $this->assertSame([[$this->workspace->id, 'feed.changed']], $heard);

        $this->travel(5)->seconds();
        $this->comment($this->lin, $ref, 'Two')->assertCreated();
        $this->set(['comments' => false])->assertOk();
        $this->assertSame([[$this->workspace->id, 'feed.changed'], [$this->workspace->id, 'feed.changed'], [$this->workspace->id, 'member.changed']], $heard);
    }

    public function test_a_scheduled_post_waits_for_its_time_and_only_its_author_sees_it(): void
    {
        $told = [];
        $this->mock(WebPushNotifier::class)->shouldReceive('tell')->andReturnUsing(function (int $id, array $payload) use (&$told) {
            $told[] = [$id, $payload['body']];
        });
        $at = now()->addHours(3);
        $file = $this->upload($this->grace);

        $this->share($this->grace, [], 'Too late', ['publish_at' => now()->subMinute()->toIso8601String()])->assertUnprocessable()->assertJsonPath('errors.publish_at.0', 'Choose a time that is still to come.');
        $this->share($this->grace, [], 'Too far', ['publish_at' => now()->addDays(366)->toIso8601String()])->assertUnprocessable();
        $made = $this->as($this->grace)->postJson($this->url('feed/posts'), ['files' => [$file], 'document' => $this->words('Launch day with @Lin Chen', ['Lin Chen' => $this->lin->id]), 'client_id' => 'later-001', 'publish_at' => $at->toIso8601String()])
            ->assertCreated()->assertJsonPath('post.scheduled_for', $at->toIso8601String())->assertJsonPath('post.late', false);
        $ref = $made->json('post.ref');
        // Sent again, it is the same one.
        $this->share($this->grace, [$file], 'Launch day', ['client_id' => 'later-001', 'publish_at' => $at->toIso8601String()])->assertOk()->assertJsonPath('replayed', true);

        // Nobody is told, nothing is counted, and to everyone else it is not there: not the post, not its picture.
        $this->assertSame([], $told);
        $this->as($this->lin)->getJson($this->url('feed'))->assertOk()->assertJsonCount(0, 'posts')->assertJsonPath('scheduled', 0);
        $this->as($this->lin)->getJson($this->url('members'))->assertJsonPath('feed.unseen', 0);
        $this->as($this->lin)->getJson($this->url('feed/changes?since='.urlencode(now()->subMinute()->toIso8601String())))->assertOk()->assertJsonCount(0, 'posts');
        $this->as($this->lin)->getJson($this->url('feed/scheduled'))->assertOk()->assertJsonCount(0, 'posts');
        $this->as($this->lin)->get($this->url("feed/files/{$file}"))->assertNotFound();
        foreach ([['getJson', "feed/posts/{$ref}"], ['patchJson', "feed/scheduled/{$ref}"], ['postJson', "feed/scheduled/{$ref}/publish"], ['deleteJson', "feed/scheduled/{$ref}"]] as [$method, $path]) {
            $this->as($this->owner)->{$method}($this->url($path), ['publish_at' => now()->addDay()->toIso8601String()])->assertNotFound();
        }
        // Not a post yet for its author either: nothing to pin, react to or comment on.
        $this->as($this->grace)->getJson($this->url("feed/posts/{$ref}"))->assertNotFound();
        $this->comment($this->grace, $ref, 'Early')->assertNotFound();

        $this->as($this->grace)->getJson($this->url('feed'))->assertJsonCount(0, 'posts')->assertJsonPath('scheduled', 1);
        $this->as($this->grace)->getJson($this->url('feed/scheduled'))->assertOk()->assertJsonPath('posts.0.text', 'Launch day with @Lin Chen')->assertJsonCount(1, 'posts.0.files');
        $this->as($this->grace)->get($this->url("feed/files/{$file}"))->assertOk();

        // Other words and another time, while it waits.
        $later = now()->addHours(5);
        $this->as($this->grace)->patchJson($this->url("feed/scheduled/{$ref}"), ['publish_at' => now()->subHour()->toIso8601String()])->assertUnprocessable();
        $this->as($this->grace)->patchJson($this->url("feed/scheduled/{$ref}"), ['document' => $this->words('We launch with @Lin Chen', ['Lin Chen' => $this->lin->id]), 'publish_at' => $later->toIso8601String()])
            ->assertOk()->assertJsonPath('post.text', 'We launch with @Lin Chen')->assertJsonPath('post.scheduled_for', $later->toIso8601String());
        $this->assertStringNotContainsString('We launch', json_encode(DB::table('feed_posts')->get()));

        $this->travelTo($at->copy()->addMinute());
        $this->artisan('smackchat:post-scheduled')->assertSuccessful();
        $this->as($this->lin)->getJson($this->url('feed'))->assertJsonCount(0, 'posts');

        $this->travelTo($later->copy()->addSeconds(30));
        $this->artisan('smackchat:post-scheduled')->assertSuccessful();
        $this->artisan('smackchat:post-scheduled')->assertSuccessful();
        // On the feed as a post made now, with its picture, and the person it names is told.
        $posted = $this->as($this->lin)->getJson($this->url('feed'))->assertJsonCount(1, 'posts')->assertJsonPath('posts.0.text', 'We launch with @Lin Chen')
            ->assertJsonPath('posts.0.scheduled_for', null)->assertJsonPath('posts.0.created_at', now()->toIso8601String())->assertJsonCount(1, 'posts.0.files')->json('posts.0');
        $this->assertNotSame($ref, $posted['ref']);
        $this->assertSame([[$this->lin->id, 'Grace Hopper mentioned you in a post']], $told);
        $this->as($this->lin)->getJson($this->url('members'))->assertJsonPath('feed.unseen', 1);
        $this->as($this->lin)->get($this->url("feed/files/{$file}"))->assertOk();
        $this->as($this->grace)->getJson($this->url('feed/scheduled'))->assertJsonCount(0, 'posts');
        $this->as($this->grace)->patchJson($this->url("feed/scheduled/{$ref}"), ['document' => $this->words('Changed')])->assertNotFound();
        $this->assertSame(1, FeedPost::query()->count());
    }

    public function test_a_scheduled_post_is_posted_now_or_taken_back_and_not_by_itself_when_its_time_went_by(): void
    {
        $at = now()->addHour();
        $now = $this->share($this->grace, [], 'Sooner', ['publish_at' => $at->toIso8601String()])->assertCreated()->json('post.ref');
        $file = $this->upload($this->grace);
        $gone = $this->share($this->grace, [$file], null, ['publish_at' => $at->toIso8601String()])->assertCreated()->json('post.ref');
        $missed = $this->share($this->grace, [], 'Old news', ['publish_at' => $at->toIso8601String()])->assertCreated()->json('post.ref');
        $this->as($this->grace)->patchJson($this->url("feed/scheduled/{$gone}"), ['document' => null])->assertOk();

        $this->as($this->grace)->postJson($this->url("feed/scheduled/{$now}/publish"))->assertOk()->assertJsonPath('post.scheduled_for', null)->assertJsonPath('post.text', 'Sooner');
        $this->as($this->lin)->getJson($this->url('feed'))->assertJsonCount(1, 'posts');

        $this->as($this->grace)->deleteJson($this->url("feed/scheduled/{$gone}"))->assertOk();
        $this->as($this->grace)->get($this->url("feed/files/{$file}"))->assertNotFound();
        $this->assertSame(0, FeedFile::query()->count());

        // The feed was off at its time. Turned on again long after, the post stays with its author.
        $this->set(['enabled' => false])->assertOk();
        $this->travelTo($at->copy()->addMinutes(5));
        $this->artisan('smackchat:post-scheduled')->assertSuccessful();
        $this->travelTo($at->copy()->addHours(2));
        $this->set(['enabled' => true])->assertOk();
        $this->artisan('smackchat:post-scheduled')->assertSuccessful();
        $this->as($this->lin)->getJson($this->url('feed'))->assertJsonCount(1, 'posts');
        $this->as($this->grace)->getJson($this->url('feed/scheduled'))->assertJsonCount(1, 'posts')->assertJsonPath('posts.0.late', true);

        // Who may not post any more does not post through the clock either, and a post of someone who left goes.
        $soon = $this->share($this->lin, [], 'From Lin', ['publish_at' => now()->addMinutes(10)->toIso8601String()])->assertCreated()->json('post.ref');
        $this->set(['posting' => 'chosen'])->assertOk();
        $this->travel(11)->minutes();
        $this->artisan('smackchat:post-scheduled')->assertSuccessful();
        $this->as($this->owner)->getJson($this->url('feed'))->assertJsonCount(1, 'posts');
        $this->as($this->lin)->postJson($this->url("feed/scheduled/{$soon}/publish"))->assertForbidden();
        $this->as($this->grace)->postJson($this->url("feed/scheduled/{$missed}/publish"))->assertForbidden();
        $this->set(['posting' => 'everyone'])->assertOk();
        $this->as($this->grace)->postJson($this->url("feed/scheduled/{$missed}/publish"))->assertOk()->assertJsonPath('post.text', 'Old news');

        $this->as($this->owner)->deleteJson($this->url("members/{$this->lin->id}"))->assertOk();
        $this->artisan('smackchat:post-scheduled')->assertSuccessful();
        $this->assertSame(0, FeedPost::query()->waiting()->count());
        $this->as($this->owner)->getJson($this->url('feed'))->assertJsonCount(2, 'posts');
    }

    public function test_only_so_many_posts_wait_for_one_person(): void
    {
        config(['smackchat.feed.scheduled_most' => 2]);
        $at = ['publish_at' => now()->addDay()->toIso8601String()];
        $this->share($this->grace, [], 'One', $at)->assertCreated();
        $this->share($this->grace, [], 'Two', $at)->assertCreated();
        $this->share($this->grace, [], 'Three', $at)->assertUnprocessable()->assertJsonPath('errors.publish_at.0', 'You have 2 posts scheduled. Post or delete one first.');
        $this->share($this->lin, [], 'Hers', $at)->assertCreated();
        $this->share($this->grace, [], 'Now')->assertCreated();
    }

    private function bucket(): string
    {
        $disk = StorageBucket::query()->create([
            'workspace_id' => $this->workspace->id, 'account_id' => str_repeat('a', 32), 'bucket' => 'testing',
            'access_key_id' => 'test-key', 'secret_access_key' => 'test-secret', 'active' => true, 'direct' => true,
        ])->disk();
        Storage::fake($disk);

        return $disk;
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->image('team.png', 40, 30);
    }

    /** A picture that came through this server and is waiting to be posted. */
    private function upload(User $by): string
    {
        return $this->as($by)->post($this->url('feed/files'), ['file' => $this->png()], ['Accept' => 'application/json'])->assertCreated()->json('attachment.ref');
    }

    /**
     * @param  list<string>  $files
     * @param  array<string, mixed>  $more
     */
    private function share(User $by, array $files, ?string $text = null, array $more = []): TestResponse
    {
        return $this->as($by)->postJson($this->url('feed/posts'), ['files' => $files, 'document' => $text === null ? null : $this->words($text), ...$more]);
    }

    /**
     * What the editor sends for a line of text. "@Name" of someone in `$named` is a mention of them.
     *
     * @param  array<string, int>  $named  name => id
     * @return array<string, mixed>
     */
    private function words(string $text, array $named = []): array
    {
        $parts = [['type' => 'text', 'text' => $text]];
        foreach ($named as $name => $id) {
            $parts = collect($parts)->flatMap(function (array $part) use ($name, $id) {
                if ($part['type'] !== 'text' || ! str_contains($part['text'], '@'.$name)) {
                    return [$part];
                }
                [$before, $after] = explode('@'.$name, $part['text'], 2);

                return array_values(array_filter([
                    $before !== '' ? ['type' => 'text', 'text' => $before] : null,
                    ['type' => 'mention', 'attrs' => ['id' => $id, 'label' => $name]],
                    $after !== '' ? ['type' => 'text', 'text' => $after] : null,
                ]));
            })->all();
        }

        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $parts]]];
    }

    /** @param  array<string, mixed>  $more */
    private function comment(User $by, string $post, string $text, array $more = []): TestResponse
    {
        return $this->as($by)->postJson($this->url("feed/posts/{$post}/comments"), ['text' => $text, ...$more]);
    }

    private function react(User $by, string $post, string $emoji, bool $on = true): TestResponse
    {
        return $this->as($by)->putJson($this->url("feed/posts/{$post}/reactions"), ['emoji' => $emoji, 'on' => $on]);
    }

    /** @param  array<string, mixed>  $data */
    private function set(array $data): TestResponse
    {
        return $this->as($this->owner)->putJson($this->url('feed/settings'), $data);
    }

    /** @param  list<string>  $permissions */
    private function give(User $person, array $permissions): void
    {
        $this->as($this->owner)->putJson($this->url("members/{$person->id}/permissions"), ['permissions' => $permissions])->assertOk();
    }

    private function as(User $person): static
    {
        return $this->actingAs($person);
    }

    private function url(string $path): string
    {
        return rtrim("/api/workspaces/{$this->workspace->slug}/{$path}", '/');
    }
}

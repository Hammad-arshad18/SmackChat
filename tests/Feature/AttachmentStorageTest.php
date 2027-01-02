<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\AttachmentUpload;
use App\Models\Message;
use App\Models\StorageBucket;
use App\Models\User;
use App\Services\ChatFiles;
use App\Services\WorkspaceProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Support\E2eParty;
use Tests\Support\TestPictures;
use Tests\TestCase;

/** Chat files and profile photos in a company's own R2 bucket. The bucket is a fake disk: nothing here reaches the network. */
class AttachmentStorageTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $member;

    private string $slug;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storeFilesAsTheyAre();
        $this->owner = User::factory()->create();
        $workspace = app(WorkspaceProvisioner::class)->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        $this->slug = $workspace->slug;
        $this->disk = StorageBucket::query()->create([
            'workspace_id' => $workspace->id, 'account_id' => str_repeat('a', 32), 'bucket' => 'testing',
            'access_key_id' => 'test-key', 'secret_access_key' => 'test-secret', 'active' => true, 'direct' => true,
        ])->disk();
        Storage::fake($this->disk);
        $this->member = $this->join();
    }

    public function test_a_file_is_uploaded_confirmed_downloaded_and_deleted(): void
    {
        $link = $this->issue($this->owner, 'general', 'Q4 plan.png', strlen($this->png()))->assertCreated();
        $link->assertJsonPath('method', 'PUT')->assertJsonPath('headers.Content-Type', 'image/png');

        $upload = AttachmentUpload::query()->sole();
        $this->assertMatchesRegularExpression('#^chats/'.$upload->channel_id.'/[0-9a-f-]{36}\.png$#', $upload->path);
        $this->assertStringNotContainsString('plan', $upload->path);
        $this->assertEqualsWithDelta(600, now()->diffInSeconds($upload->expires_at), 5);

        Storage::disk($this->disk)->put($upload->path, $this->png());
        $attachment = $this->confirm($this->owner, 'general', $link->json('upload'))
            ->assertCreated()
            ->assertJsonPath('attachment.name', 'Q4 plan.png')
            ->assertJsonPath('attachment.mime', 'image/png')
            ->assertJsonPath('attachment.width', 30)
            ->assertJsonPath('attachment.direct', true)
            ->json('attachment');

        $row = Attachment::query()->sole();
        $this->assertSame($this->disk, $row->disk);
        $this->assertMatchesRegularExpression('#^chats/'.$row->channel_id.'/[0-9a-f-]{36}\.png$#', $row->path);
        Storage::disk($this->disk)->assertExists($row->path);

        // The key the upload link points at is empty again, so the link cannot change the file.
        $this->assertNotSame($upload->path, $row->path);
        Storage::disk($this->disk)->assertMissing($upload->path);

        $this->actingAs($this->member, 'sanctum')->getJson("/api/attachments/{$attachment['ref']}/link")
            ->assertOk()
            ->assertJsonStructure(['url', 'expires_at']);
        // The mobile app still loads it through this server.
        $this->actingAs($this->member, 'sanctum')->get($attachment['url'])
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        $this->actingAs($this->owner, 'sanctum')->deleteJson("/api/attachments/{$attachment['ref']}")->assertOk();
        Storage::disk($this->disk)->assertMissing($row->path);
        $this->assertModelMissing($row);
        $this->getJson("/api/attachments/{$attachment['ref']}/link")->assertNotFound();
    }

    public function test_someone_outside_the_chat_is_refused_everywhere(): void
    {
        $channel = $this->privateChannel();
        $link = $this->issue($this->owner, $channel, 'salaries.pdf', 9)->assertCreated();
        Storage::disk($this->disk)->put(AttachmentUpload::query()->sole()->path, "%PDF-1.7\n");

        $this->issue($this->member, $channel, 'a.pdf', 10)->assertForbidden();
        $this->confirm($this->member, $channel, $link->json('upload'))->assertForbidden();

        $ref = $this->confirm($this->owner, $channel, $link->json('upload'))->assertCreated()->json('attachment.ref');
        $this->actingAs($this->member, 'sanctum')->getJson("/api/attachments/{$ref}/link")->assertForbidden();
        $this->actingAs($this->member, 'sanctum')->deleteJson("/api/attachments/{$ref}")->assertForbidden();

        // Another workspace does not even learn that the file is there.
        $stranger = User::factory()->create();
        app(WorkspaceProvisioner::class)->create($stranger, 'Other Studio', 'UTC');
        $this->issue($stranger, 'general', 'a.pdf', 10)->assertStatus(403);
        $this->actingAs($stranger, 'sanctum')->getJson("/api/attachments/{$ref}/link")->assertNotFound();
        $this->actingAs($stranger, 'sanctum')->deleteJson("/api/attachments/{$ref}")->assertNotFound();

        $this->assertSame(1, Attachment::query()->count());
    }

    public function test_signing_in_is_required(): void
    {
        $this->postJson("/api/workspaces/{$this->slug}/channels/general/attachments/uploads", ['name' => 'a.pdf', 'size' => 1])->assertUnauthorized();
        $this->getJson('/api/attachments/v1.x/link')->assertUnauthorized();
        $this->deleteJson('/api/attachments/v1.x')->assertUnauthorized();
    }

    public function test_disallowed_empty_and_oversized_files_get_no_link(): void
    {
        config(['smackchat.uploads.max_bytes.image' => 1000]);

        foreach (['run.exe', 'page.html', 'logo.svg', 'photo.png.php', 'noextension'] as $name) {
            $this->issue($this->owner, 'general', $name, 10)->assertUnprocessable()->assertJsonValidationErrors('file');
        }

        $this->issue($this->owner, 'general', 'a.png', 1001)->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->issue($this->owner, 'general', 'a.png', 0)->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->issue($this->owner, 'general', 'a.png', 1000)->assertCreated();
        $this->assertSame(1, AttachmentUpload::query()->count());
    }

    public function test_a_file_that_is_not_what_was_promised_is_deleted(): void
    {
        $cases = [
            'larger than promised' => ['a.png', 20, $this->png()],
            'a page called a picture' => ['a.png', null, '<html><script>alert(1)</script></html>'],
            'a program called a PDF' => ['a.pdf', null, "MZ\x90\x00\x03\x00\x00\x00\x04\x00"],
            'a picture called a document' => ['a.docx', null, $this->png()],
        ];

        foreach ($cases as $case => [$name, $size, $contents]) {
            $link = $this->issue($this->owner, 'general', $name, $size ?? strlen($contents))->assertCreated();
            Storage::disk($this->disk)->put(AttachmentUpload::query()->latest('id')->first()->path, $contents);

            $this->confirm($this->owner, 'general', $link->json('upload'))->assertUnprocessable()->assertJsonValidationErrors('file');
            $this->assertSame([], Storage::disk($this->disk)->allFiles(), $case);
        }

        $this->assertSame(0, Attachment::query()->count());
    }

    public function test_confirming_needs_the_file_and_the_person_who_asked(): void
    {
        $link = $this->issue($this->owner, 'general', 'notes.txt', 5)->assertCreated()->json('upload');

        $this->confirm($this->owner, 'general', $link)->assertUnprocessable()->assertJsonValidationErrors('file');
        Storage::disk($this->disk)->put(AttachmentUpload::query()->sole()->path, 'hello');
        $this->confirm($this->member, 'general', $link)->assertNotFound();
        $this->confirm($this->owner, 'timesheets', $link)->assertNotFound();

        // The answer can get lost on the way: asking again gives the same attachment.
        $first = $this->confirm($this->owner, 'general', $link)->assertCreated()->json('attachment.id');
        $this->assertSame($first, $this->confirm($this->owner, 'general', $link)->assertCreated()->json('attachment.id'));
        $this->assertSame(1, Attachment::query()->count());
    }

    public function test_only_the_uploader_or_a_moderator_deletes_a_file_from_a_message(): void
    {
        $attachment = $this->uploaded($this->member);
        $message = E2eParty::register($this->actingAs($this->member, 'sanctum'))
            ->send($this, $this->slug, 'general', 'The file you wanted.', ['attachment_ids' => [$attachment->id]])
            ->assertCreated()->json('message');
        $this->assertCount(1, $message['attachments']);

        $this->actingAs($this->join(), 'sanctum')->deleteJson('/api/attachments/'.$attachment->ref())->assertForbidden();
        Storage::disk($this->disk)->assertExists($attachment->path);

        $this->actingAs($this->owner, 'sanctum')->deleteJson('/api/attachments/'.$attachment->ref())
            ->assertOk()
            ->assertJsonPath('event', 'message.updated')
            ->assertJsonPath('message.attachments', []);
        Storage::disk($this->disk)->assertMissing($attachment->path);
        $this->assertDatabaseHas('audit_events', ['action' => 'attachment.deleted_by_manager', 'actor_id' => $this->owner->id]);
    }

    public function test_the_row_stays_when_storage_cannot_delete_the_file(): void
    {
        $attachment = $this->uploaded($this->owner);
        $secret = 'AKIA-should-not-be-logged';
        Log::spy();
        Storage::shouldReceive('disk')->andThrow(new RuntimeException('Request failed for '.$secret));

        $this->actingAs($this->owner, 'sanctum')->deleteJson('/api/attachments/'.$attachment->ref())->assertStatus(503);

        $this->assertModelExists($attachment);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => ! str_contains(json_encode([$message, $context]), $secret));
    }

    public function test_abandoned_uploads_and_late_writes_are_swept(): void
    {
        $abandoned = $this->issue($this->owner, 'general', 'a.txt', 5)->assertCreated();
        Storage::disk($this->disk)->put(AttachmentUpload::query()->sole()->path, 'hello');
        $kept = $this->uploaded($this->owner);
        // Sent through the old link after the file had been confirmed.
        Storage::disk($this->disk)->put(AttachmentUpload::query()->latest('id')->first()->path, 'changed');

        $this->artisan('smackchat:prune-history')->assertSuccessful();
        $this->assertCount(3, Storage::disk($this->disk)->allFiles());

        $this->travel(2)->hours();
        $this->artisan('smackchat:prune-history')->assertSuccessful();
        $this->assertSame([$kept->path], Storage::disk($this->disk)->allFiles());
        $this->assertSame(0, AttachmentUpload::query()->count());
        $this->assertModelExists($kept);
        $this->confirm($this->owner, 'general', $abandoned->json('upload'))->assertNotFound();
    }

    public function test_deleting_a_message_deletes_its_files_and_no_others(): void
    {
        $party = E2eParty::register($this->actingAs($this->member, 'sanctum'));
        [$first, $second, $other] = [$this->uploaded($this->member), $this->uploaded($this->member), $this->uploaded($this->member)];
        $send = fn (array $ids, array $extra = []) => $party
            ->send($this->actingAs($this->member, 'sanctum'), $this->slug, 'general', 'Files.', ['attachment_ids' => $ids, ...$extra])
            ->assertCreated()->json('message.id');
        $message = $send([$first->id, $second->id]);
        $send([$other->id], ['parent_id' => $message]);

        $this->deleteJson("/api/workspaces/{$this->slug}/messages/{$message}")
            ->assertOk()
            ->assertJsonPath('message.deleted', true)
            ->assertJsonPath('message.attachments', []);

        // The reply is still there, and so is its file.
        $this->assertSame([$other->path], Storage::disk($this->disk)->allFiles());
        $this->assertSame([$other->id], Attachment::query()->pluck('id')->all());
        $this->getJson('/api/attachments/'.$first->ref().'/link')->assertNotFound();
    }

    public function test_files_storage_could_not_delete_go_with_the_next_clean_up(): void
    {
        $party = E2eParty::register($this->actingAs($this->member, 'sanctum'));
        $send = fn (Attachment $file, array $extra = []) => $party
            ->send($this->actingAs($this->member, 'sanctum'), $this->slug, 'general', 'A file.', ['attachment_ids' => [$file->id], ...$extra])
            ->assertCreated()->json('message.id');
        $deleted = $send($this->uploaded($this->member));
        $root = $send($this->uploaded($this->member));
        $reply = $send($this->uploaded($this->member), ['parent_id' => $root]);

        $storage = Storage::getFacadeRoot();
        $away = fn () => Storage::shouldReceive('disk')->andThrow(new RuntimeException('Storage is away.'));
        $away();
        $this->deleteJson("/api/workspaces/{$this->slug}/messages/{$deleted}")->assertOk()->assertJsonPath('message.attachments', []);
        $this->assertSame(3, Attachment::query()->count());

        // Old history waits as well: without its rows nobody would know which files are left.
        $this->travel(config('smackchat.retention_days') + 1)->days();
        $this->artisan('smackchat:prune-history')->assertSuccessful();
        $this->assertDatabaseHas('messages', ['id' => $root]);
        $this->assertDatabaseHas('messages', ['id' => $reply]);

        Storage::swap($storage);
        $this->assertCount(3, Storage::disk($this->disk)->allFiles());
        $this->artisan('smackchat:prune-history')->assertSuccessful();
        $this->assertSame([], Storage::disk($this->disk)->allFiles());
        $this->assertSame(0, Attachment::query()->count());
        $this->assertDatabaseMissing('messages', ['id' => $root]);
    }

    public function test_the_archive_plan_also_clears_files_of_deleted_messages(): void
    {
        $this->owner->currentWorkspace->update(['plan' => 'archive']);
        $kept = $this->uploaded($this->member);
        $gone = $this->uploaded($this->member);
        $party = E2eParty::register($this->actingAs($this->member, 'sanctum'));
        $party->send($this, $this->slug, 'general', 'Kept.', ['attachment_ids' => [$kept->id]])->assertCreated();
        $message = $party->send($this, $this->slug, 'general', 'Gone.', ['attachment_ids' => [$gone->id]])->assertCreated()->json('message.id');
        // As messages were deleted before their files went with them.
        Message::query()->whereKey($message)->update(['deleted_at' => now(), 'ciphertext' => '']);

        $this->travel(400)->days();
        $this->artisan('smackchat:prune-history')->assertSuccessful();
        $this->assertSame([$kept->path], Storage::disk($this->disk)->allFiles());
    }

    public function test_a_cancelled_upload_is_deleted_however_far_it_got(): void
    {
        $cancel = fn (User $person, string $upload) => $this->actingAs($person, 'sanctum')
            ->deleteJson("/api/workspaces/{$this->slug}/channels/general/attachments/uploads/{$upload}");

        // Sent to storage but not checked yet.
        $waiting = $this->issue($this->member, 'general', 'a.txt', 5)->assertCreated()->json('upload');
        Storage::disk($this->disk)->put(AttachmentUpload::query()->sole()->path, 'hello');
        $cancel($this->owner, $waiting)->assertNotFound();
        $this->assertCount(1, Storage::disk($this->disk)->allFiles());
        $cancel($this->member, $waiting)->assertOk();
        $this->assertSame([], Storage::disk($this->disk)->allFiles());
        $this->confirm($this->member, 'general', $waiting)->assertUnprocessable();

        // Checked, but the browser had stopped listening for the answer.
        $checked = $this->uploaded($this->member);
        $upload = AttachmentUpload::query()->latest('id')->first();
        $cancel($this->member, $upload->ref())->assertOk();
        $this->assertModelMissing($checked);
        $this->assertSame([], Storage::disk($this->disk)->allFiles());
        // The row stays: its link can still put something there.
        $this->assertModelExists($upload);

        // Too late once it is in a message.
        $sent = $this->uploaded($this->member);
        E2eParty::register($this->actingAs($this->member, 'sanctum'))
            ->send($this, $this->slug, 'general', 'Here.', ['attachment_ids' => [$sent->id]])->assertCreated();
        $cancel($this->member, AttachmentUpload::query()->latest('id')->first()->ref())->assertStatus(409);
        Storage::disk($this->disk)->assertExists($sent->path);
    }

    public function test_a_file_that_was_never_sent_is_cleared_after_three_days(): void
    {
        $unsent = $this->uploaded($this->member);
        $sent = $this->uploaded($this->member);
        E2eParty::register($this->actingAs($this->member, 'sanctum'))
            ->send($this, $this->slug, 'general', 'Here.', ['attachment_ids' => [$sent->id]])->assertCreated();

        // A phone may still have the message waiting in its outbox.
        $this->travel(2)->days();
        $this->artisan('smackchat:prune-history')->assertSuccessful();
        Storage::disk($this->disk)->assertExists($unsent->path);

        $this->travel(2)->days();
        $this->artisan('smackchat:prune-history')->assertSuccessful();
        $this->assertSame([$sent->path], Storage::disk($this->disk)->allFiles());
        $this->assertModelMissing($unsent);
    }

    public function test_pruned_history_and_a_deleted_account_take_their_files_along(): void
    {
        $old = $this->uploaded($this->member);
        E2eParty::register($this->actingAs($this->member, 'sanctum'))
            ->send($this, $this->slug, 'general', 'Old news.', ['attachment_ids' => [$old->id]])->assertCreated();
        $this->travel(config('smackchat.retention_days') + 1)->days();
        $this->artisan('smackchat:prune-history')->assertSuccessful();
        Storage::disk($this->disk)->assertMissing($old->path);

        $theirs = $this->uploaded($this->member);
        $others = $this->uploaded($this->owner);
        $this->actingAs($this->member, 'sanctum')->deleteJson('/api/me', ['password' => 'password'])->assertOk();
        Storage::disk($this->disk)->assertMissing($theirs->path);
        Storage::disk($this->disk)->assertExists($others->path);
    }

    public function test_a_file_sent_through_the_server_follows_the_same_rules(): void
    {
        $send = fn (string $name, string $contents): TestResponse => $this->actingAs($this->owner, 'sanctum')->post(
            "/api/workspaces/{$this->slug}/channels/general/attachments",
            ['file' => UploadedFile::fake()->createWithContent($name, $contents)],
            ['Accept' => 'application/json'],
        );

        $send('page.html', '<html></html>')->assertUnprocessable();
        $send('photo.png', '<svg xmlns="http://www.w3.org/2000/svg"></svg>')->assertUnprocessable();
        $send('photo.png', $this->png())->assertCreated()->assertJsonPath('attachment.direct', true);
        $this->assertStringStartsWith('chats/', Attachment::query()->sole()->path);
        Storage::disk($this->disk)->assertExists(Attachment::query()->sole()->path);
    }

    public function test_files_from_before_r2_are_moved_into_it(): void
    {
        Storage::fake('local');
        $channel = $this->owner->currentWorkspace->channels()->where('slug', 'general')->sole();
        [$first, $second, $lost] = array_map(fn (string $name) => Attachment::query()->create([
            'channel_id' => $channel->id, 'user_id' => $this->owner->id, 'disk' => 'local', 'path' => 'attachments/1/1/'.$name,
            'original_name' => $name, 'extension' => 'txt', 'mime_type' => 'text/plain', 'size' => 5,
        ]), ['first.txt', 'second.txt', 'lost.txt']);
        Storage::disk('local')->put($first->path, 'hello');
        Storage::disk('local')->put($second->path, 'world');

        $this->artisan('smackchat:move-files --dry-run')->assertSuccessful();
        $this->assertSame('local', $first->fresh()->disk);

        $this->artisan('smackchat:move-files')->assertSuccessful();
        foreach ([[$first, 'hello'], [$second, 'world']] as [$old, $contents]) {
            $this->assertSame($this->disk, $old->fresh()->disk);
            $this->assertStringStartsWith('chats/'.$channel->id.'/', $old->fresh()->path);
            $this->assertSame($contents, Storage::disk($this->disk)->get($old->fresh()->path));
            Storage::disk('local')->assertExists($old->path);
        }
        $this->assertSame('local', $lost->fresh()->disk);

        // Again: nothing is moved twice.
        $this->artisan('smackchat:move-files')->assertSuccessful();
        $this->assertCount(2, Storage::disk($this->disk)->allFiles());
    }

    public function test_a_profile_photo_is_kept_in_r2_and_read_through_this_server(): void
    {
        Storage::fake('local');
        $stranger = User::factory()->create();
        $post = fn (UploadedFile $file) => $this->actingAs($this->owner, 'sanctum')->post('/api/me/avatar', ['avatar' => $file], ['Accept' => 'application/json']);

        $address = $post(UploadedFile::fake()->createWithContent('holiday photo.png', $this->png()))->assertOk()->json('user.avatar_url');
        $owner = $this->owner->fresh();
        $this->assertSame($this->disk, $owner->avatar_disk);
        $this->assertMatchesRegularExpression('#^avatars/'.$owner->id.'/[0-9a-f-]{36}\.png$#', $owner->avatar_path);
        Storage::disk($this->disk)->assertExists($owner->avatar_path);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertStringNotContainsString('holiday', $owner->avatar_path);
        $this->assertStringNotContainsString($owner->avatar_path, $address);

        $shown = $this->actingAs($this->member, 'sanctum')->get($address)->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($this->png(), $shown->streamedContent());
        $this->actingAs($this->member, 'sanctum')->get($address, ['If-None-Match' => $shown->headers->get('ETag')])->assertStatus(304);
        $this->actingAs($stranger, 'sanctum')->get($address)->assertForbidden();

        // The address changes with the photo and with nothing else, so browsers keep their copy.
        $this->travel(5)->minutes();
        $this->actingAs($this->owner, 'sanctum')->postJson('/api/heartbeat')->assertOk();
        $this->assertSame($address, $this->owner->fresh()->avatarUrl());

        $first = $owner->avatar_path;
        $next = $post(UploadedFile::fake()->image('new.jpg', 40, 40))->assertOk()->json('user.avatar_url');
        $this->assertNotSame($address, $next);
        Storage::disk($this->disk)->assertMissing($first);
        $this->assertSame([$this->owner->fresh()->avatar_path], Storage::disk($this->disk)->allFiles());

        $this->actingAs($this->owner, 'sanctum')->deleteJson('/api/me/avatar')->assertOk()->assertJsonPath('user.avatar_url', null);
        $this->assertSame([], Storage::disk($this->disk)->allFiles());
        $this->actingAs($this->member, 'sanctum')->get($next)->assertNotFound();
    }

    public function test_a_photo_from_before_r2_still_shows_and_can_be_moved(): void
    {
        Storage::fake('local');
        $lost = $this->join();
        $this->member->forceFill(['avatar_path' => 'avatars/'.$this->member->id.'/old.jpeg'])->save();
        $lost->forceFill(['avatar_path' => 'avatars/'.$lost->id.'/lost.png'])->save();
        Storage::disk('local')->put($this->member->avatar_path, $this->png());
        $old = $this->member->avatar_path;
        $show = fn () => $this->actingAs($this->owner, 'sanctum')->get($this->member->fresh()->avatarUrl())->assertOk()->assertHeader('Content-Type', 'image/png');
        $show();

        $this->artisan('smackchat:move-files --dry-run')->assertSuccessful();
        $this->assertSame('local', $this->member->fresh()->avatar_disk);

        $this->artisan('smackchat:move-files')->assertSuccessful();
        $this->artisan('smackchat:delete-old-copies --force')->assertSuccessful();
        $moved = $this->member->fresh();
        // The old name said .jpeg. The key says what the file is.
        $this->assertSame($this->disk, $moved->avatar_disk);
        $this->assertMatchesRegularExpression('#^avatars/'.$moved->id.'/[0-9a-f-]{36}\.png$#', $moved->avatar_path);
        $this->assertSame($this->png(), Storage::disk($this->disk)->get($moved->avatar_path));
        Storage::disk('local')->assertMissing($old);
        $this->assertSame($this->png(), $show()->streamedContent());
        $this->assertSame('local', $lost->fresh()->avatar_disk);

        // Again: nothing is moved twice.
        $this->artisan('smackchat:move-files')->assertSuccessful();
        $this->assertCount(1, Storage::disk($this->disk)->allFiles());
    }

    public function test_a_deleted_account_takes_its_photo_along(): void
    {
        $this->actingAs($this->member, 'sanctum')->post('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('me.png')])->assertOk();
        $this->assertCount(1, Storage::disk($this->disk)->allFiles());

        $this->actingAs($this->member, 'sanctum')->deleteJson('/api/me', ['password' => 'password'])->assertOk();
        $this->assertSame([], Storage::disk($this->disk)->allFiles());
    }

    public function test_the_photo_stays_as_it_was_when_storage_is_not_answering(): void
    {
        $secret = 'AKIA-should-not-be-logged';
        Log::spy();
        Storage::shouldReceive('disk')->andThrow(new RuntimeException('Request failed for '.$secret));

        $this->actingAs($this->owner, 'sanctum')->post('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('me.png')], ['Accept' => 'application/json'])->assertStatus(503);

        $this->assertNull($this->owner->fresh()->avatar_path);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => ! str_contains(json_encode([$message, $context]), $secret));
    }

    public function test_a_removed_photo_stays_known_until_storage_deletes_it(): void
    {
        $this->actingAs($this->owner, 'sanctum')->post('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('me.png')])->assertOk();
        $path = $this->owner->fresh()->avatar_path;

        $storage = Storage::getFacadeRoot();
        Storage::shouldReceive('disk')->andThrow(new RuntimeException('Storage is away.'));
        $this->deleteJson('/api/me/avatar')->assertStatus(503);
        $this->assertSame($path, $this->owner->fresh()->avatar_path);

        Storage::swap($storage);
        $this->deleteJson('/api/me/avatar')->assertOk();
        $this->assertSame([], Storage::disk($this->disk)->allFiles());
    }

    public function test_of_two_photos_sent_at_once_only_the_last_is_kept(): void
    {
        // Both requests read the account before either had stored its photo.
        [$one, $two] = [User::query()->find($this->owner->id), User::query()->find($this->owner->id)];
        app(ChatFiles::class)->keepAvatar($one, UploadedFile::fake()->image('one.png'), $this->owner->currentWorkspace);
        app(ChatFiles::class)->keepAvatar($two, UploadedFile::fake()->image('two.png'), $this->owner->currentWorkspace);

        $this->assertSame([$this->owner->fresh()->avatar_path], Storage::disk($this->disk)->allFiles());
    }

    public function test_without_a_bucket_files_stay_on_the_server(): void
    {
        // Not in the server's own bucket either, whatever keys it has.
        config(['filesystems.disks.r2.key' => 'server-key', 'filesystems.disks.r2.secret' => 'server-secret']);
        StorageBucket::query()->sole()->delete();
        Storage::fake('local');
        Storage::fake('r2');

        $this->issue($this->owner, 'general', 'a.pdf', 10)->assertStatus(409);
        $this->actingAs($this->owner, 'sanctum')->getJson("/api/workspaces/{$this->slug}")
            ->assertJsonPath('workspace.uploads.direct', false)
            ->assertJsonPath('workspace.uploads.types.png', 20 * 1024 * 1024);
        $this->post("/api/workspaces/{$this->slug}/channels/general/attachments", ['file' => UploadedFile::fake()->createWithContent('a.txt', 'hello')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('attachment.direct', false);
        Storage::disk('local')->assertExists(Attachment::query()->sole()->path);
        $this->assertSame([], Storage::disk('r2')->allFiles());
    }

    public function test_links_are_signed_for_the_private_bucket_and_carry_no_secret(): void
    {
        // The real driver. Signing happens here, so this needs no network either.
        Storage::forgetDisk($this->disk);
        $files = app(ChatFiles::class);
        $channel = $this->owner->currentWorkspace->channels()->where('slug', 'general')->sole();
        $link = $files->issue($channel, $this->owner, 'a.pdf', 10);
        $path = AttachmentUpload::query()->sole()->path;

        $this->assertStringStartsWith('https://'.str_repeat('a', 32).'.r2.cloudflarestorage.com/testing/'.$path.'?', $link['url']);
        parse_str(parse_url($link['url'], PHP_URL_QUERY), $query);
        $this->assertEqualsWithDelta(600, (int) $query['X-Amz-Expires'], 2);
        $this->assertSame('host', $query['X-Amz-SignedHeaders']);
        // A checksum of nothing would make R2 refuse every upload.
        $this->assertStringNotContainsStringIgnoringCase('checksum', $link['url']);
        $this->assertStringNotContainsString('test-secret', json_encode($link));

        $attachment = Attachment::query()->create([
            'channel_id' => $channel->id, 'user_id' => $this->owner->id, 'disk' => $this->disk, 'path' => $path,
            'original_name' => '100% "übersicht"/v2.pdf', 'extension' => 'pdf', 'mime_type' => 'application/pdf', 'size' => 10,
        ]);
        parse_str(parse_url($files->downloadLink($attachment)['url'], PHP_URL_QUERY), $query);
        $this->assertSame('application/pdf', $query['response-content-type']);
        $this->assertStringStartsWith('inline;', $query['response-content-disposition']);
    }

    private function join(): User
    {
        $person = User::factory()->create();
        app(WorkspaceProvisioner::class)->admit($this->owner->fresh()->currentWorkspace, $person, 'member');

        return $person;
    }

    public function test_a_picture_is_made_smaller_before_it_is_kept_whichever_way_it_came(): void
    {
        $photo = TestPictures::jpeg(95);
        $sent = fn (string $name, string $contents) => $this->actingAs($this->owner, 'sanctum')
            ->post("/api/workspaces/{$this->slug}/channels/general/attachments", ['file' => UploadedFile::fake()->createWithContent($name, $contents)], ['Accept' => 'application/json'])
            ->assertCreated();

        // Through this server, as the mobile app sends it.
        $through = Attachment::query()->findOrFail($sent('Holiday.jpg', $photo)->assertJsonPath('attachment.width', 320)->json('attachment.id'));
        $kept = Storage::disk($this->disk)->get($through->path);
        $this->assertLessThan(strlen($photo) * 0.9, strlen($kept));
        $this->assertSame(strlen($kept), $through->size);
        $this->assertSame([320, 200, IMAGETYPE_JPEG], array_slice(getimagesizefromstring($kept), 0, 3));

        // Straight to the bucket: the size the app said is the one that has to arrive, and the row has the one that is kept.
        $link = $this->issue($this->owner, 'general', 'Offsite.jpg', strlen($photo))->assertCreated();
        Storage::disk($this->disk)->put(AttachmentUpload::query()->sole()->path, $photo);
        $direct = Attachment::query()->findOrFail($this->confirm($this->owner, 'general', $link->json('upload'))->assertCreated()->json('attachment.id'));
        $this->assertSame($kept, Storage::disk($this->disk)->get($direct->path));
        $this->assertSame(strlen($kept), $direct->size);
        $this->actingAs($this->member, 'sanctum')->get($direct->url())->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        // One that was compressed before, and what is not a picture, are kept byte for byte.
        foreach (['Small.jpg' => TestPictures::jpeg(80), 'notes.txt' => str_repeat('hello ', 400)] as $name => $contents) {
            $row = Attachment::query()->findOrFail($sent($name, $contents)->json('attachment.id'));
            $this->assertSame($contents, Storage::disk($this->disk)->get($row->path));
            $this->assertSame(strlen($contents), $row->size);
        }

        config(['smackchat.pictures.compress' => false]);
        $row = Attachment::query()->findOrFail($sent('Asis.jpg', $photo)->json('attachment.id'));
        $this->assertSame($photo, Storage::disk($this->disk)->get($row->path));
    }

    public function test_a_forwarded_file_is_a_copy_for_the_new_conversation(): void
    {
        $channel = $this->privateChannel();
        $this->actingAs($this->owner, 'sanctum');
        $party = E2eParty::register($this);
        $file = $this->uploaded($this->owner);
        $original = $party->send($this, $this->slug, 'general', 'Read this', ['attachment_ids' => [$file->id]])->assertCreated()->json('message.id');

        $copy = $this->copies($this->owner, $channel, $original)->assertCreated()
            ->assertJsonCount(1, 'attachments')
            ->assertJsonPath('attachments.0.name', 'notes.txt')
            ->json('attachments.0');
        $row = Attachment::query()->findOrFail($copy['id']);
        $this->assertNotSame($file->path, $row->path);
        $this->assertNull($row->message_id);
        $this->assertSame('hello', Storage::disk($this->disk)->get($row->path));
        $party->send($this, $this->slug, $channel, 'From general', ['attachment_ids' => [$row->id]])->assertCreated();

        // Only people of the new conversation open it, and it outlives the message it came from.
        $this->actingAs($this->member, 'sanctum')->getJson("/api/attachments/{$copy['ref']}/link")->assertForbidden();
        $this->actingAs($this->owner, 'sanctum')->deleteJson("/api/workspaces/{$this->slug}/messages/{$original}")->assertOk();
        Storage::disk($this->disk)->assertMissing($file->path);
        Storage::disk($this->disk)->assertExists($row->path);

        $this->copies($this->owner, $channel, $original)->assertUnprocessable();
    }

    public function test_files_are_forwarded_only_by_someone_who_reads_them_and_can_send_there(): void
    {
        $channel = $this->privateChannel();
        $this->actingAs($this->owner, 'sanctum');
        $party = E2eParty::register($this);
        $upload = $this->issue($this->owner, $channel, 'notes.txt', 5)->assertCreated()->json('upload');
        Storage::disk($this->disk)->put(AttachmentUpload::query()->sole()->path, 'hello');
        $file = $this->confirm($this->owner, $channel, $upload)->assertCreated()->json('attachment.id');
        $secret = $party->send($this, $this->slug, $channel, 'Closed', ['attachment_ids' => [$file]])->assertCreated()->json('message.id');
        $open = $party->send($this, $this->slug, 'general', 'Open')->assertCreated()->json('message.id');

        $this->copies($this->member, 'general', $secret)->assertForbidden();
        $this->copies($this->member, $channel, $open)->assertForbidden();

        $stranger = User::factory()->create();
        $other = app(WorkspaceProvisioner::class)->create($stranger, 'Other Studio', 'UTC');
        $this->actingAs($stranger, 'sanctum')
            ->postJson("/api/workspaces/{$other->slug}/channels/general/attachments/copies", ['message_id' => $open])
            ->assertNotFound();
        $this->assertSame(1, Attachment::query()->count());
    }

    public function test_files_are_forwarded_all_or_none(): void
    {
        $this->actingAs($this->owner, 'sanctum');
        $party = E2eParty::register($this);
        $files = [$this->uploaded($this->owner), $this->uploaded($this->owner)];
        $message = $party->send($this, $this->slug, 'general', 'Two', ['attachment_ids' => [$files[0]->id, $files[1]->id]])->assertCreated()->json('message.id');
        Storage::disk($this->disk)->delete($files[1]->path);
        $before = Storage::disk($this->disk)->allFiles();

        $this->copies($this->owner, 'general', $message)->assertUnprocessable();
        $this->assertSame(2, Attachment::query()->count());
        $this->assertSame($before, Storage::disk($this->disk)->allFiles());
    }

    public function test_an_older_file_on_the_server_is_forwarded_into_the_bucket(): void
    {
        Storage::fake('local');
        $this->actingAs($this->owner, 'sanctum');
        $party = E2eParty::register($this);
        $file = $this->uploaded($this->owner);
        $message = $party->send($this, $this->slug, 'general', 'Old', ['attachment_ids' => [$file->id]])->assertCreated()->json('message.id');
        Storage::disk('local')->put('old/notes.txt', 'hello');
        $file->update(['disk' => 'local', 'path' => 'old/notes.txt']);

        $row = Attachment::query()->findOrFail($this->copies($this->owner, 'general', $message)->assertCreated()->json('attachments.0.id'));
        $this->assertSame($this->disk, $row->disk);
        $this->assertSame('hello', Storage::disk($this->disk)->get($row->path));
        Storage::disk('local')->assertExists('old/notes.txt');
    }

    private function copies(User $person, string $channel, int $message): TestResponse
    {
        return $this->actingAs($person, 'sanctum')
            ->postJson("/api/workspaces/{$this->slug}/channels/{$channel}/attachments/copies", ['message_id' => $message]);
    }

    private function privateChannel(): string
    {
        return $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/workspaces/{$this->slug}/channels", ['name' => 'Payroll', 'private' => true, 'member_ids' => []])
            ->assertCreated()->json('slug');
    }

    private function issue(User $person, string $channel, string $name, int $size): TestResponse
    {
        return $this->actingAs($person, 'sanctum')
            ->postJson("/api/workspaces/{$this->slug}/channels/{$channel}/attachments/uploads", ['name' => $name, 'size' => $size]);
    }

    private function confirm(User $person, string $channel, string $upload): TestResponse
    {
        return $this->actingAs($person, 'sanctum')
            ->postJson("/api/workspaces/{$this->slug}/channels/{$channel}/attachments/uploads/{$upload}");
    }

    private function uploaded(User $person): Attachment
    {
        $upload = $this->issue($person, 'general', 'notes.txt', 5)->assertCreated()->json('upload');
        Storage::disk($this->disk)->put(AttachmentUpload::query()->latest('id')->first()->path, 'hello');

        return Attachment::query()->findOrFail($this->confirm($person, 'general', $upload)->assertCreated()->json('attachment.id'));
    }

    private function png(): string
    {
        return UploadedFile::fake()->image('a.png', 30, 20)->getContent();
    }
}

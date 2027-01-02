<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\AttachmentUpload;
use App\Models\EmployeeDocument;
use App\Models\FeedFile;
use App\Models\FeedUpload;
use App\Models\StaleFile;
use App\Models\StorageBucket;
use App\Models\User;
use App\Models\Workspace;
use App\Services\FileStore;
use App\Services\WorkspaceProvisioner;
use App\Support\FileCipher;
use ArrayObject;
use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use LogicException;
use RuntimeException;
use Tests\Support\E2eParty;
use Tests\Support\TestPictures;
use Tests\TestCase;

/**
 * Files are encrypted before they are stored. What is in a bucket, or on this server's disk, is
 * never the file itself, whichever way it came, and everyone who may open it still gets the file.
 */
class FileEncryptionTest extends TestCase
{
    use RefreshDatabase;

    private const MARK = "\x89SMKF\r\n\x01";

    private User $owner;

    private User $member;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('r2');
        $this->owner = User::factory()->create();
        $this->workspace = app(WorkspaceProvisioner::class)->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        $this->member = User::factory()->create();
        app(WorkspaceProvisioner::class)->admit($this->workspace, $this->member, 'member');
    }

    public function test_every_kind_of_file_is_stored_encrypted_and_opens_as_it_was(): void
    {
        $disk = $this->bucket(direct: false);
        $this->as($this->owner)->putJson($this->url('feed/settings'), ['enabled' => true])->assertOk();
        $send = fn (string $url, array $data) => $this->as($this->owner)->post($url, $data, ['Accept' => 'application/json'])->assertSuccessful();

        $words = 'The salaries of everyone, which nobody outside should read. ';
        $chat = $send($this->url('channels/general/attachments'), ['file' => UploadedFile::fake()->createWithContent('notes.txt', $words)])->json('attachment');
        $send($this->url('employees/'.$this->member->id.'/documents'), ['file' => UploadedFile::fake()->createWithContent('passport.pdf', $this->pdf()), 'name' => 'Passport', 'category' => 'passport']);
        $send($this->url('logo'), ['logo' => UploadedFile::fake()->image('logo.png', 60, 40)]);
        $send('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('me.png', 50, 50)]);
        $feed = $send($this->url('feed/files'), ['file' => UploadedFile::fake()->image('team.png', 400, 300)])->json('attachment.ref');
        $send($this->url("feed/files/{$feed}/thumb"), ['file' => UploadedFile::fake()->image('t.jpg', 200, 150)]);

        // Nothing in the bucket is a file anyone could read, and nothing says what it is but its name.
        $stored = Storage::disk($disk)->allFiles();
        $this->assertCount(6, $stored);
        foreach ($stored as $path) {
            $this->assertTrue(FileStore::sealed($path), $path);
            $this->assertStringStartsWith(self::MARK, Storage::disk($disk)->get($path), $path);
        }
        $row = Attachment::query()->sole();
        $this->assertStringNotContainsString('salaries', Storage::disk($disk)->get($row->path));
        $this->assertStringNotContainsString('%PDF', Storage::disk($disk)->get(EmployeeDocument::query()->sole()->path));
        $this->assertFalse(@getimagesizefromstring(Storage::disk($disk)->get($this->workspace->fresh()->logo_path)));

        // The row says how large the file is, not how large it is stored.
        $this->assertSame(strlen($words), $row->size);
        $this->assertSame(FileCipher::storedSize(strlen($words)), Storage::disk($disk)->size($row->path));

        // Everyone who may open a file gets it as it was, with its own size and type.
        $opened = $this->as($this->member)->get($chat['url'])->assertOk()->assertHeader('Content-Length', (string) strlen($words));
        $this->assertSame($words, $opened->streamedContent());
        $document = $this->as($this->member)->get($this->url('employees/'.$this->member->id.'/documents/'.EmployeeDocument::query()->sole()->id))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Length', (string) strlen($this->pdf()));
        $this->assertSame($this->pdf(), $document->streamedContent());
        foreach ([$this->workspace->fresh()->logoUrl() => [60, 40], $this->owner->fresh()->avatarUrl() => [50, 50], $this->url("feed/files/{$feed}") => [400, 300], $this->url("feed/files/{$feed}?size=thumb") => [200, 150]] as $address => $sides) {
            // The owner: a file of the feed that was not posted yet is only its uploader's.
            $picture = $this->as($this->owner)->get($address)->assertOk();
            $this->assertSame($sides, array_slice((array) getimagesizefromstring($picture->streamedContent()), 0, 2), $address);
        }

        // Deleting takes the stored file along as before.
        $this->as($this->owner)->deleteJson('/api/attachments/'.$chat['ref'])->assertOk();
        Storage::disk($disk)->assertMissing($row->path);
    }

    public function test_an_app_encrypts_what_it_sends_straight_to_the_bucket(): void
    {
        $disk = $this->bucket();
        $png = UploadedFile::fake()->image('plan.png', 30, 20)->getContent();
        $this->as($this->owner)->getJson($this->url())->assertJsonPath('workspace.uploads.sealed', true)->assertJsonPath('workspace.uploads.direct', false);

        // An app that does not encrypt gets no link, and sends the file through this server instead.
        $this->issue('plan.png', strlen($png), sealed: false)->assertStatus(409);
        $this->assertSame(0, AttachmentUpload::query()->count());

        $link = $this->issue('plan.png', strlen($png))->assertCreated()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('headers.Content-Type', 'application/octet-stream');
        $upload = AttachmentUpload::query()->sole();
        $key = base64_decode($link->json('key'));
        $this->assertSame(32, strlen($key));

        Storage::disk($disk)->put($upload->path, FileCipher::seal($png, $key));
        $attachment = $this->confirm($link->json('upload'))->assertCreated()
            ->assertJsonPath('attachment.width', 30)
            ->assertJsonPath('attachment.size', strlen($png))
            ->assertJsonPath('attachment.sealed', true)
            ->assertJsonPath('attachment.direct', false)
            ->json('attachment');

        // The copy the link cannot reach has the key of what was uploaded: the bucket made it itself.
        $row = Attachment::query()->sole();
        $this->assertNotSame($upload->path, $row->path);
        $this->assertSame(FileCipher::keyFor($upload->path), FileCipher::keyFor($row->path));
        Storage::disk($disk)->assertMissing($upload->path);
        $this->assertStringStartsWith(self::MARK, Storage::disk($disk)->get($row->path));

        // An app that opens encrypted files gets the link and the key. Another one gets this server's address.
        $this->as($this->member)->getJson("/api/attachments/{$attachment['ref']}/link")->assertOk()
            ->assertJsonPath('expires_at', null)->assertJsonPath('url', $attachment['url'])->assertJsonMissingPath('key');
        $direct = $this->as($this->member)->getJson("/api/attachments/{$attachment['ref']}/link?sealed=1")->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('type', 'image/png');
        $this->assertNotNull($direct->json('expires_at'));
        $this->assertStringContainsString(basename($row->path), $direct->json('url'));
        $this->assertSame($png, FileCipher::open($this->stream(Storage::disk($disk)->get($row->path)), base64_decode($direct->json('key'))));
        $this->assertSame($png, $this->as($this->member)->get($attachment['url'])->assertOk()->streamedContent());

        // Someone who cannot read the chat gets neither.
        $stranger = User::factory()->create();
        app(WorkspaceProvisioner::class)->create($stranger, 'Other Studio', 'UTC');
        $this->as($stranger)->getJson("/api/attachments/{$attachment['ref']}/link?sealed=1")->assertNotFound();
    }

    public function test_what_an_app_put_in_the_bucket_is_refused_unless_it_is_the_encrypted_file(): void
    {
        $disk = $this->bucket();
        $png = UploadedFile::fake()->image('plan.png', 30, 20)->getContent();
        $try = function (callable $stored) use ($disk, $png) {
            $link = $this->issue('plan.png', strlen($png))->assertCreated();
            $upload = AttachmentUpload::query()->latest('id')->first();
            Storage::disk($disk)->put($upload->path, $stored(base64_decode($link->json('key'))));

            return $this->confirm($link->json('upload'));
        };

        // As it is, which is what an app from before would send.
        $try(fn () => $png)->assertUnprocessable();
        // Padded to the size an encrypted file of it would have.
        $try(fn () => str_pad($png, FileCipher::storedSize(strlen($png)), 'x'))->assertUnprocessable();
        // Encrypted with a key of the app's own.
        $try(fn () => FileCipher::seal($png, random_bytes(32)))->assertUnprocessable();
        // The right key, but not the file that was announced.
        $try(fn (string $key) => FileCipher::seal($png.'more', $key))->assertUnprocessable();
        $try(fn (string $key) => FileCipher::seal('%PDF-1.7 not a picture', $key))->assertUnprocessable();

        $this->assertSame(0, Attachment::query()->count());
        $this->assertSame([], Storage::disk($disk)->allFiles());

        $try(fn (string $key) => FileCipher::seal($png, $key))->assertCreated();
    }

    public function test_a_picture_is_still_made_smaller_and_a_forwarded_file_is_still_a_copy(): void
    {
        $disk = $this->bucket();
        $photo = TestPictures::jpeg(95);
        $link = $this->issue('Holiday.jpg', strlen($photo))->assertCreated();
        Storage::disk($disk)->put(AttachmentUpload::query()->sole()->path, FileCipher::seal($photo, base64_decode($link->json('key'))));
        $this->confirm($link->json('upload'))->assertCreated()->assertJsonPath('attachment.width', 320);

        // Made smaller where it lies, and encrypted again there.
        $row = Attachment::query()->sole();
        $kept = app(FileStore::class)->contents($row->disk, $row->path);
        $this->assertLessThan(strlen($photo) * 0.9, strlen($kept));
        $this->assertSame(strlen($kept), $row->size);
        $this->assertSame([320, 200, IMAGETYPE_JPEG], array_slice(getimagesizefromstring($kept), 0, 3));
        $this->assertStringStartsWith(self::MARK, Storage::disk($disk)->get($row->path));
        $this->assertSame(FileCipher::storedSize($row->size), Storage::disk($disk)->size($row->path));

        // Forwarded: another stored file, which stays when the first is deleted.
        $this->as($this->owner);
        $message = E2eParty::register($this)->send($this, $this->workspace->slug, 'general', 'Read this', ['attachment_ids' => [$row->id]])->assertCreated()->json('message.id');
        $channel = $this->postJson($this->url('channels'), ['name' => 'Leads', 'type' => 'private'])->assertCreated()->json('slug');
        $copy = $this->postJson($this->url("channels/{$channel}/attachments/copies"), ['message_id' => $message])->assertCreated()->json('attachments.0');

        $copied = Attachment::query()->findOrFail($copy['id']);
        $this->assertNotSame($row->path, $copied->path);
        $this->assertTrue(FileStore::sealed($copied->path));
        $this->as($this->owner)->deleteJson('/api/attachments/'.$row->ref())->assertOk();
        $this->assertSame($kept, $this->as($this->owner)->get($copy['url'])->assertOk()->streamedContent());
    }

    public function test_the_feed_sends_and_loads_its_pictures_encrypted_too(): void
    {
        $disk = $this->bucket();
        $this->as($this->owner)->putJson($this->url('feed/settings'), ['enabled' => true])->assertOk();
        $png = UploadedFile::fake()->image('Offsite.png', 400, 300)->getContent();

        $this->as($this->owner)->postJson($this->url('feed/files/uploads'), ['name' => 'Offsite.png', 'size' => strlen($png)])->assertStatus(409);
        $link = $this->as($this->owner)->postJson($this->url('feed/files/uploads'), ['name' => 'Offsite.png', 'size' => strlen($png), 'sealed' => true])->assertCreated()
            ->assertJsonPath('headers.Content-Type', 'application/octet-stream');
        Storage::disk($disk)->put(FeedUpload::query()->sole()->path, FileCipher::seal($png, base64_decode($link->json('key'))));
        $file = $this->as($this->owner)->postJson($this->url('feed/files/uploads/'.$link->json('upload')))->assertCreated()
            ->assertJsonPath('attachment.width', 400)->assertJsonPath('attachment.sealed', true)->assertJsonPath('attachment.direct', false)->json('attachment.ref');
        $this->as($this->owner)->post($this->url("feed/files/{$file}/thumb"), ['file' => UploadedFile::fake()->image('t.jpg', 200, 150)], ['Accept' => 'application/json'])->assertCreated();
        $this->as($this->owner)->postJson($this->url('feed/posts'), ['files' => [$file], 'document' => null])->assertCreated();

        // The page brings the link to the small copy with its key, so a screen of pictures is still one request here.
        $model = FeedFile::query()->sole();
        $page = $this->as($this->member)->getJson($this->url('feed'))->assertOk()->assertJsonPath('uploads.sealed', true)->assertJsonPath('uploads.direct', false)->json('posts.0.files.0');
        $this->assertSame([false, true], [$page['direct'], $page['sealed']]);
        $this->assertStringContainsString(basename($model->thumb_path), $page['thumb']['url']);
        $small = FileCipher::open($this->stream(Storage::disk($disk)->get($model->thumb_path)), base64_decode($page['thumb']['key']));
        $this->assertSame([200, 150, IMAGETYPE_JPEG], array_slice(getimagesizefromstring($small), 0, 3));

        // The picture itself: a link with the key for an app that asks for one, none for another.
        $this->as($this->member)->getJson($this->url("feed/files/{$file}/link"))->assertOk()->assertJsonPath('url', null);
        $whole = $this->as($this->member)->getJson($this->url("feed/files/{$file}/link?sealed=1"))->assertOk()->assertJsonPath('type', 'image/png');
        $this->assertSame($png, FileCipher::open($this->stream(Storage::disk($disk)->get($model->path)), base64_decode($whole->json('key'))));
        $this->assertSame($png, $this->as($this->member)->get($this->url("feed/files/{$file}"))->assertOk()->streamedContent());
    }

    /** The real R2 disk, answered here: one request for a file, which comes encrypted and leaves as it was. */
    public function test_a_file_in_a_bucket_is_opened_as_it_arrives(): void
    {
        $disk = $this->bucket(direct: false);
        $words = random_bytes(3 * FileCipher::CHUNK + 5);
        $this->as($this->owner)->post($this->url('channels/general/attachments'), ['file' => UploadedFile::fake()->createWithContent('big.zip', "PK\x03\x04".$words)], ['Accept' => 'application/json'])->assertCreated();
        $row = Attachment::query()->sole();
        $stored = Storage::disk($disk)->get($row->path);

        $asked = [];
        $answer = function (string $body) use (&$asked) {
            return function (CommandInterface $command) use (&$asked, $body) {
                $asked[] = [$command->getName(), $command['Key']];

                return Create::promiseFor(new Result(['Body' => Utils::streamFor($body), 'ContentLength' => strlen($body)]));
            };
        };
        config(['filesystems.disks.r2.handler' => $answer($stored)]);
        Storage::forgetDisk($disk);

        $opened = $this->as($this->member)->get($row->url())->assertOk()->assertHeader('Content-Length', (string) (strlen($words) + 4));
        $this->assertSame("PK\x03\x04".$words, $opened->streamedContent());
        $this->assertSame([['GetObject', $row->path]], $asked);

        // One that was cut short in the bucket ends short here. What was not checked is not passed on.
        config(['filesystems.disks.r2.handler' => $answer(substr($stored, 0, -7))]);
        Storage::forgetDisk($disk);
        $short = $this->as($this->member)->get($row->url())->streamedContent();
        $this->assertSame(substr("PK\x03\x04".$words, 0, 3 * FileCipher::CHUNK), $short);
    }

    /**
     * Everything once more with the driver a real bucket is reached through, answered by a bucket
     * that is kept here in memory: what is sent to R2, and read from it, is what it would be there.
     */
    public function test_the_driver_of_a_real_bucket_stores_copies_and_opens_encrypted_files(): void
    {
        [$disk, $bucket, $asked] = $this->bucketInMemory();
        $send = fn (string $name, string $contents) => $this->as($this->owner)
            ->post($this->url('channels/general/attachments'), ['file' => UploadedFile::fake()->createWithContent($name, $contents)], ['Accept' => 'application/json'])
            ->assertCreated()->json('attachment');
        $open = fn (array $attachment) => $this->as($this->member)->get($attachment['url'])->assertOk()->streamedContent();

        // Through this server: a small one, and one so large that it goes to the bucket in parts.
        $small = $send('notes.txt', 'The salaries of everyone.');
        $large = "PK\x03\x04".random_bytes(17 * 1024 * 1024);
        $big = $send('archive.zip', $large);
        $this->assertContains('CreateMultipartUpload', $asked->getArrayCopy());
        $this->assertCount(2, $bucket);
        foreach ($bucket as $key => $stored) {
            $this->assertTrue(FileStore::sealed($key), $key);
            $this->assertStringStartsWith(self::MARK, $stored, $key);
        }
        $this->assertSame(FileCipher::storedSize(strlen($large)), strlen($bucket[Attachment::query()->findOrFail($big['id'])->path]));
        $this->assertSame('The salaries of everyone.', $open($small));
        $this->assertTrue($large === $open($big));

        // Straight to the bucket: the link is signed for the name, and the key is not in it.
        $png = UploadedFile::fake()->image('plan.png', 30, 20)->getContent();
        $link = $this->issue('plan.png', strlen($png))->assertCreated();
        $upload = AttachmentUpload::query()->sole();
        $this->assertStringContainsString(basename($upload->path), $link->json('url'));
        $this->assertStringContainsString('X-Amz-Signature=', $link->json('url'));
        $this->assertStringNotContainsString(rawurlencode($link->json('key')), $link->json('url'));
        $bucket[$upload->path] = FileCipher::seal($png, base64_decode($link->json('key')));

        $asked->exchangeArray([]);
        $direct = $this->confirm($link->json('upload'))->assertCreated()->assertJsonPath('attachment.width', 30)->assertJsonPath('attachment.sealed', true)->json('attachment');
        // The bucket copied it itself: the file did not come here to be stored again.
        $this->assertContains('CopyObject', $asked->getArrayCopy());
        $this->assertNotContains('PutObject', $asked->getArrayCopy());
        $this->assertArrayNotHasKey($upload->path, $bucket->getArrayCopy());
        $this->assertSame($png, $open($direct));
        $answer = $this->as($this->member)->getJson("/api/attachments/{$direct['ref']}/link?sealed=1")->assertOk();
        $this->assertStringContainsString('X-Amz-Signature=', $answer->json('url'));
        $this->assertSame($png, FileCipher::open($this->stream($bucket[Attachment::query()->findOrFail($direct['id'])->path]), base64_decode($answer->json('key'))));

        // A picture is made smaller where it lies, and is still encrypted there.
        $photo = TestPictures::jpeg(95);
        $link = $this->issue('Holiday.jpg', strlen($photo))->assertCreated();
        $bucket[AttachmentUpload::query()->latest('id')->first()->path] = FileCipher::seal($photo, base64_decode($link->json('key')));
        $smaller = $this->confirm($link->json('upload'))->assertCreated()->json('attachment');
        $this->assertLessThan(strlen($photo) * 0.9, $smaller['size']);
        $this->assertSame($smaller['size'], strlen($open($smaller)));
        $this->assertStringStartsWith(self::MARK, $bucket[Attachment::query()->findOrFail($smaller['id'])->path]);

        // One from before, as it was stored: encrypted in the bucket, compared, and the original kept until it is deleted.
        $old = Attachment::query()->create([
            'channel_id' => $this->workspace->channels()->first()->id, 'user_id' => $this->owner->id, 'disk' => $disk, 'path' => 'chats/1/0b0e5bd7-9d0c-4f0f-8d0f-0a4dd3b2a3a1.txt',
            'original_name' => 'old.txt', 'extension' => 'txt', 'mime_type' => 'text/plain', 'size' => 10,
        ]);
        $bucket[$old->path] = 'from before';
        $this->artisan('smackchat:encrypt-files')->expectsOutputToContain('encrypted 1, missing 0, failed 0.')->expectsOutputToContain('Every file is encrypted.')->assertSuccessful();
        $now = $old->fresh()->path;
        $this->assertTrue(FileStore::sealed($now));
        $this->assertStringStartsWith(self::MARK, $bucket[$now]);
        $this->assertSame('from before', $bucket[$old->path]);
        $this->assertSame('from before', $open($old->fresh()->present()));
        $this->artisan('smackchat:encrypt-files --delete-originals --force')->assertSuccessful();
        $this->assertArrayNotHasKey($old->path, $bucket->getArrayCopy());

        // Nothing is left in the bucket that is a file as it is, and deleting still deletes.
        foreach ($bucket as $key => $stored) {
            $this->assertStringStartsWith(self::MARK, $stored, $key);
        }
        $this->as($this->owner)->deleteJson('/api/attachments/'.$small['ref'])->assertOk();
        $this->assertCount(4, $bucket);
    }

    public function test_a_new_file_is_never_stored_as_it_is_while_files_are_encrypted(): void
    {
        $store = app(FileStore::class);
        $file = UploadedFile::fake()->createWithContent('notes.txt', 'hello');

        // A name made by hand has no key. Nothing is written, and nothing is recorded.
        try {
            $store->keep('local', 'chats/1/made-by-hand.txt', $file, 'text/plain', fn () => $this->fail('Recorded.'));
            $this->fail('Stored as it is.');
        } catch (LogicException) {
            $this->assertSame([], Storage::disk('local')->allFiles());
        }

        // A copy of a file from before is encrypted, wherever it goes.
        Storage::disk('local')->put('chats/1/old.txt', 'from before');
        $copy = FileStore::copyPath('chats/2', 'chats/1/old.txt', 'txt');
        $store->duplicate('local', 'chats/1/old.txt', $copy);
        $this->assertStringStartsWith(self::MARK, Storage::disk('local')->get($copy));
        $this->assertSame('from before', $store->contents('local', $copy));

        $this->expectException(LogicException::class);
        $store->transfer('local', 'chats/1/old.txt', 'local', 'chats/2/made-by-hand.txt', 'text/plain');
    }

    public function test_files_from_before_still_open_and_are_encrypted_where_they_are(): void
    {
        // As a server that was running before files were encrypted.
        $this->storeFilesAsTheyAre();
        $disk = $this->bucket(direct: false);
        $send = fn (string $url, array $data) => $this->as($this->owner)->post($url, $data, ['Accept' => 'application/json'])->assertSuccessful();
        $chat = $send($this->url('channels/general/attachments'), ['file' => UploadedFile::fake()->createWithContent('notes.txt', 'hello from before')])->json('attachment');
        $send($this->url('employees/'.$this->member->id.'/documents'), ['file' => UploadedFile::fake()->createWithContent('passport.pdf', $this->pdf()), 'name' => 'Passport', 'category' => 'passport']);
        $send($this->url('logo'), ['logo' => UploadedFile::fake()->image('logo.png', 60, 40)]);
        $send('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('me.png', 50, 50)]);
        $before = Storage::disk($disk)->allFiles();
        $this->assertCount(4, $before);
        $this->assertSame('hello from before', Storage::disk($disk)->get(Attachment::query()->sole()->path));

        // The update: they open as they did, and are counted as still to do.
        config(['smackchat.files.encrypt' => true]);
        $this->assertSame('hello from before', $this->as($this->member)->get($chat['url'])->assertOk()->streamedContent());
        $this->as($this->owner)->getJson($this->url('storage'))
            ->assertJsonPath('storage.encrypted', true)
            ->assertJsonPath('storage.waiting', ['chat' => 1, 'documents' => 1, 'receipts' => 0, 'letterheads' => 0, 'assets' => 0, 'candidates' => 0, 'feed' => 0, 'feed_previews' => 0, 'photos' => 1, 'logo' => 1])
            ->assertJsonPath('storage.files', 0);

        $this->artisan('smackchat:move-files')->assertSuccessful();

        // Each is a new, encrypted file in the same bucket, and says the same as before.
        $row = Attachment::query()->sole();
        $this->assertSame($disk, $row->disk);
        $this->assertTrue(FileStore::sealed($row->path));
        $this->assertStringStartsWith(self::MARK, Storage::disk($disk)->get($row->path));
        $this->assertSame('hello from before', $this->as($this->member)->get($chat['url'])->assertOk()->streamedContent());
        $this->assertSame($this->pdf(), app(FileStore::class)->contents($disk, EmployeeDocument::query()->sole()->path));
        $this->assertTrue(FileStore::sealed($this->workspace->fresh()->logo_path));
        $this->assertTrue(FileStore::sealed($this->owner->fresh()->avatar_path));
        $this->as($this->member)->get($this->owner->fresh()->avatarUrl())->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->as($this->owner)->getJson($this->url('storage'))->assertJsonPath('storage.waiting_total', 0)->assertJsonPath('storage.files', 4)->assertJsonPath('storage.old_copies', 4);

        // The originals stay until whoever runs the server deletes them. A second round finds nothing to do.
        $this->assertCount(8, Storage::disk($disk)->allFiles());
        $this->assertSame(4, StaleFile::query()->where('workspace_id', $this->workspace->id)->whereNotNull('now_path')->count());
        $this->artisan('smackchat:move-files')->assertSuccessful();
        $this->assertCount(8, Storage::disk($disk)->allFiles());

        $this->artisan('smackchat:delete-old-copies --force')->assertSuccessful();
        $left = Storage::disk($disk)->allFiles();
        $this->assertCount(4, $left);
        $this->assertSame([], array_intersect($before, $left));
        foreach ($left as $path) {
            $this->assertStringStartsWith(self::MARK, Storage::disk($disk)->get($path), $path);
        }
        $this->assertSame('hello from before', $this->as($this->member)->get($chat['url'])->assertOk()->streamedContent());
    }

    public function test_a_company_without_a_bucket_has_its_files_encrypted_on_this_server(): void
    {
        $this->storeFilesAsTheyAre();
        $chat = $this->as($this->owner)->post($this->url('channels/general/attachments'), ['file' => UploadedFile::fake()->createWithContent('notes.txt', 'hello from before')], ['Accept' => 'application/json'])->assertCreated()->json('attachment');
        // One from the time when chat files went to the server's own bucket.
        $shared = Attachment::query()->create([
            'channel_id' => $this->workspace->channels()->first()->id, 'user_id' => $this->owner->id, 'disk' => 'r2', 'path' => 'chats/1/shared.txt',
            'original_name' => 'shared.txt', 'extension' => 'txt', 'mime_type' => 'text/plain', 'size' => 6,
        ]);
        Storage::disk('r2')->put($shared->path, 'shared');

        // Turned off, nothing is done.
        $this->artisan('smackchat:move-files')->assertSuccessful();
        $this->assertFalse(FileStore::sealed($shared->fresh()->path));

        config(['smackchat.files.encrypt' => true]);
        $this->artisan('smackchat:move-files')->assertSuccessful();

        // Each where it was: nothing of a company is moved into the server's bucket, or out of it.
        $local = Attachment::query()->findOrFail($chat['id']);
        $this->assertSame(['local', true], [$local->disk, FileStore::sealed($local->path)]);
        $this->assertSame(['r2', true], [$shared->fresh()->disk, FileStore::sealed($shared->fresh()->path)]);
        $this->assertStringStartsWith(self::MARK, Storage::disk('r2')->get($shared->fresh()->path));
        $this->assertSame('shared', $this->as($this->member)->get($shared->fresh()->url())->assertOk()->streamedContent());
        $this->assertSame('hello from before', $this->as($this->member)->get($chat['url'])->assertOk()->streamedContent());

        // A new file is encrypted from the start, also without a bucket.
        $this->as($this->owner)->post($this->url('channels/general/attachments'), ['file' => UploadedFile::fake()->createWithContent('new.txt', 'hello')], ['Accept' => 'application/json'])->assertCreated();
        $this->assertTrue(FileStore::sealed(Attachment::query()->latest('id')->first()->path));
    }

    public function test_one_command_encrypts_everything_from_before_and_deletes_the_originals_when_asked(): void
    {
        $this->storeFilesAsTheyAre();
        $send = fn (User $by, string $url, array $data) => $this->as($by)->post($url, $data, ['Accept' => 'application/json'])->assertSuccessful();
        $chat = $send($this->owner, $this->url('channels/general/attachments'), ['file' => UploadedFile::fake()->createWithContent('notes.txt', 'hello from before')])->json('attachment');
        $send($this->owner, $this->url('employees/'.$this->member->id.'/documents'), ['file' => UploadedFile::fake()->createWithContent('passport.pdf', $this->pdf()), 'name' => 'Passport', 'category' => 'passport']);
        $send($this->owner, $this->url('logo'), ['logo' => UploadedFile::fake()->image('logo.png', 60, 40)]);
        $send($this->owner, '/api/me/avatar', ['avatar' => UploadedFile::fake()->image('me.png', 50, 50)]);
        // Someone who is in no company any more still has a photo on this server.
        $gone = User::factory()->create();
        $send($gone, '/api/me/avatar', ['avatar' => UploadedFile::fake()->image('gone.png', 40, 40)]);
        $before = Storage::disk('local')->allFiles();
        $this->assertCount(5, $before);

        // Turned off, it says so and does nothing.
        $this->artisan('smackchat:encrypt-files')->expectsOutputToContain('SMACKCHAT_ENCRYPT_FILES is off')->assertFailed();

        config(['smackchat.files.encrypt' => true]);
        $this->artisan('smackchat:encrypt-files --dry-run')
            ->expectsOutputToContain($this->workspace->slug.': 1 chat, 1 documents, 1 photos, 1 logo')
            ->expectsOutputToContain('Photos of people without a company: 1')
            ->expectsOutputToContain('5 files are not encrypted yet')
            ->assertSuccessful();
        $this->assertSame($before, Storage::disk('local')->allFiles());

        $this->artisan('smackchat:encrypt-files')
            ->expectsOutputToContain($this->workspace->slug.': encrypted 4, missing 0, failed 0.')
            ->expectsOutputToContain('Every file is encrypted.')
            ->expectsOutputToContain('4 originals are still kept')
            ->assertSuccessful();

        // Everything opens as before, from an encrypted file on this server. The originals of the company are kept.
        $this->assertSame('hello from before', $this->as($this->member)->get($chat['url'])->assertOk()->streamedContent());
        $this->assertSame($this->pdf(), app(FileStore::class)->contents('local', EmployeeDocument::query()->sole()->path));
        $this->as($this->member)->get($this->workspace->fresh()->logoUrl())->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->as($this->member)->get($this->owner->fresh()->avatarUrl())->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame([40, 40], array_slice((array) getimagesizefromstring((string) app(FileStore::class)->contents('local', $gone->fresh()->avatar_path)), 0, 2));
        $this->assertCount(9, Storage::disk('local')->allFiles());

        // A second time there is nothing to do, and the originals go only when that is asked for.
        $this->artisan('smackchat:encrypt-files --delete-originals --force')
            ->expectsOutputToContain('Every file is encrypted.')
            ->expectsOutputToContain($this->workspace->slug.': deleted 4 originals, kept 0.')
            ->assertSuccessful();
        $left = Storage::disk('local')->allFiles();
        $this->assertCount(5, $left);
        $this->assertSame([], array_intersect($before, $left));
        foreach ($left as $path) {
            $this->assertTrue(FileStore::sealed($path), $path);
            $this->assertStringStartsWith(self::MARK, Storage::disk('local')->get($path), $path);
        }
        $this->assertSame('hello from before', $this->as($this->member)->get($chat['url'])->assertOk()->streamedContent());
        $this->assertSame(0, StaleFile::query()->count());
    }

    public function test_a_file_whose_key_is_gone_does_not_open_and_one_with_a_former_key_does(): void
    {
        config(['smackchat.files.key' => 'the first secret']);
        $chat = $this->as($this->owner)->post($this->url('channels/general/attachments'), ['file' => UploadedFile::fake()->createWithContent('notes.txt', 'hello')], ['Accept' => 'application/json'])->assertCreated()->json('attachment');

        config(['smackchat.files.key' => 'another secret']);
        $this->as($this->owner)->get($chat['url'])->assertStatus(503);

        config(['smackchat.files.previous_keys' => ['the first secret']]);
        $this->assertSame('hello', $this->as($this->owner)->get($chat['url'])->assertOk()->streamedContent());
    }

    private function bucket(bool $direct = true): string
    {
        $disk = StorageBucket::query()->create([
            'workspace_id' => $this->workspace->id, 'account_id' => str_repeat('a', 32), 'bucket' => 'testing',
            'access_key_id' => 'test-key', 'secret_access_key' => 'test-secret', 'active' => true, 'direct' => $direct,
        ])->disk();
        Storage::fake($disk);
        $link = fn (string $path) => 'https://r2.example.test/'.$path;
        Storage::disk($disk)->buildTemporaryUrlsUsing($link);
        Storage::disk($disk)->buildTemporaryUploadUrlsUsing(fn (string $path) => ['url' => $link($path), 'headers' => []]);

        return $disk;
    }

    /**
     * The company's bucket on the real driver, with the requests answered from memory.
     *
     * @return array{string, ArrayObject<string, string>, ArrayObject<int, string>} the disk, what is in the bucket by name, and what was asked of it
     */
    private function bucketInMemory(): array
    {
        $disk = StorageBucket::query()->create([
            'workspace_id' => $this->workspace->id, 'account_id' => str_repeat('a', 32), 'bucket' => 'testing',
            'access_key_id' => 'test-key', 'secret_access_key' => 'test-secret', 'active' => true, 'direct' => true,
        ])->disk();
        $bucket = new ArrayObject;
        $asked = new ArrayObject;
        $parts = [];
        $missing = fn (CommandInterface $command, string $code) => new S3Exception('missing', $command, ['code' => $code, 'response' => new Response(404)]);

        config(['filesystems.disks.r2.handler' => function (CommandInterface $command) use ($bucket, $asked, &$parts, $missing) {
            $asked[] = $command->getName();
            $key = (string) $command['Key'];

            $result = match ($command->getName()) {
                'PutObject' => (function () use ($bucket, $command, $key) {
                    $bucket[$key] = (string) $command['Body'];

                    return [];
                })(),
                'CreateMultipartUpload' => ['UploadId' => 'upload-'.count($parts)],
                'UploadPart' => (function () use (&$parts, $command) {
                    $parts[$command['UploadId']][(int) $command['PartNumber']] = (string) $command['Body'];

                    return ['ETag' => '"part-'.$command['PartNumber'].'"'];
                })(),
                'CompleteMultipartUpload' => (function () use ($bucket, &$parts, $command, $key) {
                    ksort($parts[$command['UploadId']]);
                    $bucket[$key] = implode('', $parts[$command['UploadId']]);

                    return [];
                })(),
                'HeadObject' => isset($bucket[$key]) ? ['ContentLength' => strlen($bucket[$key]), 'ContentType' => 'application/octet-stream', 'LastModified' => now()->toRfc7231String()] : $missing($command, 'NotFound'),
                'GetObject' => isset($bucket[$key]) ? ['Body' => Utils::streamFor($bucket[$key]), 'ContentLength' => strlen($bucket[$key])] : $missing($command, 'NoSuchKey'),
                'CopyObject' => (function () use ($bucket, $command, $key, $missing) {
                    $from = rawurldecode(preg_replace('#^/?testing/#', '', (string) $command['CopySource']));

                    if (! isset($bucket[$from])) {
                        return $missing($command, 'NoSuchKey');
                    }

                    $bucket[$key] = $bucket[$from];

                    return [];
                })(),
                'DeleteObject' => (function () use ($bucket, $key) {
                    unset($bucket[$key]);

                    return [];
                })(),
                'ListObjectsV2' => ['Contents' => [], 'KeyCount' => 0],
                default => throw new RuntimeException('The bucket in memory was asked something it does not know: '.$command->getName()),
            };

            return $result instanceof S3Exception ? Create::rejectionFor($result) : Create::promiseFor(new Result($result));
        }]);

        return [$disk, $bucket, $asked];
    }

    private function issue(string $name, int $size, bool $sealed = true): TestResponse
    {
        return $this->as($this->owner)->postJson($this->url('channels/general/attachments/uploads'), ['name' => $name, 'size' => $size, ...($sealed ? ['sealed' => true] : [])]);
    }

    private function confirm(string $upload): TestResponse
    {
        return $this->as($this->owner)->postJson($this->url("channels/general/attachments/uploads/{$upload}"));
    }

    /** @return resource */
    private function stream(string $contents)
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }

    private function pdf(): string
    {
        return "%PDF-1.7\nA passport.\n";
    }

    private function as(User $person): static
    {
        return $this->actingAs($person, 'sanctum');
    }

    private function url(string $path = ''): string
    {
        return rtrim("/api/workspaces/{$this->workspace->slug}/{$path}", '/');
    }
}

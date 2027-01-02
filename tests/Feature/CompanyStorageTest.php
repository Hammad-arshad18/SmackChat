<?php

namespace Tests\Feature;

use App\Models\AssetFile;
use App\Models\Attachment;
use App\Models\EmployeeDocument;
use App\Models\ExpenseClaim;
use App\Models\FeedFile;
use App\Models\PayslipDesign;
use App\Models\StaleFile;
use App\Models\StorageBucket;
use App\Models\User;
use App\Models\Workspace;
use App\Services\BucketCheck;
use App\Services\FileMover;
use App\Services\WorkspaceProvisioner;
use App\Support\OpaqueId;
use Aws\Command;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/** Every company's own R2 bucket: connecting it, what goes there, and bringing older files into it. */
class CompanyStorageTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'verysecretverysecretverysecret99';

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
        $this->member = $this->join($this->workspace);
        $this->mock(BucketCheck::class, fn (MockInterface $check) => $check->shouldReceive('problem')->andReturn(null)->byDefault());
    }

    public function test_only_the_owner_connects_a_bucket_and_the_keys_never_come_back(): void
    {
        $this->actingAs($this->member, 'sanctum')->getJson($this->url('storage'))->assertForbidden();
        $this->actingAs($this->member, 'sanctum')->putJson($this->url('storage'), $this->keys())->assertForbidden();
        $this->actingAs($this->member, 'sanctum')->deleteJson($this->url('storage'))->assertForbidden();
        $this->actingAs($this->member, 'sanctum')->postJson($this->url('storage/browser-check'))->assertForbidden();

        $answer = $this->connect()->assertOk()
            ->assertJsonPath('storage.connected', true)
            ->assertJsonPath('storage.bucket', 'northwind')
            ->assertJsonPath('storage.key', '••••KEY1')
            ->assertJsonPath('storage.direct', false);

        $stored = json_encode([DB::table('storage_buckets')->get(), DB::table('audit_events')->get(), $answer->json(), $this->getJson($this->url())->json()]);
        $this->assertStringNotContainsString(self::SECRET, $stored);
        $this->assertStringNotContainsString('ACCESSKEY1', $stored);
        $this->assertSame(self::SECRET, StorageBucket::query()->sole()->secret_access_key);
        $this->assertDatabaseHas('audit_events', ['action' => 'workspace.storage_connected', 'actor_id' => $this->owner->id]);
    }

    public function test_keys_that_do_not_work_are_not_saved(): void
    {
        $this->mock(BucketCheck::class, fn (MockInterface $check) => $check->shouldReceive('problem')->andReturn('There is no bucket with that name.'));
        $this->connect()->assertUnprocessable()->assertJsonPath('errors.bucket.0', 'There is no bucket with that name.');
        $this->assertSame(0, StorageBucket::query()->count());
    }

    public function test_the_account_is_an_id_or_cloudflares_own_address_and_nothing_else(): void
    {
        $id = str_repeat('ab', 16);

        foreach (['127.0.0.1', 'https://evil.test', "https://{$id}.evil.test", "https://{$id}.r2.cloudflarestorage.com.evil.test", "https://{$id}.r2.cloudflarestorage.com@evil.test", 'short'] as $account) {
            $this->connect(['account' => $account])->assertUnprocessable()->assertJsonValidationErrors('account');
        }

        $this->connect(['account' => "https://{$id}.eu.r2.cloudflarestorage.com/northwind"])->assertOk();
        $this->assertSame("https://{$id}.eu.r2.cloudflarestorage.com", StorageBucket::query()->sole()->diskConfig()['endpoint']);
    }

    public function test_every_kind_of_file_goes_to_the_companys_bucket_and_none_to_the_server(): void
    {
        $disk = $this->connected();
        $this->addEverything();

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('r2')->allFiles());
        $folders = collect(Storage::disk($disk)->allFiles())->map(fn (string $path) => explode('/', $path)[0])->sort()->values()->all();
        $this->assertSame(['avatars', 'chats', 'employees', 'logos'], $folders);

        // Everything still opens through this server, for the people who may.
        $document = EmployeeDocument::query()->sole();
        $opened = $this->actingAs($this->owner, 'sanctum')->get($this->documents($document->id))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $opened->headers->get('Cache-Control'));
        $this->assertSame($this->pdf(), $opened->streamedContent());
        // It is in the member's own record, so they read it. A colleague does not.
        $this->actingAs($this->member, 'sanctum')->get($this->documents($document->id))->assertOk();
        $this->actingAs($this->join($this->workspace), 'sanctum')->get($this->documents($document->id))->assertForbidden();
        $this->actingAs($this->member, 'sanctum')->get($this->workspace->fresh()->logoUrl())->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($this->member, 'sanctum')->get($this->owner->fresh()->avatarUrl())->assertOk()->assertHeader('Content-Type', 'image/png');

        $this->actingAs($this->owner, 'sanctum')->deleteJson($this->documents($document->id))->assertOk();
        $this->deleteJson($this->url('logo'))->assertOk();
        $this->deleteJson('/api/me/avatar')->assertOk();
        $this->deleteJson('/api/attachments/'.Attachment::query()->sole()->ref())->assertOk();
        $this->assertSame([], Storage::disk($disk)->allFiles());
    }

    /** Each request to the bucket is a wait for the person: it says whether the file is there, how big it is, and brings it. */
    public function test_a_file_is_opened_with_one_request_to_the_bucket(): void
    {
        // The bucket answers with the file as it is here.
        $this->storeFilesAsTheyAre();
        $disk = $this->connected();
        $this->addEverything();
        $document = EmployeeDocument::query()->sole();
        $asked = [];
        $this->answerFor($disk, function (CommandInterface $command) use (&$asked) {
            $asked[] = [$command->getName(), $command['Bucket'], $command['Key']];

            return new Result(['Body' => Utils::streamFor($this->pdf()), 'ContentLength' => strlen($this->pdf())]);
        });

        $opened = $this->actingAs($this->owner, 'sanctum')->get($this->documents($document->id))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Length', (string) strlen($this->pdf()));
        $this->assertSame($this->pdf(), $opened->streamedContent());
        $this->assertSame([['GetObject', 'northwind', $document->path]], $asked);

        foreach (['/api/attachments/'.Attachment::query()->sole()->ref(), $this->workspace->fresh()->logoUrl(), $this->owner->fresh()->avatarUrl()] as $address) {
            $asked = [];
            $this->get($address)->assertOk();
            $this->assertCount(1, $asked, $address);
        }
    }

    public function test_a_document_that_did_not_open_is_not_logged_as_opened(): void
    {
        $disk = $this->connected();
        $this->addEverything();
        $address = $this->documents(EmployeeDocument::query()->sole()->id);

        foreach ([['NoSuchKey', 404, 404], ['NoSuchBucket', 404, 503], ['AccessDenied', 403, 503]] as [$code, $status, $answer]) {
            $this->answerFor($disk, fn (CommandInterface $command) => new AwsException('refused', $command, ['code' => $code, 'response' => new Response($status)]));
            $this->actingAs($this->owner, 'sanctum')->getJson($address)->assertStatus($answer);
        }

        $this->assertDatabaseMissing('audit_events', ['action' => 'employee.document_opened']);
    }

    public function test_a_document_stays_listed_until_storage_deletes_it(): void
    {
        $this->connected();
        $this->addEverything();
        $document = EmployeeDocument::query()->sole();

        $storage = Storage::getFacadeRoot();
        Storage::shouldReceive('disk')->andThrow(new RuntimeException('Storage is away.'));
        $this->deleteJson($this->documents($document->id))->assertStatus(503);
        $this->assertModelExists($document);

        Storage::swap($storage);
        $this->deleteJson($this->documents($document->id))->assertOk();
        $this->assertModelMissing($document);
    }

    public function test_older_files_are_moved_and_their_originals_kept_until_they_are_deleted(): void
    {
        $this->addEverything();
        $before = Storage::disk('local')->allFiles();
        $this->assertCount(4, $before);
        // One from the time when chat files went to the server's own bucket.
        $shared = Attachment::query()->create([
            'channel_id' => $this->workspace->channels()->first()->id, 'user_id' => $this->owner->id, 'disk' => 'r2', 'path' => 'chats/1/shared.txt',
            'original_name' => 'shared.txt', 'extension' => 'txt', 'mime_type' => 'text/plain', 'size' => 6,
        ]);
        Storage::disk('r2')->put($shared->path, 'shared');

        $disk = $this->connected();
        $this->getJson($this->url('storage'))
            ->assertJsonPath('storage.waiting', ['chat' => 2, 'documents' => 1, 'receipts' => 0, 'letterheads' => 0, 'assets' => 0, 'candidates' => 0, 'feed' => 0, 'feed_previews' => 0, 'photos' => 1, 'logo' => 1])
            ->assertJsonPath('storage.files', 0);

        $this->artisan('smackchat:move-files --dry-run')->assertSuccessful();
        $this->assertSame([], Storage::disk($disk)->allFiles());
        $this->artisan('smackchat:move-files')->assertSuccessful();

        $this->assertCount(5, Storage::disk($disk)->allFiles());
        $this->assertSame($before, Storage::disk('local')->allFiles());
        $this->getJson($this->url('storage'))
            ->assertJsonPath('storage.waiting_total', 0)
            ->assertJsonPath('storage.files', 5)
            ->assertJsonPath('storage.old_copies', 5);
        $document = EmployeeDocument::query()->sole();
        $this->assertSame($disk, $document->disk);
        $this->assertSame($this->pdf(), $this->get($this->documents($document->id))->assertOk()->streamedContent());
        $this->get($this->workspace->fresh()->logoUrl())->assertOk()->assertHeader('Content-Type', 'image/png');

        // Deleting a passport deletes the original on this server as well.
        $this->deleteJson($this->documents($document->id))->assertOk();
        $this->assertSame([], collect(Storage::disk('local')->allFiles())->filter(fn ($path) => str_starts_with($path, 'employees/'))->all());
        $this->assertSame(4, StaleFile::query()->count());

        // Never the last copy: this one is gone from the bucket.
        $lost = $this->owner->fresh()->avatar_path;
        Storage::disk($disk)->delete($lost);
        $this->artisan('smackchat:delete-old-copies --dry-run')->assertSuccessful();
        $this->assertSame(4, StaleFile::query()->count());
        $this->artisan('smackchat:delete-old-copies --force')->assertFailed();
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('r2')->allFiles());
        $this->assertSame(1, StaleFile::query()->count());
    }

    public function test_expense_receipts_go_to_the_bucket_and_older_ones_follow(): void
    {
        $this->actingAs($this->owner, 'sanctum')->putJson($this->url('payroll/settings'), ['enabled' => true])->assertOk();
        $send = fn () => $this->post($this->url('payroll/expenses'), [
            'category' => 'Travel', 'spent_on' => now()->subDay()->toDateString(), 'currency' => 'USD', 'amount' => 500, 'receipt' => UploadedFile::fake()->image('taxi.png'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('expense.id');
        $older = $send();
        $disk = $this->connected();
        $newer = $send();
        $this->assertSame($disk, ExpenseClaim::query()->find($newer)->disk);
        $this->getJson($this->url('storage'))->assertJsonPath('storage.waiting.receipts', 1);

        $this->artisan('smackchat:move-files')->assertSuccessful();
        $this->assertSame($disk, ExpenseClaim::query()->find($older)->disk);
        $this->get($this->url("payroll/expenses/{$older}/receipt"))->assertOk()->assertHeader('Content-Type', 'image/png');
        // They hold the bucket: it cannot be given up while they are in it.
        $this->deleteJson($this->url('storage'))->assertConflict();
    }

    public function test_files_of_assets_go_to_the_bucket_and_older_ones_follow(): void
    {
        $this->actingAs($this->owner, 'sanctum')->putJson($this->url('assets/settings'), ['enabled' => true])->assertOk();
        $asset = $this->postJson($this->url('assets'), ['name' => 'Laptop'])->assertCreated()->json('asset.ref');
        $send = fn () => $this->post($this->url("assets/{$asset}/files"), ['kind' => 'photo', 'file' => UploadedFile::fake()->image('laptop.png')], ['Accept' => 'application/json'])->assertCreated();
        $send();
        $disk = $this->connected();
        $send();
        $this->assertSame(['local', $disk], AssetFile::query()->orderBy('id')->pluck('disk')->all());
        $this->getJson($this->url('storage'))->assertJsonPath('storage.waiting.assets', 1);

        $this->artisan('smackchat:move-files')->assertSuccessful();
        $this->assertSame([$disk, $disk], AssetFile::query()->pluck('disk')->all());
        $this->deleteJson($this->url('storage'))->assertConflict();
        $this->deleteJson($this->url("assets/{$asset}"))->assertOk();
        $this->assertSame([], Storage::disk($disk)->allFiles());
    }

    public function test_files_of_the_feed_go_to_the_bucket_and_older_ones_follow_with_their_small_copies(): void
    {
        $this->actingAs($this->owner, 'sanctum')->putJson($this->url('feed/settings'), ['enabled' => true])->assertOk();
        $send = function () {
            $file = $this->post($this->url('feed/files'), ['file' => UploadedFile::fake()->image('team.png', 400, 300)], ['Accept' => 'application/json'])->assertCreated()->json('attachment.ref');
            $this->post($this->url("feed/files/{$file}/thumb"), ['file' => UploadedFile::fake()->image('small.jpg', 200, 150)], ['Accept' => 'application/json'])->assertCreated();

            return $this->postJson($this->url('feed/posts'), ['files' => [$file]])->assertCreated()->json('post.ref');
        };
        $older = $send();
        $disk = $this->connected();
        $send();
        $this->assertSame([['local', 'local'], [$disk, $disk]], FeedFile::query()->orderBy('id')->get()->map(fn (FeedFile $file) => [$file->disk, $file->thumb_disk])->all());
        $this->getJson($this->url('storage'))->assertJsonPath('storage.waiting.feed', 1)->assertJsonPath('storage.waiting.feed_previews', 1);

        // The picture and its small copy are two files, and each is moved by itself.
        $this->artisan('smackchat:move-files')->assertSuccessful();
        $moved = FeedFile::query()->orderBy('id')->first();
        $this->assertSame([$disk, $disk], [$moved->disk, $moved->thumb_disk]);
        $this->assertCount(4, Storage::disk($disk)->allFiles('feed'));
        Storage::disk($disk)->assertExists($moved->thumb_path);
        $this->get($this->url('feed/files/'.OpaqueId::encode($moved->id).'?size=thumb'))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->deleteJson($this->url('storage'))->assertConflict();

        // Deleting the post deletes both, and the originals they were moved from.
        $this->deleteJson($this->url("feed/posts/{$older}"))->assertOk();
        $this->assertCount(2, Storage::disk($disk)->allFiles('feed'));
        $this->assertSame([], Storage::disk('local')->allFiles('feed'));
    }

    public function test_a_letterhead_goes_to_the_bucket_and_an_older_one_follows(): void
    {
        $this->actingAs($this->owner, 'sanctum')->putJson($this->url('payroll/settings'), ['enabled' => true])->assertOk();
        $send = fn () => $this->letterhead()->json('designs');
        $this->postJson($this->url("payroll/designs/{$send()[0]['id']}/use"))->assertOk();
        $disk = $this->connected();
        $send();
        $this->assertSame(['local', $disk], PayslipDesign::query()->orderBy('id')->pluck('disk')->all());

        $this->artisan('smackchat:move-files')->assertSuccessful();
        $this->assertSame([$disk, $disk], PayslipDesign::query()->pluck('disk')->all());
        $this->postJson($this->url('payroll/designs/'.PayslipDesign::query()->min('id').'/preview'))->assertOk();
        $this->deleteJson($this->url('storage'))->assertConflict();

        // It goes with the company.
        $this->workspace->members()->detach($this->member->id);
        $this->deleteJson('/api/me', ['password' => 'password'])->assertOk();
        $this->artisan('smackchat:prune-history')->assertSuccessful();
        $this->assertSame([], Storage::disk($disk)->allFiles('letterheads'));
    }

    public function test_an_original_that_could_not_be_deleted_is_deleted_at_night(): void
    {
        $this->addEverything();
        $disk = $this->connected();
        $this->artisan('smackchat:move-files')->assertSuccessful();
        $document = EmployeeDocument::query()->sole();
        $original = StaleFile::query()->where('now_path', $document->path)->sole();

        $local = Storage::disk('local');
        Storage::set('local', Mockery::mock($local)->shouldReceive('delete')->andReturn(false)->getMock());
        $this->deleteJson($this->documents($document->id))->assertOk();
        Storage::set('local', $local);
        Storage::disk($disk)->assertMissing($document->path);
        $local->assertExists($original->path);

        $this->artisan('smackchat:prune-history')->assertSuccessful();
        $local->assertMissing($original->path);
        $this->assertModelMissing($original);
    }

    public function test_a_file_that_cannot_be_moved_keeps_working_and_is_not_asked_for_every_minute(): void
    {
        $this->addEverything();
        $disk = $this->connected();
        Storage::disk('local')->delete(EmployeeDocument::query()->sole()->path);

        $this->artisan('smackchat:move-files')->assertSuccessful();
        $this->getJson($this->url('storage'))->assertJsonPath('storage.waiting_total', 1)->assertJsonPath('storage.missing', 1);
        // A round with something moved is followed by another one, which finds nothing but the missing file.
        $this->artisan('smackchat:move-files')->assertSuccessful();
        $at = StorageBucket::query()->sole()->last_move['at'];
        $this->travel(5)->minutes();
        $this->artisan('smackchat:move-files')->assertSuccessful();
        $this->assertSame($at, StorageBucket::query()->sole()->last_move['at']);
        $this->travel(2)->hours();
        $this->artisan('smackchat:move-files')->assertSuccessful();
        $this->assertNotSame($at, StorageBucket::query()->sole()->last_move['at']);
        $this->assertCount(3, Storage::disk($disk)->allFiles());
    }

    public function test_changing_the_bucket_keeps_files_open_and_moves_them(): void
    {
        $first = $this->connected();

        // New keys for the same bucket are not a new bucket.
        $this->connect(['access_key_id' => 'ACCESSKEY2'])->assertOk()->assertJsonPath('storage.key', '••••KEY2');
        $bucket = StorageBucket::query()->sole();
        $this->assertSame($first, $bucket->disk());
        $this->assertDatabaseHas('audit_events', ['action' => 'workspace.storage_keys_changed']);
        // With new keys the disk is opened again, so it has to be faked again.
        config(['filesystems.disks.'.$first => $bucket->diskConfig()]);
        Storage::fake($first);

        $this->post($this->documents(), $this->document(), ['Accept' => 'application/json'])->assertCreated();
        $this->deleteJson($this->url('storage'))->assertStatus(409);

        $second = $this->connected(['bucket' => 'northwind-new']);
        $this->assertNotSame($first, $second);
        $document = EmployeeDocument::query()->sole();
        $this->assertSame($first, $document->disk);
        $this->get($this->documents($document->id))->assertOk();

        $this->artisan('smackchat:move-files')->assertSuccessful();
        $this->assertSame($second, $document->fresh()->disk);
        $this->get($this->documents($document->id))->assertOk();

        // The keys of the old bucket are kept only as long as something is in it.
        $this->artisan('smackchat:prune-history')->assertSuccessful();
        $this->assertSame(2, StorageBucket::query()->count());
        $this->artisan('smackchat:delete-old-copies --force')->assertSuccessful();
        $this->travel(2)->days();
        $this->artisan('smackchat:prune-history')->assertSuccessful();
        $this->assertSame($second, StorageBucket::query()->sole()->disk());

        $this->deleteJson($this->documents($document->id))->assertOk();
        $this->deleteJson($this->url('storage'))->assertOk()->assertJsonPath('storage.connected', false);
        $this->post($this->documents(), $this->document(), ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame('local', EmployeeDocument::query()->sole()->disk);
    }

    public function test_a_photo_leaves_the_bucket_of_a_company_its_owner_left(): void
    {
        $disk = $this->connected();
        $this->actingAs($this->member, 'sanctum')->post('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('me.png')])->assertOk();
        $this->assertSame($disk, $this->member->fresh()->avatar_disk);

        // Another company they are in does not pull it over.
        $other = app(WorkspaceProvisioner::class)->create(User::factory()->create(), 'Other Studio', 'UTC');
        app(WorkspaceProvisioner::class)->admit($other, $this->member, 'member');
        $otherDisk = $this->bucketFor($other);
        $this->member->forceFill(['current_workspace_id' => $other->id])->save();
        $this->artisan('smackchat:move-files')->assertSuccessful();
        $this->assertSame($disk, $this->member->fresh()->avatar_disk);

        $this->actingAs($this->member, 'sanctum')->deleteJson($this->url('members/'.$this->member->id))->assertOk();
        $this->assertSame($otherDisk, $this->member->fresh()->avatar_disk);
        $this->assertSame([], Storage::disk($disk)->allFiles());
        $this->assertSame([$this->member->fresh()->avatar_path], Storage::disk($otherDisk)->allFiles());
    }

    public function test_deleting_the_account_and_its_company_empties_the_bucket(): void
    {
        $this->addEverything();
        $disk = $this->connected();
        $this->artisan('smackchat:move-files')->assertSuccessful();
        $this->actingAs($this->owner, 'sanctum')->deleteJson($this->url('members/'.$this->member->id))->assertOk();

        $this->actingAs($this->owner->fresh(), 'sanctum')->deleteJson('/api/me', ['password' => 'password'])->assertOk();
        $this->assertSame([], Storage::disk($disk)->allFiles());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, StaleFile::query()->count());

        // Its keys go too, once nothing is left to delete with them.
        $this->travel(2)->days();
        $this->artisan('smackchat:prune-history')->assertSuccessful();
        $this->assertSame(0, StorageBucket::query()->count());
    }

    public function test_what_a_deleted_company_leaves_behind_is_deleted_at_night(): void
    {
        $this->addEverything();
        $disk = $this->connected();
        $this->artisan('smackchat:move-files')->assertSuccessful();
        $this->actingAs($this->owner, 'sanctum')->deleteJson($this->url('members/'.$this->member->id))->assertOk();

        $storage = Storage::getFacadeRoot();
        Storage::shouldReceive('disk')->andThrow(new RuntimeException('Storage is away.'));
        $this->actingAs($this->owner->fresh(), 'sanctum')->deleteJson('/api/me', ['password' => 'password'])->assertOk();
        Storage::swap($storage);
        $this->assertCount(4, Storage::disk($disk)->allFiles());
        $this->assertDatabaseMissing('workspaces', ['id' => $this->workspace->id]);

        $this->travel(2)->days();
        $this->artisan('smackchat:prune-history')->assertSuccessful();
        $this->assertSame([], Storage::disk($disk)->allFiles());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, StaleFile::query()->count());
        $this->assertSame(0, StorageBucket::query()->count());
    }

    public function test_disconnecting_counts_the_files_in_a_former_bucket(): void
    {
        $this->connected();
        $this->addEverything();
        $this->connected(['bucket' => 'northwind-new']);

        $this->deleteJson($this->url('storage'))->assertStatus(409)->assertJsonPath('message', '4 files are still in your R2 storage. Connect another bucket instead: the files are moved there.');
    }

    public function test_moving_stops_when_the_owner_connects_another_bucket_meanwhile(): void
    {
        $this->addEverything();
        $first = $this->connected();
        $rounds = 0;
        // Switched while the second file is on its way.
        $done = app(FileMover::class)->run($this->workspace, function () use (&$rounds) {
            if (++$rounds === 2) {
                $second = $this->bucketFor($this->workspace);
                StorageBucket::query()->where('workspace_id', $this->workspace->id)->get()
                    ->each(fn (StorageBucket $bucket) => $bucket->update(['active' => $bucket->disk() === $second]));
            }

            return false;
        });

        $this->assertSame(1, $done['moved']);
        $this->assertCount(1, Storage::disk($first)->allFiles());
        $this->artisan('smackchat:move-files')->assertSuccessful();
        $second = StorageBucket::query()->where('active', true)->sole()->disk();
        $this->assertNotSame($first, $second);
        $this->assertCount(4, Storage::disk($second)->allFiles());
    }

    public function test_a_copy_that_lands_after_the_switch_is_thrown_away(): void
    {
        $this->addEverything();
        Attachment::query()->delete();
        $first = $this->connected();
        $document = EmployeeDocument::query()->sole();
        $disk = Storage::disk($first);
        Storage::set($first, Mockery::mock($disk)->shouldReceive('size')->andReturnUsing(function (string $path) use ($disk) {
            StorageBucket::query()->update(['active' => false]);

            return $disk->size($path);
        })->getMock());

        app(FileMover::class)->run($this->workspace, fn () => false);
        $this->assertSame('local', $document->fresh()->disk);
        $this->assertSame([], $disk->allFiles());
    }

    public function test_a_place_that_does_not_answer_does_not_hold_up_the_others(): void
    {
        $this->addEverything();
        foreach (range(1, 5) as $number) {
            Attachment::query()->create([
                'channel_id' => $this->workspace->channels()->first()->id, 'user_id' => $this->owner->id, 'disk' => 'r2', 'path' => "chats/1/{$number}.txt",
                'original_name' => 'a.txt', 'extension' => 'txt', 'mime_type' => 'text/plain', 'size' => 1,
            ]);
        }
        $asked = 0;
        Storage::set('r2', Mockery::mock(Storage::disk('r2'))->shouldReceive('exists')->andReturnUsing(function () use (&$asked) {
            $asked++;
            throw new RuntimeException('Storage is away.');
        })->getMock());

        $disk = $this->connected();
        $this->artisan('smackchat:move-files')->assertFailed();
        $this->assertCount(4, Storage::disk($disk)->allFiles());
        $this->assertSame(3, $asked);
        $this->getJson($this->url('storage'))->assertJsonPath('storage.waiting_total', 5)->assertJsonPath('storage.failed', 5);
    }

    public function test_a_former_bucket_taken_back_into_use_is_not_forgotten(): void
    {
        $first = $this->connected();
        $this->connected(['bucket' => 'northwind-new']);
        $this->travel(2)->days();
        $this->assertSame($first, $this->connected());

        $this->artisan('smackchat:prune-history')->assertSuccessful();
        $this->assertSame($first, StorageBucket::query()->where('active', true)->sole()->disk());
    }

    public function test_files_go_straight_to_the_bucket_only_once_a_browser_got_through(): void
    {
        $disk = $this->connected();
        $this->getJson($this->url())->assertJsonPath('workspace.uploads.direct', false);

        $this->mockLinks($disk);
        $this->postJson($this->url('storage/browser-check'))->assertOk()->assertJsonPath('headers.Content-Type', 'application/pdf');
        // It says it worked, but nothing arrived.
        $this->putJson($this->url('storage/browser-check'), ['ok' => true])->assertOk()->assertJsonPath('storage.direct', false);

        $link = $this->postJson($this->url('storage/browser-check'))->assertOk()->json('upload_url');
        Storage::disk($disk)->put(ltrim(parse_url($link, PHP_URL_PATH), '/'), 'x');
        $this->putJson($this->url('storage/browser-check'), ['ok' => true])->assertOk()->assertJsonPath('storage.direct', true);
        $this->assertSame([], Storage::disk($disk)->allFiles());
        // Straight to the bucket, by an app that encrypts the file first. One that cannot sends it through this server.
        $this->getJson($this->url())->assertJsonPath('workspace.uploads.sealed', true)->assertJsonPath('workspace.uploads.direct', false);
        $this->storeFilesAsTheyAre();
        $this->getJson($this->url())->assertJsonPath('workspace.uploads.sealed', false)->assertJsonPath('workspace.uploads.direct', true);

        $this->putJson($this->url('storage/browser-check'), ['ok' => false])->assertOk()->assertJsonPath('storage.direct', false);
    }

    public function test_what_cloudflare_answers_is_said_in_plain_words(): void
    {
        $this->app->forgetInstance(BucketCheck::class);
        $check = new BucketCheck;
        $bucket = new StorageBucket(['account_id' => str_repeat('a', 32), 'bucket' => 'northwind', 'access_key_id' => 'k', 'secret_access_key' => 's']);

        foreach ([
            'NoSuchBucket' => [404, 'no bucket with that name'],
            'SignatureDoesNotMatch' => [403, 'did not accept those keys'],
            'AccessDenied' => [403, 'Object Read & Write'],
            'InternalError' => [500, 'Could not reach'],
        ] as $code => [$status, $words]) {
            config(['filesystems.disks.r2.handler' => fn () => Create::rejectionFor(
                new AwsException('refused', new Command('PutObject'), ['code' => $code, 'response' => new Response($status)])
            )]);
            $this->assertStringContainsString($words, $check->problem($bucket), $code);
        }
    }

    public function test_backups_go_to_the_servers_own_bucket_and_stay_here_when_it_is_away(): void
    {
        $directory = storage_path('app/backups');
        $here = fn () => glob($directory.'/smackchat-*.sql.gz') ?: [];
        $before = $here();
        $this->assertSame([], $before, 'Backups left in storage/app/backups would be sent by this test.');
        config(['filesystems.disks.r2.key' => 'server-key', 'filesystems.disks.r2.secret' => 'server-secret']);
        $company = $this->connected();

        $this->artisan('smackchat:backup --skip-files')->assertSuccessful();
        $this->assertSame([], $here());
        $stored = Storage::disk('r2')->files('backups');
        $this->assertCount(1, $stored);
        $this->assertStringContainsString('storage_buckets', gzdecode(Storage::disk('r2')->get($stored[0])));
        $this->assertSame([], Storage::disk($company)->allFiles());

        $this->travel(1)->days();
        $storage = Storage::getFacadeRoot();
        Storage::shouldReceive('disk')->andThrow(new RuntimeException('Storage is away.'));
        $this->artisan('smackchat:backup --skip-files')->assertSuccessful();
        $this->assertCount(1, $here());

        // The next one takes it along, and only the newest is kept.
        Storage::swap($storage);
        $this->travel(1)->days();
        $this->artisan('smackchat:backup --skip-files')->assertSuccessful();
        $this->assertSame([], $here());
        $this->assertSame(
            ['backups/smackchat-'.now()->format('Ymd-His').'.sql.gz'],
            Storage::disk('r2')->files('backups')
        );
    }

    public function test_a_failed_backup_leaves_the_last_one_alone(): void
    {
        config(['filesystems.disks.r2.key' => 'server-key', 'filesystems.disks.r2.secret' => 'server-secret']);
        $this->artisan('smackchat:backup --skip-files')->assertSuccessful();
        $stored = Storage::disk('r2')->files('backups');
        $this->assertCount(1, $stored);

        $this->travel(1)->days();
        DB::listen(function ($query) {
            if (str_contains($query->sql, 'from "users"')) {
                throw new RuntimeException('The database went away.');
            }
        });
        $this->artisan('smackchat:backup --skip-files')->assertFailed();

        $this->assertSame($stored, Storage::disk('r2')->files('backups'));
        $this->assertSame([], glob(storage_path('app/backups').'/{,.}*.sql*', GLOB_BRACE));
    }

    /** The rule itself: a new feature that stores a file anywhere else fails here. */
    public function test_only_file_store_touches_storage(): void
    {
        $allowed = ['Services/FileStore.php', 'Services/BucketCheck.php'];
        $direct = '/\bStorage::|Facades\\\\Storage\b|->(store|storeAs|storePublicly|storePubliclyAs)\(\s*[\'"$]|->move\(\s*(storage_path|public_path)|\bpublic_path\(|move_uploaded_file/';
        $found = [];

        foreach (Finder::create()->files()->name('*.php')->in(app_path()) as $file) {
            if (! in_array($file->getRelativePathname(), $allowed, true) && preg_match($direct, $file->getContents())) {
                $found[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $found, 'Files are kept, read and deleted through App\Services\FileStore, so they go to the company\'s R2 bucket.');
    }

    /** @param  array<string, string>  $changes */
    private function connect(array $changes = []): TestResponse
    {
        return $this->actingAs($this->owner, 'sanctum')->putJson($this->url('storage'), [...$this->keys(), ...$changes]);
    }

    /** @param  array<string, string>  $changes */
    private function connected(array $changes = []): string
    {
        $this->connect($changes)->assertOk();
        $disk = StorageBucket::query()->where('active', true)->sole()->disk();
        Storage::fake($disk);

        return $disk;
    }

    /** A real R2 disk whose requests are answered here instead of on the network. */
    private function answerFor(string $disk, callable $answer): void
    {
        config(['filesystems.disks.r2.handler' => fn (CommandInterface $command) => Create::promiseFor($answer($command))
            ->then(fn ($result) => $result instanceof AwsException ? Create::rejectionFor($result) : $result)]);
        Storage::forgetDisk($disk);
    }

    private function bucketFor(Workspace $workspace): string
    {
        $disk = StorageBucket::query()->create(['workspace_id' => $workspace->id, 'account_id' => str_repeat('b', 32), 'bucket' => 'other', 'access_key_id' => 'k', 'secret_access_key' => 's'])->disk();
        Storage::fake($disk);

        return $disk;
    }

    /** @return array<string, string> */
    private function keys(): array
    {
        return ['account' => str_repeat('a1', 16), 'bucket' => 'northwind', 'access_key_id' => 'ACCESSKEY1', 'secret_access_key' => self::SECRET];
    }

    /** One of each: a chat file, a document, a logo and a photo. */
    private function letterhead(): TestResponse
    {
        $page = imagecreatetruecolor(700, 990);
        imagefill($page, 0, 0, 0xFFFFFF);
        ob_start();
        imagepng($page);

        return $this->post($this->url('payroll/designs'), ['letterhead' => UploadedFile::fake()->createWithContent('letterhead.png', (string) ob_get_clean())], ['Accept' => 'application/json'])->assertCreated();
    }

    private function addEverything(): void
    {
        $send = fn (string $url, array $data) => $this->actingAs($this->owner, 'sanctum')->post($url, $data, ['Accept' => 'application/json'])->assertSuccessful();
        $send($this->url('channels/general/attachments'), ['file' => UploadedFile::fake()->createWithContent('notes.txt', 'hello')]);
        $send($this->documents(), $this->document());
        $send($this->url('logo'), ['logo' => UploadedFile::fake()->image('logo.png')]);
        $send('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('me.png')]);
    }

    /** @return array<string, mixed> */
    private function document(): array
    {
        return ['file' => UploadedFile::fake()->createWithContent('passport.pdf', $this->pdf()), 'name' => 'Passport', 'category' => 'passport'];
    }

    private function documents(?int $id = null): string
    {
        return $this->url('employees/'.$this->member->id.'/documents'.($id ? '/'.$id : ''));
    }

    private function mockLinks(string $disk): void
    {
        $link = fn (string $path) => 'https://r2.example.test/'.$path;
        Storage::disk($disk)->buildTemporaryUrlsUsing($link);
        Storage::disk($disk)->buildTemporaryUploadUrlsUsing(fn (string $path) => ['url' => $link($path), 'headers' => []]);
    }

    private function join(Workspace $workspace): User
    {
        $person = User::factory()->create();
        app(WorkspaceProvisioner::class)->admit($workspace, $person, 'member');

        return $person;
    }

    private function pdf(): string
    {
        return "%PDF-1.7\nA passport.\n";
    }

    private function url(string $path = ''): string
    {
        return rtrim("/api/workspaces/{$this->workspace->slug}/{$path}", '/');
    }
}

<?php

namespace Tests\Feature;

use App\Mail\RegistrationCodeMail;
use App\Models\AttendanceDay;
use App\Models\Channel;
use App\Models\Message;
use App\Models\User;
use App\Services\AblyPublisher;
use App\Services\WebPushNotifier;
use App\Services\WorkspaceProvisioner;
use App\Support\E2eSealer;
use App\Support\OpaqueId;
use Base64Url\Base64Url;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Minishlink\WebPush\VAPID;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\E2eParty;
use Tests\TestCase;

class OfficeChatTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, E2eParty> */
    private array $parties = [];

    public function test_messages_are_encrypted_and_direct_messages_stay_private(): void
    {
        $owner = $this->openOffice();
        $other = User::factory()->create(['email' => 'grace@northwind.test']);
        $outsider = User::factory()->create(['email' => 'outsider@northwind.test']);
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $other, 'member');
        app(WorkspaceProvisioner::class)->admit($workspace, $outsider, 'member');

        $dm = $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/dms", [
            'user_id' => $other->id,
        ])->assertOk()->json('slug');

        $this->party($other);
        $sent = $this->party($owner)->send($this, $workspace->slug, $dm, 'The launch number is 42.')
            ->assertCreated();
        $this->assertStringNotContainsString('The launch number is 42.', $sent->getContent());
        $this->assertSame('', $sent->json('message.text'));
        $this->assertNotEmpty($sent->json('message.sealed'));

        $stored = Message::query()->latest('id')->first();
        $this->assertSame('e2e', $stored->cipher);
        $this->assertStringNotContainsString('The launch number is 42.', $stored->ciphertext);

        $this->actingAs($outsider, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/channels/{$dm}/messages")
            ->assertForbidden();

        $received = $this->actingAs($other, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/channels/{$dm}/messages")
            ->assertOk();
        $this->assertStringNotContainsString('The launch number is 42.', $received->getContent());
        $this->assertSame(
            'The launch number is 42.',
            $this->party($other)->plain($this, $workspace->slug, $dm, $received->json('messages.0'))
        );
    }

    public function test_someone_removed_from_their_only_workspace_can_sign_in_and_open_a_new_one(): void
    {
        $owner = $this->openOffice();
        $person = User::factory()->create(['email' => 'grace@northwind.test']);
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $person, 'member');

        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/workspaces/{$workspace->slug}/members/{$person->id}")
            ->assertOk();

        // The page at /app reads exactly this to say "You are not in a workspace".
        $this->actingAs($person->fresh(), 'sanctum')->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.current_workspace', null)
            ->assertJsonPath('user.workspaces', []);

        $slug = $this->actingAs($person->fresh(), 'sanctum')
            ->postJson('/api/workspaces', ['name' => 'Second Studio', 'timezone' => 'Asia/Dubai'])
            ->assertCreated()->json('slug');

        $this->actingAs($person->fresh(), 'sanctum')->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.current_workspace.slug', $slug);
    }

    public function test_unauthenticated_attachment_access_returns_unauthorized(): void
    {
        $this->get('/api/attachments/1')->assertUnauthorized();
        $this->getJson('/api/attachments/1')->assertUnauthorized();
    }

    public function test_attachments_stay_inside_their_workspace_and_use_opaque_links(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;

        $upload = $this->actingAs($owner, 'sanctum')
            ->post("/api/workspaces/{$workspace->slug}/channels/general/attachments", [
                'file' => UploadedFile::fake()->image('payroll.png', 40, 40),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('attachment');

        $this->assertMatchesRegularExpression('#/api/attachments/v1\.[A-Za-z0-9_-]+$#', $upload['url']);
        $this->assertStringEndsWith('/'.$upload['ref'], $upload['url']);

        // Raw ids are no longer routable, so files cannot be enumerated.
        $this->actingAs($owner, 'sanctum')
            ->get('/api/attachments/'.$upload['id'])
            ->assertNotFound();

        // Someone signed in to another workspace must not read it, even on a public channel.
        $stranger = User::factory()->create();
        app(WorkspaceProvisioner::class)->create($stranger, 'Other Studio', 'UTC');

        $this->actingAs($stranger, 'sanctum')
            ->get($upload['url'])
            ->assertNotFound();

        // The owner can still download it.
        $this->actingAs($owner, 'sanctum')
            ->get($upload['url'])
            ->assertOk();
    }

    public function test_attachment_requires_membership_of_a_private_channel(): void
    {
        $owner = $this->openOffice();
        $member = User::factory()->create();
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $member, 'member');

        $slug = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/channels", [
                'name' => 'Payroll',
                'private' => true,
                'member_ids' => [],
            ])
            ->assertCreated()
            ->json('slug');

        $upload = $this->actingAs($owner, 'sanctum')
            ->post("/api/workspaces/{$workspace->slug}/channels/{$slug}/attachments", [
                'file' => UploadedFile::fake()->image('salaries.png', 10, 10),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('attachment');

        $this->actingAs($member, 'sanctum')
            ->get($upload['url'])
            ->assertForbidden();
    }

    public function test_messages_can_include_uploaded_media(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;

        $upload = $this->actingAs($owner, 'sanctum')
            ->post("/api/workspaces/{$workspace->slug}/channels/general/attachments", [
                'file' => UploadedFile::fake()->image('screenshot.png', 1200, 800),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('attachment');

        $this->assertSame('image', $upload['kind']);
        $this->assertNotEmpty($upload['url']);

        $response = $this->party($owner)->send($this, $workspace->slug, 'general', 'Here is the mockup.', [
            'attachment_ids' => [$upload['id']],
        ])->assertCreated();
        $this->assertStringNotContainsString('Here is the mockup.', $response->getContent());
        $message = $response->json('message');

        $this->assertCount(1, $message['attachments']);
        $this->assertSame('screenshot.png', $message['attachments'][0]['name']);

        $cached = $this->actingAs($owner, 'sanctum')
            ->get($message['attachments'][0]['url'])
            ->assertOk();
        $cacheControl = strtolower((string) $cached->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('max-age=604800', $cacheControl);
        $this->assertStringContainsString('immutable', $cacheControl);
    }

    public function test_only_sender_or_admin_can_delete_a_message(): void
    {
        $owner = $this->openOffice();
        $member = User::factory()->create(['email' => 'grace@northwind.test']);
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $member, 'member');

        $messageId = $this->party($member)->send($this, $workspace->slug, 'general', 'Please leave this alone.')
            ->assertCreated()
            ->json('message.id');

        $stranger = User::factory()->create();
        app(WorkspaceProvisioner::class)->admit($workspace, $stranger, 'member');

        $this->actingAs($stranger, 'sanctum')
            ->deleteJson("/api/workspaces/{$workspace->slug}/messages/{$messageId}")
            ->assertForbidden();

        $this->actingAs($member, 'sanctum')
            ->deleteJson("/api/workspaces/{$workspace->slug}/messages/{$messageId}")
            ->assertOk()
            ->assertJsonPath('message.deleted', true);

        $adminMessageId = $this->party($member)->send($this, $workspace->slug, 'general', 'Admin can clear this.')
            ->assertCreated()
            ->json('message.id');

        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/workspaces/{$workspace->slug}/messages/{$adminMessageId}")
            ->assertOk()
            ->assertJsonPath('message.deleted', true);
    }

    public function test_location_restriction_blocks_remote_check_in_when_enabled(): void
    {
        $owner = $this->openOffice();
        $worker = User::factory()->create();
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $worker, 'member');

        Carbon::setTestNow(Carbon::parse('2026-11-04 09:00:00', 'UTC'));

        $this->actingAs($owner, 'sanctum')->putJson("/api/workspaces/{$workspace->slug}/schedule", [
            'timezone' => 'UTC',
            'work_start' => '09:00',
            'work_end' => '17:00',
            'work_days' => [1, 2, 3, 4, 5],
            'location_restricted' => true,
            'location_latitude' => 25.2048,
            'location_longitude' => 55.2708,
            'location_radius_m' => 200,
            'location_allowed_ips' => ['203.0.113.10'],
        ])->assertOk()->assertJsonPath('schedule.location_restricted', true);

        $workspace->refresh();
        $this->assertTrue((bool) $workspace->location_restricted);

        $this->actingAs($worker, 'sanctum')
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])
            ->assertStatus(422);

        $this->actingAs($worker, 'sanctum')
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", [
                'action' => 'check_in',
                'latitude' => 24.4539,
                'longitude' => 54.3773,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['location']);

        $this->actingAs($worker, 'sanctum')
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", [
                'action' => 'check_in',
                'latitude' => 25.2048,
                'longitude' => 55.2708,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['network']);

        $this->actingAs($worker, 'sanctum')
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", [
                'action' => 'check_in',
                'latitude' => 25.2048,
                'longitude' => 55.2708,
            ])
            ->assertOk()
            ->assertJsonPath('day.location_verified', true)
            ->assertJsonPath('day.network_verified', true)
            ->assertJsonPath('day.presence_verified', true)
            ->assertJsonPath('day.check_in_ip', '203.0.113.10');

        Carbon::setTestNow();
    }

    public function test_location_restriction_requires_office_ips_before_enabling(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;

        $this->actingAs($owner, 'sanctum')->putJson("/api/workspaces/{$workspace->slug}/schedule", [
            'timezone' => 'UTC',
            'work_start' => '09:00',
            'work_end' => '17:00',
            'work_days' => [1, 2, 3, 4, 5],
            'location_restricted' => true,
            'location_latitude' => 25.2048,
            'location_longitude' => 55.2708,
            'location_radius_m' => 200,
            'location_allowed_ips' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['location_allowed_ips']);
    }

    public function test_location_restriction_rejects_incomplete_workspace_coordinates(): void
    {
        $owner = $this->openOffice();
        $worker = User::factory()->create();
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $worker, 'member');

        $workspace->forceFill([
            'location_restricted' => true,
            'location_latitude' => null,
            'location_longitude' => null,
            'location_radius_m' => 200,
            'location_allowed_ips' => ['203.0.113.10'],
        ])->save();

        Carbon::setTestNow(Carbon::parse('2026-11-04 09:00:00', 'UTC'));

        $this->actingAs($worker, 'sanctum')
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", [
                'action' => 'check_in',
                'latitude' => 25.2048,
                'longitude' => 55.2708,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['location']);

        Carbon::setTestNow();
    }

    public function test_presence_guard_covers_full_shift_and_blocks_bad_checkout(): void
    {
        $owner = $this->openOffice();
        $worker = User::factory()->create();
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $worker, 'member');

        $this->actingAs($owner, 'sanctum')->putJson("/api/workspaces/{$workspace->slug}/schedule", [
            'timezone' => 'UTC',
            'work_start' => '09:00',
            'work_end' => '17:00',
            'work_days' => [1, 2, 3, 4, 5],
            'location_restricted' => true,
            'location_latitude' => 25.2048,
            'location_longitude' => 55.2708,
            'location_radius_m' => 200,
            'location_allowed_ips' => ['203.0.113.0/24'],
        ])->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-11-04 09:00:00', 'UTC'));
        $this->actingAs($worker, 'sanctum')
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.44'])
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", [
                'action' => 'check_in',
                'latitude' => 25.2048,
                'longitude' => 55.2708,
            ])
            ->assertOk()
            ->assertJsonPath('day.status', 'open')
            ->assertJsonPath('day.check_in_ip', '203.0.113.44');

        Carbon::setTestNow(Carbon::parse('2026-11-04 12:00:00', 'UTC'));
        $this->actingAs($worker, 'sanctum')
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", [
                'action' => 'break_in',
                'latitude' => 25.2048,
                'longitude' => 55.2708,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['network']);

        $this->actingAs($worker, 'sanctum')
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.44'])
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", [
                'action' => 'break_in',
                'latitude' => 25.2048,
                'longitude' => 55.2708,
            ])
            ->assertOk()
            ->assertJsonPath('day.status', 'on_break');

        Carbon::setTestNow(Carbon::parse('2026-11-04 12:30:00', 'UTC'));
        $this->actingAs($worker, 'sanctum')
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.44'])
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", [
                'action' => 'break_out',
                'latitude' => 25.2048,
                'longitude' => 55.2708,
            ])
            ->assertOk()
            ->assertJsonPath('day.status', 'open');

        Carbon::setTestNow(Carbon::parse('2026-11-04 17:00:00', 'UTC'));
        $this->actingAs($worker, 'sanctum')
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", [
                'action' => 'check_out',
                'latitude' => 25.2048,
                'longitude' => 55.2708,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['network']);

        $this->actingAs($worker, 'sanctum')
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.44'])
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", [
                'action' => 'check_out',
                'latitude' => 24.4539,
                'longitude' => 54.3773,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['location']);

        $this->actingAs($worker, 'sanctum')
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.44'])
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_out'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['location']);

        $this->actingAs($worker, 'sanctum')
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.44'])
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", [
                'action' => 'check_out',
                'latitude' => 25.2048,
                'longitude' => 55.2708,
            ])
            ->assertOk()
            ->assertJsonPath('day.status', 'completed')
            ->assertJsonPath('day.work_minutes', 450)
            ->assertJsonPath('day.break_minutes', 30)
            ->assertJsonPath('day.check_out_ip', '203.0.113.44');

        Carbon::setTestNow();
    }

    public function test_heartbeats_and_key_backups_do_not_use_up_the_punch_limit(): void
    {
        $owner = $this->openOffice();
        $worker = User::factory()->create();
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $worker, 'member');

        for ($beat = 0; $beat < 20; $beat++) {
            $this->actingAs($worker, 'sanctum')->postJson('/api/heartbeat')->assertSuccessful();
        }
        for ($backup = 0; $backup < 15; $backup++) {
            $status = $this->actingAs($worker, 'sanctum')
                ->putJson('/api/e2e/vault/channels', ['channels' => []])
                ->status();
            $this->assertNotSame(429, $status);
        }

        Carbon::setTestNow(Carbon::parse('2026-11-05 09:00:00', 'UTC'));
        $this->actingAs($worker, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])
            ->assertOk();
    }

    public function test_unrestricted_attendance_still_checks_in_and_out_without_presence(): void
    {
        $owner = $this->openOffice();
        $worker = User::factory()->create();
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $worker, 'member');

        $this->assertFalse((bool) $workspace->location_restricted);

        Carbon::setTestNow(Carbon::parse('2026-11-05 09:00:00', 'UTC'));
        $this->actingAs($worker, 'sanctum')
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])
            ->assertOk()
            ->assertJsonPath('day.status', 'open')
            ->assertJsonPath('day.check_in_ip', '198.51.100.7')
            ->assertJsonPath('day.presence_verified', false);

        Carbon::setTestNow(Carbon::parse('2026-11-05 17:00:00', 'UTC'));
        $this->actingAs($worker, 'sanctum')
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_out'])
            ->assertOk()
            ->assertJsonPath('day.status', 'completed')
            ->assertJsonPath('day.check_out_ip', '198.51.100.7')
            ->assertJsonPath('day.work_minutes', 480);

        Carbon::setTestNow();
    }

    public function test_a_second_device_check_in_reuses_today_open_shift(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;

        Carbon::setTestNow(Carbon::parse('2026-11-13 08:57:00', $workspace->timezone)->utc());
        $first = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])
            ->assertOk()
            ->json('day');

        Carbon::setTestNow(Carbon::parse('2026-11-13 14:22:00', $workspace->timezone)->utc());
        $second = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])
            ->assertOk()
            ->json('day');

        $this->assertSame($first['id'], $second['id']);
        $this->assertSame('open', $second['status']);
        $this->assertSame(
            1,
            AttendanceDay::query()
                ->where('workspace_id', $workspace->id)
                ->where('user_id', $owner->id)
                ->whereIn('status', ['open', 'on_break'])
                ->count()
        );

        Carbon::setTestNow();
    }

    public function test_check_in_stores_the_real_instant_so_the_shift_counter_runs(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;
        $workspace->forceFill([
            'timezone' => 'Asia/Dubai',
            'work_start' => '09:00:00',
            'work_end' => '18:00:00',
            'work_days' => [1, 2, 3, 4, 5, 6],
        ])->save();

        Carbon::setTestNow(Carbon::parse('2026-11-16 09:00:00', 'Asia/Dubai')->utc());
        $day = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])
            ->assertOk()
            ->json('day');

        // The office clock is 09:00 in Dubai, which is 05:00 UTC. Storing the
        // Dubai wall clock instead would put the check-in four hours in the
        // future and freeze the live counter at 00:00:00.
        $this->assertSame('2026-11-16T05:00:00+00:00', $day['check_in_at']);
        $this->assertSame('2026-11-16T05:00:00+00:00', $day['events'][0]['happened_at']);

        Carbon::setTestNow(Carbon::parse('2026-11-16 10:00:00', 'Asia/Dubai')->utc());
        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/attendance/today")
            ->assertOk()
            ->assertJsonPath('day.status', 'open')
            ->assertJsonPath('day.work_minutes', 60)
            ->assertJsonPath('day.counted_minutes', 60);

        Carbon::setTestNow();
    }

    public function test_duplicate_open_shifts_are_collapsed_on_the_next_punch(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;

        Carbon::setTestNow(Carbon::parse('2026-11-12 08:57:00', $workspace->timezone)->utc());
        $stale = AttendanceDay::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $owner->id,
            'work_date' => '2026-11-12',
            'check_in_at' => now(),
            'status' => 'open',
            'outside_hours' => false,
            'non_working_day' => false,
        ]);
        $stale->events()->create([
            'type' => 'check_in',
            'happened_at' => now(),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-11-13 14:22:00', $workspace->timezone)->utc());
        $current = AttendanceDay::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $owner->id,
            'work_date' => '2026-11-13',
            'check_in_at' => now(),
            'status' => 'open',
            'outside_hours' => true,
            'non_working_day' => false,
        ]);
        $current->events()->create([
            'type' => 'check_in',
            'happened_at' => now(),
        ]);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'break_in'])
            ->assertOk()
            ->assertJsonPath('day.id', $current->id)
            ->assertJsonPath('day.status', 'on_break');

        $this->assertSame('completed', $stale->fresh()->status);
        $this->assertSame('on_break', $current->fresh()->status);
        $this->assertSame(
            1,
            AttendanceDay::query()
                ->where('workspace_id', $workspace->id)
                ->where('user_id', $owner->id)
                ->whereIn('status', ['open', 'on_break'])
                ->count()
        );

        Carbon::setTestNow();
    }

    public function test_checkout_calculates_the_day_and_posts_it_for_the_owner(): void
    {
        $owner = $this->openOffice();
        $worker = User::factory()->create();
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $worker, 'member');

        Carbon::setTestNow(Carbon::parse('2026-11-03 09:00:00', 'UTC'));
        $this->actingAs($worker, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-03 12:00:00', 'UTC'));
        $this->actingAs($worker, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'break_in'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-03 12:30:00', 'UTC'));
        $this->actingAs($worker, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'break_out'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-03 17:00:00', 'UTC'));
        $this->actingAs($worker, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_out'])
            ->assertOk()
            ->assertJsonPath('day.work_minutes', 450)
            ->assertJsonPath('day.break_minutes', 30)
            ->assertJsonPath('day.regular_minutes', 450)
            ->assertJsonPath('day.overtime_minutes', 0);

        Carbon::setTestNow();

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/channels/timesheets/messages")
            ->assertOk()
            ->assertJsonPath('messages.0.system_type', 'attendance');

        $this->actingAs($worker, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/channels/timesheets/messages")
            ->assertForbidden();

        $this->actingAs($owner, 'sanctum')
            ->get("/api/workspaces/{$workspace->slug}/attendance/export?month=2026-11")
            ->assertOk();
    }

    public function test_a_break_is_published_so_other_sessions_can_pause_the_clock(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;
        $bag = new \stdClass;
        $bag->shifts = [];
        $this->app->instance(AblyPublisher::class, new class($bag) extends AblyPublisher
        {
            public function __construct(private object $bag) {}

            public function publishShift(int $workspaceId, int $userId, array $day): void
            {
                $this->bag->shifts[] = [
                    'workspace_id' => $workspaceId,
                    'user_id' => $userId,
                    'day' => $day,
                ];
            }
        });

        Carbon::setTestNow(Carbon::parse('2026-11-03 09:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])
            ->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-11-03 12:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'break_in'])
            ->assertOk()
            ->assertJsonPath('day.status', 'on_break');

        Carbon::setTestNow();

        $this->assertCount(2, $bag->shifts);
        $this->assertSame($workspace->id, $bag->shifts[1]['workspace_id']);
        $this->assertSame($owner->id, $bag->shifts[1]['user_id']);
        $this->assertSame('on_break', $bag->shifts[1]['day']['status']);
        $this->assertSame('break_in', $bag->shifts[1]['day']['events'][1]['type']);
    }

    public function test_history_drops_after_ninety_days_until_the_archive_is_paid(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;

        $this->party($owner)->send($this, $workspace->slug, 'general', 'Keep this decision.')->assertCreated();

        Message::query()->whereNull('system_type')->update([
            'created_at' => now()->subDays(100),
            'updated_at' => now()->subDays(100),
        ]);

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/channels/general/messages")
            ->assertOk()
            ->assertJsonMissing(['text' => 'Keep this decision.']);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/billing/archive")
            ->assertOk()
            ->assertJsonPath('monthly_cents', 700);

        $restored = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/channels/general/messages")
            ->assertOk();
        $this->assertStringNotContainsString('Keep this decision.', $restored->getContent());
        $kept = collect($restored->json('messages'))
            ->first(fn (array $message) => $message['cipher'] === 'e2e' && $message['sealed']);
        $this->assertSame(
            'Keep this decision.',
            $this->party($owner)->plain($this, $workspace->slug, 'general', $kept)
        );
    }

    public function test_an_invited_teammate_can_join(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;

        $url = $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/invitations", [
            'email' => 'new@northwind.test',
            'role' => 'member',
        ])->assertCreated()->json('invitation.url');

        $token = basename(parse_url($url, PHP_URL_PATH));

        $this->postJson('/api/logout')->assertOk();
        $this->app['auth']->forgetGuards();

        $this->postJson("/api/invitations/{$token}/accept", [
            'name' => 'New Person',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertOk()->assertJsonPath('workspace_slug', $workspace->slug);

        $this->assertDatabaseHas('workspace_members', [
            'workspace_id' => $workspace->id,
            'user_id' => User::query()->where('email', 'new@northwind.test')->value('id'),
            'role' => 'member',
        ]);
    }

    public function test_search_respects_private_conversations_and_the_history_window(): void
    {
        $owner = $this->openOffice();
        $other = User::factory()->create();
        $outsider = User::factory()->create();
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $other, 'member');
        app(WorkspaceProvisioner::class)->admit($workspace, $outsider, 'member');

        $dm = $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/dms", [
            'user_id' => $other->id,
        ])->assertOk()->json('slug');

        $this->party($other);
        $secret = $this->party($owner)->send($this, $workspace->slug, $dm, 'The confidential launch code is ORBIT.')
            ->assertCreated()
            ->json('message');

        $found = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/search")
            ->assertOk();
        $this->assertStringNotContainsString('ORBIT', $found->getContent());
        $match = collect($found->json('results'))->first(fn (array $row) => $row['message']['id'] === $secret['id']);
        $this->assertNotNull($match);
        $this->assertSame(
            'The confidential launch code is ORBIT.',
            $this->party($owner)->plain($this, $workspace->slug, $dm, $match['message'])
        );

        $hidden = $this->actingAs($outsider, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/search")
            ->assertOk();
        $this->assertStringNotContainsString('ORBIT', $hidden->getContent());
        $this->assertFalse(collect($hidden->json('results'))->contains(
            fn (array $row) => $row['message']['id'] === $secret['id']
        ));

        Message::query()->where('channel_id', '!=', $workspace->channels()->where('type', 'attendance')->value('id'))->update([
            'created_at' => now()->subDays(100),
            'updated_at' => now()->subDays(100),
        ]);

        $aged = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/search")
            ->assertOk();
        $this->assertFalse(collect($aged->json('results'))->contains(
            fn (array $row) => $row['message']['id'] === $secret['id']
        ));
    }

    public function test_owner_manages_roles_and_invitations_and_floor_view_is_private(): void
    {
        $owner = $this->openOffice();
        $worker = User::factory()->create();
        $outsider = User::factory()->create();
        $workspace = $owner->currentWorkspace;
        $provisioner = app(WorkspaceProvisioner::class);
        $provisioner->admit($workspace, $worker, 'member');
        $provisioner->admit($workspace, $outsider, 'member');

        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/workspaces/{$workspace->slug}/members/{$worker->id}", ['role' => 'admin'])
            ->assertOk()
            ->assertJsonPath('member.role', 'admin');

        $this->actingAs($outsider, 'sanctum')
            ->patchJson("/api/workspaces/{$workspace->slug}/members/{$worker->id}", ['role' => 'member'])
            ->assertForbidden();

        $invitation = $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/invitations", [
            'email' => 'revoke@northwind.test',
            'role' => 'member',
        ])->assertCreated()->json('invitation');

        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/workspaces/{$workspace->slug}/invitations/{$invitation['id']}")
            ->assertOk();

        $this->assertDatabaseMissing('invitations', ['email' => 'revoke@northwind.test']);

        Carbon::setTestNow(Carbon::parse('2026-11-03 09:00:00', 'UTC'));
        $this->actingAs($worker, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])
            ->assertOk();

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/attendance/floor")
            ->assertOk()
            ->assertJsonPath('rows.0.user_id', $worker->id);

        $this->actingAs($outsider, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/attendance/floor")
            ->assertOk()
            ->assertJsonCount(0, 'rows');

        Carbon::setTestNow();
    }

    public function test_thread_replies_count_as_unread_and_push_subscriptions_can_be_saved(): void
    {
        $owner = $this->openOffice();
        $worker = User::factory()->create();
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $worker, 'member');

        $this->party($worker);
        $parent = $this->party($owner)->send($this, $workspace->slug, 'general', 'The laptop will not boot.')
            ->assertCreated()
            ->json('message.id');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/channels/general/read")
            ->assertOk();

        Carbon::setTestNow(now()->addMinute());

        $this->party($worker)->send($this, $workspace->slug, 'general', 'The UI of this app is totally broken.', [
            'parent_id' => $parent,
        ])->assertCreated();

        $general = collect($this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/channels")
            ->assertOk()
            ->json('channels'))
            ->firstWhere('slug', 'general');

        $this->assertSame(1, $general['unread']);
        $this->assertStringNotContainsString('totally broken', json_encode($general));
        $this->assertStringContainsString(
            'totally broken',
            $this->party($owner)->plain($this, $workspace->slug, 'general', [
                'channel_id' => $general['id'],
                'sealed' => $general['latest_sealed'],
            ])
        );

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/push/key')
            ->assertOk()
            ->assertJsonPath('enabled', true);

        $this->actingAs($owner, 'sanctum')->putJson('/api/push/subscription', [
            'endpoint' => 'https://push.example.test/subscription/1',
            'public_key' => str_repeat('A', 87),
            'auth_token' => str_repeat('B', 22),
            'content_encoding' => 'aes128gcm',
        ])->assertOk();

        $this->assertDatabaseHas('push_subscriptions', [
            'user_id' => $owner->id,
            'endpoint' => 'https://push.example.test/subscription/1',
        ]);

        $this->actingAs($owner, 'sanctum')->deleteJson('/api/push/subscription', [
            'endpoint' => 'https://push.example.test/subscription/1',
        ])->assertOk();

        $this->assertDatabaseMissing('push_subscriptions', [
            'endpoint' => 'https://push.example.test/subscription/1',
        ]);

        Carbon::setTestNow();
    }

    public function test_a_notification_target_opens_the_message_and_its_thread(): void
    {
        $owner = $this->openOffice();
        $worker = User::factory()->create();
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $worker, 'member');

        $this->party($worker);
        $parent = $this->party($owner)->send($this, $workspace->slug, 'general', 'Please look at the lobby.')
            ->assertCreated()
            ->json('message.id');

        $reply = $this->party($worker)->send($this, $workspace->slug, 'general', 'On my way.', [
            'parent_id' => $parent,
        ])->assertCreated()->json('message.id');

        $replyRef = OpaqueId::encode($reply);

        $ignored = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/channels/general/messages?focus={$reply}")
            ->assertOk()
            ->json();
        $this->assertArrayNotHasKey('focus_id', $ignored);

        $focused = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/workspaces/'.$workspace->slug.'/channels/general/messages?focus='.urlencode($replyRef))
            ->assertOk()
            ->json();

        $this->assertSame($parent, $focused['focus_id']);
        $this->assertTrue(collect($focused['messages'])->pluck('id')->contains($parent));
        $this->assertSame(OpaqueId::encode($parent), collect($focused['messages'])->firstWhere('id', $parent)['ref'] ?? null);

        $channel = collect($this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/channels")
            ->assertOk()
            ->json('channels'))
            ->firstWhere('slug', 'general');

        $this->assertSame(0, $channel['unread']);
    }

    public function test_a_message_is_pushed_to_everyone_except_the_author(): void
    {
        $owner = $this->openOffice();
        $worker = User::factory()->create();
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $worker, 'member');

        $vapid = VAPID::createVapidKeys();
        config([
            'webpush.subject' => 'mailto:notifications@smack.chat',
            'webpush.public_key' => $vapid['publicKey'],
            'webpush.private_key' => $vapid['privateKey'],
        ]);

        $client = new class implements ClientInterface
        {
            /** @var list<string> */
            public array $urls = [];

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->urls[] = (string) $request->getUri();

                return new Response(201);
            }
        };

        $push = new WebPushNotifier;
        $push->useClient($client);
        $this->app->instance(WebPushNotifier::class, $push);

        foreach ([$owner, $worker] as $user) {
            $keys = $this->browserPushKeys();
            $this->actingAs($user, 'sanctum')->putJson('/api/push/subscription', [
                'endpoint' => 'https://push.example.test/user/'.$user->id,
                'public_key' => $keys['public'],
                'auth_token' => $keys['auth'],
                'content_encoding' => 'aes128gcm',
            ])->assertOk();
        }

        $sent = $this->party($worker)->send($this, $workspace->slug, 'general', 'Can you see this on your phone?')
            ->assertCreated();
        $this->assertStringNotContainsString('Can you see this on your phone?', $sent->getContent());

        $this->assertSame(['https://push.example.test/user/'.$owner->id], $client->urls);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/push/test')
            ->assertOk()
            ->assertJsonPath('subscriptions', 1)
            ->assertJsonPath('sent', 1);

        $this->assertSame('https://push.example.test/user/'.$owner->id, $client->urls[1]);
    }

    public function test_the_profile_can_be_updated_with_a_status(): void
    {
        $owner = $this->openOffice();

        $this->actingAs($owner, 'sanctum')
            ->patchJson('/api/me', [
                'name' => 'Ada L.',
                'title' => 'Founder',
                'status_emoji' => '🎯',
                'status_text' => 'Heads down',
            ])
            ->assertOk()
            ->assertJsonPath('user.name', 'Ada L.')
            ->assertJsonPath('user.status_text', 'Heads down');
    }

    public function test_a_profile_photo_is_visible_to_teammates_only(): void
    {
        Storage::fake('local');
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;
        $stranger = User::factory()->create();
        $teammate = User::factory()->create();
        app(WorkspaceProvisioner::class)->admit($workspace, $teammate, 'member');

        $uploaded = $this->actingAs($owner, 'sanctum')
            ->post('/api/me/avatar', [
                'avatar' => UploadedFile::fake()->image('ada.jpg', 80, 80),
            ])
            ->assertOk();

        $this->assertStringContainsString('/api/avatars/'.$owner->id, (string) $uploaded->json('user.avatar_url'));
        Storage::disk('local')->assertExists($owner->fresh()->avatar_path);

        $this->actingAs($owner, 'sanctum')->get('/api/avatars/'.$owner->id)->assertOk();
        $this->actingAs($teammate, 'sanctum')->get('/api/avatars/'.$owner->id)->assertOk();
        $this->actingAs($stranger, 'sanctum')->get('/api/avatars/'.$owner->id)->assertForbidden();

        $this->actingAs($owner, 'sanctum')
            ->deleteJson('/api/me/avatar')
            ->assertOk()
            ->assertJsonPath('user.avatar_url', null);
    }

    public function test_off_day_shifts_are_overtime_and_weekdays_keep_the_standard_split(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;

        Carbon::setTestNow(Carbon::parse('2026-11-07 05:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-07 09:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_out'])
            ->assertOk()
            ->assertJsonPath('day.non_working_day', true)
            ->assertJsonPath('day.holiday_name', null)
            ->assertJsonPath('day.work_minutes', 240)
            ->assertJsonPath('day.regular_minutes', 0)
            ->assertJsonPath('day.overtime_minutes', 240);

        $timesheet = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/channels/timesheets/messages")
            ->assertOk()
            ->json('messages.0.text');
        $this->assertStringContainsString('4h of that is overtime on an off day', (string) $timesheet);

        $sheets = $this->workbook($this->actingAs($owner, 'sanctum')
            ->get("/api/workspaces/{$workspace->slug}/attendance/export?month=2026-11"));
        $saturday = $this->attendanceLine($sheets['Attendance'], 'ada@northwind.test', '2026-11-07');
        $this->assertEqualsWithDelta(4.0, $saturday[6], 0.001);
        $this->assertEqualsWithDelta(0.0, $saturday[7], 0.001);
        $this->assertEqualsWithDelta(4.0, $saturday[8], 0.001);
        $this->assertEqualsWithDelta(0.0, $saturday[9], 0.001);
        $summary = $this->summaryLine($sheets['Summary'], 'ada@northwind.test');
        $this->assertEqualsWithDelta(168.0, $summary[2], 0.001);
        $this->assertEqualsWithDelta(4.0, $summary[3], 0.001);
        $this->assertEqualsWithDelta(-164.0, $summary[4], 0.001);

        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/holidays", [
            'name' => 'Founders day',
            'observed_on' => '2026-11-05',
        ])->assertCreated();

        Carbon::setTestNow(Carbon::parse('2026-11-05 09:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-05 11:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_out'])
            ->assertOk()
            ->assertJsonPath('day.non_working_day', false)
            ->assertJsonPath('day.holiday_name', 'Founders day')
            ->assertJsonPath('day.work_minutes', 120)
            ->assertJsonPath('day.regular_minutes', 0)
            ->assertJsonPath('day.overtime_minutes', 120);

        Carbon::setTestNow();
    }

    public function test_this_weeks_target_drops_a_standard_day_for_each_holiday_in_the_week(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;

        Carbon::setTestNow(Carbon::parse('2026-11-18 05:00:00', 'UTC'));

        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/holidays", [
            'name' => 'Planning day',
            'observed_on' => '2026-11-23',
        ])->assertCreated();
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/holidays", [
            'name' => 'Team day',
            'observed_on' => '2026-11-24',
        ])->assertCreated();

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/schedule")
            ->assertOk()
            ->assertJsonPath('schedule.week_starts_on', '2026-11-16')
            ->assertJsonPath('schedule.week_ends_on', '2026-11-22')
            ->assertJsonPath('schedule.week_expected_minutes', 2400);

        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/holidays", [
            'name' => 'Thursday off',
            'observed_on' => '2026-11-19',
        ])->assertCreated();
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/holidays", [
            'name' => 'Friday off',
            'observed_on' => '2026-11-20',
        ])->assertCreated();
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/holidays", [
            'name' => 'Weekend marker',
            'observed_on' => '2026-11-21',
        ])->assertCreated();

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/schedule")
            ->assertOk()
            ->assertJsonPath('schedule.week_expected_minutes', 1440);

        $sheets = $this->workbook($this->actingAs($owner, 'sanctum')
            ->get("/api/workspaces/{$workspace->slug}/attendance/export?month=2026-11"));
        $this->assertSame(17, $sheets['Summary'][3][1]);
        $this->assertEqualsWithDelta(136.0, $sheets['Summary'][4][1], 0.001);

        Carbon::setTestNow();
    }

    public function test_six_day_week_drops_sixteen_hours_for_two_holidays_in_the_week_and_month(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;

        Carbon::setTestNow(Carbon::parse('2026-11-18 05:00:00', 'UTC'));

        $this->actingAs($owner, 'sanctum')->putJson("/api/workspaces/{$workspace->slug}/schedule", [
            'timezone' => 'Asia/Dubai',
            'work_start' => '09:00',
            'work_end' => '18:00',
            'break_allowance_minutes' => 60,
            'work_days' => [1, 2, 3, 4, 5, 6],
        ])
            ->assertOk()
            ->assertJsonPath('schedule.standard_day_minutes', 480)
            ->assertJsonPath('schedule.week_expected_minutes', 2880);

        $before = $this->workbook($this->actingAs($owner, 'sanctum')
            ->get("/api/workspaces/{$workspace->slug}/attendance/export?month=2026-11"));
        $this->assertSame(25, $before['Summary'][3][1]);
        $this->assertEqualsWithDelta(200.0, $before['Summary'][4][1], 0.001);

        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/holidays", [
            'name' => 'Thursday off',
            'observed_on' => '2026-11-19',
        ])->assertCreated();
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/holidays", [
            'name' => 'Saturday off',
            'observed_on' => '2026-11-21',
        ])->assertCreated();
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/holidays", [
            'name' => 'Sunday',
            'observed_on' => '2026-11-22',
        ])->assertCreated();

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/schedule")
            ->assertOk()
            ->assertJsonPath('schedule.week_expected_minutes', 1920);

        $after = $this->workbook($this->actingAs($owner, 'sanctum')
            ->get("/api/workspaces/{$workspace->slug}/attendance/export?month=2026-11"));
        $this->assertSame(23, $after['Summary'][3][1]);
        $this->assertEqualsWithDelta(184.0, $after['Summary'][4][1], 0.001);

        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-18 09:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'break_in'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-18 10:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'break_out'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-18 14:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_out'])
            ->assertOk()
            ->assertJsonPath('day.work_minutes', 480)
            ->assertJsonPath('day.regular_minutes', 480)
            ->assertJsonPath('day.overtime_minutes', 0)
            ->assertJsonPath('day.holiday_name', null);

        Carbon::setTestNow();
    }

    public function test_holiday_and_non_working_shifts_are_overtime_on_a_six_day_week(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;

        $this->actingAs($owner, 'sanctum')->putJson("/api/workspaces/{$workspace->slug}/schedule", [
            'timezone' => 'Asia/Dubai',
            'work_start' => '09:00',
            'work_end' => '18:00',
            'break_allowance_minutes' => 60,
            'work_days' => [1, 2, 3, 4, 5, 6],
        ])->assertOk();

        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/holidays", [
            'name' => 'Thursday off',
            'observed_on' => '2026-11-19',
        ])->assertCreated();

        Carbon::setTestNow(Carbon::parse('2026-11-19 05:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/schedule")
            ->assertOk()
            ->assertJsonPath('schedule.week_expected_minutes', 2400);

        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-19 09:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'break_in'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-19 10:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'break_out'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-19 14:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_out'])
            ->assertOk()
            ->assertJsonPath('day.holiday_name', 'Thursday off')
            ->assertJsonPath('day.non_working_day', false)
            ->assertJsonPath('day.work_minutes', 480)
            ->assertJsonPath('day.break_minutes', 60)
            ->assertJsonPath('day.regular_minutes', 0)
            ->assertJsonPath('day.overtime_minutes', 480);

        $holidayNote = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/channels/timesheets/messages")
            ->assertOk()
            ->json('messages.0.text');
        $this->assertStringContainsString('8h of that is overtime on an off day', (string) $holidayNote);

        Carbon::setTestNow(Carbon::parse('2026-11-22 05:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-22 08:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_out'])
            ->assertOk()
            ->assertJsonPath('day.non_working_day', true)
            ->assertJsonPath('day.holiday_name', null)
            ->assertJsonPath('day.work_minutes', 180)
            ->assertJsonPath('day.regular_minutes', 0)
            ->assertJsonPath('day.overtime_minutes', 180);

        Carbon::setTestNow(Carbon::parse('2026-11-21 05:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-21 09:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_out'])
            ->assertOk()
            ->assertJsonPath('day.non_working_day', false)
            ->assertJsonPath('day.holiday_name', null)
            ->assertJsonPath('day.work_minutes', 240)
            ->assertJsonPath('day.regular_minutes', 240)
            ->assertJsonPath('day.overtime_minutes', 0);

        $sheets = $this->workbook($this->actingAs($owner, 'sanctum')
            ->get("/api/workspaces/{$workspace->slug}/attendance/export?month=2026-11"));
        $thursday = $this->attendanceLine($sheets['Attendance'], 'ada@northwind.test', '2026-11-19');
        $this->assertEqualsWithDelta(8.0, $thursday[6], 0.001);
        $this->assertEqualsWithDelta(0.0, $thursday[7], 0.001);
        $this->assertEqualsWithDelta(8.0, $thursday[8], 0.001);
        $this->assertEqualsWithDelta(1.0, $thursday[9], 0.001);
        $sunday = $this->attendanceLine($sheets['Attendance'], 'ada@northwind.test', '2026-11-22');
        $this->assertEqualsWithDelta(3.0, $sunday[6], 0.001);
        $this->assertEqualsWithDelta(0.0, $sunday[7], 0.001);
        $this->assertEqualsWithDelta(3.0, $sunday[8], 0.001);
        $this->assertSame(24, $sheets['Summary'][3][1]);
        $this->assertEqualsWithDelta(192.0, $sheets['Summary'][4][1], 0.001);

        Carbon::setTestNow();
    }

    public function test_hours_past_eight_are_overtime_after_breaks(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;

        Carbon::setTestNow(Carbon::parse('2026-11-05 09:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-05 12:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'break_in'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-05 12:30:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'break_out'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-05 18:15:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_out'])
            ->assertOk()
            ->assertJsonPath('day.work_minutes', 525)
            ->assertJsonPath('day.regular_minutes', 480)
            ->assertJsonPath('day.overtime_minutes', 45)
            ->assertJsonPath('day.break_minutes', 30);

        Carbon::setTestNow();

        $sheets = $this->workbook($this->actingAs($owner, 'sanctum')
            ->get("/api/workspaces/{$workspace->slug}/attendance/export?month=2026-11"));
        $this->assertSame('Overtime', $sheets['Attendance'][0][8]);
        $day = $this->attendanceLine($sheets['Attendance'], 'ada@northwind.test', '2026-11-05');
        $this->assertEqualsWithDelta(8.75, $day[6], 0.001);
        $this->assertEqualsWithDelta(8.0, $day[7], 0.001);
        $this->assertEqualsWithDelta(0.75, $day[8], 0.001);
        $this->assertEqualsWithDelta(0.5, $day[9], 0.001);
    }

    public function test_export_includes_an_open_shift_with_no_checkout(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;

        Carbon::setTestNow(Carbon::parse('2026-11-16 04:57:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])
            ->assertOk()
            ->assertJsonPath('day.status', 'open')
            ->assertJsonPath('day.check_out_at', null);

        $sheets = $this->workbook($this->actingAs($owner, 'sanctum')
            ->get("/api/workspaces/{$workspace->slug}/attendance/export?month=2026-11"));
        $open = $this->attendanceLine($sheets['Attendance'], 'ada@northwind.test', '2026-11-16');
        $this->assertSame('2026-11-16 04:57', $open[4]);
        $this->assertNull($open[5]);
        $this->assertSame('open', $open[10]);

        Carbon::setTestNow();
    }

    public function test_export_summary_compares_expected_hours_with_hours_worked(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;
        $teammate = User::factory()->create([
            'name' => 'Grace Hopper',
            'email' => 'grace@northwind.test',
        ]);
        app(WorkspaceProvisioner::class)->admit($workspace, $teammate, 'member');

        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/holidays", [
            'name' => 'Founders day',
            'observed_on' => '2026-11-05',
        ])->assertCreated();

        Carbon::setTestNow(Carbon::parse('2026-11-04 09:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-04 11:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_out'])->assertOk();
        Carbon::setTestNow();

        $sheets = $this->workbook($this->actingAs($owner, 'sanctum')
            ->get("/api/workspaces/{$workspace->slug}/attendance/export?month=2026-11"));

        $this->assertSame(['Summary', 'Attendance', 'Calendar', 'Timeline', 'Leave', 'Absences', 'Guide'], array_keys($sheets));
        $this->assertSame('Expected hours each', $sheets['Summary'][4][0]);
        $this->assertEqualsWithDelta(160.0, $sheets['Summary'][4][1], 0.001);
        $this->assertSame(20, $sheets['Summary'][3][1]);

        $ada = $this->summaryLine($sheets['Summary'], 'ada@northwind.test');
        $grace = $this->summaryLine($sheets['Summary'], 'grace@northwind.test');
        $this->assertEqualsWithDelta(160.0, $ada[2], 0.001);
        $this->assertEqualsWithDelta(2.0, $ada[3], 0.001);
        $this->assertEqualsWithDelta(-158.0, $ada[4], 0.001);
        $this->assertEqualsWithDelta(160.0, $grace[2], 0.001);
        $this->assertEqualsWithDelta(0.0, $grace[3], 0.001);

        $total = collect($sheets['Summary'])->first(fn (array $row) => ($row[0] ?? null) === 'Total');
        $this->assertEqualsWithDelta(320.0, $total[2], 0.001);
        $this->assertEqualsWithDelta(2.0, $total[3], 0.001);
    }

    public function test_break_allowance_sets_the_expected_work_day(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;

        $this->actingAs($owner, 'sanctum')->putJson("/api/workspaces/{$workspace->slug}/schedule", [
            'timezone' => 'Asia/Dubai',
            'work_start' => '09:00',
            'work_end' => '18:00',
            'break_allowance_minutes' => 60,
            'work_days' => [1, 2, 3, 4, 5],
        ])
            ->assertOk()
            ->assertJsonPath('schedule.break_allowance_minutes', 60)
            ->assertJsonPath('schedule.window_minutes', 540)
            ->assertJsonPath('schedule.standard_day_minutes', 480);

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}")
            ->assertOk()
            ->assertJsonPath('workspace.break_allowance_minutes', 60)
            ->assertJsonPath('workspace.standard_day_minutes', 480);
    }

    public function test_completed_days_are_recalculated_from_the_event_timeline(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;

        Carbon::setTestNow(Carbon::parse('2026-11-09 09:00:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_in'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-09 13:07:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'break_in'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-09 14:05:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'break_out'])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-09 18:05:00', 'UTC'));
        $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/attendance/punch", ['action' => 'check_out'])
            ->assertOk()
            ->assertJsonPath('day.work_minutes', 487)
            ->assertJsonPath('day.break_minutes', 58)
            ->assertJsonPath('day.regular_minutes', 480)
            ->assertJsonPath('day.overtime_minutes', 7);

        $day = AttendanceDay::query()->where('workspace_id', $workspace->id)->firstOrFail();
        $day->forceFill(['work_minutes' => 521, 'break_minutes' => 58])->saveQuietly();

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/workspaces/{$workspace->slug}/attendance?month=2026-11")
            ->assertOk()
            ->assertJsonPath('rows.0.work_minutes', 487)
            ->assertJsonPath('rows.0.break_minutes', 58)
            ->assertJsonPath('rows.0.overtime_minutes', 7);

        $this->assertSame(487, $day->fresh()->work_minutes);

        Carbon::setTestNow();
    }

    public function test_reactions_are_broadcast_to_the_conversation(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;
        $message = $this->party($owner)->send($this, $workspace->slug, 'general', 'Ship the homepage.')
            ->assertCreated()
            ->json('message');

        $bag = new \stdClass;
        $bag->events = [];
        $this->app->instance(AblyPublisher::class, new class($bag) extends AblyPublisher
        {
            public function __construct(private object $bag) {}

            public function publish(int $workspaceId, int $channelId, array $payload): void
            {
                $this->bag->events[] = $payload;
            }
        });

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/messages/{$message['id']}/reactions", [
                'emoji' => '👍',
            ])
            ->assertOk()
            ->assertJsonPath('event', 'message.reacted')
            ->assertJsonPath('actor_id', $owner->id)
            ->assertJsonPath('message.reactions.0.emoji', '👍')
            ->assertJsonPath('message.reactions.0.count', 1);

        $this->assertSame('message.reacted', $bag->events[0]['event'] ?? null);
        $this->assertSame($message['id'], $bag->events[0]['message']['id'] ?? null);
        $this->assertStringNotContainsString('Ship the homepage.', json_encode($bag->events[0]));
    }

    public function test_workspace_logo_can_be_uploaded_viewed_and_removed(): void
    {
        Storage::fake('local');
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;

        $file = UploadedFile::fake()->image('logo.png', 200, 200);

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/workspaces/{$workspace->slug}/logo", [
                'logo' => $file,
            ])
            ->assertOk();

        $this->assertNotNull($response->json('workspace.logo_url'));

        $this->actingAs($owner, 'sanctum')
            ->get("/api/workspaces/{$workspace->slug}/logo")
            ->assertOk();

        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/workspaces/{$workspace->slug}/logo")
            ->assertOk()
            ->assertJsonPath('workspace.logo_url', null);
    }

    public function test_a_second_device_can_receive_conversation_keys_from_an_existing_device(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;
        $first = $this->party($owner);
        $first->send($this, $workspace->slug, 'general', 'Keep this for the laptop.')
            ->assertCreated();

        $this->actingAs($owner, 'sanctum');
        $second = E2eParty::register($this);
        $bundle = $this->getJson("/api/workspaces/{$workspace->slug}/channels/general/keys")
            ->assertOk()
            ->json();
        $this->assertNull(collect($bundle['wraps'])->firstWhere('device_id', $second->deviceId()));

        $this->actingAs($owner, 'sanctum');
        $first->shareMissing($this, $workspace->slug, 'general');

        $this->actingAs($owner, 'sanctum');
        $message = collect($this->getJson("/api/workspaces/{$workspace->slug}/channels/general/messages")
            ->assertOk()
            ->json('messages'))
            ->first(fn (array $row) => $row['cipher'] === 'e2e' && $row['sealed']);
        $this->assertSame(
            'Keep this for the laptop.',
            $second->plain($this, $workspace->slug, 'general', $message)
        );
        $second->send($this, $workspace->slug, 'general', 'Sent from the new browser.')
            ->assertCreated();
    }

    public function test_a_new_device_can_restore_conversation_keys_from_the_password_vault(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;
        $first = $this->party($owner);
        $first->installVault($this, 'password');
        $first->send($this, $workspace->slug, 'general', 'Vault this for later.')
            ->assertCreated();
        $first->backupChannel($this, $workspace->slug, 'general');

        $this->actingAs($owner, 'sanctum');
        $second = E2eParty::register($this);
        $bundle = $this->getJson("/api/workspaces/{$workspace->slug}/channels/general/keys")
            ->assertOk()
            ->json();
        $this->assertNull(collect($bundle['wraps'])->firstWhere('device_id', $second->deviceId()));

        $second->unlockVault($this, 'password');
        $second->claimFromVault($this, $workspace->slug, 'general');
        $message = collect($this->getJson("/api/workspaces/{$workspace->slug}/channels/general/messages")
            ->assertOk()
            ->json('messages'))
            ->first(fn (array $row) => $row['cipher'] === 'e2e' && $row['sealed']);
        $this->assertSame(
            'Vault this for later.',
            $second->plain($this, $workspace->slug, 'general', $message)
        );
        $second->send($this, $workspace->slug, 'general', 'Recovered and sending.')
            ->assertCreated();
    }

    public function test_an_existing_encryption_vault_is_not_replaced(): void
    {
        $owner = $this->openOffice();
        $this->actingAs($owner, 'sanctum');
        $first = E2eSealer::wrapMaster(random_bytes(32), 'password');
        $this->putJson('/api/e2e/vault', $first)->assertOk()
            ->assertJsonPath('vault.salt', $first['salt'])
            ->assertJsonPath('vault.wrapped_master', $first['wrapped_master']);

        $second = E2eSealer::wrapMaster(random_bytes(32), 'password');
        $this->putJson('/api/e2e/vault', $second)->assertOk()
            ->assertJsonPath('vault.salt', $first['salt'])
            ->assertJsonPath('vault.wrapped_master', $first['wrapped_master']);
    }

    public function test_a_device_without_the_key_or_vault_cannot_overwrite_conversation_wraps(): void
    {
        $owner = $this->openOffice();
        $member = User::factory()->create(['email' => 'grace@northwind.test']);
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $member, 'member');

        $this->party($owner)->send($this, $workspace->slug, 'general', 'Owner started the key.')
            ->assertCreated();

        $this->actingAs($member, 'sanctum');
        $intruder = E2eParty::register($this);
        $bundle = $this->getJson("/api/workspaces/{$workspace->slug}/channels/general/keys")->assertOk()->json();
        $device = collect($bundle['devices'])->firstWhere('id', $intruder->deviceId());
        $fake = random_bytes(32);

        $this->putJson("/api/workspaces/{$workspace->slug}/channels/general/keys", [
            'wraps' => [[
                'device_id' => $intruder->deviceId(),
                'wrapped' => E2eSealer::wrap($fake, base64_decode($device['public_key']), $intruder->deviceId()),
            ]],
        ])->assertStatus(409);
    }

    public function test_one_request_says_what_a_device_needs_of_every_conversation_key(): void
    {
        $owner = $this->openOffice();
        $grace = User::factory()->create(['email' => 'grace@northwind.test']);
        $outsider = User::factory()->create(['email' => 'outsider@northwind.test']);
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $grace, 'member');
        app(WorkspaceProvisioner::class)->admit($workspace, $outsider, 'member');
        $dm = $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/dms", ['user_id' => $grace->id])->assertOk()->json('slug');
        $phone = $this->party($grace);
        $other = $this->party($outsider);
        $first = $this->party($owner);
        $first->send($this, $workspace->slug, 'general', 'For everyone.')->assertCreated();
        $first->send($this, $workspace->slug, $dm, 'For Grace alone.')->assertCreated();
        // A second browser of Grace's, which nobody has given a key yet.
        $this->actingAs($grace, 'sanctum');
        $laptop = E2eParty::register($this);
        $url = "/api/workspaces/{$workspace->slug}/keys";
        $ids = Channel::query()->where('workspace_id', $workspace->id)->pluck('id', 'slug');

        $answer = $this->getJson($url.'?device='.$phone->deviceId())->assertOk();
        $channels = collect($answer->json('channels'))->keyBy('id');
        // Timesheets is not hers to read.
        $this->assertEqualsCanonicalizing([$ids['general'], $ids[$dm]], $channels->keys()->all());
        $this->assertSame([$laptop->deviceId()], array_column($answer->json('devices'), 'id'));
        foreach (['general', $dm] as $slug) {
            $bundle = $this->getJson("/api/workspaces/{$workspace->slug}/channels/{$slug}/keys")->assertOk()->json();
            $wraps = collect($bundle['wraps'])->pluck('wrapped', 'device_id');
            $this->assertSame([
                'id' => $ids[$slug],
                'wrap' => $wraps[$phone->deviceId()],
                'started' => true,
                'missing' => [$laptop->deviceId()],
                'backed_up' => false,
            ], $channels[$ids[$slug]]);
            // Her own copy, and nobody else's.
            $this->assertStringNotContainsString($wraps[$first->deviceId()], $answer->getContent());
        }
        // The laptop has no copy, and learns that someone else has to give it one.
        $this->getJson($url.'?device='.$laptop->deviceId())->assertOk()
            ->assertJsonPath('channels.0.wrap', null)->assertJsonPath('channels.0.started', true);

        $phone->installVault($this, 'password');
        $phone->backupChannel($this, $workspace->slug, 'general');
        $backed = collect($this->getJson($url.'?device='.$phone->deviceId())->json('channels'))->pluck('backed_up', 'id');
        $this->assertSame([true, false], [$backed[$ids['general']], $backed[$ids[$dm]]]);

        // Someone else sees their own conversations, never the DM.
        $this->actingAs($outsider, 'sanctum');
        $this->assertSame([$ids['general']], array_column($this->getJson($url.'?device='.$other->deviceId())->assertOk()->json('channels'), 'id'));
        // A conversation without a key yet: whoever opens it first makes one for the devices in it.
        $this->actingAs($owner, 'sanctum');
        $timesheets = collect($this->getJson($url.'?device='.$first->deviceId())->assertOk()->json('channels'))->keyBy('id')[$ids['timesheets']];
        $this->assertSame([null, false, [$first->deviceId()]], [$timesheets['wrap'], $timesheets['started'], $timesheets['missing']]);

        // A device has to be one's own.
        $this->getJson($url.'?device='.$phone->deviceId())->assertUnprocessable()->assertJsonValidationErrors('device');
        $this->getJson($url)->assertUnprocessable();
        $this->actingAs(User::factory()->create(), 'sanctum')->getJson($url.'?device=1')->assertForbidden();
    }

    public function test_asking_for_every_key_costs_the_same_however_many_conversations_there_are(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;
        $device = $this->party($owner)->deviceId();
        $queries = function () use ($workspace, $device) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson("/api/workspaces/{$workspace->slug}/keys?device={$device}")->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $few = $queries();

        foreach (range(1, 8) as $number) {
            $this->postJson("/api/workspaces/{$workspace->slug}/channels", ['name' => "room {$number}", 'type' => $number % 2 ? 'public' : 'private'])->assertCreated();
        }

        $this->assertSame($few, $queries());
    }

    public function test_a_message_sent_again_with_the_same_client_id_is_saved_once(): void
    {
        $owner = $this->openOffice();
        $other = User::factory()->create();
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $other, 'member');

        $bag = new \stdClass;
        $bag->events = [];
        $this->app->instance(AblyPublisher::class, new class($bag) extends AblyPublisher
        {
            public function __construct(private object $bag) {}

            public function publish(int $workspaceId, int $channelId, array $payload): void
            {
                $this->bag->events[] = $payload;
            }
        });

        $first = $this->party($owner)->send($this, $workspace->slug, 'general', 'Queued on the train.', [
            'client_id' => 'outbox-0001-abcd',
        ])->assertCreated();
        $this->assertSame('outbox-0001-abcd', $first->json('message.client_id'));
        $this->assertNull($first->json('replayed'));

        // The reply was lost; the outbox seals again and resends under the same id.
        $again = $this->party($owner)->send($this, $workspace->slug, 'general', 'Queued on the train.', [
            'client_id' => 'outbox-0001-abcd',
        ])->assertOk();
        $this->assertSame($first->json('message.id'), $again->json('message.id'));
        $this->assertTrue($again->json('replayed'));
        $this->assertStringNotContainsString('Queued on the train.', $again->getContent());

        $this->assertSame(1, Message::query()->where('client_id', 'outbox-0001-abcd')->count());
        $this->assertCount(1, array_filter($bag->events, fn ($event) => $event['event'] === 'message.created'));
        $this->assertStringNotContainsString('Queued on the train.', Message::query()->findOrFail($first->json('message.id'))->ciphertext);

        // The id belongs to its sender: someone else may use the same string.
        $this->party($other);
        $this->party($owner)->shareMissing($this, $workspace->slug, 'general');
        $this->party($other)->send($this, $workspace->slug, 'general', 'Mine too.', [
            'client_id' => 'outbox-0001-abcd',
        ])->assertCreated();

        // A thread reply resent keeps the parent's count right.
        $parentId = $first->json('message.id');
        $this->party($owner)->send($this, $workspace->slug, 'general', 'Reply from the tunnel.', [
            'parent_id' => $parentId,
            'client_id' => 'outbox-0002-abcd',
        ])->assertCreated();
        $this->party($owner)->send($this, $workspace->slug, 'general', 'Reply from the tunnel.', [
            'parent_id' => $parentId,
            'client_id' => 'outbox-0002-abcd',
        ])->assertOk()->assertJsonPath('parent.reply_count', 1);
        $this->assertSame(1, Message::query()->findOrFail($parentId)->reply_count);

        // The same id cannot stand for a message in another conversation.
        $dm = $this->actingAs($owner, 'sanctum')->postJson("/api/workspaces/{$workspace->slug}/dms", [
            'user_id' => $other->id,
        ])->assertOk()->json('slug');
        $this->party($owner)->send($this, $workspace->slug, $dm, 'Wrong room.', [
            'client_id' => 'outbox-0001-abcd',
        ])->assertStatus(409);

        $this->party($owner)->send($this, $workspace->slug, 'general', 'Bad id.', [
            'client_id' => 'has spaces',
        ])->assertStatus(422)->assertJsonValidationErrors(['client_id']);
    }

    public function test_a_reaction_sent_with_on_can_be_sent_twice_without_flipping(): void
    {
        $owner = $this->openOffice();
        $workspace = $owner->currentWorkspace;
        $message = $this->party($owner)->send($this, $workspace->slug, 'general', 'React twice.')
            ->assertCreated()
            ->json('message');
        $url = "/api/workspaces/{$workspace->slug}/messages/{$message['id']}/reactions";

        foreach ([1, 2] as $attempt) {
            $this->actingAs($owner, 'sanctum')->postJson($url, ['emoji' => '🎉', 'on' => true])
                ->assertOk()
                ->assertJsonPath('message.reactions.0.count', 1)
                ->assertJsonPath('message.reactions.0.mine', true);
        }

        foreach ([1, 2] as $attempt) {
            $this->actingAs($owner, 'sanctum')->postJson($url, ['emoji' => '🎉', 'on' => false])
                ->assertOk()
                ->assertJsonCount(0, 'message.reactions');
        }

        // Without `on` it still toggles, as the web app expects.
        $this->actingAs($owner, 'sanctum')->postJson($url, ['emoji' => '🎉'])
            ->assertOk()->assertJsonPath('message.reactions.0.count', 1);
        $this->actingAs($owner, 'sanctum')->postJson($url, ['emoji' => '🎉'])
            ->assertOk()->assertJsonCount(0, 'message.reactions');
    }

    public function test_a_punch_made_offline_keeps_its_time_and_is_saved_once(): void
    {
        $owner = $this->openOffice();
        $worker = User::factory()->create();
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $worker, 'member');
        $url = "/api/workspaces/{$workspace->slug}/attendance/punch";

        // The phone was offline all day and syncs at 17:30. It sends how long ago each punch was pressed.
        Carbon::setTestNow(Carbon::parse('2026-11-04 17:30:00', 'UTC'));
        $sync = Carbon::parse('2026-11-04 17:30:00', 'UTC');
        $punch = fn (string $action, string $at, string $id) => $this->actingAs($worker, 'sanctum')->postJson($url, [
            'action' => $action,
            'age_seconds' => (int) Carbon::parse("2026-11-04 {$at}", 'UTC')->diffInSeconds($sync, true),
            'client_id' => $id,
        ]);

        $punch('check_in', '09:00:00', 'punch-in-0001')->assertOk()->assertJsonPath('day.status', 'open');
        // Sent again after a lost reply: the day is unchanged.
        $punch('check_in', '09:00:00', 'punch-in-0001')->assertOk()->assertJsonPath('day.status', 'open');
        $punch('break_in', '12:00:00', 'punch-br-0001')->assertOk()->assertJsonPath('day.status', 'on_break');
        $punch('break_out', '12:30:00', 'punch-bo-0001')->assertOk()->assertJsonPath('day.status', 'open');
        $punch('check_out', '17:00:00', 'punch-out-0001')->assertOk()->assertJsonPath('day.status', 'completed');
        $done = $punch('check_out', '17:00:00', 'punch-out-0001')->assertOk()->assertJsonPath('day.status', 'completed');

        $day = AttendanceDay::query()->where('user_id', $worker->id)->firstOrFail();
        $this->assertSame('2026-11-04 09:00:00', $day->check_in_at->utc()->toDateTimeString());
        $this->assertSame('2026-11-04 17:00:00', $day->check_out_at->utc()->toDateTimeString());
        $this->assertSame(450, (int) $day->work_minutes);
        $this->assertSame(30, (int) $day->break_minutes);
        $this->assertSame(['check_in', 'break_in', 'break_out', 'check_out'], $day->events()->orderBy('happened_at')->pluck('type')->all());
        $this->assertCount(4, $done->json('day.events'));

        // A resend that comes much later (the phone stayed offline) still finds the saved punch.
        Carbon::setTestNow(Carbon::parse('2026-11-05 08:00:00', 'UTC'));
        $this->actingAs($worker, 'sanctum')->postJson($url, [
            'action' => 'check_in',
            'age_seconds' => 23 * 3600,
            'client_id' => 'punch-in-0001',
        ])->assertOk()->assertJsonPath('day.id', $day->id);
        $this->assertSame(4, $day->events()->count());

        Carbon::setTestNow();
    }

    public function test_a_punch_made_offline_must_be_recent_in_order_and_not_at_a_checked_office(): void
    {
        $owner = $this->openOffice();
        $worker = User::factory()->create();
        $workspace = $owner->currentWorkspace;
        app(WorkspaceProvisioner::class)->admit($workspace, $worker, 'member');
        $url = "/api/workspaces/{$workspace->slug}/attendance/punch";
        Carbon::setTestNow(Carbon::parse('2026-11-04 18:00:00', 'UTC'));
        $punch = fn (array $body) => $this->actingAs($worker, 'sanctum')->postJson($url, $body);

        $punch(['action' => 'check_in', 'age_seconds' => -600])
            ->assertStatus(422)->assertJsonValidationErrors(['age_seconds']);
        // 12 hours and a minute.
        $punch(['action' => 'check_in', 'age_seconds' => 12 * 3600 + 60])
            ->assertStatus(422)->assertJsonValidationErrors(['age_seconds']);

        // Pressed at 10:00.
        $punch(['action' => 'check_in', 'age_seconds' => 8 * 3600])->assertOk();
        $this->assertSame('2026-11-04 10:00:00', AttendanceDay::query()->where('user_id', $worker->id)->firstOrFail()->check_in_at->utc()->toDateTimeString());
        // Pressed at 09:30: older than the check-in it would follow.
        $punch(['action' => 'break_in', 'age_seconds' => 8 * 3600 + 1800])
            ->assertStatus(422)->assertJsonValidationErrors(['age_seconds']);

        // A minute old is a live punch, stamped with server time.
        $punch(['action' => 'break_in', 'age_seconds' => 60])->assertOk();
        $this->assertSame('2026-11-04 18:00:00', AttendanceDay::query()->where('user_id', $worker->id)->firstOrFail()->events()->where('type', 'break_in')->first()->happened_at->utc()->toDateTimeString());

        // An office that checks presence takes every punch live, breaks included.
        $workspace->forceFill([
            'location_restricted' => true,
            'location_latitude' => 25.2048,
            'location_longitude' => 55.2708,
            'location_radius_m' => 200,
            'location_allowed_ips' => ['203.0.113.10'],
        ])->save();
        $atOffice = fn (array $body) => $this->actingAs($worker, 'sanctum')
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->postJson($url, ['latitude' => 25.2048, 'longitude' => 55.2708, ...$body]);

        $atOffice(['action' => 'break_out', 'age_seconds' => 600])
            ->assertStatus(422)->assertJsonValidationErrors(['network']);
        $atOffice(['action' => 'break_out', 'age_seconds' => 0])->assertOk();
        $atOffice(['action' => 'check_out', 'age_seconds' => 3600])
            ->assertStatus(422)->assertJsonValidationErrors(['network']);

        Carbon::setTestNow();
    }

    private function party(User $user): E2eParty
    {
        if (! isset($this->parties[$user->id])) {
            $this->actingAs($user, 'sanctum');
            $this->parties[$user->id] = E2eParty::register($this);
        }

        $this->actingAs($user, 'sanctum');

        return $this->parties[$user->id];
    }

    /**
     * @return array<string, list<list<mixed>>>
     */
    private function workbook(TestResponse $response): array
    {
        $response->assertOk();
        $this->assertStringContainsString('.xlsx', (string) $response->headers->get('content-disposition'));

        $path = tempnam(sys_get_temp_dir(), 'attendance');
        file_put_contents($path, $response->streamedContent());
        $spreadsheet = IOFactory::load($path);
        if (is_file($path)) {
            unlink($path);
        }

        $sheets = [];
        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            $sheets[$sheet->getTitle()] = $sheet->toArray(null, true, false, false);
        }
        $spreadsheet->disconnectWorksheets();

        return $sheets;
    }

    /**
     * @param  list<list<mixed>>  $rows
     * @return list<mixed>
     */
    private function attendanceLine(array $rows, string $email, string $date): array
    {
        foreach ($rows as $row) {
            if (($row[1] ?? null) === $email && ($row[2] ?? null) === $date) {
                return $row;
            }
        }

        $this->fail("Missing attendance row for {$email} on {$date}.");
    }

    /**
     * @param  list<list<mixed>>  $rows
     * @return list<mixed>
     */
    private function summaryLine(array $rows, string $email): array
    {
        foreach ($rows as $row) {
            if (($row[1] ?? null) === $email) {
                return $row;
            }
        }

        $this->fail("Missing summary row for {$email}.");
    }

    private function openOffice(): User
    {
        Mail::fake();

        $this->postJson('/api/register', [
            'name' => 'Ada Lovelace',
            'email' => 'ada@northwind.test',
            'password' => 'password',
            'password_confirmation' => 'password',
            'workspace_name' => 'Northwind Studio',
            'timezone' => 'UTC',
        ])->assertStatus(202)->assertJsonPath('pending', true);

        $code = null;
        Mail::assertSent(RegistrationCodeMail::class, function (RegistrationCodeMail $mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        $this->postJson('/api/register/verify', [
            'email' => 'ada@northwind.test',
            'code' => $code,
        ])->assertCreated();

        return User::query()->where('email', 'ada@northwind.test')->firstOrFail();
    }

    /**
     * @return array{public: string, auth: string}
     */
    private function browserPushKeys(): array
    {
        $key = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        $details = openssl_pkey_get_details($key);

        return [
            'public' => Base64Url::encode(
                "\x04"
                .str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)
                .str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT)
            ),
            'auth' => Base64Url::encode(random_bytes(16)),
        ];
    }
}

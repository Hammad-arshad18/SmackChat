<?php

namespace Tests\Feature;

use App\Mail\PasswordResetByWorkspaceMail;
use App\Models\Channel;
use App\Models\E2eDevice;
use App\Models\Notice;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AblyPublisher;
use App\Services\LeaveService;
use App\Services\Notices;
use App\Services\WorkspaceProvisioner;
use App\Support\Permissions;
use App\Support\PushPayloads;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\Support\E2eParty;
use Tests\TestCase;

/** Resetting someone's password and closing the workspace for them, without removing them. */
class MemberAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private User $hr;

    private User $worker;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->owner, $this->admin, $this->hr, $this->worker] = User::factory()->count(4)->create()->all();
        $provisioner = app(WorkspaceProvisioner::class);
        $this->workspace = $provisioner->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        $provisioner->admit($this->workspace, $this->admin, 'admin');
        $provisioner->admit($this->workspace, $this->hr, 'member');
        $provisioner->admit($this->workspace, $this->worker, 'member');
    }

    public function test_revoked_access_closes_the_workspace_and_deletes_nothing(): void
    {
        $party = E2eParty::register($this->actingAs($this->worker));
        $party->send($this, $this->workspace->slug, 'general', 'Still here.')->assertCreated();
        $channels = $this->worker->fresh()->belongsToMany(Channel::class, 'channel_user')->count();

        $this->revoke($this->worker)->assertOk()->assertJsonPath('access_revoked', true);

        $this->actingAs($this->worker->fresh());
        foreach (['', 'members', 'channels', 'channels/general/messages', 'attendance/today'] as $path) {
            $this->getJson($this->url($path))->assertForbidden();
        }
        $this->getJson('/api/realtime/token?workspace='.$this->workspace->slug)->assertForbidden();
        $this->getJson('/api/me')->assertOk()
            ->assertJsonPath('user.current_workspace', null)
            ->assertJsonPath('user.workspaces', [])
            ->assertJsonPath('user.revoked_workspaces', ['Northwind Studio']);
        $this->assertSame([], app(AblyPublisher::class)->capability($this->worker->fresh()));

        $this->assertDatabaseHas('workspace_members', ['workspace_id' => $this->workspace->id, 'user_id' => $this->worker->id, 'role' => 'member']);
        $this->assertDatabaseHas('messages', ['user_id' => $this->worker->id, 'deleted_at' => null]);
        $this->assertSame($channels, $this->worker->fresh()->belongsToMany(Channel::class, 'channel_user')->count());

        $this->actingAs($this->owner)->putJson($this->url("members/{$this->worker->id}/access"))->assertOk();
        $this->actingAs($this->worker->fresh())->getJson($this->url('channels/general/messages'))->assertOk();
        $this->assertDatabaseHas('audit_events', ['action' => 'member.access_revoked']);
        $this->assertDatabaseHas('audit_events', ['action' => 'member.access_restored']);
    }

    public function test_another_workspace_stays_open(): void
    {
        $other = app(WorkspaceProvisioner::class)->create($this->worker, 'Their Own', 'UTC');
        $this->revoke($this->worker)->assertOk();

        $this->actingAs($this->worker->fresh())->getJson("/api/workspaces/{$other->slug}")->assertOk();
        $this->getJson('/api/workspaces')->assertJsonCount(1, 'workspaces')->assertJsonPath('workspaces.0.slug', $other->slug);
    }

    public function test_someone_without_access_gets_no_push_no_new_keys_and_no_call(): void
    {
        $general = $this->workspace->channels()->where('slug', 'general')->firstOrFail();
        $party = E2eParty::register($this->actingAs($this->owner));
        E2eParty::register($this->actingAs($this->worker));
        $party->send($this->actingAs($this->owner), $this->workspace->slug, 'general', 'Hello.')->assertCreated();
        $dm = $this->postJson($this->url('dms'), ['user_id' => $this->worker->id])->assertSuccessful()->json('slug');
        $device = E2eDevice::query()->where('user_id', $this->worker->id)->value('id');
        $own = E2eDevice::query()->where('user_id', $this->owner->id)->value('id');
        $this->assertContains($device, array_column($this->getJson($this->url('channels/general/keys'))->json('devices'), 'id'));

        $this->revoke($this->worker)->assertOk();

        $this->assertNotContains($this->worker->id, PushPayloads::channelAudience($general)->all());
        $this->assertNotContains($device, array_column($this->getJson($this->url('channels/general/keys'))->assertOk()->json('devices'), 'id'));
        $this->assertNotContains($device, array_column($this->getJson($this->url("keys?device={$own}"))->assertOk()->json('devices'), 'id'));
        $this->postJson($this->url('calls'), ['channel' => $dm])->assertUnprocessable();
    }

    public function test_a_key_only_they_hold_still_counts_as_started(): void
    {
        $theirs = E2eParty::register($this->actingAs($this->worker));
        $theirs->send($this, $this->workspace->slug, 'general', 'First.')->assertCreated();
        E2eParty::register($this->actingAs($this->owner));
        $own = E2eDevice::query()->where('user_id', $this->owner->id)->value('id');
        $general = $this->workspace->channels()->where('slug', 'general')->value('id');

        $this->revoke($this->worker)->assertOk();

        $entry = collect($this->getJson($this->url("keys?device={$own}"))->json('channels'))->firstWhere('id', $general);
        $this->assertTrue($entry['started']);
        $this->assertNotEmpty($this->getJson($this->url('channels/general/keys'))->json('wraps'));
    }

    public function test_nothing_waits_on_an_approver_without_access(): void
    {
        WorkspaceMember::query()->where('user_id', $this->worker->id)->update(['leave_approver_id' => $this->hr->id]);
        $this->assertSame($this->hr->id, app(LeaveService::class)->approverId($this->workspace, $this->worker->id));

        $this->revoke($this->hr)->assertOk();
        $this->assertSame($this->owner->id, app(LeaveService::class)->approverId($this->workspace, $this->worker->id));

        $this->revoke($this->admin)->assertOk();
        $this->assertSame([$this->owner->id], app(Notices::class)->holders($this->workspace, Permissions::ASSETS_MANAGE));
        $this->assertSame(0, Notice::query()->count());
    }

    public function test_only_people_who_may_remove_someone_can_do_either(): void
    {
        $tries = fn (User $by, User $target) => [
            $this->actingAs($by)->deleteJson($this->url("members/{$target->id}/access"))->status(),
            $this->actingAs($by)->putJson($this->url("members/{$target->id}/access"))->status(),
            $this->actingAs($by)->postJson($this->url("members/{$target->id}/password-reset"))->status(),
        ];
        Mail::fake();

        $this->assertSame([403, 403, 403], $tries($this->hr, $this->worker));
        $this->assertSame([422, 422, 422], $tries($this->admin, $this->owner));
        $this->assertSame([422, 422, 422], $tries($this->owner, $this->owner));

        $second = User::factory()->create();
        app(WorkspaceProvisioner::class)->admit($this->workspace, $second, 'admin');
        $this->assertSame([403, 403, 403], $tries($this->admin, $second));

        $this->give($this->hr, [Permissions::PEOPLE_REMOVE]);
        $this->give($this->worker, [Permissions::ATTENDANCE_VIEW]);
        $this->assertSame([403, 403, 403], $tries($this->hr, $this->worker));
        Mail::assertNothingSent();
        $this->give($this->worker, null);
        $this->assertSame([200, 200, 200], $tries($this->hr, $this->worker));

        $stranger = User::factory()->create();
        $this->assertSame([404, 404, 404], $tries($this->owner, $stranger));
    }

    public function test_only_people_who_can_change_it_see_who_has_no_access(): void
    {
        $this->revoke($this->worker)->assertOk();

        $row = fn (User $by) => collect($this->actingAs($by)->getJson($this->url('members'))->assertOk()->json('members'))->firstWhere('id', $this->worker->id);
        $this->assertTrue($row($this->owner)['access_revoked']);
        $this->assertFalse($row($this->owner)['online']);
        $this->assertArrayNotHasKey('access_revoked', $row($this->hr));
    }

    public function test_a_password_reset_signs_them_out_and_only_emails_them_the_link(): void
    {
        Mail::fake();
        $this->worker->createToken('mobile:Phone');

        $answer = $this->actingAs($this->owner)->postJson($this->url("members/{$this->worker->id}/password-reset"))
            ->assertOk()->assertJsonPath('signed_out', true);

        $url = null;
        Mail::assertSent(PasswordResetByWorkspaceMail::class, function (PasswordResetByWorkspaceMail $mail) use (&$url) {
            $url = $mail->url;

            return $mail->hasTo($this->worker->email) && $mail->signedOut;
        });
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertStringNotContainsString($query['token'], $answer->getContent());
        $this->assertFalse(Hash::check('password', $this->worker->fresh()->password));
        $this->assertSame(0, $this->worker->tokens()->count());
        $this->assertDatabaseHas('audit_events', ['action' => 'member.password_reset']);

        // Too soon for another one.
        $this->postJson($this->url("members/{$this->worker->id}/password-reset"))->assertStatus(429);

        $this->postJson('/api/reset-password', [
            'token' => $query['token'], 'email' => $query['email'], 'password' => 'a-brand-new-password', 'password_confirmation' => 'a-brand-new-password',
        ])->assertOk();
        $this->assertTrue(Hash::check('a-brand-new-password', $this->worker->fresh()->password));
    }

    public function test_someone_in_another_workspace_too_only_gets_the_link(): void
    {
        Mail::fake();
        app(WorkspaceProvisioner::class)->create($this->worker, 'Their Own', 'UTC');
        $this->worker->createToken('mobile:Phone');

        $this->actingAs($this->owner)->postJson($this->url("members/{$this->worker->id}/password-reset"))->assertOk()->assertJsonPath('signed_out', false);

        Mail::assertSent(PasswordResetByWorkspaceMail::class, fn (PasswordResetByWorkspaceMail $mail) => ! $mail->signedOut);
        $this->assertTrue(Hash::check('password', $this->worker->fresh()->password));
        $this->assertSame(1, $this->worker->tokens()->count());
    }

    public function test_nothing_changes_when_the_email_cannot_be_sent(): void
    {
        Mail::shouldReceive('to')->twice()->andThrow(new \RuntimeException('down'));

        foreach ([1, 2] as $try) {
            $this->actingAs($this->owner)->postJson($this->url("members/{$this->worker->id}/password-reset"))->assertStatus(503);
        }
        $this->assertTrue(Hash::check('password', $this->worker->fresh()->password));
    }

    public function test_someone_without_access_can_still_be_removed(): void
    {
        $this->revoke($this->worker)->assertOk();
        $this->actingAs($this->owner)->deleteJson($this->url("members/{$this->worker->id}"))->assertOk();
        $this->assertDatabaseMissing('workspace_members', ['workspace_id' => $this->workspace->id, 'user_id' => $this->worker->id]);
    }

    private function revoke(User $person)
    {
        return $this->actingAs($this->owner)->deleteJson($this->url("members/{$person->id}/access"));
    }

    private function give(User $to, ?array $permissions): void
    {
        WorkspaceMember::query()->where('workspace_id', $this->workspace->id)->where('user_id', $to->id)->firstOrFail()->update(['permissions' => $permissions]);
    }

    private function url(string $path = ''): string
    {
        return rtrim("/api/workspaces/{$this->workspace->slug}/{$path}", '/');
    }
}

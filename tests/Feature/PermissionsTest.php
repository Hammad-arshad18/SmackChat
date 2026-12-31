<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\WorkspaceProvisioner;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\E2eParty;
use Tests\TestCase;

/** Extra access the owner gives one member, such as HR reading attendance. */
class PermissionsTest extends TestCase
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

    public function test_the_month_lists_days_without_places_and_one_day_has_the_rest(): void
    {
        foreach ([$this->owner, $this->worker] as $person) {
            $this->actingAs($person)->postJson($this->url('attendance/punch'), ['action' => 'check_in'])->assertOk();
        }
        $month = fn (User $by, string $extra = '') => $this->actingAs($by)->getJson($this->url('attendance?month='.now()->format('Y-m').$extra))->assertOk();

        $rows = $month($this->owner)->assertJsonCount(2, 'rows')->json('rows');
        foreach (['check_in_ip', 'check_in_latitude', 'check_out_longitude', 'events'] as $field) {
            $this->assertArrayNotHasKey($field, $rows[0]);
        }
        $month($this->owner, '&mine=1')->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.user_id', $this->owner->id);
        // Asking for more than your own gives no more.
        $month($this->worker, '&mine=0')->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.user_id', $this->worker->id);

        $day = $this->url('attendance/days/'.collect($rows)->firstWhere('user_id', $this->worker->id)['id']);
        $this->actingAs($this->owner)->getJson($day)->assertOk()->assertJsonPath('day.events.0.type', 'check_in');
        $this->actingAs($this->worker)->getJson($day)->assertOk();
        $this->actingAs($this->hr)->getJson($day)->assertForbidden();
    }

    public function test_only_the_owner_gives_access_and_only_to_a_member(): void
    {
        $url = $this->url("members/{$this->hr->id}/permissions");
        $body = ['permissions' => [Permissions::ATTENDANCE_VIEW]];

        foreach ([$this->admin, $this->hr, $this->worker] as $person) {
            $this->actingAs($person)->putJson($url, $body)->assertForbidden();
        }
        $this->assertSame([], $this->member($this->hr)->grantedPermissions());

        $this->actingAs($this->owner)->putJson($url, $body)->assertOk()->assertJsonPath('member.permissions', [Permissions::ATTENDANCE_VIEW]);
        $this->actingAs($this->owner)->putJson($url, ['permissions' => ['billing.manage']])->assertUnprocessable();
        $this->actingAs($this->owner)->putJson($url, [])->assertUnprocessable();
        $this->actingAs($this->owner)->putJson($this->url("members/{$this->admin->id}/permissions"), $body)->assertUnprocessable();
        $this->actingAs($this->owner)->putJson($this->url("members/{$this->owner->id}/permissions"), $body)->assertUnprocessable();

        $stranger = User::factory()->create();
        $this->actingAs($this->owner)->putJson($this->url("members/{$stranger->id}/permissions"), $body)->assertNotFound();

        $this->assertDatabaseHas('audit_events', ['action' => 'member.permissions_changed', 'actor_id' => $this->owner->id, 'subject_id' => $this->hr->id]);
    }

    public function test_an_admin_gets_payroll_only_from_the_owner_and_loses_it_with_the_role(): void
    {
        $theirs = fn () => $this->actingAs($this->admin)->getJson($this->url())->json('workspace.permissions');
        $this->assertSame([], array_intersect(Permissions::OWNER_GIVES, $theirs()));

        $this->give([Permissions::PAYROLL_MANAGE], $this->admin);
        $this->assertSame([Permissions::PAYROLL_VIEW, Permissions::PAYROLL_MANAGE], array_values(array_intersect(Permissions::OWNER_GIVES, $theirs())));
        // Everything of the role is still there.
        $this->assertSame([], array_diff(array_diff(Permissions::ALL, Permissions::OWNER_GIVES), $theirs()));
        // An admin cannot give it on, to themself or anyone.
        $this->actingAs($this->admin)->putJson($this->url("members/{$this->admin->id}/permissions"), ['permissions' => Permissions::OWNER_GIVES])->assertForbidden();

        foreach (['member', 'admin'] as $role) {
            $this->actingAs($this->owner)->patchJson($this->url("members/{$this->admin->id}"), ['role' => $role])->assertOk();
            $this->assertSame([], array_intersect(Permissions::OWNER_GIVES, $theirs()));
        }
    }

    public function test_access_to_one_workspace_opens_nothing_in_another(): void
    {
        $other = app(WorkspaceProvisioner::class)->create(User::factory()->create(), 'Southwind', 'Asia/Dubai');
        app(WorkspaceProvisioner::class)->admit($other, $this->hr, 'member');
        $this->give(Permissions::ALL);

        $this->actingAs($this->hr)->getJson("/api/workspaces/{$other->slug}/attendance/export")->assertForbidden();
        $this->actingAs($this->hr)->getJson("/api/workspaces/{$other->slug}")->assertJsonPath('workspace.permissions', []);
    }

    public function test_the_owner_adds_someone_from_another_workspace_of_theirs_without_an_invite(): void
    {
        $provisioner = app(WorkspaceProvisioner::class);
        $second = $provisioner->create($this->owner, 'Northwind Abu Dhabi', 'Asia/Dubai');
        $this->give([Permissions::ATTENDANCE_EXPORT]);
        $url = "/api/workspaces/{$second->slug}/members";
        $there = fn (User $user) => WorkspaceMember::query()->where('workspace_id', $second->id)->where('user_id', $user->id)->first();

        // The list offers the people of the first workspace, with what they have there.
        $people = $this->actingAs($this->owner)->getJson("{$url}/elsewhere")->assertOk()->assertJsonCount(3, 'people')->json('people');
        $hr = collect($people)->firstWhere('id', $this->hr->id);
        $this->assertSame('Northwind Studio', $hr['in'][0]['workspace']);
        $this->assertSame([Permissions::ATTENDANCE_VIEW, Permissions::ATTENDANCE_EXPORT], $hr['in'][0]['permissions']);

        // An invite that was waiting for them must not change the role later.
        $second->invitations()->create(['email' => $this->hr->email, 'role' => 'admin', 'token' => str_repeat('a', 48), 'invited_by' => $this->owner->id, 'expires_at' => now()->addDay()]);

        $this->actingAs($this->owner)->postJson($url, ['user_id' => $this->hr->id, 'role' => 'member', 'permissions' => [Permissions::ATTENDANCE_EXPORT]])
            ->assertCreated()
            ->assertJsonPath('member.permissions', [Permissions::ATTENDANCE_VIEW, Permissions::ATTENDANCE_EXPORT]);

        $this->assertSame('member', $there($this->hr)->role);
        $this->assertSame([Permissions::ATTENDANCE_VIEW, Permissions::ATTENDANCE_EXPORT], $there($this->hr)->grantedPermissions());
        $this->assertSame(0, $second->invitations()->count());
        $this->assertTrue($second->channels()->where('slug', 'general')->first()->members()->where('user_id', $this->hr->id)->exists());
        $this->assertDatabaseHas('audit_events', ['action' => 'member.added', 'workspace_id' => $second->id, 'subject_id' => $this->hr->id]);
        // The same account opens both, and stays where it was.
        $this->actingAs($this->hr)->getJson('/api/workspaces')->assertJsonCount(2, 'workspaces');
        $this->assertSame($this->workspace->id, $this->hr->fresh()->current_workspace_id);
        $this->actingAs($this->hr)->getJson("/api/workspaces/{$second->slug}")->assertOk();

        // The two are separate afterwards.
        $this->give([]);
        $this->assertSame([Permissions::ATTENDANCE_VIEW, Permissions::ATTENDANCE_EXPORT], $there($this->hr)->grantedPermissions());

        // Twice is refused, and nobody already here is offered again.
        $this->actingAs($this->owner)->postJson($url, ['user_id' => $this->hr->id, 'role' => 'admin'])->assertUnprocessable();
        $this->assertSame('member', $there($this->hr)->role);
        $this->actingAs($this->owner)->getJson("{$url}/elsewhere")->assertJsonCount(2, 'people');

        // An admin keeps no list of extra access.
        $this->actingAs($this->owner)->postJson($url, ['user_id' => $this->worker->id, 'role' => 'admin', 'permissions' => [Permissions::LEAVE_MANAGE]])->assertCreated();
        $this->assertSame('admin', $there($this->worker)->role);
        $this->assertNull($there($this->worker)->permissions);
    }

    public function test_only_the_owner_of_both_workspaces_adds_someone_across_them(): void
    {
        $provisioner = app(WorkspaceProvisioner::class);
        $second = $provisioner->create($this->owner, 'Northwind Abu Dhabi', 'Asia/Dubai');
        $provisioner->admit($second, $this->admin, 'admin');
        $url = "/api/workspaces/{$second->slug}/members";
        $body = ['user_id' => $this->worker->id, 'role' => 'member'];

        // An admin of both is not the owner.
        $this->actingAs($this->admin)->getJson("{$url}/elsewhere")->assertForbidden();
        $this->actingAs($this->admin)->postJson($url, $body)->assertForbidden();

        // Someone the owner has nowhere is not on the list and cannot be added: that takes an invite.
        $stranger = User::factory()->create();
        $elsewhere = $provisioner->create(User::factory()->create(), 'Southwind', 'Asia/Dubai');
        $provisioner->admit($elsewhere, $stranger, 'member');
        $provisioner->admit($elsewhere, $this->owner, 'admin');
        $this->actingAs($this->owner)->postJson($url, ['user_id' => $stranger->id, 'role' => 'member'])->assertNotFound();
        $this->assertNotContains($stranger->id, $this->actingAs($this->owner)->getJson("{$url}/elsewhere")->json('people.*.id'));

        // Nobody becomes an owner this way.
        $this->actingAs($this->owner)->postJson($url, ['user_id' => $this->worker->id, 'role' => 'owner'])->assertUnprocessable();
        $this->assertSame(2, $second->members()->count());
    }

    public function test_seeing_attendance_does_not_allow_exporting_or_correcting_it(): void
    {
        // Noon in Dubai: just after midnight there, eight hours ago is another day and the correction is refused.
        $this->travelTo(now()->setTime(8, 0));
        $day = $this->actingAs($this->worker)->postJson($this->url('attendance/punch'), ['action' => 'check_in'])->assertOk()->json('day');
        $times = ['check_in_at' => now()->subHours(8)->toIso8601String(), 'check_out_at' => now()->toIso8601String()];

        $this->actingAs($this->hr)->getJson($this->url('attendance'))->assertOk()->assertJsonCount(0, 'rows');
        $this->actingAs($this->hr)->getJson($this->url('attendance/floor'))->assertOk()->assertJsonCount(0, 'rows');

        $this->give([Permissions::ATTENDANCE_VIEW]);
        $this->actingAs($this->hr)->getJson($this->url('attendance'))->assertOk()->assertJsonPath('rows.0.user_id', $this->worker->id);
        $this->actingAs($this->hr)->getJson($this->url('attendance/floor'))->assertOk()->assertJsonPath('rows.0.user_id', $this->worker->id);
        $this->actingAs($this->hr)->getJson($this->url('attendance/export'))->assertForbidden();
        $this->actingAs($this->hr)->getJson($this->url('attendance/export/machine'))->assertForbidden();
        $this->actingAs($this->hr)->getJson($this->url('attendance/export/time-card'))->assertForbidden();
        $this->actingAs($this->hr)->putJson($this->url("attendance/days/{$day['id']}"), $times)->assertForbidden();
        $this->actingAs($this->hr)->postJson($this->url("attendance/days/{$day['id']}/review"), ['use' => 'app'])->assertForbidden();

        // Correcting brings seeing with it.
        $this->give([Permissions::ATTENDANCE_CORRECT, Permissions::ATTENDANCE_EXPORT]);
        $this->assertTrue($this->member($this->hr)->allows(Permissions::ATTENDANCE_VIEW));
        $this->actingAs($this->hr)->getJson($this->url('attendance/export'))->assertOk();
        $this->actingAs($this->hr)->putJson($this->url("attendance/days/{$day['id']}"), $times)->assertOk()->assertJsonPath('day.corrected', true);
    }

    public function test_each_permission_opens_only_its_own_doors(): void
    {
        $timesheets = $this->workspace->channels()->where('type', Channel::ATTENDANCE)->firstOrFail();
        $schedule = ['timezone' => 'Asia/Dubai', 'work_start' => '08:00', 'work_end' => '16:00', 'work_days' => [1, 2, 3]];
        $document = ['file' => UploadedFile::fake()->create('contract.pdf', 5), 'name' => 'Contract', 'category' => 'contract'];
        Storage::fake('local');
        $doors = [
            Permissions::ATTENDANCE_EXPORT => fn () => $this->getJson($this->url('attendance/export')),
            Permissions::ATTENDANCE_SETUP => fn () => $this->getJson($this->url('attendance/employees')),
            Permissions::TIMESHEETS_MANAGE => fn () => $this->putJson($this->url("channels/{$timesheets->slug}/members"), ['member_ids' => [$this->hr->id]]),
            Permissions::SCHEDULE_MANAGE => fn () => $this->putJson($this->url('schedule'), $schedule),
            Permissions::PEOPLE_INVITE => fn () => $this->postJson($this->url('invitations'), ['email' => 'new@northwind.test', 'role' => 'member']),
            Permissions::EMPLOYEES_EDIT => fn () => $this->putJson($this->url("employees/{$this->worker->id}"), ['department' => 'Sales']),
            Permissions::EMPLOYEES_DOCUMENTS => fn () => $this->postJson($this->url("employees/{$this->worker->id}/documents"), $document),
            Permissions::WORKSPACE_MANAGE => fn () => $this->patchJson($this->url(), ['name' => 'Northwind', 'timezone' => 'Asia/Dubai']),
        ];

        foreach (array_keys($doors) as $given) {
            Cache::flush(); // The rate limits are not what this is about.
            $this->give([$given]);
            $this->actingAs($this->hr);

            foreach ($doors as $needed => $open) {
                $status = $open()->baseResponse->getStatusCode();
                $given === $needed
                    ? $this->assertContains($status, [200, 201], "{$given} should open its own door")
                    : $this->assertSame(403, $status, "{$given} should not open {$needed}");
            }
        }
    }

    /** Both say it in their own words, and one that is missing there can never be given. */
    public function test_the_app_offers_exactly_the_permissions_there_are(): void
    {
        preg_match_all("/\\{ key: '([a-z]+\\.[a-z]+)'/", (string) file_get_contents(resource_path('js/lib/permissions.js')), $offered);
        $this->assertEqualsCanonicalizing(Permissions::ALL, $offered[1]);
    }

    public function test_what_belongs_to_the_owner_stays_there(): void
    {
        $this->give(Permissions::ALL);
        $office = $this->workspace->offices()->firstOrFail();
        $this->actingAs($this->hr);

        $this->postJson($this->url('billing/archive'))->assertForbidden();
        $this->postJson($this->url("offices/{$office->id}/token"))->assertForbidden();
        $this->patchJson($this->url("offices/{$office->id}"), ['attendance_type' => 'machine'])->assertForbidden();
        $this->deleteJson($this->url('realtime'))->assertForbidden();
        $this->patchJson($this->url("members/{$this->hr->id}"), ['role' => 'admin'])->assertForbidden();
        $this->getJson($this->url('audit'))->assertForbidden();
        $this->putJson($this->url('schedule'), [
            'timezone' => 'Asia/Dubai', 'work_start' => '09:00', 'work_end' => '17:00', 'work_days' => [1], 'location_guards_login' => true,
        ])->assertForbidden();
    }

    public function test_someone_who_may_invite_cannot_reach_an_admin_invite(): void
    {
        $invite = fn (User $as, string $email, string $role) => $this->actingAs($as)->postJson($this->url('invitations'), ['email' => $email, 'role' => $role]);
        $adminInvite = $invite($this->owner, 'boss@northwind.test', 'admin')->assertCreated()->json('invitation');
        $this->give([Permissions::PEOPLE_INVITE]);

        $invite($this->hr, 'friend@northwind.test', 'admin')->assertForbidden();
        $own = $invite($this->hr, 'new@northwind.test', 'member')->assertCreated()->json('invitation');

        $list = $this->actingAs($this->hr)->getJson($this->url('members'))->assertOk()->assertJsonCount(1, 'invitations');
        $this->assertStringNotContainsString(basename($adminInvite['url']), $list->getContent());
        $this->actingAs($this->owner)->getJson($this->url('members'))->assertJsonCount(2, 'invitations');

        $this->actingAs($this->hr)->deleteJson($this->url("invitations/{$adminInvite['id']}"))->assertForbidden();
        $this->actingAs($this->hr)->deleteJson($this->url("invitations/{$own['id']}"))->assertOk();
    }

    public function test_someone_who_may_remove_people_cannot_remove_anyone_above_a_plain_member(): void
    {
        $remove = fn (User $target) => $this->actingAs($this->hr)->deleteJson($this->url("members/{$target->id}"));
        $remove($this->worker)->assertForbidden();

        $this->give([Permissions::PEOPLE_REMOVE]);
        $this->give([Permissions::ATTENDANCE_VIEW], $this->worker);
        $remove($this->owner)->assertUnprocessable();
        $remove($this->admin)->assertForbidden();
        $remove($this->worker)->assertForbidden();

        $this->give([], $this->worker);
        $remove($this->worker)->assertOk();
        $this->assertDatabaseMissing('workspace_members', ['workspace_id' => $this->workspace->id, 'user_id' => $this->worker->id]);
    }

    public function test_a_moderator_can_delete_a_message_but_still_not_enter_a_private_channel(): void
    {
        $party = E2eParty::register($this->actingAs($this->worker));
        $id = $party->send($this, $this->workspace->slug, 'general', 'Please remove me.')->assertCreated()->json('message.id');
        $private = $this->actingAs($this->owner)->postJson($this->url('channels'), ['name' => 'Board', 'private' => true])->assertCreated()->json('slug');

        $this->actingAs($this->hr)->deleteJson($this->url("messages/{$id}"))->assertForbidden();
        $this->give([Permissions::CHAT_MODERATE]);
        $this->actingAs($this->hr)->deleteJson($this->url("messages/{$id}"))->assertOk()->assertJsonPath('message.deleted', true);
        $this->actingAs($this->hr)->getJson($this->url("channels/{$private}/messages"))->assertForbidden();
        $this->actingAs($this->hr)->putJson($this->url("channels/{$private}/members"), ['member_ids' => [$this->hr->id]])->assertForbidden();
    }

    public function test_people_learn_their_own_access_and_only_managers_see_everyone_elses(): void
    {
        $this->give([Permissions::ATTENDANCE_VIEW]);

        $this->actingAs($this->hr)->getJson($this->url())->assertJsonPath('workspace.permissions', [Permissions::ATTENDANCE_VIEW]);
        $seen = $this->actingAs($this->hr)->getJson($this->url('members'))->assertJsonPath('viewer.permissions', [Permissions::ATTENDANCE_VIEW])->json('members');
        $this->assertArrayNotHasKey('permissions', $seen[0]);

        foreach ([$this->owner, $this->admin] as $manager) {
            $has = $manager->is($this->owner) ? Permissions::ALL : array_values(array_diff(Permissions::ALL, Permissions::OWNER_GIVES));
            $this->actingAs($manager)->getJson($this->url())->assertJsonPath('workspace.permissions', $has);
            $members = collect($this->actingAs($manager)->getJson($this->url('members'))->json('members'))->keyBy('id');
            $this->assertSame([Permissions::ATTENDANCE_VIEW], $members[$this->hr->id]['permissions']);
            $this->assertSame([], $members[$this->worker->id]['permissions']);
        }
    }

    public function test_access_ends_when_it_is_taken_away_or_the_role_changes(): void
    {
        $export = fn () => $this->actingAs($this->hr)->getJson($this->url('attendance/export'));
        $role = fn (string $role) => $this->actingAs($this->owner)->patchJson($this->url("members/{$this->hr->id}"), ['role' => $role])->assertOk();

        $this->give([Permissions::ATTENDANCE_EXPORT]);
        $export()->assertOk();
        $this->give([]);
        $export()->assertForbidden();

        // An old set does not come back after a spell as an admin.
        $this->give([Permissions::ATTENDANCE_EXPORT]);
        $role('member');
        $export()->assertOk();
        $role('admin');
        $role('member');
        $export()->assertForbidden();
    }

    /** @param  array<int, string>  $permissions */
    private function give(array $permissions, ?User $to = null): void
    {
        $to ??= $this->hr;
        $this->actingAs($this->owner)->putJson($this->url("members/{$to->id}/permissions"), ['permissions' => $permissions])->assertOk();
    }

    private function member(User $user): WorkspaceMember
    {
        return WorkspaceMember::query()->where('workspace_id', $this->workspace->id)->where('user_id', $user->id)->firstOrFail();
    }

    private function url(string $path = ''): string
    {
        return rtrim("/api/workspaces/{$this->workspace->slug}/{$path}", '/');
    }
}

<?php

namespace Tests\Feature;

use App\Models\Invitation;
use App\Models\Office;
use App\Models\User;
use App\Models\Workspace;
use App\Services\WorkspaceProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OfficePresenceTest extends TestCase
{
    use RefreshDatabase;

    private const OFFICE_IP = '203.0.113.10';

    private const HOME_IP = '198.51.100.20';

    private const OFFICE = ['latitude' => 25.2048, 'longitude' => 55.2708, 'accuracy' => 20];

    private const HOME = ['latitude' => 24.4539, 'longitude' => 54.3773, 'accuracy' => 20];

    private User $owner;

    private User $worker;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->worker = User::factory()->create();
        $this->workspace = app(WorkspaceProvisioner::class)->create($this->owner, 'Northwind Studio', 'UTC');
        app(WorkspaceProvisioner::class)->admit($this->workspace, $this->worker, 'member');
    }

    /** @return array<string, array{0: string, 1: bool, 2: bool}> */
    public static function rules(): array
    {
        // mode, at the place only, on the network only
        return [
            'location' => ['location', true, false],
            'network' => ['network', false, true],
            'either' => ['either', true, true],
            'both' => ['both', false, false],
        ];
    }

    #[DataProvider('rules')]
    public function test_every_punch_follows_the_rule_the_owner_chose(string $mode, bool $placeOnly, bool $networkOnly): void
    {
        $this->guard(['location_mode' => $mode]);

        foreach (['check_in', 'break_in', 'break_out', 'check_out'] as $action) {
            $this->punch($action, self::HOME_IP, self::HOME)->assertStatus(422);
            $this->punch($action, self::HOME_IP)->assertStatus(422);

            if (! $placeOnly) {
                $this->punch($action, self::HOME_IP, self::OFFICE)->assertStatus(422)->assertJsonValidationErrors(['network']);
            }
            if (! $networkOnly) {
                $this->punch($action, self::OFFICE_IP, self::HOME)->assertStatus(422)->assertJsonValidationErrors(['location']);
                $this->punch($action, self::OFFICE_IP)->assertStatus(422)->assertJsonValidationErrors(['location']);
            }

            // The weakest proof this mode accepts moves the shift on.
            $response = $networkOnly
                ? $this->punch($action, self::OFFICE_IP)
                : $this->punch($action, $placeOnly ? self::HOME_IP : self::OFFICE_IP, self::OFFICE);
            $response->assertOk();
        }

        $response->assertJsonPath('day.status', 'completed');
    }

    #[DataProvider('rules')]
    public function test_a_late_punch_is_refused_under_the_rule_even_from_the_office(string $mode): void
    {
        $this->guard(['location_mode' => $mode]);
        $this->travelTo(Carbon::parse('2026-11-04 09:00:00', 'UTC'));

        foreach (['check_in', 'break_in', 'break_out', 'check_out'] as $action) {
            $this->travel(1)->hours();
            $id = 'late-'.$action.'-0001';

            // Ten minutes ago, and so long ago that its age alone would refuse it.
            foreach ([600, 13 * 3600] as $age) {
                $this->punch($action, self::OFFICE_IP, [...self::OFFICE, 'age_seconds' => $age, 'client_id' => $id])
                    ->assertStatus(422)
                    ->assertJsonValidationErrors(['network'])
                    ->assertJsonPath('errors.network.0', fn (string $text) => str_contains($text, 'made offline cannot be saved'));
            }
            $this->assertDatabaseMissing('attendance_events', ['client_id' => $id]);

            // A live punch moves the shift on, so each late one was refused for its age and not its order.
            $this->punch($action, self::OFFICE_IP, [...self::OFFICE, 'age_seconds' => 5, 'client_id' => $id])->assertOk();
        }
    }

    public function test_late_breaks_are_saved_at_their_own_time_without_the_rule(): void
    {
        $this->travelTo(Carbon::parse('2026-11-04 09:00:00', 'UTC'));
        $this->punch('check_in', self::HOME_IP)->assertOk();

        $this->travelTo(Carbon::parse('2026-11-04 13:00:00', 'UTC'));
        $this->punch('break_in', self::HOME_IP, ['age_seconds' => 3600, 'client_id' => 'late-break-in'])
            ->assertOk()->assertJsonPath('day.status', 'on_break');
        $this->punch('break_out', self::HOME_IP, ['age_seconds' => 1800, 'client_id' => 'late-break-out'])
            ->assertOk()->assertJsonPath('day.status', 'open');

        $this->assertDatabaseHas('attendance_events', ['client_id' => 'late-break-in', 'happened_at' => '2026-11-04 12:00:00']);
        $this->assertDatabaseHas('attendance_events', ['client_id' => 'late-break-out', 'happened_at' => '2026-11-04 12:30:00']);
    }

    public function test_a_break_saved_before_the_rule_is_still_answered_when_sent_again(): void
    {
        $this->punch('check_in', self::HOME_IP)->assertOk();
        $this->travel(1)->hours();
        $this->punch('break_in', self::HOME_IP, ['age_seconds' => 600, 'client_id' => 'late-break-in'])->assertOk();
        $this->guard(['location_mode' => 'network']);

        $this->punch('break_in', self::HOME_IP, ['age_seconds' => 900, 'client_id' => 'late-break-in'])
            ->assertOk()->assertJsonPath('day.status', 'on_break');
        $this->assertDatabaseCount('attendance_events', 2);
    }

    public function test_either_accepts_the_place_when_the_network_is_wrong(): void
    {
        $this->guard(['location_mode' => 'either']);

        $this->punch('check_in', self::HOME_IP, self::OFFICE)
            ->assertOk()
            ->assertJsonPath('day.location_verified', true);
    }

    public function test_a_vague_position_is_explained(): void
    {
        $this->guard(['location_mode' => 'location']);

        $this->punch('check_in', self::HOME_IP, [...self::HOME, 'accuracy' => 5000])
            ->assertStatus(422)
            ->assertJsonPath('errors.location.0', fn (string $text) => str_contains($text, 'within 5.0 km'));
    }

    public function test_only_what_the_rule_needs_has_to_be_filled_in(): void
    {
        $this->saveRule(['location_mode' => 'network', 'location_latitude' => null, 'location_longitude' => null])->assertOk();
        $this->saveRule(['location_mode' => 'location', 'location_allowed_ips' => []])->assertOk();
        $this->saveRule(['location_mode' => 'location', 'location_latitude' => null])
            ->assertStatus(422)->assertJsonValidationErrors(['location_latitude']);
        $this->saveRule(['location_mode' => 'network', 'location_allowed_ips' => []])
            ->assertStatus(422)->assertJsonValidationErrors(['location_allowed_ips']);
        $this->saveRule(['location_mode' => 'network', 'location_allowed_ips' => ['Office WiFi']])
            ->assertStatus(422)->assertJsonValidationErrors(['location_allowed_ips']);
        $this->saveRule(['location_mode' => 'anywhere'])
            ->assertStatus(422)->assertJsonValidationErrors(['location_mode']);
        $this->saveRule(['location_radius_m' => null])->assertOk()->assertJsonPath('schedule.location_radius_m', 250);
    }

    public function test_only_the_owner_can_change_the_place(): void
    {
        $admin = User::factory()->create();
        app(WorkspaceProvisioner::class)->admit($this->workspace, $admin, 'admin');
        $this->guard(['location_mode' => 'either']);

        $this->saveRule(['location_restricted' => false], $admin)->assertForbidden();
        $this->saveRule(['location_allowed_ips' => [self::HOME_IP]], $admin)->assertForbidden();
        $this->saveRule(['location_restricted' => false], $this->worker)->assertForbidden();

        // The rest of the schedule is still an admin's to change.
        $this->actingAs($admin, 'sanctum')
            ->putJson($this->url('schedule'), $this->week(['work_end' => '18:00']))
            ->assertOk()
            ->assertJsonPath('schedule.work_end', '18:00')
            ->assertJsonPath('schedule.location_restricted', true);
        $this->saveRule(['location_mode' => 'either'], $admin)->assertOk();

        $this->assertSame([self::OFFICE_IP], $this->workspace->fresh()->location_allowed_ips);
    }

    public function test_sign_in_is_open_until_the_owner_guards_it(): void
    {
        $this->guard(['location_mode' => 'network']);
        $this->signOut();

        $this->signIn($this->worker, self::HOME_IP)->assertOk();
    }

    public function test_guarded_sign_in_only_works_from_the_office(): void
    {
        $this->guard(['location_mode' => 'either', 'location_guards_login' => true]);
        $this->signOut();

        $this->signIn($this->worker, self::HOME_IP)->assertStatus(422)->assertJsonValidationErrors(['location']);
        $this->signIn($this->worker, self::HOME_IP, self::HOME)->assertStatus(422)->assertJsonValidationErrors(['location']);
        $this->assertGuest('web');

        $this->signIn($this->worker, self::HOME_IP, self::OFFICE)->assertOk();
        $this->assertAuthenticatedAs($this->worker, 'web');
        $this->signOut();

        $this->signIn($this->worker, self::OFFICE_IP)->assertOk();
        $this->assertAuthenticatedAs($this->worker, 'web');
    }

    public function test_a_wrong_password_never_mentions_the_office(): void
    {
        $this->guard(['location_guards_login' => true]);
        $this->signOut();

        $this->fromIp(self::HOME_IP)
            ->postJson('/api/login', ['email' => $this->worker->email, 'password' => 'nope'])
            ->assertStatus(422)
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('message', 'Those credentials do not match an account.');
    }

    public function test_the_owner_can_always_sign_in_but_an_admin_cannot(): void
    {
        $admin = User::factory()->create();
        app(WorkspaceProvisioner::class)->admit($this->workspace, $admin, 'admin');
        $this->guard(['location_mode' => 'network', 'location_guards_login' => true]);
        $this->signOut();

        $this->signIn($admin, self::HOME_IP)->assertStatus(422)->assertJsonValidationErrors(['network']);
        $this->signIn($this->owner, self::HOME_IP)->assertOk();
    }

    public function test_the_phone_sign_in_follows_the_same_rule(): void
    {
        $this->guard(['location_mode' => 'location', 'location_guards_login' => true]);
        $this->signOut();
        $body = ['email' => $this->worker->email, 'password' => 'password', 'device_name' => 'Pixel'];

        $this->fromIp(self::HOME_IP)->postJson('/api/mobile/login', $body)->assertStatus(422);
        $this->assertSame(0, $this->worker->tokens()->count());
        $this->fromIp(self::HOME_IP)->postJson('/api/mobile/login', $body + self::OFFICE)->assertOk();
    }

    public function test_someone_in_two_guarded_offices_can_sign_in_from_either(): void
    {
        $this->guard(['location_mode' => 'network', 'location_guards_login' => true]);
        $other = app(WorkspaceProvisioner::class)->create(User::factory()->create(), 'Second office', 'UTC');
        app(WorkspaceProvisioner::class)->admit($other, $this->worker, 'member');
        $other->forceFill([
            'location_restricted' => true,
            'location_mode' => 'location',
            'location_guards_login' => true,
            'location_latitude' => self::HOME['latitude'],
            'location_longitude' => self::HOME['longitude'],
        ])->save();
        $this->signOut();

        // Whatever order they are checked in, the answer must ask for a position.
        $this->signIn($this->worker, self::HOME_IP)->assertStatus(422)->assertJsonValidationErrors(['location']);
        $this->signIn($this->worker, self::HOME_IP, self::HOME)->assertOk();
        $this->signOut();
        $this->signIn($this->worker, self::OFFICE_IP)->assertOk();
    }

    public function test_an_office_that_punches_only_at_the_machine_never_asks_for_the_place(): void
    {
        $this->guard(['location_mode' => 'location', 'location_guards_login' => true]);
        $first = $this->workspace->firstOffice();
        $first->update(['attendance_type' => Office::MACHINE]);
        $this->signOut();

        // Nobody has placed the worker, so they are in the first office.
        $this->signIn($this->worker, self::HOME_IP)->assertOk();
        $this->signOut();
        $this->fromIp(self::HOME_IP)->postJson('/api/mobile/login', [
            'email' => $this->worker->email, 'password' => 'password', 'device_name' => 'Pixel',
        ])->assertOk();

        // The buttons work in an office with both, so there the rule stays.
        $first->update(['attendance_type' => Office::BOTH]);
        $this->signIn($this->worker, self::HOME_IP)->assertStatus(422)->assertJsonValidationErrors(['location']);

        // It is the person's own office that counts.
        $first->update(['attendance_type' => Office::MACHINE]);
        $app = $this->workspace->offices()->create(['name' => 'Second office']);
        $this->workspace->members()->updateExistingPivot($this->worker->id, ['office_id' => $app->id]);
        $this->signIn($this->worker, self::HOME_IP)->assertStatus(422)->assertJsonValidationErrors(['location']);
    }

    public function test_a_machine_office_does_not_excuse_someone_from_another_guarded_one(): void
    {
        $this->guard(['location_mode' => 'network', 'location_guards_login' => true]);
        $other = app(WorkspaceProvisioner::class)->create(User::factory()->create(), 'Second office', 'UTC');
        app(WorkspaceProvisioner::class)->admit($other, $this->worker, 'member');
        $other->forceFill(['location_restricted' => true, 'location_mode' => 'network', 'location_guards_login' => true, 'location_allowed_ips' => [self::HOME_IP]])->save();
        $other->firstOffice()->update(['attendance_type' => Office::MACHINE]);
        $this->signOut();

        $this->signIn($this->worker, '192.0.2.30')->assertStatus(422)->assertJsonValidationErrors(['network']);
        $this->signIn($this->worker, self::OFFICE_IP)->assertOk();
        $this->signOut();
        // Being at either of them still does.
        $this->signIn($this->worker, self::HOME_IP)->assertOk();
    }

    public function test_only_the_owner_can_excuse_someone_by_moving_them_to_a_machine_office(): void
    {
        $admin = User::factory()->create();
        app(WorkspaceProvisioner::class)->admit($this->workspace, $admin, 'admin');
        $machine = $this->workspace->offices()->create(['name' => 'Factory', 'attendance_type' => Office::MACHINE]);
        $app = $this->workspace->firstOffice();
        $move = fn (User $as, Office $to) => $this->actingAs($as, 'sanctum')
            ->putJson($this->url("members/{$this->worker->id}/office"), ['office_id' => $to->id]);

        $move($admin, $machine)->assertOk();
        $move($admin, $app)->assertOk();

        $this->guard(['location_mode' => 'network', 'location_guards_login' => true]);
        $move($admin, $machine)->assertForbidden();
        $move($admin, $app)->assertOk();
        $move($this->owner, $machine)->assertOk();
    }

    public function test_a_new_account_joins_a_machine_office_from_anywhere(): void
    {
        $this->guard(['location_mode' => 'location', 'location_guards_login' => true]);
        $this->workspace->firstOffice()->update(['attendance_type' => Office::MACHINE]);
        $this->signOut();
        $invitation = Invitation::query()->forceCreate([
            'workspace_id' => $this->workspace->id,
            'email' => 'new@northwind.test',
            'role' => 'member',
            'token' => Str::random(48),
            'invited_by' => $this->owner->id,
            'expires_at' => now()->addDays(14),
        ]);

        $this->fromIp(self::HOME_IP)->postJson("/api/invitations/{$invitation->token}/accept", [
            'name' => 'New Person', 'password' => 'password', 'password_confirmation' => 'password',
        ])->assertSuccessful();
    }

    public function test_a_password_reset_away_from_the_office_does_not_sign_in(): void
    {
        $this->guard(['location_mode' => 'network', 'location_guards_login' => true]);
        $this->signOut();
        $reset = fn (string $ip) => $this->fromIp($ip)->postJson('/api/reset-password', [
            'token' => Password::createToken($this->worker),
            'email' => $this->worker->email,
            'password' => 'a-brand-new-password',
            'password_confirmation' => 'a-brand-new-password',
        ]);

        $reset(self::HOME_IP)->assertOk()->assertJsonPath('user', null);
        $this->assertGuest('web');

        $reset(self::OFFICE_IP)->assertOk()->assertJsonPath('user.id', $this->worker->id);
        $this->assertAuthenticatedAs($this->worker, 'web');
    }

    public function test_a_new_account_joins_a_guarded_office_from_the_office(): void
    {
        $this->guard(['location_mode' => 'either', 'location_guards_login' => true]);
        $this->signOut();
        $invitation = Invitation::query()->forceCreate([
            'workspace_id' => $this->workspace->id,
            'email' => 'new@northwind.test',
            'role' => 'member',
            'token' => Str::random(48),
            'invited_by' => $this->owner->id,
            'expires_at' => now()->addDays(14),
        ]);
        $body = ['name' => 'New Person', 'password' => 'password', 'password_confirmation' => 'password'];
        $url = "/api/invitations/{$invitation->token}/accept";

        $this->fromIp(self::HOME_IP)->postJson($url, $body)->assertStatus(422)->assertJsonValidationErrors(['location']);
        $this->assertDatabaseMissing('users', ['email' => 'new@northwind.test']);
        $this->assertNull($invitation->fresh()->accepted_at);

        $this->fromIp(self::HOME_IP)->postJson($url, $body + self::OFFICE)->assertOk();
        $this->assertDatabaseHas('users', ['email' => 'new@northwind.test']);
    }

    private function guard(array $rule): void
    {
        $this->saveRule($rule)->assertOk();
    }

    private function saveRule(array $rule, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner, 'sanctum')->putJson($this->url('schedule'), $this->week([
            'location_restricted' => true,
            'location_mode' => 'both',
            'location_guards_login' => false,
            'location_latitude' => self::OFFICE['latitude'],
            'location_longitude' => self::OFFICE['longitude'],
            'location_radius_m' => 200,
            'location_allowed_ips' => [self::OFFICE_IP],
            ...$rule,
        ]));
    }

    private function week(array $extra = []): array
    {
        return [
            'timezone' => 'UTC',
            'work_start' => '09:00',
            'work_end' => '17:00',
            'work_days' => [1, 2, 3, 4, 5],
            ...$extra,
        ];
    }

    private function punch(string $action, string $ip, array $location = [])
    {
        return $this->actingAs($this->worker, 'sanctum')
            ->fromIp($ip)
            ->postJson($this->url('attendance/punch'), ['action' => $action, ...$location]);
    }

    private function signIn(User $user, string $ip, array $location = [])
    {
        return $this->fromIp($ip)->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'password',
            ...$location,
        ]);
    }

    /** The Origin header makes Sanctum treat the request as the browser's. */
    private function fromIp(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->withHeader('Origin', 'http://localhost');
    }

    private function signOut(): void
    {
        // actingAs() made `sanctum` the default guard; the browser uses `web`.
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->app['session']->flush();
    }

    private function url(string $path): string
    {
        return "/api/workspaces/{$this->workspace->slug}/{$path}";
    }
}

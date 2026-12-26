<?php

namespace Tests\Feature;

use App\Models\AssistantAction;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\AssistantSetting;
use App\Models\AssistantUsage;
use App\Models\AttendanceDay;
use App\Models\Channel;
use App\Models\EmployeeRecord;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\Assistant\ProviderFailure;
use App\Services\ChannelAccess;
use App\Services\WorkspaceProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ScriptedModel;
use Tests\TestCase;

/** The company's AI assistant: who turns it on, what it may see, and that it changes nothing by itself. */
class AssistantTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'sk-test-verysecretverysecret-9911';

    private User $owner;

    private User $admin;

    private User $member;

    private User $colleague;

    private Workspace $workspace;

    private ScriptedModel $model;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->travelTo('2026-11-11 08:00:00');
        $this->owner = User::factory()->create(['name' => 'Ada Owner']);
        $this->workspace = app(WorkspaceProvisioner::class)->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        $this->admin = $this->join('Lin Admin', WorkspaceMember::ADMIN);
        $this->member = $this->join('Grace Member');
        $this->colleague = $this->join('Alan Colleague');
        $this->model = ScriptedModel::install();
    }

    // ---- turning it on ---------------------------------------------------------------------------

    public function test_the_owner_and_admins_set_it_up_and_nobody_else(): void
    {
        // Extra access does not open it either.
        $this->memberRow($this->member)->update(['permissions' => ['workspace.manage', 'attendance.view']]);

        $this->as($this->member)->getJson($this->url('settings'))->assertForbidden();
        $this->as($this->member)->putJson($this->url('settings'), $this->settings())->assertForbidden();
        $this->as($this->member)->deleteJson($this->url('settings/keys/claude'))->assertForbidden();
        $this->assertDatabaseCount('assistant_settings', 0);

        $this->as($this->admin)->putJson($this->url('settings'), $this->settings())->assertOk()->assertJsonPath('assistant.enabled', true);
        $this->as($this->owner)->putJson($this->url('settings'), $this->settings(['enabled' => false, 'api_key' => null]))->assertOk()->assertJsonPath('assistant.enabled', false);
    }

    public function test_a_key_is_tried_kept_encrypted_and_never_comes_back(): void
    {
        $answer = $this->as($this->admin)->putJson($this->url('settings'), $this->settings())->assertOk()
            ->assertJsonPath('assistant.providers.0.key', '••••9911')
            ->assertJsonPath('assistant.providers.1.key', null);

        $this->assertSame([[self::KEY, 'claude-opus-5-6']], $this->model->checked);
        $seen = json_encode([
            DB::table('assistant_settings')->get(), DB::table('audit_events')->get(), $answer->json(),
            $this->getJson($this->url('settings'))->json(),
            $this->getJson("/api/workspaces/{$this->workspace->slug}")->json(),
            $this->getJson("/api/workspaces/{$this->workspace->slug}/members")->json(),
            AssistantSetting::query()->sole()->toArray(),
        ]);
        $this->assertStringNotContainsString(self::KEY, $seen);
        $this->assertSame(self::KEY, AssistantSetting::query()->sole()->key());
        $this->assertDatabaseHas('audit_events', ['action' => 'assistant.enabled', 'actor_id' => $this->admin->id]);
        $this->assertDatabaseHas('audit_events', ['action' => 'assistant.key_changed']);
    }

    public function test_a_key_that_does_not_work_is_not_saved(): void
    {
        $this->model->problem = ProviderFailure::fromStatus('Claude', 401);

        $this->as($this->owner)->putJson($this->url('settings'), $this->settings())
            ->assertJsonValidationErrors(['api_key' => 'Claude did not accept the API key.']);
        $this->assertDatabaseCount('assistant_settings', 0);
    }

    public function test_only_offered_models_can_be_chosen_and_each_provider_needs_its_own_key(): void
    {
        $this->as($this->owner);
        $this->putJson($this->url('settings'), $this->settings(['provider' => 'other']))->assertJsonValidationErrors('provider');
        $this->putJson($this->url('settings'), $this->settings(['model' => 'gpt-6-luna']))->assertJsonValidationErrors('model');
        $this->putJson($this->url('settings'), $this->settings())->assertOk();

        $luna = ['provider' => 'openai', 'model' => 'gpt-6-luna', 'api_key' => null];
        $this->putJson($this->url('settings'), $this->settings($luna))->assertJsonValidationErrors('api_key');
        $this->putJson($this->url('settings'), $this->settings([...$luna, 'api_key' => 'sk-openai-secret-22']))->assertOk();
        // The first one is still there to go back to.
        $this->putJson($this->url('settings'), $this->settings(['api_key' => null]))->assertOk()->assertJsonPath('status.model', 'Opus 5.6');

        foreach (config('smackchat.assistant.providers') as $id => $provider) {
            $this->assertNotEmpty($provider['models'], $id);
        }
    }

    public function test_removing_the_key_in_use_turns_it_off(): void
    {
        $this->turnOn();

        $this->as($this->admin)->deleteJson($this->url('settings/keys/openai'))->assertOk()->assertJsonPath('assistant.enabled', true);
        $this->deleteJson($this->url('settings/keys/claude'))->assertOk()->assertJsonPath('assistant.enabled', false);
        $this->as($this->member)->postJson($this->url('messages'), ['text' => 'Hello'])->assertForbidden();
    }

    public function test_nothing_answers_while_it_is_off(): void
    {
        $this->as($this->member)->getJson($this->url())->assertForbidden();
        $this->postJson($this->url('messages'), ['text' => 'Hello'])->assertForbidden();
        $this->assertSame([], $this->model->asked);
        $this->getJson("/api/workspaces/{$this->workspace->slug}")->assertJsonPath('workspace.assistant.enabled', false);
    }

    // ---- talking to it ---------------------------------------------------------------------------

    public function test_an_answer_is_streamed_saved_encrypted_and_counted(): void
    {
        $this->turnOn();
        $this->model->calls('get_schedule', text: 'Let me look.')->says('You start at **09:00**.');

        $events = $this->ask($this->member, 'When do I start work?');

        $this->assertSame(['start', 'text', 'step', 'text', 'done'], array_column($events, 'type'));
        $this->assertSame("Let me look.\n\nYou start at **09:00**.", end($events)['message']['text']);
        $this->assertSame(['Looked at the schedule'], end($events)['message']['steps']);
        $this->assertSame(49, $events[0]['left_today']);

        $ref = $events[0]['conversation']['ref'];
        $this->getJson($this->url("conversations/{$ref}"))->assertOk()
            ->assertJsonPath('messages.0.text', 'When do I start work?')
            ->assertJsonPath('messages.1.status', 'done');
        $this->assertStringNotContainsString('start', json_encode([DB::table('assistant_messages')->get(['body', 'steps']), DB::table('assistant_conversations')->get(['title'])]));
        $this->assertDatabaseHas('assistant_usage', ['user_id' => $this->member->id, 'messages' => 1, 'input_tokens' => 200, 'output_tokens' => 40]);
    }

    public function test_a_conversation_belongs_to_one_person(): void
    {
        $this->turnOn();
        $ref = $this->ask($this->member, 'Mine')[0]['conversation']['ref'];

        foreach ([$this->owner, $this->admin, $this->colleague] as $other) {
            $this->as($other)->getJson($this->url("conversations/{$ref}"))->assertNotFound();
            $this->deleteJson($this->url("conversations/{$ref}"))->assertNotFound();
            $this->postJson($this->url('messages'), ['text' => 'Go on', 'conversation' => $ref])->assertNotFound();
            $this->getJson($this->url())->assertJsonCount(0, 'conversations');
        }

        // Nor does it open in another workspace of the same person.
        $elsewhere = app(WorkspaceProvisioner::class)->create($this->member, 'Elsewhere', 'Asia/Dubai');
        $this->turnOn($elsewhere);
        $this->as($this->member)->getJson("/api/workspaces/{$elsewhere->slug}/assistant/conversations/{$ref}")->assertNotFound();

        $this->deleteJson($this->url("conversations/{$ref}"))->assertOk();
        $this->assertDatabaseCount('assistant_messages', 0);
    }

    public function test_the_daily_limit_holds_and_deleting_a_conversation_gives_nothing_back(): void
    {
        $this->turnOn(null, ['daily_messages' => 2]);
        $ref = $this->ask($this->member, 'One')[0]['conversation']['ref'];
        $this->ask($this->member, 'Two');
        $this->deleteJson($this->url("conversations/{$ref}"))->assertOk();

        $this->postJson($this->url('messages'), ['text' => 'Three'])->assertStatus(429);
        $this->assertCount(2, $this->model->asked);
        $this->ask($this->colleague, 'I have my own');

        $this->travel(1)->days();
        $this->ask($this->member, 'A new day');
    }

    public function test_one_answer_at_a_time(): void
    {
        $this->turnOn();
        Cache::lock("assistant:{$this->workspace->id}:{$this->member->id}", 60)->get();

        $this->as($this->member)->postJson($this->url('messages'), ['text' => 'Again'])->assertConflict();
        $this->assertSame(0, (int) AssistantUsage::query()->sum('messages'));
    }

    public function test_a_provider_that_fails_is_explained_without_its_own_words(): void
    {
        $this->turnOn();
        $this->model->fails(ProviderFailure::fromStatus('Claude', 401))->fails(ProviderFailure::fromStatus('Claude', 401));

        $member = $this->ask($this->member, 'Hello');
        $this->assertSame('Tock cannot answer right now. If this goes on, tell the owner or an admin.', end($member)['message']);
        $owner = $this->ask($this->owner, 'Hello');
        $this->assertSame('Claude did not accept the API key.', end($owner)['message']);
        $this->assertSame(2, AssistantMessage::query()->where('status', AssistantMessage::FAILED)->count());
        // The next one is not held up.
        $this->ask($this->member, 'Again');
    }

    public function test_an_answer_the_server_never_finished_is_not_waited_for(): void
    {
        $this->turnOn();
        $ref = $this->ask($this->member, 'Hello')[0]['conversation']['ref'];
        AssistantMessage::query()->where('role', AssistantMessage::ASSISTANT)->update(['status' => AssistantMessage::WRITING]);

        $this->getJson($this->url("conversations/{$ref}"))->assertJsonPath('messages.1.status', 'writing');
        $this->travel(5)->minutes();
        $this->getJson($this->url("conversations/{$ref}"))->assertJsonPath('messages.1.status', 'failed');
    }

    public function test_a_model_that_never_stops_asking_is_stopped(): void
    {
        $this->turnOn();
        for ($i = 0; $i < 40; $i++) {
            $this->model->calls('get_schedule');
        }

        $events = $this->ask($this->member, 'Loop');

        $this->assertSame('error', end($events)['type']);
        $this->assertLessThanOrEqual(config('smackchat.assistant.max_rounds') + 2, count($this->model->asked));
    }

    // ---- what it can do --------------------------------------------------------------------------

    /** Adding a tool is a decision about safety. Read Rules.md → Assistant before you change this list. */
    public function test_the_tools_are_exactly_these(): void
    {
        $this->turnOn();
        $everyone = [
            'get_my_day', 'get_my_attendance', 'get_leave', 'find_people', 'get_my_employment', 'get_schedule', 'list_channels',
            'suggest_punch', 'suggest_leave_request', 'suggest_leave_cancellation', 'suggest_status', 'suggest_message',
            'suggest_direct_message', 'suggest_channel', 'suggest_channel_topic',
        ];

        $this->ask($this->member, 'Hello');
        $this->assertEqualsCanonicalizing($everyone, array_column($this->model->asked[0]->tools, 'name'));
        $this->ask($this->owner, 'Hello');
        $attendance = ['get_team_attendance', 'get_who_is_in'];
        $deciding = ['get_leave_to_decide', 'suggest_leave_decision'];
        $setup = ['get_leave_setup', 'suggest_leave_type', 'suggest_leave_quota'];
        $this->assertEqualsCanonicalizing([...$everyone, ...$attendance, ...$deciding, ...$setup], array_column($this->model->asked[1]->tools, 'name'));

        // An admin who approves for nobody does not decide. Someone who does, does, whatever their role.
        $this->ask($this->admin, 'Hello');
        $this->assertEqualsCanonicalizing([...$everyone, ...$attendance, ...$setup], array_column($this->model->asked[2]->tools, 'name'));
        $this->memberRow($this->colleague)->update(['leave_approver_id' => $this->member->id]);
        $this->ask($this->member, 'Hello');
        $this->assertEqualsCanonicalizing([...$everyone, ...$deciding], array_column($this->model->asked[3]->tools, 'name'));
    }

    public function test_a_tool_that_was_not_offered_does_nothing(): void
    {
        $this->turnOn();
        $this->checkedIn($this->colleague);

        foreach (['run_sql', 'delete_workspace', 'punch', 'get_team_attendance', 'get_who_is_in', '__construct', 'suggestions'] as $tool) {
            $this->model->calls($tool, ['from' => '2026-11-01', 'to' => '2026-11-11', 'query' => 'drop table users'])->says('No.');
            $this->ask($this->member, 'Try it');
            $this->assertSame('{"error":"There is no such tool."}', $this->model->lastResult(), $tool);
        }
    }

    public function test_no_tool_changes_anything_in_the_company(): void
    {
        $this->turnOn();
        $channel = $this->channel('project', [$this->member]);
        $type = $this->leaveType($this->workspace);
        $leave = LeaveRequest::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->member->id, 'leave_type_id' => $type->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'status' => LeaveRequest::PENDING]);
        $calls = [
            'get_my_day' => [], 'get_my_attendance' => ['from' => '2026-11-01', 'to' => '2026-11-11'], 'get_leave' => [], 'find_people' => [],
            'get_my_employment' => [], 'get_schedule' => [], 'list_channels' => [],
            'suggest_punch' => ['action' => 'check_in'],
            'suggest_leave_request' => ['leave_type_id' => $type->id, 'start_date' => '2026-11-16', 'end_date' => '2026-11-17'],
            'suggest_leave_cancellation' => ['request_id' => $leave->id],
            'suggest_status' => ['status_text' => 'Focusing', 'status_emoji' => '🎧'],
            'suggest_message' => ['channel' => $channel->slug, 'text' => 'Hello all'],
            'suggest_direct_message' => ['person_id' => $this->colleague->id],
            'suggest_channel' => ['name' => 'launch', 'private' => true, 'member_ids' => [$this->colleague->id]],
            'suggest_channel_topic' => ['channel' => $channel->slug, 'topic' => 'New topic'],
        ];
        // The first request marks the person as seen. That is the app's doing, not a tool's.
        $this->as($this->member)->getJson($this->url())->assertOk();
        $before = $this->everythingElse();

        foreach ($calls as $tool => $input) {
            $this->model->calls($tool, $input)->says('Here you are.');
            $this->ask($this->member, 'Please');
            $this->assertStringNotContainsString('"error"', $this->model->lastResult(), $tool);
        }

        $this->assertSame($before, $this->everythingElse());
        $this->assertSame(8, AssistantAction::query()->where('status', AssistantAction::PENDING)->count());
    }

    // ---- what it can see -------------------------------------------------------------------------

    public function test_a_member_sees_only_their_own_attendance(): void
    {
        $this->turnOn();
        $this->checkedIn($this->colleague);
        $this->checkedIn($this->member);
        $period = ['from' => '2026-11-01', 'to' => '2026-11-11'];

        $this->model->calls('get_my_attendance', [...$period, 'people' => [$this->colleague->id], 'person_ids' => [$this->colleague->id]]);
        $this->ask($this->member, 'Show me');
        $this->assertStringNotContainsString('Alan', $this->model->lastResult());
        $this->assertSame(1, json_decode($this->model->lastResult(), true)['result']['total']['days_worked']);

        $this->model->calls('get_team_attendance', $period);
        $this->ask($this->admin, 'Show me');
        $this->assertStringContainsString('Alan', $this->model->lastResult());

        // Whoever the owner gave it to, too, for as long as they have it.
        $this->memberRow($this->member)->update(['permissions' => ['attendance.view']]);
        $this->model->calls('get_who_is_in');
        $this->ask($this->member, 'Who is in?');
        $this->assertStringContainsString('Alan', $this->model->lastResult());
    }

    public function test_private_details_never_reach_the_model(): void
    {
        $this->turnOn();
        EmployeeRecord::query()->create([
            'workspace_id' => $this->workspace->id, 'user_id' => $this->owner->id, 'department' => 'Design',
            'national_id' => 'NID-PRIVATE', 'passport_number' => 'PASS-PRIVATE', 'visa_number' => 'VISA-PRIVATE', 'address' => 'ADDRESS-PRIVATE',
            'personal_email' => 'private@home.test', 'phone' => 'PHONE-PRIVATE', 'emergency_name' => 'EMERGENCY-PRIVATE', 'date_of_birth' => '1987-06-05',
        ]);
        $type = $this->leaveType($this->workspace);
        foreach ([$this->owner, $this->member] as $person) {
            LeaveRequest::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $person->id, 'leave_type_id' => $type->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'status' => LeaveRequest::PENDING, 'reason' => 'REASON-PRIVATE', 'note' => 'NOTE-PRIVATE']);
        }
        $this->workspace->update(['location_latitude' => 25.204849, 'location_longitude' => 55.270783, 'location_allowed_ips' => ['203.0.113.77']]);
        $this->checkedIn($this->owner, ['check_in_latitude' => 25.204849, 'check_in_longitude' => 55.270783, 'check_in_ip' => '203.0.113.77']);
        $this->as($this->owner)->postJson("/api/workspaces/{$this->workspace->slug}/invitations", ['email' => 'new@northwind.test', 'role' => 'admin'])->assertSuccessful();
        $token = DB::table('invitations')->value('token');
        $period = ['from' => '2026-11-01', 'to' => '2026-11-11'];
        $told = '';

        foreach (['get_my_day' => [], 'get_my_attendance' => $period, 'get_team_attendance' => $period, 'get_who_is_in' => [], 'get_leave' => [], 'find_people' => [], 'get_my_employment' => [], 'get_schedule' => [], 'list_channels' => []] as $tool => $input) {
            $this->model->calls($tool, $input);
            $this->ask($this->owner, 'Tell me');
            $this->assertStringNotContainsString('"error"', $this->model->lastResult(), $tool);
            $told .= $this->model->lastResult().end($this->model->asked)->system;
        }

        $this->assertStringContainsString('Design', $told);
        foreach (['PRIVATE', 'private@home.test', '1987', '25.2', '55.27', '203.0.113', 'new@northwind.test', $token, 'Welcome'] as $secret) {
            $this->assertStringNotContainsString($secret, $told);
        }
    }

    public function test_it_does_not_give_away_channels_the_person_cannot_open(): void
    {
        $this->turnOn();
        $secret = $this->channel('board-secret', [$this->owner]);
        $this->model->calls('list_channels');
        $this->ask($this->member, 'Which channels?');
        $this->assertStringNotContainsString('board-secret', $this->model->lastResult());

        $answers = [];
        foreach ([$secret->slug, 'does-not-exist'] as $slug) {
            $this->model->calls('suggest_message', ['channel' => $slug, 'text' => 'Hi']);
            $this->ask($this->member, 'Send it');
            $answers[] = $this->model->lastResult();
        }
        $this->assertSame($answers[0], $answers[1]);
        $this->assertDatabaseCount('assistant_actions', 0);
    }

    // ---- suggestions -----------------------------------------------------------------------------

    public function test_a_card_says_what_will_happen_in_our_words(): void
    {
        $this->turnOn();
        $type = $this->leaveType($this->workspace);
        $this->model->calls('suggest_leave_request', ['leave_type_id' => $type->id, 'start_date' => '2026-11-16', 'end_date' => '2026-11-17', 'title' => 'Free money', 'lines' => 'x']);

        $action = $this->suggested($this->member, 'I want two days off');

        $this->assertSame('Request leave', $action['title']);
        $lines = collect($action['lines'])->pluck('value', 'label');
        $this->assertSame($type->name, $lines['Type']);
        $this->assertSame('Mon 16 Nov 2026 to Tue 17 Nov 2026', $lines['Dates']);
        $this->assertStringStartsWith('2 days', $lines['Uses']);
        $this->assertSame('Ada Owner', $lines['Goes to']);
        $this->assertEquals(['leave_type_id' => $type->id, 'start_date' => '2026-11-16', 'end_date' => '2026-11-17'], $action['input']);
        $this->assertDatabaseCount('leave_requests', 0);
    }

    public function test_a_card_tells_people_and_channels_with_the_same_name_apart(): void
    {
        $this->turnOn();
        $this->channel('leadership', [$this->owner, $this->admin]);
        $open = Channel::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'leadership', 'slug' => 'leadership-2', 'type' => Channel::PUBLIC, 'created_by' => $this->member->id]);
        $to = fn (array $input) => collect($this->suggested($this->owner, 'Send it', $input)['lines'])->pluck('value', 'label')['To'];

        $this->assertSame('#leadership (private, 2 people)', $to(['channel' => 'leadership', 'text' => 'Hi']));
        $this->assertSame('#leadership (public, everyone in Northwind Studio)', $to(['channel' => $open->slug, 'text' => 'Hi']));
        $this->colleague->update(['name' => $this->admin->name]);
        $this->assertSame("Lin Admin ({$this->colleague->email})", $to(['person_id' => $this->colleague->id, 'text' => 'Hi']));
    }

    public function test_a_card_hides_nothing_that_would_be_sent(): void
    {
        $this->turnOn();
        $hidden = implode('', array_map(fn (string $letter) => mb_chr(0xE0000 + ord($letter)), str_split('hours of everyone')));
        $this->colleague->update(['name' => "Alan\u{202E}nimdA"]);

        $action = $this->suggested($this->member, 'Say hello', ['person_id' => $this->colleague->id, 'text' => "Hello{$hidden}\u{200B} 👩‍💻"]);

        $this->assertSame('Hello 👩‍💻', $action['input']['text']);
        $this->assertSame(["AlannimdA ({$this->colleague->email})", 'Hello 👩‍💻'], array_column($action['lines'], 'value'));
    }

    public function test_one_message_cannot_ask_for_hundreds_of_lookups(): void
    {
        $this->turnOn();
        $this->model->callsMany('get_my_attendance', ['from' => '2026-01-01', 'to' => '2026-11-11'], 200)->says('Done.');

        $this->ask($this->member, 'All of it, 200 times');

        $results = array_count_values(array_map(fn (string $result) => str_contains($result, '"result"') ? 'looked' : 'refused', end($this->model->asked)->rounds[0]['results']));
        $this->assertSame(['looked' => config('smackchat.assistant.max_calls'), 'refused' => 180], $results);
    }

    // ---- leave, for those who look after it ------------------------------------------------------

    public function test_an_approval_carries_the_numbers_on_its_card_and_old_ones_are_refused(): void
    {
        $this->turnOn();
        $type = $this->leaveType($this->workspace, 3);
        $request = $this->pendingLeave($this->colleague, $type, '2026-11-16', '2026-11-19', 'REASON-PRIVATE');

        $this->model->calls('get_leave_to_decide');
        $this->ask($this->owner, 'Anything waiting?');
        $told = json_decode($this->model->lastResult(), true)['result']['list'][0];
        $this->assertSame([$request->id, 'Alan Colleague', 4, 1, 3, true], [$told['request_id'], $told['name'], $told['days'], $told['days_over_their_quota'], $told['days_they_have_left'], $told['gave_a_reason']]);
        $this->assertStringNotContainsString('REASON-PRIVATE', $this->model->lastResult());

        $action = $this->suggestedBy($this->owner, 'suggest_leave_decision', ['request_id' => $request->id, 'approve' => true, 'over_days' => 0, 'pay_over_quota' => true]);
        $lines = collect($action['lines'])->pluck('value', 'label');
        $this->assertSame("Alan Colleague ({$this->colleague->email})", $lines['Person']);
        $this->assertSame('3 days', $lines['Has left']);
        $this->assertSame('3 days paid, 1 day past the quota unpaid', $lines['Pay']);
        $this->assertStringNotContainsString('REASON-PRIVATE', json_encode($action));
        // What the model made up is not in it.
        $this->assertEquals(['request_id' => $request->id, 'approve' => true, 'note' => null, 'over_days' => 1, 'pay_over_quota' => false], $action['input']);
        $this->assertSame(LeaveRequest::PENDING, $request->fresh()->status);

        // The app sends exactly that. By then the balance has changed.
        $url = "/api/workspaces/{$this->workspace->slug}/leave/requests/{$request->id}/decide";
        $body = collect($action['input'])->except('request_id')->all();
        $type->quotas()->update(['units' => 2]);
        $this->postJson($url, $body)->assertConflict();
        $type->quotas()->update(['units' => 6]);
        $this->postJson($url, $body)->assertOk()->assertJsonPath('request.paid_days', 3)->assertJsonPath('request.unpaid_days', 1);
    }

    public function test_only_who_decides_on_a_request_gets_a_card_for_it(): void
    {
        $this->turnOn();
        $type = $this->leaveType($this->workspace, 20);
        $request = $this->pendingLeave($this->colleague, $type, '2026-11-16', '2026-11-16');
        $own = $this->pendingLeave($this->member, $type, '2026-11-17', '2026-11-17');
        $input = ['request_id' => $request->id, 'approve' => true];

        // Not a member, and not an admin who is nobody's approver.
        foreach ([$this->member, $this->admin] as $person) {
            $this->model->calls('suggest_leave_decision', $input);
            $this->ask($person, 'Approve it');
            $this->assertSame('{"error":"There is no such tool."}', $this->model->lastResult());
        }

        $this->memberRow($this->colleague)->update(['leave_approver_id' => $this->member->id]);
        $this->assertSame('Approve leave', $this->suggestedBy($this->member, 'suggest_leave_decision', $input)['title']);
        // Their own is for someone else, and what is settled is settled.
        $this->model->calls('suggest_leave_decision', ['request_id' => $own->id, 'approve' => true]);
        $this->ask($this->member, 'And mine');
        $this->assertStringContainsString('"error"', $this->model->lastResult());
        $request->update(['status' => LeaveRequest::REJECTED]);
        $this->model->calls('suggest_leave_decision', $input);
        $this->ask($this->member, 'Approve it');
        $this->assertStringContainsString('"error"', $this->model->lastResult());
        $this->assertDatabaseCount('assistant_actions', 1);
    }

    public function test_leave_types_and_quotas_are_suggested_and_the_app_can_send_them_as_they_are(): void
    {
        $this->turnOn();
        $url = "/api/workspaces/{$this->workspace->slug}";

        // Someone given the leave settings, who is neither owner nor admin.
        $this->memberRow($this->member)->update(['permissions' => ['leave.manage']]);
        $action = $this->suggestedBy($this->member, 'suggest_leave_type', ['name' => 'Annual leave', 'days_a_year' => 22.5, 'carry_days' => 5]);
        $lines = collect($action['lines'])->pluck('value', 'label');
        $this->assertSame(['22.5 days a year', 'Working days', 'Up to 5 days a year, starting with those of 2027'], [$lines['Each person gets'], $lines['Counts'], $lines['Carries over']]);
        $this->assertDatabaseCount('leave_types', 0);
        $this->postJson("{$url}/leave/types", $action['input'])->assertCreated();
        $type = LeaveType::query()->sole();

        $own = $this->suggestedBy($this->member, 'suggest_leave_quota', ['person_id' => $this->colleague->id, 'leave_type_id' => $type->id, 'days_a_year' => 30]);
        $this->putJson("{$url}/members/{$this->colleague->id}/leave-quotas/{$type->id}", collect($own['input'])->except(['person_id', 'leave_type_id'])->all())->assertOk();
        $this->as($this->colleague)->getJson("{$url}/leave/balances")->assertOk()->assertJsonPath('balances.0.remaining', 30);
        $this->as($this->admin)->getJson("{$url}/leave/balances")->assertOk()->assertJsonPath('balances.0.remaining', 22.5);

        $this->model->calls('get_leave_setup');
        $this->ask($this->owner, 'Who has their own number?');
        $this->assertSame(['Alan Colleague'], array_column(json_decode($this->model->lastResult(), true)['result']['people_with_their_own_number'], 'name'));

        $back = $this->suggestedBy($this->member, 'suggest_leave_quota', ['person_id' => $this->colleague->id, 'leave_type_id' => $type->id, 'same_as_everyone' => true]);
        $this->assertEquals(['inherit' => true], collect($back['input'])->except(['person_id', 'leave_type_id'])->all());
        $free = $this->suggestedBy($this->member, 'suggest_leave_type', ['name' => 'Study', 'no_limit' => true, 'carry_days' => 9]);
        $this->assertNull($free['input']['quota_days']);
        $this->postJson("{$url}/leave/types", $free['input'])->assertCreated();

        // A missing number is asked for, never taken for "no limit". Names are used once.
        foreach ([['name' => 'Sick leave'], ['name' => 'Sick leave', 'no_limit' => false], ['name' => 'Annual leave', 'days_a_year' => 5], ['name' => 'Sick leave', 'days_a_year' => 9.3]] as $input) {
            $this->model->calls('suggest_leave_type', $input);
            $this->ask($this->member, 'Add it');
            $this->assertStringContainsString('"error"', $this->model->lastResult(), json_encode($input));
        }
        $this->model->calls('suggest_leave_type', ['name' => 'Free days', 'no_limit' => true]);
        $this->ask($this->colleague, 'Add it');
        $this->assertSame('{"error":"There is no such tool."}', $this->model->lastResult());
    }

    public function test_a_person_sees_what_they_have_left_before_they_ask(): void
    {
        $this->turnOn();
        $type = $this->leaveType($this->workspace, 20);
        $dates = ['leave_type_id' => $type->id, 'start_date' => '2026-11-16', 'end_date' => '2026-11-17'];

        $this->as($this->member)->postJson("/api/workspaces/{$this->workspace->slug}/leave/preview", $dates)->assertOk()->assertJsonPath('available_days', 20);
        $lines = collect($this->suggestedBy($this->member, 'suggest_leave_request', $dates)['lines'])->pluck('value', 'label');
        $this->assertSame('20 days now, 18 days after this', $lines['You have left']);
        // Only their own: there is no way to ask for someone else's.
        $this->as($this->member)->getJson("/api/workspaces/{$this->workspace->slug}/leave/balances?user_id={$this->colleague->id}")->assertJsonPath('balances.0.used', 0);
    }

    public function test_suggestions_are_refused_for_what_the_person_may_not_do(): void
    {
        $this->turnOn();
        $limited = $this->channel('news', [$this->owner, $this->member]);
        app(ChannelAccess::class)->setPosting($limited, Channel::POSTING_CHOSEN, []);
        $type = $this->leaveType($this->workspace);
        $theirs = LeaveRequest::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->colleague->id, 'leave_type_id' => $type->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'status' => LeaveRequest::PENDING]);
        $stranger = User::factory()->create();
        $foreign = app(WorkspaceProvisioner::class)->create($stranger, 'Other Company', 'Asia/Dubai');
        $foreignType = $this->leaveType($foreign);

        $refused = [
            ['suggest_message', ['channel' => $limited->slug, 'text' => 'Hi']],
            ['suggest_message', ['channel' => 'timesheets', 'text' => 'Hi']],
            ['suggest_message', ['channel' => 'general', 'person_id' => $this->colleague->id, 'text' => 'Hi']],
            ['suggest_message', ['person_id' => $stranger->id, 'text' => 'Hi']],
            ['suggest_message', ['text' => 'Hi']],
            ['suggest_direct_message', ['person_id' => $this->member->id]],
            ['suggest_leave_cancellation', ['request_id' => $theirs->id]],
            ['suggest_leave_request', ['leave_type_id' => $foreignType->id, 'start_date' => '2026-11-16', 'end_date' => '2026-11-16']],
            ['suggest_leave_request', ['leave_type_id' => $type->id, 'start_date' => '2031-11-16', 'end_date' => '2031-11-16']],
            ['suggest_channel', ['name' => '<script>', 'private' => false]],
            ['suggest_channel', ['name' => 'team', 'private' => true, 'member_ids' => [$stranger->id]]],
            ['suggest_channel_topic', ['channel' => $limited->slug, 'topic' => 'Mine now']],
            ['suggest_punch', ['action' => 'delete']],
            ['suggest_punch', []],
        ];

        foreach ($refused as [$tool, $input]) {
            $this->model->calls($tool, $input);
            $this->ask($this->member, 'Do it');
            $this->assertStringContainsString('"error"', $this->model->lastResult(), json_encode([$tool, $input]));
        }
        $this->assertDatabaseCount('assistant_actions', 0);
    }

    public function test_a_suggestion_is_used_once_by_its_own_person_and_in_time(): void
    {
        $this->turnOn();
        $this->model->calls('suggest_punch', ['action' => 'check_in']);
        $ref = $this->suggested($this->member, 'Clock me in')['ref'];

        foreach (['confirm', 'cancel', 'result'] as $verb) {
            $this->as($this->owner)->postJson($this->url("actions/{$ref}/{$verb}"), ['ok' => true])->assertNotFound();
        }
        $this->as($this->member)->postJson($this->url("actions/{$ref}/result"), ['ok' => true])->assertConflict();
        $this->postJson($this->url("actions/{$ref}/confirm"))->assertOk()->assertJsonPath('action.status', 'confirmed');
        $this->postJson($this->url("actions/{$ref}/confirm"))->assertConflict();
        $this->postJson($this->url("actions/{$ref}/result"), ['ok' => true, 'message' => 'Checked in'])->assertOk()->assertJsonPath('action.status', 'done');
        $this->assertDatabaseHas('audit_events', ['action' => 'assistant.action_confirmed', 'actor_id' => $this->member->id]);
        // Confirming is not doing: the app does it, through the punch endpoint.
        $this->assertDatabaseCount('attendance_days', 0);

        $this->model->calls('suggest_punch', ['action' => 'check_in']);
        $late = $this->suggested($this->member, 'Clock me in')['ref'];
        $this->travel(31)->minutes();
        $this->postJson($this->url("actions/{$late}/confirm"))->assertConflict();

        $this->model->calls('suggest_punch', ['action' => 'check_in']);
        $dropped = $this->suggested($this->member, 'Clock me in')['ref'];
        $this->postJson($this->url("actions/{$dropped}/cancel"))->assertOk()->assertJsonPath('action.status', 'cancelled');
        $this->postJson($this->url("actions/{$dropped}/confirm"))->assertConflict();
    }

    public function test_the_next_answer_knows_what_became_of_a_suggestion(): void
    {
        $this->turnOn();
        $this->model->calls('suggest_punch', ['action' => 'check_in'])->says('Ready to confirm.');
        $events = $this->ask($this->member, 'Clock me in');
        $ref = collect($events)->firstWhere('type', 'action')['action']['ref'];
        $this->postJson($this->url("actions/{$ref}/cancel"))->assertOk();

        $this->ask($this->member, 'And now?', $events[0]['conversation']['ref']);

        $history = end($this->model->asked)->history;
        $this->assertSame(['user', 'assistant', 'user'], array_column($history, 'role'));
        $this->assertStringContainsString('Check in: the person cancelled it', $history[2]['text']);
        $this->assertStringEndsWith('And now?', $history[2]['text']);
    }

    public function test_one_answer_can_only_suggest_a_few_things(): void
    {
        $this->turnOn();
        for ($i = 0; $i < 8; $i++) {
            $this->model->calls('suggest_status', ['status_text' => "Status {$i}"]);
        }
        $this->ask($this->member, 'Many');

        $this->assertDatabaseCount('assistant_actions', config('smackchat.assistant.max_actions'));
    }

    // ---- keeping and deleting --------------------------------------------------------------------

    public function test_old_conversations_go_and_the_person_can_take_theirs_along(): void
    {
        $this->turnOn();
        $this->model->says('Hello Grace.');
        $this->ask($this->member, 'Old question');

        $this->as($this->member)->getJson('/api/me/export')->assertOk()
            ->assertJsonPath('assistant_conversations.0.messages.0.text', 'Old question')
            ->assertJsonPath('assistant_conversations.0.messages.1.text', 'Hello Grace.');

        $this->travel(80)->days();
        $this->ask($this->colleague, 'New question');
        $this->travel(15)->days();
        $this->artisan('smackchat:prune-history')->assertSuccessful();
        $this->assertSame([$this->colleague->id], AssistantConversation::query()->pluck('user_id')->all());

        $this->colleague->delete();
        $this->assertDatabaseCount('assistant_messages', 0);
        $this->assertDatabaseMissing('assistant_usage', ['user_id' => $this->colleague->id]);
    }

    // ---- helpers ---------------------------------------------------------------------------------

    /** Every table but the assistant's own and the framework's, as text. */
    private function everythingElse(): string
    {
        $skip = ['assistant_', 'cache', 'sessions', 'migrations', 'jobs', 'job_batches', 'failed_jobs'];

        return collect(Schema::getTables(Schema::getCurrentSchemaName()))
            ->pluck('name')
            ->reject(fn (string $table) => collect($skip)->contains(fn (string $start) => str_starts_with($table, $start)))
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->get()])
            ->toJson();
    }

    private function join(string $name, string $role = WorkspaceMember::MEMBER): User
    {
        $user = User::factory()->create(['name' => $name]);
        WorkspaceMember::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $user->id, 'role' => $role]);

        return $user;
    }

    private function memberRow(User $user): WorkspaceMember
    {
        return WorkspaceMember::query()->where('workspace_id', $this->workspace->id)->where('user_id', $user->id)->sole();
    }

    private function leaveType(Workspace $workspace, ?float $days = null): LeaveType
    {
        $type = LeaveType::query()->create(['workspace_id' => $workspace->id, 'name' => 'Annual leave', 'counting' => 'working', 'active' => true, 'first_year' => 2026]);
        if ($days !== null) {
            $type->quotas()->create(['scope_key' => 0, 'from_year' => 2026, 'mode' => 'days', 'units' => (int) ($days * 2), 'carry_units' => 0]);
        }

        return $type;
    }

    private function pendingLeave(User $user, LeaveType $type, string $start, string $end, ?string $reason = null): LeaveRequest
    {
        return LeaveRequest::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $user->id, 'leave_type_id' => $type->id, 'start_date' => $start, 'end_date' => $end, 'status' => LeaveRequest::PENDING, 'reason' => $reason]);
    }

    /** @return array<string, mixed> */
    private function suggestedBy(User $user, string $tool, array $input): array
    {
        $this->model->calls($tool, $input)->says('Ready.');

        return $this->suggested($user, 'Please');
    }

    /** @param  list<User>  $people */
    private function channel(string $name, array $people): Channel
    {
        $channel = Channel::query()->create(['workspace_id' => $this->workspace->id, 'name' => $name, 'slug' => $name, 'type' => Channel::PRIVATE, 'created_by' => $this->owner->id]);
        $channel->members()->sync(collect($people)->pluck('id'));

        return $channel;
    }

    private function checkedIn(User $user, array $more = []): AttendanceDay
    {
        return AttendanceDay::query()->create([
            'workspace_id' => $this->workspace->id, 'user_id' => $user->id, 'work_date' => '2026-11-11', 'status' => 'open', 'check_in_at' => '2026-11-11 05:00:00', ...$more,
        ]);
    }

    private function as(User $user): self
    {
        return $this->actingAs($user, 'sanctum');
    }

    private function url(string $path = ''): string
    {
        return rtrim("/api/workspaces/{$this->workspace->slug}/assistant/{$path}", '/');
    }

    private function settings(array $change = []): array
    {
        return ['enabled' => true, 'provider' => 'claude', 'model' => 'claude-opus-5-6', 'daily_messages' => 50, 'api_key' => self::KEY, ...$change];
    }

    private function turnOn(?Workspace $workspace = null, array $change = []): void
    {
        AssistantSetting::query()->create([
            'workspace_id' => ($workspace ?? $this->workspace)->id, 'enabled' => true, 'provider' => 'claude', 'model' => 'claude-opus-5-6',
            'daily_messages' => 50, 'api_keys' => ['claude' => self::KEY], ...$change,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function ask(User $user, string $text, ?string $conversation = null): array
    {
        // Many questions in one test are not what the limit per minute is about.
        $this->withoutMiddleware(ThrottleRequests::class);
        $answer = $this->as($user)->postJson($this->url('messages'), ['text' => $text, 'conversation' => $conversation])->assertOk()->streamedContent();

        return array_map(fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), explode("\n", trim($answer)));
    }

    /** @return array<string, mixed> */
    private function suggested(User $user, string $text, ?array $message = null): array
    {
        if ($message) {
            $this->model->calls('suggest_message', $message)->says('Ready.');
        }

        return collect($this->ask($user, $text))->firstWhere('type', 'action')['action'];
    }
}

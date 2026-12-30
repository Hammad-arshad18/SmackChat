<?php

namespace Tests\Feature;

use App\Models\Notice;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AblyPublisher;
use App\Services\Notices;
use App\Services\WorkspaceProvisioner;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Everything to decide on in one list, and how people are told about it. */
class ApprovalsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private User $worker;

    private Workspace $workspace;

    /** @var object{live: array<int, array{int, array<string, mixed>}>, all: array<int, string>} */
    private object $heard;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-28 08:00:00');
        Storage::fake('local');
        $this->owner = User::factory()->create(['name' => 'Ada Lovelace']);
        $this->manager = User::factory()->create(['name' => 'Nadia Karim']);
        $this->worker = User::factory()->create(['name' => 'Grace Hopper']);
        $provisioner = app(WorkspaceProvisioner::class);
        $this->workspace = $provisioner->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        $provisioner->admit($this->workspace, $this->manager, 'member');
        $provisioner->admit($this->workspace, $this->worker, 'member');

        $this->heard = (object) ['live' => [], 'all' => []];
        $this->app->instance(AblyPublisher::class, new class($this->heard) extends AblyPublisher
        {
            public function __construct(private object $heard) {}

            public function publishNotice(int $workspaceId, int $userId, array $notice): void
            {
                $this->heard->live[] = [$userId, $notice];
            }

            public function publishWorkspace(int|string $workspaceId, string $event, array $payload = []): void
            {
                $this->heard->all[] = $event;
            }
        });

        $this->as($this->owner, 'PUT', 'supplies/settings', ['enabled' => true, 'approver_id' => $this->manager->id])->assertOk();
        $this->as($this->owner, 'PUT', 'payroll/settings', ['enabled' => true, 'rules' => ['receipt_required' => false]])->assertOk();
    }

    public function test_every_kind_is_in_one_list_for_whoever_decides_on_it(): void
    {
        $this->askForAll();

        // Leave and money go to the owner here, supplies to the manager.
        $this->assertSame(['leave', 'expense'], $this->kinds($this->owner));
        $this->assertSame(['supplies'], $this->kinds($this->manager));
        $this->assertSame([], $this->kinds($this->worker));

        $this->give($this->manager, [Permissions::PAYROLL_REQUESTS]);
        $this->assertSame(['expense', 'supplies'], $this->kinds($this->manager));
        $items = $this->as($this->manager, 'GET', 'approvals')->json('items');
        $this->assertSame([12500, 'Coffee'], [$items[0]['data']['amount'], $items[1]['data']['items'][0]['name']]);
        $this->assertTrue($items[1]['data']['can']['decide']);
    }

    public function test_the_menu_counts_them_and_shows_the_page_only_to_people_who_decide(): void
    {
        $this->assertSame(['shown' => true, 'waiting' => 0], $this->menu($this->owner));
        $this->assertSame(['shown' => true, 'waiting' => 0], $this->menu($this->manager));
        $this->assertSame(['shown' => false, 'waiting' => 0], $this->menu($this->worker));

        $this->askForAll();
        $this->assertSame([2, 1, 0], array_map(fn (User $person) => $this->menu($person)['waiting'], [$this->owner, $this->manager, $this->worker]));

        // Approving leave for one person is enough to need the page.
        WorkspaceMember::query()->where('user_id', $this->owner->id)->update(['leave_approver_id' => $this->worker->id]);
        $this->assertSame(['shown' => true, 'waiting' => 0], $this->menu($this->worker));
    }

    public function test_what_was_decided_moves_to_the_other_list_of_whoever_decided_it(): void
    {
        [$leave, $expense, $supply] = $this->askForAll();
        $this->as($this->owner, 'POST', "leave/requests/{$leave}/decide", ['approve' => true, 'over_days' => 0])->assertOk();
        $this->travel(1)->minutes();
        $this->as($this->owner, 'POST', "payroll/expenses/{$expense}/decide", ['approve' => false])->assertOk();
        $this->as($this->manager, 'POST', "supplies/{$supply}/decide", ['approve' => true])->assertOk();

        // The owner may issue and pay, so the approved supplies are next for them. Not for the manager.
        $this->assertSame(['supplies'], $this->kinds($this->owner));
        $this->assertSame([], $this->kinds($this->manager));
        $this->assertSame(['expense', 'leave'], $this->kinds($this->owner, 'decided'));
        $this->assertSame(['supplies'], $this->kinds($this->manager, 'decided'));
        $this->assertSame([], $this->kinds($this->worker, 'decided'));

        // Someone who may no longer see a kind does not find it here either.
        $this->as($this->owner, 'PUT', 'supplies/settings', ['approver_id' => null])->assertOk();
        $this->assertSame([], $this->kinds($this->manager, 'decided'));
    }

    public function test_a_kind_that_is_turned_off_is_not_in_the_list(): void
    {
        $this->askForAll();
        $this->as($this->owner, 'PUT', 'supplies/settings', ['enabled' => false])->assertOk();
        $this->as($this->owner, 'PUT', 'payroll/settings', ['enabled' => false])->assertOk();
        $this->assertSame(['leave'], $this->kinds($this->owner));
        $this->assertSame([], $this->kinds($this->manager));
    }

    public function test_each_person_is_told_live_on_their_own_channel_and_finds_it_in_the_bell(): void
    {
        [, , $supply] = $this->askForAll();
        $this->assertSame([
            [$this->owner->id, 'Grace Hopper asked for leave'],
            [$this->owner->id, 'Grace Hopper sent a request to payroll'],
            [$this->manager->id, 'Grace Hopper asked for office supplies'],
        ], array_map(fn (array $live) => [$live[0], $live[1]['body']], $this->heard->live));
        $this->assertSame("/w/{$this->workspace->slug}/approvals", $this->heard->live[0][1]['url']);

        $bell = $this->as($this->manager, 'GET', 'notices')->assertOk()->assertJsonPath('unread', 1)->assertJsonPath('notices.0.body', 'Grace Hopper asked for office supplies');
        $this->assertSame($bell->json('notices.0'), $this->heard->live[2][1]);
        $this->as($this->worker, 'GET', 'notices')->assertJsonPath('unread', 0)->assertJsonCount(0, 'notices');

        $this->as($this->manager, 'POST', "supplies/{$supply}/decide", ['approve' => true])->assertOk();
        $this->as($this->worker, 'GET', 'notices')->assertJsonPath('unread', 1)->assertJsonPath('notices.0.body', 'Your supplies request was approved');
        $this->as($this->worker, 'GET', 'members')->assertJsonPath('notices.unread', 1);
    }

    public function test_documents_people_add_wait_for_whoever_approves_them(): void
    {
        $this->give($this->manager, [Permissions::EMPLOYEES_APPROVE]);
        $this->heard->live = $this->heard->all = [];
        $add = fn (string $name) => $this->as($this->worker, 'POST', "employees/{$this->worker->id}/documents", ['file' => UploadedFile::fake()->create('visa-784-1990.pdf', 20), 'name' => $name, 'category' => 'visa'])->assertCreated()->json('document.id');
        [$first, $second] = [$add('Residence visa'), $add('Old visa')];

        // Once for the record, however many files. Never which document it is.
        $this->assertSame([[$this->owner->id, 'Grace Hopper added documents to approve'], [$this->manager->id, 'Grace Hopper added documents to approve']], array_map(fn (array $live) => [$live[0], $live[1]['body']], $this->heard->live));
        $this->assertSame("/w/{$this->workspace->slug}/approvals", $this->heard->live[0][1]['url']);
        $this->assertContains('hr.changed', $this->heard->all);
        $this->assertStringNotContainsStringIgnoringCase('visa', Notice::query()->get()->toJson());

        $this->assertSame(['document', 'document'], $this->kinds($this->manager));
        $this->assertSame([], $this->kinds($this->worker));
        $this->assertSame(['shown' => true, 'waiting' => 2], $this->menu($this->manager));
        $this->as($this->manager, 'GET', 'approvals')->assertJsonPath('items.0.data.name', 'Residence visa')->assertJsonPath('items.0.data.user.name', 'Grace Hopper')->assertJsonPath('items.0.data.can.decide', true);

        // Still one to look at, so the notice stays until the last is decided on.
        $this->as($this->manager, 'POST', "employees/{$this->worker->id}/documents/{$first}/decide", ['approve' => true])->assertOk();
        $this->assertSame(1, $this->as($this->owner, 'GET', 'notices')->json('unread'));
        $this->as($this->manager, 'POST', "employees/{$this->worker->id}/documents/{$second}/decide", ['approve' => false])->assertOk();
        $this->assertSame(0, $this->as($this->owner, 'GET', 'notices')->json('unread'));
        $this->assertSame(['A document you added was declined', 'A document you added was approved'], array_column($this->as($this->worker, 'GET', 'notices')->json('notices'), 'body'));

        // What was declined is gone, so only the approval is something that was decided.
        $this->assertSame(['document'], $this->kinds($this->manager, 'decided'));
        $this->assertSame([], $this->kinds($this->owner, 'decided'));
        $this->assertSame(['shown' => true, 'waiting' => 0], $this->menu($this->manager));
    }

    public function test_a_notice_is_published_where_only_its_person_can_listen(): void
    {
        $said = (object) ['channels' => []];
        $ably = new class($said) extends AblyPublisher
        {
            public function __construct(private object $said) {}

            protected function send(int|string $workspaceId, string $channel, string $event, array $payload): void
            {
                $this->said->channels[] = [$channel, $event];
            }
        };
        $ably->publishNotice($this->workspace->id, $this->owner->id, ['id' => 1]);
        [$channel, $event] = $said->channels[0];

        $this->assertSame('notice', $event);
        $this->assertSame(['subscribe'], $ably->capability($this->owner, $this->workspace)[$channel]);
        $this->assertArrayNotHasKey($channel, $ably->capability($this->manager, $this->workspace));
    }

    public function test_what_is_settled_is_no_longer_new_for_anyone_who_was_asked(): void
    {
        $this->give($this->manager, [Permissions::PAYROLL_REQUESTS]);
        [$leave, $expense] = $this->askForAll();
        $unread = fn (User $person) => $this->as($person, 'GET', 'notices')->json('unread');
        $this->assertSame([2, 2], [$unread($this->owner), $unread($this->manager)]);

        // The owner decides, so the manager has nothing to look at.
        $this->as($this->owner, 'POST', "payroll/expenses/{$expense}/decide", ['approve' => true])->assertOk();
        $this->assertSame([1, 1], [$unread($this->owner), $unread($this->manager)]);
        $this->as($this->worker, 'POST', "leave/requests/{$leave}/cancel")->assertOk();
        $this->as($this->owner, 'GET', 'notices')->assertJsonPath('unread', 1)->assertJsonPath('notices.0.body', 'Grace Hopper cancelled their leave');
    }

    public function test_the_bell_is_read_one_by_one_or_all_at_once_and_only_by_its_owner(): void
    {
        $this->askForAll();
        $ids = Notice::query()->where('user_id', $this->owner->id)->pluck('id');
        $this->as($this->worker, 'POST', 'notices/read', ['ids' => $ids->all()])->assertOk();
        $this->as($this->owner, 'POST', 'notices/read', ['ids' => [$ids[0]]])->assertOk()->assertJsonPath('unread', 1);
        $this->as($this->owner, 'POST', 'notices/read')->assertOk()->assertJsonPath('unread', 0);
        $this->assertSame(1, Notice::query()->whereNull('read_at')->count());

        $this->actingAs(User::factory()->create())->getJson("/api/workspaces/{$this->workspace->slug}/notices")->assertForbidden();
    }

    public function test_many_people_are_told_with_one_event_that_says_nothing(): void
    {
        $people = User::factory()->count(26)->create()->each(fn (User $person) => app(WorkspaceProvisioner::class)->admit($this->workspace, $person, 'member'));
        $this->heard->all = [];
        app(Notices::class)->send($this->workspace, $people->modelKeys(), ['type' => 'payroll', 'title' => 'Northwind', 'body' => 'Your payslip is ready', 'url' => '/x', 'tag' => 'smack-payroll-1']);
        $this->assertSame([[], ['notices.changed']], [$this->heard->live, $this->heard->all]);
        $this->assertSame(26, Notice::query()->count());
    }

    public function test_old_notices_are_deleted(): void
    {
        $this->askForAll();
        $this->travel(61)->days();
        Artisan::call('smackchat:prune-history');
        $this->assertSame(0, Notice::query()->count());
    }

    /** @return array{int, int, string} leave, an expense and supplies, a minute after each other */
    private function askForAll(): array
    {
        $type = $this->as($this->owner, 'POST', 'leave/types', ['name' => 'Annual', 'counting' => 'working', 'quota_days' => 20, 'carry_days' => 0, 'first_year' => 2026])->json('types.0.id');
        $this->heard->live = [];
        $leave = $this->as($this->worker, 'POST', 'leave/requests', ['leave_type_id' => $type, 'start_date' => '2026-12-30', 'end_date' => '2026-12-30'])->assertCreated()->json('request.id');
        $this->travel(1)->minutes();
        $expense = $this->as($this->worker, 'POST', 'payroll/expenses', ['category' => 'Travel', 'spent_on' => '2026-12-27', 'currency' => 'AED', 'amount' => 12500])->assertCreated()->json('expense.id');
        $this->travel(1)->minutes();
        $supply = $this->as($this->worker, 'POST', 'supplies', ['items' => [['name' => 'Coffee', 'quantity' => 2]]])->assertCreated()->json('request.ref');

        return [$leave, $expense, $supply];
    }

    /** @return list<string> */
    private function kinds(User $person, string $show = 'waiting'): array
    {
        return array_column($this->as($person, 'GET', 'approvals?show='.$show)->assertOk()->json('items'), 'kind');
    }

    /** @return array{shown: bool, waiting: int} */
    private function menu(User $person): array
    {
        return $this->as($person, 'GET', 'members')->assertOk()->json('approvals');
    }

    /** @param  list<string>  $permissions */
    private function give(User $person, array $permissions): void
    {
        $this->as($this->owner, 'PUT', "members/{$person->id}/permissions", ['permissions' => $permissions])->assertOk();
    }

    /** @param  array<string, mixed>  $data */
    private function as(User $person, string $method, string $path, array $data = []): TestResponse
    {
        return $this->actingAs($person)->json($method, "/api/workspaces/{$this->workspace->slug}/{$path}", $data);
    }
}

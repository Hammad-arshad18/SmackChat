<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\EmployeeDocument;
use App\Models\EmployeeRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\WorkspaceProvisioner;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Employee details, photos and documents, and who may touch them. */
class EmployeeRecordsTest extends TestCase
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

        Storage::fake('local');
        [$this->owner, $this->admin, $this->hr, $this->worker] = User::factory()->count(4)->create()->all();
        $provisioner = app(WorkspaceProvisioner::class);
        $this->workspace = $provisioner->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        $provisioner->admit($this->workspace, $this->admin, 'admin');
        $provisioner->admit($this->workspace, $this->hr, 'member');
        $provisioner->admit($this->workspace, $this->worker, 'member');
    }

    public function test_an_admin_and_someone_given_access_can_edit_details(): void
    {
        $this->actingAs($this->admin)->putJson($this->url($this->worker), ['department' => 'Design', 'employee_number' => 'NW-7'])
            ->assertOk()->assertJsonPath('employee.department', 'Design');

        $this->actingAs($this->hr)->putJson($this->url($this->worker), ['department' => 'Sales'])->assertForbidden();
        $this->give(Permissions::EMPLOYEES_EDIT);
        $this->actingAs($this->hr)->putJson($this->url($this->worker), [
            'name' => 'Grace B. Hopper', 'title' => 'Engineer', 'manager_id' => $this->owner->id, 'hired_on' => '2024-02-29', 'date_of_birth' => '1990-12-09',
            'passport_number' => 'P1234567', 'passport_expires_on' => '2030-01-31',
        ])->assertOk()
            ->assertJsonPath('employee.name', 'Grace B. Hopper')
            ->assertJsonPath('employee.department', 'Design')
            ->assertJsonPath('employee.hired_on', '2024-02-29')
            ->assertJsonPath('employee.passport_number', 'P1234567');

        // An empty field is cleared, and only what was sent changes.
        $this->actingAs($this->hr)->putJson($this->url($this->worker), ['department' => ''])
            ->assertOk()->assertJsonPath('employee.department', null)->assertJsonPath('employee.employee_number', 'NW-7');
        $this->assertSame(1, EmployeeRecord::query()->count());
    }

    public function test_seeing_details_does_not_allow_changing_them_or_opening_documents(): void
    {
        $id = $this->upload($this->admin)->assertCreated()->json('document.id');
        $this->give(Permissions::EMPLOYEES_VIEW);
        $this->actingAs($this->hr);

        $this->getJson($this->url($this->worker))->assertOk()
            ->assertJsonPath('can', ['edit' => false, 'edit_account' => false, 'fields' => [], 'documents' => false, 'add_documents' => [], 'documents_wait' => true])
            ->assertJsonCount(0, 'documents');
        $this->getJson($this->url())->assertOk()->assertJsonPath('employees.0.documents', null);
        $this->putJson($this->url($this->worker), ['department' => 'Sales'])->assertForbidden();
        $this->postJson($this->url($this->worker, 'photo'), ['avatar' => UploadedFile::fake()->image('me.png')])->assertForbidden();
        $this->deleteJson($this->url($this->worker, 'photo'))->assertForbidden();
        $this->getJson($this->url($this->worker, "documents/{$id}"))->assertForbidden();
        $this->deleteJson($this->url($this->worker, "documents/{$id}"))->assertForbidden();
        $this->upload($this->hr)->assertForbidden();
    }

    public function test_a_member_reads_only_their_own_details(): void
    {
        $this->actingAs($this->admin)->putJson($this->url($this->worker), ['national_id' => '784-1990'])->assertOk();
        $this->upload($this->admin)->assertCreated();
        $this->actingAs($this->worker);

        $this->getJson($this->url())->assertForbidden();
        $this->getJson($this->url($this->hr))->assertForbidden();
        $this->getJson($this->url($this->worker))->assertOk()->assertJsonPath('employee.national_id', '784-1990')->assertJsonCount(0, 'documents');
        $this->getJson('/api/me/export')->assertOk()->assertJsonPath('employee_details.0.national_id', '784-1990');
    }

    public function test_everyone_keeps_part_of_their_own_details_and_the_important_ones_are_locked(): void
    {
        $this->actingAs($this->admin)->putJson($this->url($this->worker), ['legal_name' => 'Grace Brewster Hopper', 'national_id' => '784-1990', 'employee_number' => 'NW-7'])
            ->assertOk()->assertJsonPath('can.fields', EmployeeRecord::FIELDS);
        $this->actingAs($this->worker);

        $own = [
            'gender' => 'female', 'marital_status' => 'married', 'nationality' => 'American',
            'phone' => '+971 50 000 0000', 'personal_email' => 'grace@home.test', 'address' => 'Marina 1',
            'emergency_name' => 'Vincent', 'emergency_relation' => 'Husband', 'emergency_phone' => '+971 50 111 1111',
            'national_id' => '784-2026', 'passport_number' => 'P-SECRET', 'visa_number' => 'V-1',
            'national_id_expires_on' => '2028-01-31', 'passport_expires_on' => '2036-01-31', 'visa_expires_on' => '2028-02-29',
        ];
        $this->assertSame(EmployeeRecord::OWN_FIELDS, array_keys($own));
        $saved = $this->putJson($this->url($this->worker), ['title' => 'Engineer', ...$own])->assertOk()
            ->assertJsonPath('employee.title', 'Engineer')
            ->assertJsonPath('employee.legal_name', 'Grace Brewster Hopper')
            ->assertJsonPath('can', ['edit' => false, 'edit_account' => true, 'fields' => EmployeeRecord::OWN_FIELDS, 'documents' => false, 'add_documents' => EmployeeDocument::CATEGORIES, 'documents_wait' => true]);
        $this->assertSame($own, array_intersect_key($saved->json('employee'), $own));
        $this->assertSame(['title', ...array_keys($own)], AuditEvent::query()->where('actor_id', $this->worker->id)->where('action', 'employee.updated')->sole()->metadata['fields']);
        $this->assertStringNotContainsString('P-SECRET', AuditEvent::query()->get()->toJson().json_encode(DB::table('employee_records')->get()));
        $this->postJson($this->url($this->worker, 'photo'), ['avatar' => UploadedFile::fake()->image('me.png')])->assertOk();

        // One locked detail refuses the whole request, even to empty it.
        foreach (array_diff(EmployeeRecord::FIELDS, EmployeeRecord::OWN_FIELDS) as $field) {
            $this->putJson($this->url($this->worker), [$field => null, 'phone' => '1'])->assertForbidden();
        }
        $this->getJson($this->url($this->worker))->assertJsonPath('employee.employee_number', 'NW-7')->assertJsonPath('employee.phone', $own['phone']);

        // Only their own.
        $this->putJson($this->url($this->hr), ['phone' => '1'])->assertForbidden();
        $this->postJson($this->url($this->hr, 'photo'), ['avatar' => UploadedFile::fake()->image('x.png')])->assertForbidden();
    }

    public function test_private_numbers_are_encrypted_and_never_in_the_directory_or_the_audit_log(): void
    {
        $this->actingAs($this->owner)->putJson($this->url($this->worker), [
            'national_id' => '784-SECRET', 'passport_number' => 'P-SECRET', 'visa_number' => 'V-SECRET', 'address' => 'SECRET street', 'department' => 'Design',
        ])->assertOk();

        $this->assertStringNotContainsString('SECRET', json_encode(DB::table('employee_records')->get()));
        $this->assertStringNotContainsString('SECRET', $this->getJson($this->url())->assertOk()->assertJsonFragment(['department' => 'Design'])->getContent());
        $this->assertStringNotContainsString('SECRET', AuditEvent::query()->get()->toJson());
        $this->assertSame(
            ['department', 'address', 'national_id', 'passport_number', 'visa_number'],
            AuditEvent::query()->where('action', 'employee.updated')->firstOrFail()->metadata['fields'],
        );

        // Saving the same thing again is not a change.
        $this->putJson($this->url($this->worker), ['national_id' => '784-SECRET'])->assertOk();
        $this->assertSame(1, AuditEvent::query()->where('action', 'employee.updated')->count());
    }

    public function test_wrong_details_are_refused(): void
    {
        $this->actingAs($this->owner)->putJson($this->url($this->hr), ['employee_number' => 'NW-1'])->assertOk();
        $stranger = User::factory()->create();

        foreach ([
            ['employee_number' => 'NW-1'], ['manager_id' => $this->worker->id], ['manager_id' => $stranger->id], ['hired_on' => '31/12/2025'],
            ['date_of_birth' => now()->addDay()->toDateString()], ['employment_type' => 'boss'], ['personal_email' => 'nope'], ['name' => ''],
        ] as $wrong) {
            $this->putJson($this->url($this->worker), $wrong)->assertUnprocessable();
        }

        // Keeping your own number is not a clash, and the email people sign in with cannot be changed here.
        $this->putJson($this->url($this->hr), ['employee_number' => 'NW-1', 'email' => 'taken@over.test'])->assertOk()->assertJsonPath('employee.email', $this->hr->email);
        $this->getJson($this->url($stranger))->assertNotFound();
    }

    public function test_a_photo_can_be_changed_for_someone_else(): void
    {
        $this->give(Permissions::EMPLOYEES_EDIT);
        $this->actingAs($this->hr)->postJson($this->url($this->worker, 'photo'), ['avatar' => UploadedFile::fake()->create('virus.pdf', 5)])->assertUnprocessable();
        $this->postJson($this->url($this->worker, 'photo'), ['avatar' => UploadedFile::fake()->image('grace.png')])->assertOk();
        $path = $this->worker->fresh()->avatar_path;
        Storage::disk('local')->assertExists($path);
        $this->actingAs($this->worker)->get($this->worker->fresh()->avatarUrl())->assertOk();

        $this->actingAs($this->hr)->deleteJson($this->url($this->worker, 'photo'))->assertOk()->assertJsonPath('employee.avatar_url', null);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_one_workspace_cannot_rename_someone_who_is_also_in_another(): void
    {
        $other = app(WorkspaceProvisioner::class)->create(User::factory()->create(), 'Southwind', 'Asia/Dubai');
        app(WorkspaceProvisioner::class)->admit($other, $this->worker, 'member');
        $this->actingAs($this->owner)->putJson($this->url($this->worker), ['department' => 'Design', 'name' => $this->worker->name])
            ->assertOk()->assertJsonPath('can.edit_account', false);

        $this->putJson($this->url($this->worker), ['name' => 'Someone Else'])->assertForbidden();
        $this->postJson($this->url($this->worker, 'photo'), ['avatar' => UploadedFile::fake()->image('x.png')])->assertForbidden();
        $this->deleteJson($this->url($this->worker, 'photo'))->assertForbidden();
        $this->assertNotSame('Someone Else', $this->worker->fresh()->name);

        // Each workspace has its own record.
        $this->actingAs($other->owner)->getJson("/api/workspaces/{$other->slug}/employees/{$this->worker->id}")->assertOk()->assertJsonPath('employee.department', null);
    }

    public function test_documents_are_uploaded_opened_and_deleted(): void
    {
        $this->give(Permissions::EMPLOYEES_DOCUMENTS, Permissions::EMPLOYEES_APPROVE);
        $id = $this->upload($this->hr, ['expires_on' => '2027-03-01'])->assertCreated()->assertJsonPath('document.uploaded_by', $this->hr->name)->json('document.id');
        $path = EmployeeDocument::query()->findOrFail($id)->path;
        Storage::disk('local')->assertExists($path);
        $this->getJson($this->url($this->worker))->assertJsonPath('documents.0.name', 'Passport copy')->assertJsonMissing(['path' => $path]);
        $this->getJson($this->url())->assertJsonFragment(['next_expiry' => ['label' => 'Passport copy', 'date' => '2027-03-01']]);

        $opened = $this->get($this->url($this->worker, "documents/{$id}"))->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $opened->headers->get('Cache-Control'));

        $this->deleteJson($this->url($this->worker, "documents/{$id}"))->assertOk();
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(
            ['employee.document_added', 'employee.document_opened', 'employee.document_removed'],
            AuditEvent::query()->where('action', 'like', 'employee.document%')->orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_what_people_hand_in_waits_and_they_can_open_it_and_take_it_back(): void
    {
        foreach (['passport', 'contract', 'certificate'] as $category) {
            $this->upload($this->worker, ['category' => $category, 'expires_on' => '2027-03-01'])->assertCreated()
                ->assertJsonPath('document.status', 'waiting')
                ->assertJsonPath('document.can', ['open' => true, 'withdraw' => true, 'delete' => false]);
        }
        [$first, $second] = EmployeeDocument::query()->orderBy('id')->get()->all();
        $this->getJson($this->url($this->worker))->assertOk()->assertJsonCount(3, 'documents')->assertJsonPath('to_approve', 0);
        $this->get($this->url($this->worker, "documents/{$first->id}"))->assertOk();

        // Not for anyone else's record, also not with access to the details alone.
        $this->give(Permissions::EMPLOYEES_EDIT);
        $this->upload($this->hr)->assertForbidden();
        $this->getJson($this->url($this->worker))->assertJsonPath('can.add_documents', []);

        // Not in the record yet: no count, no date to watch, and nobody who handles documents sees it.
        $this->give(Permissions::EMPLOYEES_DOCUMENTS);
        $this->getJson($this->url($this->worker))->assertJsonCount(0, 'documents')->assertJsonPath('to_approve', 0);
        $this->getJson($this->url($this->worker, "documents/{$first->id}"))->assertForbidden();
        $this->deleteJson($this->url($this->worker, "documents/{$first->id}"))->assertForbidden();
        $this->postJson($this->url($this->worker, "documents/{$first->id}/decide"), ['approve' => true])->assertForbidden();
        $row = collect($this->getJson($this->url())->json('employees'))->firstWhere('user_id', $this->worker->id);
        $this->assertSame(0, $row['documents']);
        $this->assertNull($row['next_expiry']);
        // An admin is not asked either: the owner names who approves.
        $this->actingAs($this->admin)->getJson($this->url($this->worker))->assertJsonCount(0, 'documents')->assertJsonPath('to_approve', 0);
        $this->actingAs($this->owner)->getJson($this->url($this->worker))->assertJsonCount(0, 'documents')->assertJsonPath('to_approve', 3);

        $this->actingAs($this->worker)->deleteJson($this->url($this->worker, "documents/{$first->id}"))->assertOk();
        Storage::disk('local')->assertMissing($first->path);
        Storage::disk('local')->assertExists($second->path);
        $this->assertDatabaseMissing('employee_documents', ['id' => $first->id]);
        $this->actingAs($this->owner)->postJson($this->url($this->worker, "documents/{$first->id}/decide"), ['approve' => true])->assertConflict();
    }

    public function test_an_approved_document_joins_the_record_and_a_declined_one_is_deleted(): void
    {
        $this->give(Permissions::EMPLOYEES_APPROVE);
        $kept = $this->upload($this->worker, ['expires_on' => '2027-03-01'])->json('document.id');
        $gone = $this->upload($this->worker, ['category' => 'certificate'])->json('document.id');
        $path = EmployeeDocument::query()->findOrFail($gone)->path;

        // Whoever approves opens it first, without access to the record.
        $this->actingAs($this->hr)->get($this->url($this->worker, "documents/{$kept}"))->assertOk();
        $this->postJson($this->url($this->worker, "documents/{$kept}/decide"), [])->assertUnprocessable();
        $this->postJson($this->url($this->hr, "documents/{$kept}/decide"), ['approve' => true])->assertConflict();
        $this->postJson($this->url($this->worker, "documents/{$kept}/decide"), ['approve' => true])->assertOk()->assertJsonPath('document.status', 'approved');
        $this->postJson($this->url($this->worker, "documents/{$kept}/decide"), ['approve' => false])->assertConflict();
        $this->postJson($this->url($this->worker, "documents/{$gone}/decide"), ['approve' => false])->assertOk();
        $this->postJson($this->url($this->worker, "documents/{$gone}/decide"), ['approve' => true])->assertConflict();
        Storage::disk('local')->assertMissing($path);
        $this->assertSame([$kept], EmployeeDocument::query()->pluck('id')->all());
        // In the record it is for the people who handle documents, and no longer for whoever approved it.
        $this->getJson($this->url($this->worker, "documents/{$kept}"))->assertForbidden();

        // It is in their own record, so they still see and open it. Deleting it is no longer theirs.
        $this->actingAs($this->worker)->getJson($this->url($this->worker))->assertJsonCount(1, 'documents')
            ->assertJsonPath('documents.0.status', 'approved')
            ->assertJsonPath('documents.0.can', ['open' => true, 'withdraw' => false, 'delete' => false]);
        $this->get($this->url($this->worker, "documents/{$kept}"))->assertOk();
        $this->deleteJson($this->url($this->worker, "documents/{$kept}"))->assertConflict();
        $this->assertModelExists(EmployeeDocument::query()->findOrFail($kept));
        $this->actingAs($this->admin)->getJson($this->url($this->worker))->assertJsonCount(1, 'documents')->assertJsonPath('documents.0.status', 'approved');
        $this->getJson($this->url())->assertJsonFragment(['next_expiry' => ['label' => 'Passport copy', 'date' => '2027-03-01']]);

        $this->assertSame(
            ['employee.document_added', 'employee.document_added', 'employee.document_opened', 'employee.document_approved', 'employee.document_declined', 'employee.document_opened'],
            AuditEvent::query()->where('action', 'like', 'employee.document%')->orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_only_whoever_approves_documents_adds_them_without_being_asked(): void
    {
        $this->upload($this->owner)->assertCreated()->assertJsonPath('document.status', 'approved');
        // An admin and someone who handles documents put them into anyone's record, and wait like everyone.
        $this->upload($this->admin)->assertCreated()->assertJsonPath('document.status', 'waiting');
        $this->give(Permissions::EMPLOYEES_DOCUMENTS);
        $mine = $this->upload($this->hr)->assertCreated()->assertJsonPath('document.status', 'waiting')->json('document.id');
        $this->getJson($this->url($this->worker))->assertJsonCount(2, 'documents')->assertJsonPath('documents.0.id', $mine)->assertJsonPath('documents.1.status', 'approved');
        // The person it is about reads their record, whoever added to it. What still waits is not in it, and nothing in it is theirs to delete.
        $ownerAdded = EmployeeDocument::query()->where('uploaded_by', $this->owner->id)->value('id');
        $this->actingAs($this->worker)->getJson($this->url($this->worker))->assertJsonCount(1, 'documents')
            ->assertJsonPath('documents.0.id', $ownerAdded)
            ->assertJsonPath('documents.0.can', ['open' => true, 'withdraw' => false, 'delete' => false]);
        $this->get($this->url($this->worker, "documents/{$ownerAdded}"))->assertOk();
        $this->deleteJson($this->url($this->worker, "documents/{$ownerAdded}"))->assertConflict();
        $this->getJson($this->url($this->worker, "documents/{$mine}"))->assertForbidden();
        $this->deleteJson($this->url($this->worker, "documents/{$mine}"))->assertForbidden();
        // Nobody else's record opens that way.
        $this->actingAs($this->admin)->postJson($this->url($this->hr, 'documents'), ['file' => UploadedFile::fake()->create('note.pdf', 20), 'name' => 'Note', 'category' => 'other'])->assertCreated();
        $this->actingAs($this->worker)->getJson($this->url($this->worker, "documents/{$ownerAdded}"))->assertOk();
        $this->getJson($this->url($this->hr))->assertForbidden();

        $this->give(Permissions::EMPLOYEES_DOCUMENTS, Permissions::EMPLOYEES_APPROVE);
        $this->upload($this->hr)->assertCreated()->assertJsonPath('document.status', 'approved');

        // Nobody but the owner decides on a document about themself.
        $about = $this->actingAs($this->admin)->postJson($this->url($this->hr, 'documents'), ['file' => UploadedFile::fake()->create('warning.pdf', 20), 'name' => 'Warning', 'category' => 'other'])->assertCreated()->json('document.id');
        $this->actingAs($this->hr)->getJson($this->url($this->hr))->assertJsonPath('to_approve', 0)->assertJsonMissing(['name' => 'Warning']);
        $this->getJson($this->url($this->hr, "documents/{$about}"))->assertForbidden();
        $this->postJson($this->url($this->hr, "documents/{$about}/decide"), ['approve' => true])->assertForbidden();
        $this->actingAs($this->owner)->postJson($this->url($this->hr, "documents/{$about}/decide"), ['approve' => true])->assertOk();
    }

    public function test_a_batch_of_documents_is_not_slowed_down_and_too_many_waiting_are_refused(): void
    {
        for ($sent = 0; $sent < 40; $sent++) {
            $this->upload($this->worker)->assertCreated();
        }
        $this->upload($this->worker)->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertSame(40, EmployeeDocument::query()->count());
        $this->assertCount(40, Storage::disk('local')->allFiles());
    }

    public function test_what_someone_handed_in_goes_when_they_leave_and_what_was_added_about_them_waits(): void
    {
        $own = EmployeeDocument::query()->findOrFail($this->upload($this->worker)->json('document.id'));
        $about = EmployeeDocument::query()->findOrFail($this->upload($this->admin)->json('document.id'));
        $this->actingAs($this->owner)->deleteJson("/api/workspaces/{$this->workspace->slug}/members/{$this->worker->id}")->assertOk();

        $this->assertSame([$about->id], EmployeeDocument::query()->pluck('id')->all());
        Storage::disk('local')->assertMissing($own->path);
        Storage::disk('local')->assertExists($about->path);
    }

    public function test_only_safe_document_types_are_taken_and_office_files_are_downloaded(): void
    {
        foreach (['page.html', 'shell.php', 'image.svg', 'archive.zip', 'noextension'] as $name) {
            $this->upload($this->owner, ['file' => UploadedFile::fake()->create($name, 5)])->assertUnprocessable();
        }
        $this->upload($this->owner, ['file' => UploadedFile::fake()->create('big.pdf', 10241)])->assertUnprocessable();
        $this->upload($this->owner, ['file' => null])->assertUnprocessable();

        // Served as what its name says, never as what is inside.
        $id = $this->upload($this->owner, ['file' => UploadedFile::fake()->createWithContent('letter.docx', '<script>alert(1)</script>')])->assertCreated()->json('document.id');
        $response = $this->get($this->url($this->worker, "documents/{$id}"))->assertOk();
        $this->assertStringStartsWith('attachment', $response->headers->get('Content-Disposition'));
        $this->assertStringNotContainsString('html', $response->headers->get('Content-Type'));
    }

    public function test_a_document_is_only_found_under_its_own_person_and_workspace(): void
    {
        $id = $this->upload($this->owner)->assertCreated()->json('document.id');
        $this->getJson($this->url($this->hr, "documents/{$id}"))->assertNotFound();

        $otherOwner = User::factory()->create();
        $other = app(WorkspaceProvisioner::class)->create($otherOwner, 'Southwind', 'Asia/Dubai');
        app(WorkspaceProvisioner::class)->admit($other, $this->worker, 'member');
        $this->actingAs($otherOwner)->getJson("/api/workspaces/{$other->slug}/employees/{$this->worker->id}/documents/{$id}")->assertNotFound();
        $this->deleteJson("/api/workspaces/{$other->slug}/employees/{$this->worker->id}/documents/{$id}")->assertNotFound();
        $this->assertModelExists(EmployeeDocument::query()->findOrFail($id));
    }

    public function test_a_record_stays_with_the_company_when_someone_is_removed_and_goes_with_their_account(): void
    {
        $id = $this->upload($this->owner)->assertCreated()->json('document.id');
        $path = EmployeeDocument::query()->findOrFail($id)->path;
        $this->deleteJson("/api/workspaces/{$this->workspace->slug}/members/{$this->worker->id}")->assertOk();
        $this->getJson($this->url($this->worker))->assertNotFound();
        $this->getJson($this->url($this->worker, "documents/{$id}"))->assertNotFound();
        Storage::disk('local')->assertExists($path);

        app(WorkspaceProvisioner::class)->admit($this->workspace, $this->worker, 'member');
        $this->getJson($this->url($this->worker))->assertOk()->assertJsonCount(1, 'documents');

        $this->actingAs($this->worker)->deleteJson('/api/me', ['password' => 'password'])->assertOk();
        $this->assertDatabaseCount('employee_documents', 0);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_the_people_list_gives_a_token_for_the_address_bar(): void
    {
        $members = collect($this->actingAs($this->owner)->getJson("/api/workspaces/{$this->workspace->slug}/members")->json('members'))->keyBy('id');
        $this->assertSame(OpaqueId::encode($this->worker->id), $members[$this->worker->id]['ref']);
    }

    private function upload(User $as, array $with = []): TestResponse
    {
        return $this->actingAs($as)->postJson($this->url($this->worker, 'documents'), [
            'file' => UploadedFile::fake()->create('passport.pdf', 20, 'application/pdf'), 'name' => 'Passport copy', 'category' => 'passport', ...$with,
        ]);
    }

    private function give(string ...$permissions): void
    {
        WorkspaceMember::query()->where('workspace_id', $this->workspace->id)->where('user_id', $this->hr->id)->firstOrFail()->update(['permissions' => $permissions]);
    }

    private function url(?User $user = null, string $path = ''): string
    {
        return rtrim("/api/workspaces/{$this->workspace->slug}/employees/{$user?->id}/{$path}", '/');
    }
}

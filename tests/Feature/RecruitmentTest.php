<?php

namespace Tests\Feature;

use App\Mail\CandidateMail;
use App\Mail\InvitationMail;
use App\Models\AssistantSetting;
use App\Models\AuditEvent;
use App\Models\Candidate;
use App\Models\CandidateFile;
use App\Models\EmployeeDocument;
use App\Models\EmployeeRecord;
use App\Models\Invitation;
use App\Models\JobApplication;
use App\Models\Notice;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AblyPublisher;
use App\Services\Recruitment\RecruitmentWriter;
use App\Services\WebPushNotifier;
use App\Services\WorkspaceProvisioner;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\Support\ScriptedModel;
use Tests\TestCase;

/** Recruitment, from an opening to the day the candidate works here. It is Monday 28 December 2026, noon in Dubai. */
class RecruitmentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $recruiter;

    private User $engineer;

    private User $worker;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-28 08:00:00');
        Storage::fake('local');
        Mail::fake();
        $this->owner = User::factory()->create(['name' => 'Ada Lovelace']);
        $this->recruiter = User::factory()->create(['name' => 'Nadia Karim', 'email' => 'nadia@northwind.test']);
        $this->engineer = User::factory()->create(['name' => 'Linus Berg']);
        $this->worker = User::factory()->create(['name' => 'Grace Hopper']);
        $provisioner = app(WorkspaceProvisioner::class);
        $this->workspace = $provisioner->create($this->owner, 'Northwind Studio', 'Asia/Dubai');
        foreach ([$this->recruiter, $this->engineer, $this->worker] as $person) {
            $provisioner->admit($this->workspace, $person, 'member');
        }
        $this->set(['enabled' => true, 'currency' => 'AED'])->assertOk();
        $this->give($this->recruiter, [Permissions::RECRUITMENT_MANAGE, Permissions::PEOPLE_INVITE]);
    }

    public function test_it_is_off_at_first_and_turning_it_off_loses_nothing(): void
    {
        $opening = $this->opening();
        $this->set(['enabled' => false])->assertOk();

        $this->as($this->owner)->getJson($this->url('recruitment/openings'))->assertNotFound();
        $this->as($this->owner)->getJson($this->url("recruitment/openings/{$opening}"))->assertNotFound();
        $this->as($this->owner)->postJson($this->url('recruitment/candidates'), ['name' => 'Sam'])->assertNotFound();
        $this->as($this->owner)->getJson($this->url('recruitment/interviews'))->assertNotFound();
        $this->as($this->worker)->getJson($this->url('members'))->assertOk()->assertJsonPath('recruitment', ['enabled' => false, 'sees' => false, 'mine' => 0, 'waiting' => 0]);
        $this->as($this->worker)->getJson($this->url('recruitment/settings'))->assertForbidden();

        $this->set(['enabled' => true])->assertOk()->assertJsonPath('openings', 1);
        $this->as($this->owner)->getJson($this->url("recruitment/openings/{$opening}"))->assertOk();
    }

    public function test_a_candidate_goes_from_applied_to_working_here(): void
    {
        $opening = $this->opening(['department' => 'Engineering', 'employment_type' => 'full_time']);
        $added = $this->candidate($opening, ['name' => 'Sam Rivera', 'email' => 'Sam@Example.com', 'phone' => '+971 50 111 2222', 'source' => 'linkedin'])->assertCreated();
        $candidate = $added->json('candidate.ref');
        $application = $added->json('candidate.applications.0.ref');
        $this->as($this->recruiter)->post($this->url("recruitment/candidates/{$candidate}/files"), ['kind' => 'cv', 'file' => $this->pdf('sam.pdf'), 'text' => 'Ten years of Laravel.'], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('candidate.files.0.readable', true);

        $this->step($application, 'move', ['stage' => 'shortlisted'])->assertOk()->assertJsonPath('application.stage', 'shortlisted');
        $interview = $this->step($application, 'interviews', ['starts_at' => '2026-12-30 10:00', 'kind' => 'video', 'place' => 'https://meet.example/x', 'panel' => [$this->engineer->id]])
            ->assertCreated()->assertJsonPath('interview.starts_at', '2026-12-30T06:00:00+00:00')->json('interview.ref');
        $this->show($application)->assertJsonPath('application.stage', 'interview');

        $this->as($this->engineer)->postJson($this->url("recruitment/interviews/{$interview}/feedback"), ['rating' => 4, 'feedback' => 'Strong on queues.'])
            ->assertOk()->assertJsonPath('interview.status', 'done');
        $this->step($application, 'offer', ['title' => 'Senior engineer', 'start_on' => '2027-02-01'])->assertOk()
            ->assertJsonPath('application.stage', 'offer')->assertJsonPath('application.offer.status', 'made')->assertJsonMissingPath('application.offer.amount');
        $this->step($application, 'offer/answer', ['status' => 'accepted'])->assertOk();

        $this->step($application, 'hire')->assertOk()->assertJsonPath('application.stage', 'hired')->assertJsonPath('application.hire', 'invited');
        Mail::assertSent(InvitationMail::class, fn (InvitationMail $mail) => $mail->hasTo('sam@example.com'));
        $this->as($this->owner)->getJson($this->url("recruitment/openings/{$opening}"))->assertJsonPath('opening.status', 'filled');

        $token = Invitation::query()->where('email', 'sam@example.com')->value('token');
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/invitations/{$token}/accept", ['name' => 'Sam Rivera', 'password' => 'correct horse battery', 'password_confirmation' => 'correct horse battery'])->assertSuccessful();

        $sam = User::query()->where('email', 'sam@example.com')->firstOrFail();
        $this->assertSame('Senior engineer', $sam->title);
        $record = EmployeeRecord::query()->where('user_id', $sam->id)->firstOrFail();
        $this->assertSame(['Engineering', 'full_time', '2027-02-01', '+971 50 111 2222'], [$record->department, $record->employment_type, $record->hired_on->toDateString(), $record->phone]);
        $cv = EmployeeDocument::query()->where('user_id', $sam->id)->firstOrFail();
        // Like any document someone puts into a record: it waits, because the recruiter does not approve documents.
        $this->assertSame(['cv', EmployeeDocument::WAITING, 'sam.pdf', $this->recruiter->id], [$cv->category, $cv->status, $cv->original_name, $cv->uploaded_by]);
        Storage::disk('local')->assertExists($cv->path);
        $this->assertNotSame(CandidateFile::query()->value('path'), $cv->path);
        $this->show($application)->assertJsonPath('application.hire', 'joined');
        $this->as($this->recruiter)->getJson($this->url("recruitment/candidates/{$candidate}"))->assertOk()->assertJsonPath('candidate.can.delete', false);
    }

    public function test_someone_who_was_hired_never_finds_their_own_candidacy(): void
    {
        $opening = $this->opening();
        // A colleague applies with the address they sign in with.
        $added = $this->candidate($opening, ['name' => 'Grace Hopper', 'email' => $this->worker->email])->assertCreated();
        $candidate = $added->json('candidate.ref');
        $application = $added->json('candidate.applications.0.ref');
        $interview = $this->step($application, 'interviews', ['starts_at' => '2026-12-30 10:00', 'kind' => 'onsite', 'panel' => [$this->engineer->id]])->assertCreated()->json('interview.ref');
        $this->step($application, 'interviews', ['starts_at' => '2026-12-31 10:00', 'kind' => 'onsite', 'panel' => [$this->worker->id]])->assertUnprocessable()->assertJsonValidationErrors('panel');
        $this->give($this->worker, [Permissions::RECRUITMENT_MANAGE]);

        $this->as($this->worker)->getJson($this->url('recruitment/candidates'))->assertOk()->assertJsonPath('total', 0);
        $this->as($this->worker)->getJson($this->url("recruitment/candidates/{$candidate}"))->assertNotFound();
        $this->as($this->worker)->getJson($this->url("recruitment/applications/{$application}"))->assertNotFound();
        $this->as($this->worker)->getJson($this->url("recruitment/interviews/{$interview}"))->assertNotFound();
        $this->as($this->worker)->getJson($this->url('recruitment/interviews?of=all'))->assertOk()->assertJsonCount(0, 'interviews');
        // The opening they applied for is not there for them: an empty list beside a count would say that someone is hidden.
        $this->as($this->worker)->getJson($this->url("recruitment/openings/{$opening}"))->assertNotFound();
        $this->as($this->worker)->deleteJson($this->url("recruitment/openings/{$opening}"))->assertNotFound();
        $this->as($this->worker)->getJson($this->url('recruitment/openings'))->assertOk()->assertJsonCount(0, 'openings');
        $this->as($this->owner)->putJson($this->url("members/{$this->worker->id}/permissions"), ['permissions' => [Permissions::RECRUITMENT_MANAGE, Permissions::RECRUITMENT_SETUP]])->assertOk();
        $this->as($this->worker)->getJson($this->url('recruitment/settings'))->assertOk()->assertJsonPath('candidates', 0)->assertJsonPath('openings', 0);
        // Nor does another candidate's email tell them: their own address is refused before anything is looked up.
        $other = $this->candidate($this->opening(['title' => 'Other']), ['name' => 'Kim Lee', 'email' => 'kim@example.com'])->json('candidate.ref');
        $this->as($this->worker)->putJson($this->url("recruitment/candidates/{$other}"), ['email' => $this->worker->email])->assertUnprocessable()->assertJsonPath('message', 'You cannot add yourself as a candidate.');
        $this->as($this->worker)->postJson($this->url('recruitment/candidates'), ['name' => 'Me', 'email' => $this->worker->email])->assertUnprocessable();
        $this->as($this->worker)->getJson('/api/me/export')->assertOk()->assertDontSee('recruitment')->assertDontSee('candidate');

        // Hired without an invite: they work here already.
        $this->step($application, 'offer', [])->assertOk();
        $this->step($application, 'hire')->assertOk()->assertJsonPath('application.hire', 'joined');
        Mail::assertNotSent(InvitationMail::class);
        $this->assertSame($this->worker->id, Candidate::query()->value('user_id'));
        // Their record is not recruitment's to write: someone who only recruits puts nothing into it.
        $this->assertSame(0, EmployeeRecord::query()->where('user_id', $this->worker->id)->count());
        $this->assertSame(0, EmployeeDocument::query()->count());
    }

    public function test_an_interviewer_sees_the_cv_and_their_own_feedback_and_nothing_else(): void
    {
        $this->give($this->worker, []);
        $opening = $this->opening();
        $added = $this->candidate($opening, ['name' => 'Sam Rivera', 'email' => 'sam@example.com', 'phone' => '+971 50 111 2222', 'notes' => 'Asked for a lot'])->assertCreated();
        $candidate = $added->json('candidate.ref');
        $application = $added->json('candidate.applications.0.ref');
        $file = $this->as($this->recruiter)->post($this->url("recruitment/candidates/{$candidate}/files"), ['kind' => 'cv', 'file' => $this->pdf('sam.pdf')], ['Accept' => 'application/json'])->assertCreated()->json('candidate.files.0.ref');
        $interview = $this->step($application, 'interviews', ['starts_at' => '2026-12-27 10:00', 'kind' => 'phone', 'panel' => [$this->engineer->id, $this->worker->id]])->assertCreated()->json('interview.ref');

        $this->as($this->engineer)->getJson($this->url('members'))->assertJsonPath('recruitment', ['enabled' => true, 'sees' => false, 'mine' => 1, 'waiting' => 1]);
        $mine = $this->as($this->engineer)->getJson($this->url('recruitment/interviews'))->assertOk()->assertJsonCount(1, 'interviews');
        $mine->assertJsonPath('interviews.0.candidate.name', 'Sam Rivera')->assertJsonPath('interviews.0.application', null)
            ->assertDontSee('sam@example.com')->assertDontSee('111 2222')->assertDontSee('Asked for a lot');
        $this->as($this->engineer)->get($this->url("recruitment/candidates/{$candidate}/files/{$file}"))->assertOk();
        foreach (['recruitment/openings', "recruitment/candidates/{$candidate}", "recruitment/applications/{$application}", 'recruitment/interviews?of=all', 'recruitment/candidates'] as $closed) {
            $this->as($this->engineer)->getJson($this->url($closed))->assertForbidden();
        }
        // Someone who interviews nobody has nothing here.
        $this->as($this->owner)->putJson($this->url("recruitment/interviews/{$interview}"), ['panel' => [$this->engineer->id]])->assertOk();
        $this->as($this->worker)->getJson($this->url("recruitment/interviews/{$interview}"))->assertNotFound();
        $this->as($this->worker)->get($this->url("recruitment/candidates/{$candidate}/files/{$file}"))->assertNotFound();
        $this->as($this->worker)->postJson($this->url("recruitment/interviews/{$interview}/feedback"), ['rating' => 1, 'feedback' => 'No'])->assertNotFound();

        // What the others thought shows once they said what they think themself.
        $this->as($this->owner)->putJson($this->url("recruitment/interviews/{$interview}"), ['panel' => [$this->engineer->id, $this->recruiter->id]])->assertOk();
        $this->as($this->recruiter)->postJson($this->url("recruitment/interviews/{$interview}/feedback"), ['rating' => 2, 'feedback' => 'Vague on testing'])->assertOk();
        $this->as($this->engineer)->getJson($this->url("recruitment/interviews/{$interview}"))->assertOk()->assertDontSee('Vague on testing')
            ->assertJsonPath('interview.panel.0.user.name', 'Nadia Karim')->assertJsonMissingPath('interview.panel.0.rating');
        $this->as($this->engineer)->postJson($this->url("recruitment/interviews/{$interview}/feedback"), ['rating' => 3, 'feedback' => 'Fine'])->assertOk()
            ->assertSee('Vague on testing')->assertJsonPath('interview.status', 'done');
        $this->as($this->engineer)->getJson($this->url('members'))->assertJsonPath('recruitment.waiting', 0);
    }

    public function test_an_offer_amount_is_only_for_people_the_owner_named(): void
    {
        $application = $this->candidate($this->opening(), ['name' => 'Sam Rivera', 'email' => 'sam@example.com'])->json('candidate.applications.0.ref');
        $this->as($this->owner)->patchJson($this->url("members/{$this->engineer->id}"), ['role' => 'admin'])->assertOk();

        $this->step($application, 'offer', ['title' => 'Engineer', 'amount' => 1850000, 'currency' => 'AED', 'basis' => 'month'])->assertForbidden();
        $this->step($application, 'offer', ['title' => 'Engineer', 'amount' => 1850000, 'currency' => 'AED', 'basis' => 'month'], $this->owner)->assertOk()
            ->assertJsonPath('application.offer.amount', 1850000)->assertJsonPath('application.can.amounts', true);
        // Without the amount in the request, the one that is there stays.
        $this->step($application, 'offer', ['title' => 'Senior engineer'])->assertOk()->assertJsonMissingPath('application.offer.amount')->assertDontSee('1850000');
        $this->show($application, $this->engineer)->assertOk()->assertJsonMissingPath('application.offer.amount')->assertDontSee('1850000');
        $this->show($application, $this->owner)->assertJsonPath('application.offer.amount', 1850000)->assertJsonPath('application.offer.title', 'Senior engineer');

        $this->assertStringNotContainsString('1850000', (string) DB::table('job_applications')->value('offer_amount'));
        $this->assertStringNotContainsString('1850000', AuditEvent::query()->get()->toJson());
    }

    public function test_hiring_takes_the_permission_to_invite_and_revoking_the_invite_takes_it_back(): void
    {
        $opening = $this->opening();
        $application = $this->candidate($opening, ['name' => 'Sam Rivera', 'email' => 'sam@example.com'])->json('candidate.applications.0.ref');
        $second = $this->candidate($opening, ['name' => 'Kim Lee', 'email' => 'kim@example.com'])->json('candidate.applications.0.ref');
        $this->step($application, 'hire')->assertStatus(409);
        $this->step($application, 'offer', [])->assertOk();
        $this->step($second, 'offer', [])->assertOk();

        $this->give($this->recruiter, [Permissions::RECRUITMENT_MANAGE]);
        $this->show($application)->assertJsonPath('application.can.hire', false);
        $this->step($application, 'hire')->assertForbidden();
        $this->give($this->recruiter, [Permissions::RECRUITMENT_MANAGE, Permissions::PEOPLE_INVITE]);
        $this->step($application, 'hire')->assertOk();
        // The one position has someone.
        $this->step($second, 'hire')->assertStatus(409);
        $this->step($application, 'move', ['stage' => 'interview'])->assertStatus(409);

        $invite = Invitation::query()->where('email', 'sam@example.com')->firstOrFail();
        $this->as($this->recruiter)->deleteJson($this->url("invitations/{$invite->id}"))->assertOk();
        $this->show($application)->assertJsonPath('application.stage', 'offer')->assertJsonPath('application.hire', null);
        $this->as($this->recruiter)->getJson($this->url("recruitment/openings/{$opening}"))->assertJsonPath('opening.status', 'open');

        // An invite that ran out is sent again.
        $this->step($application, 'hire')->assertOk();
        $this->travel(15)->days();
        $this->show($application)->assertJsonPath('application.hire', 'expired')->assertJsonPath('application.can.hire', true);
        $this->step($application, 'hire')->assertOk()->assertJsonPath('application.hire', 'invited');
        $this->assertSame(1, JobApplication::query()->where('stage', 'hired')->count());
    }

    public function test_one_profile_for_each_person_with_an_application_for_each_opening(): void
    {
        $first = $this->opening(['title' => 'Designer']);
        $second = $this->opening(['title' => 'Art director']);
        $candidate = $this->candidate($first, ['name' => 'Sam Rivera', 'email' => 'sam@example.com'])->assertCreated()->json('candidate.ref');
        $again = $this->candidate($second, ['name' => 'Samuel R.', 'email' => 'SAM@example.com'])->assertOk()->assertJsonPath('known', true);
        $again->assertJsonPath('candidate.ref', $candidate)->assertJsonPath('candidate.name', 'Sam Rivera')->assertJsonCount(2, 'candidate.applications');
        // Again for the same opening, as a batch of CVs does: nothing new, and no error.
        $this->candidate($second, ['name' => 'Sam', 'email' => 'sam@example.com'])->assertOk()->assertJsonPath('known', true)->assertJsonCount(2, 'candidate.applications');
        $this->as($this->recruiter)->postJson($this->url('recruitment/applications'), ['candidate' => $candidate, 'opening' => $second])->assertStatus(409);
        $this->assertSame(1, Candidate::query()->count());

        $application = $again->json('candidate.applications.0.ref');
        $this->step($application, 'end', ['stage' => 'rejected', 'reason' => 'Portfolio too thin'])->assertOk()->assertJsonPath('application.can.restore', true);
        $this->step($application, 'move', ['stage' => 'offer'])->assertStatus(409);
        $this->step($application, 'restore')->assertOk()->assertJsonPath('application.stage', 'applied')->assertJsonPath('application.reason', null);

        $this->as($this->recruiter)->postJson($this->url('recruitment/applications/bulk'), ['applications' => $again->json('candidate.applications.*.ref'), 'stage' => 'shortlisted'])
            ->assertOk()->assertExactJson(['done' => 2, 'skipped' => 0]);
        $this->as($this->recruiter)->getJson($this->url('recruitment/candidates?q=rivera'))->assertOk()->assertJsonPath('total', 1)->assertJsonPath('candidates.0.applications.0.stage', 'shortlisted');
    }

    public function test_the_candidate_is_mailed_what_the_recruiter_wrote_with_a_calendar_file(): void
    {
        $application = $this->candidate($this->opening(), ['name' => 'Sam Rivera', 'email' => 'sam@example.com'])->json('candidate.applications.0.ref');
        $mail = ['subject' => 'Your interview', 'body' => "Dear Sam,\n\nSee you on Wednesday."];
        $interview = $this->step($application, 'interviews', ['starts_at' => '2026-12-30 10:00', 'minutes' => 30, 'kind' => 'onsite', 'place' => 'Marina Plaza, 4th floor', 'panel' => [$this->engineer->id], 'email' => $mail])
            ->assertCreated()->json('interview.ref');

        Mail::assertSent(CandidateMail::class, function (CandidateMail $sent) {
            $this->assertTrue($sent->hasTo('sam@example.com') && $sent->hasReplyTo('nadia@northwind.test') && $sent->hasSubject('Your interview'));
            $this->assertStringContainsString('DTSTART:20261230T060000Z', (string) $sent->calendar);
            $this->assertStringContainsString('DTEND:20261230T063000Z', (string) $sent->calendar);
            $this->assertStringContainsString('SUMMARY:Interview with Northwind Studio: Backend engineer', (string) $sent->calendar);
            // The candidate's entry does not say who else is in the building.
            $this->assertStringNotContainsString('Linus', (string) $sent->calendar);

            return true;
        });
        $ics = $this->as($this->engineer)->get($this->url("recruitment/interviews/{$interview}/ics"))->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=utf-8');
        $this->assertStringContainsString('SUMMARY:Interview: Sam Rivera (Backend engineer)', $ics->getContent());

        // Without an email the candidate is told another way, and with emails off nothing goes out.
        $this->step($application, 'end', ['stage' => 'rejected'])->assertOk();
        Mail::assertSent(CandidateMail::class, 1);
        $this->step($application, 'restore')->assertOk();
        $this->set(['email_candidates' => false])->assertOk();
        $this->step($application, 'end', ['stage' => 'rejected', 'email' => ['subject' => 'Thank you', 'body' => 'Not this time.']])->assertOk()->assertJsonPath('application.can.email', false);
        Mail::assertSent(CandidateMail::class, 1);
    }

    public function test_tock_reads_a_cv_without_who_it_is_about(): void
    {
        $opening = $this->opening(['requirements' => 'Five years of Laravel. Queues.']);
        $added = $this->candidate($opening, ['name' => 'Sam Rivera', 'email' => 'sam.rivera@example.com', 'location' => 'Sharjah']);
        $candidate = $added->json('candidate.ref');
        $application = $added->json('candidate.applications.0.ref');
        $this->step($application, 'screen')->assertUnprocessable();
        AssistantSetting::query()->updateOrCreate(['workspace_id' => $this->workspace->id], ['enabled' => true, 'provider' => 'claude', 'model' => 'claude-haiku-5-5', 'daily_messages' => 50, 'api_keys' => ['claude' => 'sk-test']]);
        $model = ScriptedModel::install();
        $this->step($application, 'screen')->assertUnprocessable()->assertJsonPath('message', 'There is no CV here that can be read as text. Add one as a PDF with text in it, or as a Word file (.docx).');

        $cv = "SAM RIVERA\nsam.rivera@example.com | +971 50 111 2222 | linkedin.com/in/samrivera | Sharjah\nDate of birth: 6 May 1990\nNationality: Spanish\n"
            ."Tel: 050-7778888.\nPortfolio: samrivera.dev and @samrivera\nMarital status\nDivorced\nMale\n\nAcme, 2016 - 2024, a business in Dubai\nRivera built queues in Laravel for eight years.";
        $this->as($this->recruiter)->post($this->url("recruitment/candidates/{$candidate}/files"), ['kind' => 'cv', 'file' => $this->pdf('cv.pdf'), 'text' => $cv], ['Accept' => 'application/json'])->assertCreated();
        $model->calls('rate_candidate', ['summary' => '{candidate} has built queues for eight years.', 'strengths' => ['Laravel for eight years'], 'gaps' => [], 'rating' => 4]);

        $this->step($application, 'screen')->assertOk()->assertJsonPath('application.match', 4)
            ->assertJsonPath('application.screening.summary', 'Sam Rivera has built queues for eight years.')->assertJsonPath('application.stage', 'applied');
        $said = $model->asked[0]->system.$model->asked[0]->history[0]['text'];
        foreach (['Sam', 'SAM', 'Rivera', 'example.com', '111 2222', '7778888', 'samrivera', 'Sharjah', '1990', 'Spanish', 'Divorced', 'Male'] as $private) {
            $this->assertStringNotContainsString($private, $said);
        }
        $this->assertStringContainsString('{candidate} built queues in Laravel for eight years.', $said);
        // When someone worked somewhere is not a phone number, and a place is not taken out of the middle of a word.
        $this->assertStringContainsString('Acme, 2016 - 2024, a business in Dubai', $said);
        $this->assertStringContainsString('Five years of Laravel', $said);
        $this->assertDatabaseHas('assistant_usage', ['user_id' => $this->recruiter->id, 'messages' => 1]);
        $this->assertStringNotContainsString('queues', (string) DB::table('job_applications')->value('screening'));
        $this->assertStringNotContainsString('Laravel', (string) DB::table('candidate_files')->value('text'));
    }

    public function test_a_word_cv_is_read_here_and_files_are_checked(): void
    {
        $candidate = $this->candidate($this->opening(), ['name' => 'Sam Rivera'])->json('candidate.ref');
        $path = tempnam(sys_get_temp_dir(), 'cv');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<w:document><w:body><w:p><w:r><w:t>Ten years</w:t></w:r><w:r><w:t xml:space="preserve"> of R&amp;D</w:t></w:r></w:p><w:p><w:r><w:t>Madrid</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $this->as($this->recruiter)->post($this->url("recruitment/candidates/{$candidate}/files"), ['kind' => 'cv', 'file' => new UploadedFile($path, 'cv.docx', null, null, true), 'text' => 'ignored'], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('candidate.files.0.readable', true);
        $this->assertSame("Ten years of R&D\nMadrid", CandidateFile::query()->firstOrFail()->text);

        $this->as($this->recruiter)->post($this->url("recruitment/candidates/{$candidate}/files"), ['file' => UploadedFile::fake()->createWithContent('cv.pdf', 'MZ not a pdf')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->as($this->recruiter)->post($this->url("recruitment/candidates/{$candidate}/files"), ['file' => UploadedFile::fake()->create('cv.exe', 10)], ['Accept' => 'application/json'])->assertUnprocessable();

        // A file sent without saying so is not the CV: interviewers and the AI do not get it.
        $this->as($this->recruiter)->post($this->url("recruitment/candidates/{$candidate}/files"), ['file' => $this->pdf('reference.pdf')], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('candidate.files.1.kind', 'other');

        $file = CandidateFile::query()->firstOrFail();
        $this->as($this->recruiter)->deleteJson($this->url("recruitment/candidates/{$candidate}/files/".$this->as($this->recruiter)->getJson($this->url("recruitment/candidates/{$candidate}"))->json('candidate.files.0.ref')))->assertOk();
        Storage::disk('local')->assertMissing($file->path);
    }

    public function test_candidates_nobody_hired_are_deleted_with_their_files_after_the_time_the_company_chose(): void
    {
        $opening = $this->opening(['positions' => 3]);
        $rejected = $this->candidate($opening, ['name' => 'Old Rejected', 'email' => 'old@example.com']);
        $this->as($this->recruiter)->post($this->url('recruitment/candidates/'.$rejected->json('candidate.ref').'/files'), ['kind' => 'cv', 'file' => $this->pdf('old.pdf')], ['Accept' => 'application/json'])->assertCreated();
        $path = CandidateFile::query()->value('path');
        $this->step($rejected->json('candidate.applications.0.ref'), 'end', ['stage' => 'rejected'])->assertOk();
        $this->candidate($opening, ['name' => 'Still Considered', 'email' => 'still@example.com'])->assertCreated();
        $hired = $this->candidate($opening, ['name' => 'Was Hired', 'email' => 'hired@example.com'])->json('candidate.applications.0.ref');
        $this->step($hired, 'offer', [])->assertOk();
        $this->step($hired, 'hire')->assertOk();

        $this->travel(11)->months();
        $this->artisan('smackchat:prune-candidates')->assertSuccessful();
        $this->assertSame(3, Candidate::query()->count());
        $this->travel(2)->months();
        $this->artisan('smackchat:prune-candidates')->assertSuccessful();
        $this->assertSame(['Still Considered', 'Was Hired'], Candidate::query()->orderBy('id')->pluck('name')->all());
        Storage::disk('local')->assertMissing($path);

        $this->set(['keep_months' => null])->assertOk();
        $this->step($this->refOf('Still Considered'), 'end', ['stage' => 'withdrawn'])->assertOk();
        $this->travel(5)->years();
        $this->artisan('smackchat:prune-candidates')->assertSuccessful();
        $this->assertSame(2, Candidate::query()->count());
    }

    public function test_interviewers_are_told_and_no_push_event_or_log_says_who_or_what(): void
    {
        $told = [];
        $this->mock(WebPushNotifier::class)->shouldReceive('tell')->andReturnUsing(function (int $id, array $payload) use (&$told) {
            $told[] = [$id, $payload['body']];
        });
        $heard = [];
        $this->app->instance(AblyPublisher::class, Mockery::mock(AblyPublisher::class)->shouldIgnoreMissing()->shouldReceive('announce')->andReturnUsing(function (...$said) use (&$heard) {
            $heard[] = $said[1];
        })->getMock());

        $application = $this->candidate($this->opening(), ['name' => 'Sam Rivera', 'email' => 'sam@example.com', 'notes' => 'Secret note'])->json('candidate.applications.0.ref');
        $interview = $this->step($application, 'interviews', ['starts_at' => '2026-12-30 10:00', 'kind' => 'video', 'panel' => [$this->engineer->id, $this->worker->id]])->json('interview.ref');
        $this->as($this->recruiter)->putJson($this->url("recruitment/interviews/{$interview}"), ['starts_at' => '2026-12-31 11:00'])->assertOk();
        $this->as($this->engineer)->postJson($this->url("recruitment/interviews/{$interview}/feedback"), ['rating' => 1, 'feedback' => 'Secret feedback'])->assertOk();
        $this->as($this->recruiter)->postJson($this->url("recruitment/interviews/{$interview}/cancel"))->assertOk();
        $this->step($application, 'end', ['stage' => 'rejected', 'reason' => 'Secret reason'])->assertOk();

        $this->assertSame([
            [$this->engineer->id, 'Nadia Karim asked you to interview a candidate'],
            [$this->worker->id, 'Nadia Karim asked you to interview a candidate'],
            [$this->engineer->id, 'An interview you take part in has a new time'],
            [$this->worker->id, 'An interview you take part in has a new time'],
            [$this->recruiter->id, 'Linus Berg gave feedback on an interview'],
            [$this->engineer->id, 'An interview you were to take part in was cancelled'],
            [$this->worker->id, 'An interview you were to take part in was cancelled'],
        ], $told);
        $this->assertSame(['recruitment.changed'], array_values(array_unique($heard)));
        $everything = AuditEvent::query()->where('action', 'like', 'recruitment.%')->get()->toJson().Notice::query()->get()->toJson();
        foreach (['Sam', 'Rivera', 'sam@example.com', 'Secret', 'Backend'] as $private) {
            $this->assertStringNotContainsString($private, $everything);
        }
        foreach (['notes' => 'candidates', 'reason' => 'job_applications', 'feedback' => 'interview_panelists'] as $column => $table) {
            $this->assertStringNotContainsString('Secret', (string) DB::table($table)->value($column));
        }
    }

    public function test_leaving_and_deleting_an_account_take_what_belongs_to_them(): void
    {
        $opening = $this->opening();
        $application = $this->candidate($opening, ['name' => 'Sam Rivera', 'email' => 'sam@example.com'])->json('candidate.applications.0.ref');
        $interview = $this->step($application, 'interviews', ['starts_at' => '2026-12-30 10:00', 'kind' => 'video', 'panel' => [$this->engineer->id, $this->worker->id]])->json('interview.ref');
        $this->as($this->owner)->deleteJson($this->url("members/{$this->engineer->id}"))->assertOk();
        $this->show($application)->assertJsonCount(1, 'application.interviews.0.panel');

        // A colleague who was a candidate deletes their account: the profile and its file go too.
        $own = $this->candidate($opening, ['name' => 'Grace Hopper', 'email' => $this->worker->email]);
        $this->as($this->recruiter)->post($this->url('recruitment/candidates/'.$own->json('candidate.ref').'/files'), ['kind' => 'cv', 'file' => $this->pdf('grace.pdf')], ['Accept' => 'application/json'])->assertCreated();
        $path = CandidateFile::query()->value('path');
        $this->as($this->worker)->deleteJson('/api/me', ['password' => 'password'])->assertOk();
        $this->assertSame(['Sam Rivera'], Candidate::query()->pluck('name')->all());
        Storage::disk('local')->assertMissing($path);
        $this->show($application)->assertJsonCount(0, 'application.interviews.0.panel');
        $this->assertNotNull($interview);
    }

    public function test_deciding_on_a_candidate_closes_their_interviews_and_a_position_is_filled_once(): void
    {
        $opening = $this->opening(['positions' => 2]);
        $first = $this->candidate($opening, ['name' => 'Sam Rivera', 'email' => 'sam@example.com'])->json('candidate.applications.0.ref');
        $second = $this->candidate($opening, ['name' => 'Kim Lee', 'email' => 'kim@example.com'])->json('candidate.applications.0.ref');
        $past = $this->step($first, 'interviews', ['starts_at' => '2026-12-27 10:00', 'kind' => 'phone', 'panel' => [$this->engineer->id]])->json('interview.ref');
        $coming = $this->step($first, 'interviews', ['starts_at' => '2026-12-31 10:00', 'kind' => 'phone', 'panel' => [$this->engineer->id]])->json('interview.ref');
        $this->as($this->engineer)->getJson($this->url('members'))->assertJsonPath('recruitment.waiting', 1);

        $this->step($first, 'end', ['stage' => 'rejected'])->assertOk();
        $this->as($this->engineer)->getJson($this->url("recruitment/interviews/{$past}"))->assertJsonPath('interview.status', 'done')->assertJsonPath('interview.can.feedback', false);
        $this->as($this->engineer)->getJson($this->url("recruitment/interviews/{$coming}"))->assertJsonPath('interview.status', 'cancelled');
        $this->as($this->engineer)->getJson($this->url('members'))->assertJsonPath('recruitment.waiting', 0);
        $this->assertSame('An interview you were to take part in was cancelled', Notice::query()->where('user_id', $this->engineer->id)->latest('id')->value('body'));

        // An interviewer who left does not stand in the way of moving an interview, and one with nobody left to answer is over.
        $this->step($first, 'restore')->assertOk();
        $third = $this->step($first, 'interviews', ['starts_at' => '2026-12-31 12:00', 'kind' => 'phone', 'panel' => [$this->engineer->id, $this->worker->id]])->json('interview.ref');
        $this->as($this->engineer)->postJson($this->url("recruitment/interviews/{$third}/feedback"), ['rating' => 3, 'feedback' => 'Good'])->assertOk()->assertJsonPath('interview.status', 'scheduled');
        $this->as($this->owner)->deleteJson($this->url("members/{$this->engineer->id}"))->assertOk();
        $this->as($this->recruiter)->putJson($this->url("recruitment/interviews/{$third}"), ['starts_at' => '2027-01-02 09:00', 'panel' => [$this->engineer->id, $this->worker->id]])->assertOk()->assertJsonCount(2, 'interview.panel');
        $this->as($this->owner)->deleteJson($this->url("members/{$this->worker->id}"))->assertOk();
        $this->as($this->recruiter)->getJson($this->url("recruitment/interviews/{$third}"))->assertJsonPath('interview.status', 'done');

        // Two positions, one hired, then one position: nobody else is hired for it, whatever the opening is called.
        $this->step($first, 'offer', [])->assertOk();
        $this->step($second, 'offer', [])->assertOk();
        $this->step($first, 'hire')->assertOk();
        $this->as($this->recruiter)->postJson($this->url("recruitment/openings/{$opening}/status"), ['status' => 'on_hold'])->assertOk();
        $this->as($this->recruiter)->putJson($this->url("recruitment/openings/{$opening}"), ['positions' => 1])->assertOk();
        $this->step($second, 'hire')->assertStatus(409);
        // The invite went to this address.
        $this->as($this->recruiter)->putJson($this->url('recruitment/candidates/'.$this->as($this->recruiter)->getJson($this->url('recruitment/candidates?q=Sam'))->json('candidates.0.ref')), ['email' => 'other@example.com'])->assertUnprocessable();

        // A closed opening is over: its candidates are rejected, not moved along.
        $this->as($this->recruiter)->postJson($this->url("recruitment/openings/{$opening}/status"), ['status' => 'closed'])->assertOk();
        $this->step($second, 'move', ['stage' => 'interview'])->assertStatus(409);
        $this->step($second, 'interviews', ['starts_at' => '2027-01-02 09:00', 'kind' => 'phone', 'panel' => [$this->recruiter->id]])->assertStatus(409);
        $this->step($second, 'end', ['stage' => 'rejected'])->assertOk();
    }

    public function test_deleting_an_account_leaves_the_candidates_of_companies_it_was_never_in(): void
    {
        $this->candidate($this->opening(), ['name' => 'Vic Tim', 'email' => 'victim@example.com'])->assertCreated();
        // Someone else's company invites that address, opens the link itself and deletes the account.
        $stranger = User::factory()->create();
        $elsewhere = app(WorkspaceProvisioner::class)->create($stranger, 'Elsewhere', 'UTC');
        $account = User::factory()->create(['email' => 'victim@example.com']);
        app(WorkspaceProvisioner::class)->admit($elsewhere, $account, 'member');
        $this->as($account)->deleteJson('/api/me', ['password' => 'password'])->assertOk();

        $this->assertSame(['Vic Tim'], Candidate::query()->pluck('name')->all());
    }

    public function test_an_offer_is_emailed_with_its_letter_and_the_candidate_answers_from_the_email(): void
    {
        $told = [];
        $this->mock(WebPushNotifier::class)->shouldReceive('tell')->andReturnUsing(function (int $id, array $payload) use (&$told) {
            $told[] = [$id, $payload['body']];
        });
        $added = $this->candidate($this->opening(), ['name' => 'Sam Rivera', 'email' => 'sam@example.com']);
        $candidate = $added->json('candidate.ref');
        $application = $added->json('candidate.applications.0.ref');
        $send = fn (array $with = [], ?User $by = null) => $this->as($by ?? $this->owner)->post($this->url("recruitment/applications/{$application}/offer/send"), [
            'subject' => 'Your offer from Northwind Studio', 'body' => "Dear Sam,\n\nWe are delighted to offer you the position.", 'answer' => '1', 'answer_by' => '2027-01-05',
            'details' => [['label' => 'Position', 'value' => 'Senior engineer'], ['label' => 'Salary', 'value' => 'AED 18,500.00 a month']], ...$with,
        ], ['Accept' => 'application/json']);

        // Only an offer can be emailed.
        $send()->assertStatus(409);
        $this->step($application, 'offer', ['title' => 'Senior engineer', 'start_on' => '2027-02-01', 'amount' => 1850000, 'currency' => 'AED', 'basis' => 'month'], $this->owner)->assertOk()->assertJsonPath('application.can.send', true);
        // A letter says what someone will earn: the recruiter, who does not see amounts, cannot add one.
        $send(['letter' => $this->pdf('offer.pdf')], $this->recruiter)->assertForbidden();
        $send(['letter' => UploadedFile::fake()->create('offer.exe', 10)])->assertUnprocessable();
        $send(['answer_by' => '2026-12-01'])->assertUnprocessable();
        Mail::assertNotSent(CandidateMail::class);

        $sent = $send(['letter' => $this->pdf('offer.pdf'), 'attach' => '1'])->assertOk();
        $sent->assertJsonPath('application.offer.link', true)->assertJsonPath('application.offer.answer_by', '2027-01-05')->assertJsonPath('application.offer.letter.name', 'offer.pdf')->assertJsonPath('application.offer.status', 'made');
        $link = null;
        Mail::assertSent(CandidateMail::class, function (CandidateMail $mail) use (&$link) {
            $this->assertTrue($mail->hasTo('sam@example.com') && $mail->hasReplyTo($this->owner->email) && $mail->hasSubject('Your offer from Northwind Studio'));
            $html = $mail->render();
            foreach (['We are delighted', 'Senior engineer', 'AED 18,500.00 a month', 'Accept the offer', 'Decline'] as $shown) {
                $this->assertStringContainsString($shown, $html);
            }
            $this->assertSame(['offer.pdf'], array_map(fn ($file) => $file->as, $mail->attachments()));
            $link = basename(parse_url($mail->actions[0]['url'], PHP_URL_PATH));
            $this->assertStringEndsWith('?answer=decline', $mail->actions[1]['url']);

            return true;
        });
        // Only the hash of the link is kept.
        $this->assertSame(hash('sha256', $link), DB::table('job_applications')->value('offer_token'));

        // The recruiter sees that it went out, and nothing of the letter: no file, no flag.
        $this->show($application)->assertJsonPath('application.offer.sent_at', now()->toIso8601String())->assertJsonMissingPath('application.offer.letter');
        $this->as($this->recruiter)->getJson($this->url("recruitment/candidates/{$candidate}"))->assertJsonCount(0, 'candidate.files');
        $letter = $this->as($this->owner)->getJson($this->url("recruitment/candidates/{$candidate}"))->assertJsonPath('candidate.files.0.kind', 'offer')->json('candidate.files.0.ref');
        $this->as($this->recruiter)->get($this->url("recruitment/candidates/{$candidate}/files/{$letter}"))->assertNotFound();
        $this->as($this->recruiter)->deleteJson($this->url("recruitment/candidates/{$candidate}/files/{$letter}"))->assertNotFound();
        $this->as($this->owner)->get($this->url("recruitment/candidates/{$candidate}/files/{$letter}"))->assertOk();

        // The candidate has no account. Opening the link answers nothing; pressing the button does, once.
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/offers/nonsense')->assertNotFound();
        $this->getJson("/api/offers/{$link}")->assertOk()->assertExactJson(['offer' => ['company' => 'Northwind Studio', 'title' => 'Senior engineer', 'start_on' => '2027-02-01', 'answer_by' => '2027-01-05']]);
        $this->assertSame('made', JobApplication::query()->value('offer_status'));
        $this->postJson("/api/offers/{$link}", ['answer' => 'maybe'])->assertUnprocessable();
        $this->postJson("/api/offers/{$link}", ['answer' => 'accept'])->assertOk()->assertExactJson(['answer' => 'accept']);
        $this->postJson("/api/offers/{$link}", ['answer' => 'decline'])->assertNotFound();
        $this->getJson("/api/offers/{$link}")->assertNotFound();

        $this->show($application, $this->owner)->assertJsonPath('application.offer.status', 'accepted')->assertJsonPath('application.offer.link', false)
            ->assertJsonPath('application.offer.answered_at', now()->toIso8601String())->assertJsonPath('application.events.3.by', 'The candidate, from the email')->assertJsonPath('application.can.send', false);
        // Whoever sent it is told that an answer came, and not what it says or from whom.
        $this->assertSame([[$this->owner->id, 'A candidate answered an offer']], $told);
        $everything = AuditEvent::query()->where('action', 'like', 'recruitment.%')->get()->toJson().Notice::query()->get()->toJson();
        foreach (['Sam', 'Rivera', '18,500', '1850000', 'Senior engineer', $link] as $private) {
            $this->assertStringNotContainsString($private, $everything);
        }
    }

    public function test_the_link_of_an_offer_stops_when_the_offer_changes_runs_out_or_is_answered_by_hand(): void
    {
        $application = $this->candidate($this->opening(), ['name' => 'Sam Rivera', 'email' => 'sam@example.com'])->json('candidate.applications.0.ref');
        $this->step($application, 'offer', ['title' => 'Engineer'])->assertOk();
        $links = [];
        $send = function (array $with = []) use ($application, &$links) {
            $this->as($this->recruiter)->postJson($this->url("recruitment/applications/{$application}/offer/send"), ['subject' => 'Offer', 'body' => 'Dear Sam', 'answer' => true, ...$with])->assertOk();
            Mail::assertSent(CandidateMail::class, function (CandidateMail $mail) use (&$links) {
                $links[] = $mail->actions ? basename(parse_url($mail->actions[0]['url'], PHP_URL_PATH)) : null;

                return true;
            });

            return end($links);
        };
        // As the candidate: signed in as nobody.
        $open = function (string $link) {
            $this->app['auth']->forgetGuards();

            return $this->getJson("/api/offers/{$link}");
        };

        // A newer email has the link that answers.
        $first = $send();
        $second = $send();
        $this->assertNotSame($first, $second);
        $open($first)->assertNotFound();
        $open($second)->assertOk();

        // Other terms: the link was for what the email said.
        $this->step($application, 'offer', ['title' => 'Senior engineer'])->assertOk()->assertJsonPath('application.offer.link', false);
        $open($second)->assertNotFound();

        // Past the day to answer by.
        $third = $send(['answer_by' => '2026-12-30']);
        $this->travelTo('2026-12-30 19:00:00');
        $open($third)->assertOk();
        $this->travelTo('2026-12-30 21:00:00');
        $open($third)->assertStatus(410);
        $this->postJson("/api/offers/{$third}", ['answer' => 'accept'])->assertStatus(410);
        $this->show($application)->assertJsonPath('application.offer.link', false)->assertJsonPath('application.offer.status', 'made');

        // Noted by a recruiter, rejected, or recruitment turned off.
        $fourth = $send();
        $this->step($application, 'offer/answer', ['status' => 'declined'])->assertOk();
        $open($fourth)->assertNotFound();
        $fifth = $send();
        $this->set(['enabled' => false])->assertOk();
        $open($fifth)->assertNotFound();
        $this->set(['enabled' => true])->assertOk();
        $this->step($application, 'end', ['stage' => 'rejected'])->assertOk();
        $open($fifth)->assertNotFound();

        // Without the buttons there is no link at all, and with emails off nothing goes out.
        $this->step($application, 'restore')->assertOk();
        $this->assertNull($send(['answer' => false]));
        $this->set(['email_candidates' => false])->assertOk();
        $this->as($this->recruiter)->postJson($this->url("recruitment/applications/{$application}/offer/send"), ['subject' => 'Offer', 'body' => 'Dear Sam', 'answer' => true])->assertStatus(409);
    }

    public function test_what_each_permission_opens(): void
    {
        $opening = $this->opening();
        $candidate = $this->candidate($opening, ['name' => 'Sam Rivera', 'email' => 'sam@example.com']);
        $application = $candidate->json('candidate.applications.0.ref');
        $this->give($this->engineer, [Permissions::RECRUITMENT_VIEW]);

        $this->as($this->engineer)->getJson($this->url('recruitment/openings'))->assertOk()->assertJsonPath('can.add', false)->assertJsonPath('openings.0.stages.applied', 1);
        $this->show($application, $this->engineer)->assertOk()->assertJsonPath('application.can', fn (array $can) => ! in_array(true, $can, true));
        $this->as($this->engineer)->postJson($this->url('recruitment/openings'), ['title' => 'X'])->assertForbidden();
        $this->as($this->engineer)->postJson($this->url('recruitment/candidates'), ['name' => 'X'])->assertForbidden();
        $this->step($application, 'move', ['stage' => 'offer'], $this->engineer)->assertForbidden();
        $this->step($application, 'screen', [], $this->engineer)->assertForbidden();
        $this->as($this->engineer)->getJson($this->url('recruitment/settings'))->assertForbidden();
        $this->as($this->worker)->getJson($this->url('recruitment/openings'))->assertForbidden();
        $this->as($this->worker)->getJson($this->url('recruitment/interviews'))->assertOk()->assertJsonCount(0, 'interviews');

        // An opening with candidates is closed, not deleted.
        $this->as($this->recruiter)->deleteJson($this->url("recruitment/openings/{$opening}"))->assertStatus(409);
        $this->as($this->recruiter)->postJson($this->url("recruitment/openings/{$opening}/status"), ['status' => 'closed'])->assertOk()->assertJsonPath('opening.can.add', false);
        $this->candidate($opening, ['name' => 'Late'])->assertStatus(409);
        $this->as($this->recruiter)->putJson($this->url("recruitment/openings/{$opening}"), ['positions' => 0])->assertUnprocessable();
    }

    // ---- helpers -----------------------------------------------------------------------------------

    /** @param  array<string, mixed>  $data */
    public function test_tock_helps_with_an_opening_and_an_email_without_who_it_is_about_and_saves_nothing(): void
    {
        $opening = $this->opening(['title' => 'Backend engineer']);
        $application = $this->candidate($opening, ['name' => 'Sam Rivera', 'email' => 'sam.rivera@example.com'])->json('candidate.applications.0.ref');
        $assist = fn (array $data, ?User $by = null) => $this->as($by ?? $this->recruiter)->postJson($this->url('recruitment/assist'), $data);

        $assist(['kind' => 'description', 'action' => 'write', 'title' => 'Backend engineer'])->assertUnprocessable()->assertJsonPath('message', 'Tock is not turned on for this company.');
        AssistantSetting::query()->updateOrCreate(['workspace_id' => $this->workspace->id], ['enabled' => true, 'provider' => 'claude', 'model' => 'claude-haiku-5-5', 'daily_messages' => 3, 'api_keys' => ['claude' => 'sk-test']]);
        $model = ScriptedModel::install();

        // What a job is, from its title: colleagues are places on the way out and themselves on the way home.
        $model->calls('write_text', ['body' => "```\n**You** build our queues with {person_1}.\n\n\n\n- Own the API\n```"]);
        $answer = $assist(['kind' => 'description', 'action' => 'write', 'title' => 'Backend engineer', 'department' => 'Engineering', 'wish' => 'They work with Linus Berg', 'other' => 'Five years of Laravel.'])->assertOk()->json('text');
        $asked = $model->asked[0]->history[0]['text'];
        $this->assertStringNotContainsString('Linus Berg', $asked);
        $this->assertStringContainsString('Job title: Backend engineer', $asked);
        $this->assertStringContainsString('Five years of Laravel.', $asked);
        $this->assertMatchesRegularExpression('/^You build our queues with (Ada Lovelace|Nadia Karim|Linus Berg|Grace Hopper)\.\n\n- Own the API$/', $answer);

        // An email: no name, address, link, time or amount of it leaves, and all of it is back afterwards.
        $mail = "Dear Sam,\n\nWe offer you AED 18,500 a month from 4 January 2027 at 10:00. Call +971 50 111 2222 or see https://meet.example.com/abc, or write to sam.rivera@example.com.\n\nNadia Karim";
        $model->calls('write_text', ['body' => "Dear {candidate_name_1},\n\nGood news, {candidate}: AED {detail_1} a month from {detail_2} January {detail_3} at {detail_4}. See {detail_9}.\n\n{person_2}"]);
        $answer = $assist(['kind' => 'email', 'action' => 'friendly', 'text' => $mail, 'application' => $application, 'about' => 'offer'])->assertOk()->json('text');
        $asked = $model->asked[1]->history[0]['text'];
        foreach (['Sam', 'Rivera', 'Nadia', '18,500', '2027', '10:00', '971', '2222', 'meet.example.com', 'example.com'] as $secret) {
            $this->assertStringNotContainsString($secret, $asked);
        }
        $this->assertStringContainsString('The job: Backend engineer', $asked);
        $this->assertStringContainsString('an offer of the job', $asked);
        $this->assertStringStartsWith("Dear Sam,\n\nGood news, Sam Rivera: AED 18,500 a month from 4 January 2027 at 10:00. See https://meet.example.com/abc.", $answer);

        // Nothing was saved, sent or written down about it.
        Mail::assertNothingSent();
        $this->assertNull(JobApplication::query()->value('screening'));
        $this->assertSame(0, AuditEvent::query()->where('action', 'like', '%assist%')->count());

        $assist(['kind' => 'email', 'action' => 'write', 'application' => $application])->assertUnprocessable()->assertJsonValidationErrors('wish');
        $assist(['kind' => 'email', 'action' => 'improve', 'text' => 'Hello.'])->assertUnprocessable()->assertJsonValidationErrors('application');
        $assist(['kind' => 'requirements', 'action' => 'write'])->assertUnprocessable()->assertJsonValidationErrors('title');
        $assist(['kind' => 'requirements', 'action' => 'improve'])->assertUnprocessable()->assertJsonValidationErrors('text');
        $assist(['kind' => 'poem', 'action' => 'improve', 'text' => 'x'])->assertUnprocessable();
        // Only who recruits, and never about their own candidacy.
        $assist(['kind' => 'description', 'action' => 'improve', 'text' => 'Good.'], $this->engineer)->assertForbidden();
        $own = $this->candidate($opening, ['name' => 'Nadia Karim', 'email' => 'nadia.k@example.com'])->json('candidate.applications.0.ref');
        Candidate::query()->where('name', 'Nadia Karim')->update(['email' => 'nadia@northwind.test']);
        $assist(['kind' => 'email', 'action' => 'improve', 'text' => 'Hello.', 'application' => $own])->assertNotFound();

        $model->calls('write_text', ['body' => 'Better.']);
        $assist(['kind' => 'requirements', 'action' => 'improve', 'text' => 'Good.'])->assertOk()->assertExactJson(['text' => 'Better.']);
        $assist(['kind' => 'requirements', 'action' => 'improve', 'text' => 'Good.'])->assertStatus(429);

        // The page offers the same changes and kinds as the server takes.
        $words = (string) file_get_contents(resource_path('js/lib/recruitment.js'));
        preg_match_all("/\\{ value: '([a-z_]+)'/", (string) str($words)->betweenFirst('RECRUIT_AI_ACTIONS = [', '];'), $keys);
        $this->assertSame(array_values(array_diff(array_keys(RecruitmentWriter::ACTIONS), ['write'])), $keys[1]);
        preg_match_all('/^    ([a-z]+): \{$/m', (string) str($words)->betweenFirst('AI_KINDS = {', "\n};"), $kinds);
        $this->assertSame(array_keys(RecruitmentWriter::KINDS), $kinds[1]);

        $this->set(['enabled' => false])->assertOk();
        $assist(['kind' => 'description', 'action' => 'improve', 'text' => 'Good.'])->assertNotFound();
    }

    private function set(array $data): TestResponse
    {
        return $this->as($this->owner)->putJson($this->url('recruitment/settings'), $data);
    }

    /** @param  array<string, mixed>  $data */
    private function opening(array $data = []): string
    {
        return $this->as($this->recruiter)->postJson($this->url('recruitment/openings'), ['title' => 'Backend engineer', 'status' => 'open', ...$data])->assertCreated()->json('opening.ref');
    }

    /** @param  array<string, mixed>  $data */
    private function candidate(string $opening, array $data): TestResponse
    {
        return $this->as($this->recruiter)->postJson($this->url('recruitment/candidates'), ['opening' => $opening, ...$data]);
    }

    /** @param  array<string, mixed>  $data */
    private function step(string $application, string $step, array $data = [], ?User $by = null): TestResponse
    {
        return $this->as($by ?? $this->recruiter)->postJson($this->url("recruitment/applications/{$application}/{$step}"), $data);
    }

    private function show(string $application, ?User $by = null): TestResponse
    {
        return $this->as($by ?? $this->recruiter)->getJson($this->url("recruitment/applications/{$application}"));
    }

    private function refOf(string $name): string
    {
        return $this->as($this->recruiter)->getJson($this->url('recruitment/candidates?q='.urlencode($name)))->json('candidates.0.applications.0.ref');
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
    }

    /** @param  list<string>  $permissions */
    private function give(User $person, array $permissions): void
    {
        $this->as($this->owner)->putJson($this->url("members/{$person->id}/permissions"), ['permissions' => $permissions])->assertOk();
    }

    private function as(User $person): static
    {
        return $this->actingAs($person);
    }

    private function url(string $path): string
    {
        return "/api/workspaces/{$this->workspace->slug}/{$path}";
    }
}

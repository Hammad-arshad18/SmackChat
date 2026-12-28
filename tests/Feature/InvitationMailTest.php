<?php

namespace Tests\Feature;

use App\Mail\InvitationMail;
use App\Models\Invitation;
use App\Models\User;
use App\Models\Workspace;
use App\Services\WorkspaceProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class InvitationMailTest extends TestCase
{
    use RefreshDatabase;

    private const PLAY_STORE = 'https://play.google.com/store/apps/details?id=com.webosolutions.smackchat';

    private User $owner;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://chat.northwind.test/']);
        $this->owner = User::factory()->create(['name' => "Ada O'Neil"]);
        $this->workspace = app(WorkspaceProvisioner::class)->create($this->owner, 'Smith & Sons');
        $this->workspace->update(['timezone' => 'Asia/Dubai']);
    }

    public function test_an_invite_is_mailed_to_the_person_with_its_link(): void
    {
        Mail::fake();

        $url = $this->invite()->json('invitation.url');

        Mail::assertSent(InvitationMail::class, fn (InvitationMail $mail) => $mail->hasTo('new@northwind.test')
            && $mail->hasSubject('Join Smith & Sons on SmackChat')
            && $mail->url === $url
            && $mail->inviterName === "Ada O'Neil");
        Mail::assertSentCount(1);
    }

    public function test_the_email_has_the_invite_the_app_and_its_pictures_inside(): void
    {
        // 21:00 in UTC is the next day in Dubai, and the date is the company's.
        Carbon::setTestNow(Carbon::parse('2026-12-01 21:00:00', 'UTC'));
        config(['mail.default' => 'array']);

        $url = $this->invite()->json('invitation.url');
        $email = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $html = $email->getHtmlBody();
        $text = $email->getTextBody();

        foreach ([$html, $text] as $body) {
            $this->assertStringContainsString($url, $body);
            $this->assertStringContainsString(self::PLAY_STORE, $body);
            $this->assertStringContainsString('https://chat.northwind.test', $body);
            $this->assertStringContainsString('16 December 2026', $body);
            $this->assertStringContainsString('to join as a member', $body);
        }

        $this->assertStringContainsString('Smith &amp; Sons', $html);
        $this->assertStringContainsString("Ada O'Neil invited you to join Smith & Sons", $text);
        // Nothing is loaded from the web, so nothing is hidden behind "load images".
        $this->assertSame(2, preg_match_all('/<img src="cid:/', $html));
        $this->assertCount(2, $email->getAttachments());
    }

    public function test_the_play_store_part_can_be_left_out(): void
    {
        config(['smackchat.play_store.listed' => false]);
        $this->invite();
        $mail = new InvitationMail(Invitation::query()->sole(), 'Ada', 'https://chat.northwind.test/invite/x');

        $mail->assertDontSeeInHtml('Google');
        $mail->assertDontSeeInText('Google');
        $mail->assertSeeInHtml('Accept invitation');
    }

    private function invite()
    {
        return $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/workspaces/{$this->workspace->slug}/invitations", ['email' => 'new@northwind.test', 'role' => 'member'])
            ->assertCreated();
    }
}

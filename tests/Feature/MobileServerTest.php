<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MobileServerTest extends TestCase
{
    use RefreshDatabase;

    private ?string $keyFile = null;

    protected function tearDown(): void
    {
        if ($this->keyFile !== null) {
            @unlink($this->keyFile);
        }

        parent::tearDown();
    }

    public function test_an_app_without_a_sign_in_learns_that_this_is_smackchat(): void
    {
        config(['smackchat.server_name' => ' Northwind Studio ', 'services.fcm' => ['project_id' => null, 'credentials_path' => null]]);

        $this->getJson('/api/mobile/server')->assertOk()->assertExactJson([
            'app' => 'smackchat',
            'api' => 1,
            'name' => 'Northwind Studio',
            'push' => ['fcm_project' => null],
        ]);
    }

    public function test_without_a_name_the_app_shows_the_address(): void
    {
        config(['smackchat.server_name' => null]);

        $this->getJson('/api/mobile/server')->assertOk()->assertJsonPath('name', null);
    }

    public function test_it_names_the_firebase_project_only_while_the_server_can_send_with_it(): void
    {
        config(['services.fcm' => ['project_id' => 'northwind-chat', 'credentials_path' => '/nowhere/key.json']]);
        $this->getJson('/api/mobile/server')->assertJsonPath('push.fcm_project', null);

        $this->keyFile = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($this->keyFile, json_encode(['project_id' => 'from-the-key', 'private_key' => 'secret']));

        config(['services.fcm' => ['project_id' => 'northwind-chat', 'credentials_path' => $this->keyFile]]);
        $this->getJson('/api/mobile/server')->assertJsonPath('push.fcm_project', 'northwind-chat');

        config(['services.fcm.project_id' => null]);
        $answer = $this->getJson('/api/mobile/server')->assertJsonPath('push.fcm_project', 'from-the-key');
        $this->assertStringNotContainsString('secret', $answer->getContent());
    }
}

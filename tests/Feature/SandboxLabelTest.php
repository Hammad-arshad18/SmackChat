<?php

namespace Tests\Feature;

use Tests\TestCase;

class SandboxLabelTest extends TestCase
{
    public function test_staging_says_that_it_is_a_sandbox(): void
    {
        $this->app['env'] = 'staging';

        $this->get('/login')->assertOk()->assertSee('class="sandbox-label"', false);
    }

    public function test_no_other_environment_does(): void
    {
        foreach (['production', 'local'] as $environment) {
            $this->app['env'] = $environment;

            $this->get('/login')->assertOk()->assertDontSee('sandbox-label', false);
        }
    }
}

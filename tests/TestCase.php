<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // CI does not build Vite assets for the Tests job.
        $this->withoutVite();

        // Deferred work (push fan-out, mail) runs after the response in
        // production; run it inline here so assertions see the effect.
        $this->withoutDefer();
    }

    /**
     * For a test that plays an app which puts a file in the bucket as it is, or that looks at what
     * is stored: files from before they were encrypted are still taken and read this way.
     * `FileEncryptionTest` has the same ways with files encrypted, which is how a server runs.
     */
    protected function storeFilesAsTheyAre(): void
    {
        config(['smackchat.files.encrypt' => false]);
    }
}

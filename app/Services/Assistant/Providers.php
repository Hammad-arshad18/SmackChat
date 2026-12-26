<?php

namespace App\Services\Assistant;

/** Which class talks to which provider. Its keys are those of `smackchat.assistant.providers`. */
class Providers
{
    private const CLASSES = [
        'claude' => ClaudeProvider::class,
        'openai' => OpenAiProvider::class,
        'opencode' => OpenCodeProvider::class,
    ];

    public function get(string $provider): ChatProvider
    {
        return app(self::CLASSES[$provider]);
    }
}

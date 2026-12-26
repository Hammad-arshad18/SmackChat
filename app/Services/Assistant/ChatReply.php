<?php

namespace App\Services\Assistant;

/** One finished step of an answer. */
final readonly class ChatReply
{
    /**
     * @param  list<array{id: string, name: string, input: array<string, mixed>}>  $calls  what the model wants looked up or suggested
     * @param  mixed  $raw  the same step as the provider wants it back in the next request
     */
    public function __construct(
        public string $text,
        public array $calls,
        public mixed $raw,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public bool $refused = false,
        public bool $cutOff = false,
    ) {}
}

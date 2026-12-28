<?php

namespace App\Services\Assistant;

use Closure;
use SensitiveParameter;

/** Everything a model gets to see for one step of an answer. */
final readonly class ChatRequest
{
    /**
     * @param  list<array{role: string, text: string, image?: string}>  $history  ends with what the person just wrote; `image` is a JPEG in base64
     * @param  list<array{name: string, description: string, schema: array<string, mixed>}>  $tools
     * @param  list<array{reply: ChatReply, results: array<string, string>}>  $rounds  earlier steps of this answer: what the model asked for, and the results by call id
     * @param  Closure(): void  $tick  called every few seconds while waiting for the model; throws to give up
     */
    public function __construct(
        #[SensitiveParameter]
        public string $key,
        public string $model,
        public string $system,
        public array $history,
        public array $tools,
        public array $rounds,
        public int $seconds,
        public Closure $tick,
    ) {}
}

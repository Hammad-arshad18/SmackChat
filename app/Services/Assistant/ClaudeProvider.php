<?php

namespace App\Services\Assistant;

use Anthropic\Beta\Messages\BetaRawContentBlockDeltaEvent;
use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Beta\Messages\BetaTextDelta;
use Anthropic\Beta\Messages\BetaToolUseBlock;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Lib\Streaming\MessageAccumulator;
use Closure;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use Throwable;

/** Claude, through Anthropic's own SDK. */
class ClaudeProvider implements ChatProvider
{
    private const NAME = 'Claude';

    private const FALLBACK = 'server-side-fallback-2026-07-01';

    private ?ClientInterface $http = null;

    /** For tests. */
    public function useClient(ClientInterface $http): void
    {
        $this->http = $http;
    }

    public function ask(ChatRequest $request, callable $onText): ChatReply
    {
        $messages = array_map(fn (array $message) => ['role' => $message['role'], 'content' => isset($message['image']) ? [
            ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => 'image/jpeg', 'data' => $message['image']]],
            ['type' => 'text', 'text' => $message['text']],
        ] : $message['text']], $request->history);

        foreach ($request->rounds as $round) {
            // Whole, thinking included: it is only valid the way it came.
            $messages[] = ['role' => 'assistant', 'content' => $round['reply']->raw];
            $messages[] = ['role' => 'user', 'content' => array_map(
                fn (string|int $id, string $result) => ['type' => 'tool_result', 'toolUseID' => (string) $id, 'content' => $result],
                array_keys($round['results']),
                $round['results'],
            )];
        }

        // Opus can decline a harmless request by mistake; Anthropic then lets another Claude model answer it.
        // Haiku has no such thing.
        $fallbacks = config('smackchat.assistant.providers.claude.models')[$request->model]['fallbacks'] ?? false;
        $message = MessageAccumulator::forBetaMessages();

        try {
            $stream = $this->client($request->key, $request->seconds, $request->tick)->beta->messages->createStream(
                maxTokens: config('smackchat.assistant.max_output_tokens'),
                messages: $messages,
                model: $request->model,
                cacheControl: ['type' => 'ephemeral'],
                fallbacks: $fallbacks ? 'default' : null,
                outputConfig: ['effort' => 'medium'],
                system: $request->system,
                thinking: ['type' => 'adaptive'],
                tools: array_map(fn (array $tool) => [
                    'name' => $tool['name'],
                    'description' => $tool['description'],
                    'inputSchema' => $tool['schema'],
                    'eagerInputStreaming' => true,
                ], $request->tools),
                betas: $fallbacks ? [self::FALLBACK] : null,
            );

            foreach ($stream as $event) {
                $message->accumulate($event);
                if ($event instanceof BetaRawContentBlockDeltaEvent && $event->delta instanceof BetaTextDelta) {
                    $onText($event->delta->text);
                }
            }
        } catch (Throwable $exception) {
            throw $this->failure($exception);
        }

        if (! $message->isComplete()) {
            throw ProviderFailure::fromStatus(self::NAME, null);
        }

        $answer = $message->message();
        $text = '';
        $calls = [];

        foreach ($answer->content as $block) {
            if ($block instanceof BetaTextBlock) {
                $text .= $block->text;
            } elseif ($block instanceof BetaToolUseBlock && $answer->stopReason === 'tool_use') {
                $calls[] = ['id' => $block->id, 'name' => $block->name, 'input' => (array) $block->input];
            }
        }

        return new ChatReply(
            text: $text,
            calls: $calls,
            raw: $answer->content,
            inputTokens: $answer->usage->inputTokens + (int) $answer->usage->cacheReadInputTokens + (int) $answer->usage->cacheCreationInputTokens,
            outputTokens: $answer->usage->outputTokens,
            refused: $answer->stopReason === 'refusal',
            cutOff: $answer->stopReason === 'max_tokens',
        );
    }

    public function check(#[SensitiveParameter] string $key, string $model): void
    {
        try {
            $this->client($key, 15)->models->retrieve($model);
        } catch (Throwable $exception) {
            throw $this->failure($exception);
        }
    }

    private function client(#[SensitiveParameter] string $key, int $seconds, ?Closure $tick = null): Client
    {
        // An attempt that fails is made once more, so it gets half of what is reasonable to wait.
        $opening = (float) min($seconds, 30);

        return new Client(
            apiKey: $key,
            baseUrl: config('smackchat.assistant.providers.claude.url'),
            requestOptions: [
                'maxRetries' => 1,
                'middleware' => $tick === null ? [] : [fn (RequestInterface $request, callable $next): ResponseInterface => self::watched($next($request), $tick)],
                ...($this->http
                    ? ['transporter' => $this->http, 'streamingTransporter' => $this->http]
                    : ['timeout' => $opening, 'streamIdleTimeout' => (float) WatchedStream::SECONDS]),
            ],
            openTelemetry: false,
        );
    }

    private static function watched(ResponseInterface $response, Closure $tick): ResponseInterface
    {
        return $response->withBody(new WatchedStream($response->getBody(), $tick));
    }

    private function failure(Throwable $exception): Throwable
    {
        // Our own, from `tick`.
        if ($exception instanceof AnswerStopped || $exception instanceof ProviderFailure) {
            return $exception;
        }

        return ProviderFailure::fromStatus(self::NAME, $exception instanceof APIStatusException ? $exception->status : null);
    }
}

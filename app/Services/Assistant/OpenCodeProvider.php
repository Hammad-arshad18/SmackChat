<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\Http;
use SensitiveParameter;
use Throwable;

/** DeepSeek and others through OpenCode, with the Chat Completions API. */
class OpenCodeProvider implements ChatProvider
{
    private const NAME = 'OpenCode';

    public function __construct(private EventStream $events) {}

    public function ask(ChatRequest $request, callable $onText): ChatReply
    {
        $messages = [
            ['role' => 'system', 'content' => $request->system],
            ...array_map(fn (array $message) => ['role' => $message['role'], 'content' => isset($message['image']) ? [
                ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,'.$message['image']]],
                ['type' => 'text', 'text' => $message['text']],
            ] : $message['text']], $request->history),
        ];

        foreach ($request->rounds as $round) {
            $messages[] = $round['reply']->raw;
            foreach ($round['results'] as $id => $result) {
                $messages[] = ['role' => 'tool', 'tool_call_id' => (string) $id, 'content' => $result];
            }
        }

        $body = [
            'model' => $request->model,
            'stream' => true,
            'stream_options' => ['include_usage' => true],
            'max_tokens' => config('smackchat.assistant.max_output_tokens'),
            'messages' => $messages,
            'tools' => array_map(fn (array $tool) => [
                'type' => 'function',
                'function' => ['name' => $tool['name'], 'description' => $tool['description'], 'parameters' => $tool['schema']],
            ], $request->tools),
        ];

        $text = '';
        $reasoning = '';
        $calls = [];
        $reason = null;
        $usage = [];

        foreach ($this->events->post(self::NAME, $this->url(), $request->key, $body, $request->seconds, $request->tick) as $event) {
            if (isset($event['error'])) {
                throw new ProviderFailure(self::NAME.' could not finish the answer. Try again in a moment.');
            }

            $usage = $event['usage'] ?? $usage;
            $choice = $event['choices'][0] ?? [];
            $delta = $choice['delta'] ?? [];
            $reason = $choice['finish_reason'] ?? $reason;
            $reasoning .= $delta['reasoning_content'] ?? '';

            if (($delta['content'] ?? '') !== '') {
                $text .= $delta['content'];
                $onText($delta['content']);
            }

            // A call comes in pieces: its id and name once, then its input bit by bit.
            foreach ($delta['tool_calls'] ?? [] as $piece) {
                $index = $piece['index'] ?? 0;
                $calls[$index] ??= ['id' => '', 'name' => '', 'arguments' => ''];
                $calls[$index]['id'] = $piece['id'] ?? $calls[$index]['id'];
                $calls[$index]['name'] = $piece['function']['name'] ?? $calls[$index]['name'];
                $calls[$index]['arguments'] .= $piece['function']['arguments'] ?? '';
            }
        }

        if ($reason === null) {
            throw ProviderFailure::fromStatus(self::NAME, null);
        }

        $calls = $reason === 'length' ? [] : array_values(array_filter($calls, fn (array $call) => $call['id'] !== '' && $call['name'] !== ''));

        return new ChatReply(
            text: $text,
            calls: array_map(fn (array $call) => [
                'id' => $call['id'],
                'name' => $call['name'],
                'input' => json_decode($call['arguments'], true) ?: [],
            ], $calls),
            raw: array_filter([
                'role' => 'assistant',
                'content' => $text,
                // DeepSeek wants its reasoning back for as long as it is calling tools.
                'reasoning_content' => $reasoning,
                'tool_calls' => array_map(fn (array $call) => [
                    'id' => $call['id'],
                    'type' => 'function',
                    'function' => ['name' => $call['name'], 'arguments' => $call['arguments'] ?: '{}'],
                ], $calls),
            ], fn ($value, string $field) => $field === 'content' || ($value !== '' && $value !== []), ARRAY_FILTER_USE_BOTH),
            inputTokens: (int) ($usage['prompt_tokens'] ?? 0),
            outputTokens: (int) ($usage['completion_tokens'] ?? 0),
            refused: $reason === 'content_filter',
            cutOff: $reason === 'length',
        );
    }

    /** The list of models is open to everyone, so only a real request shows whether a key works. It is a tiny one. */
    public function check(#[SensitiveParameter] string $key, string $model): void
    {
        try {
            $status = Http::withToken($key)
                ->connectTimeout(5)
                ->timeout(20)
                ->withoutRedirecting()
                ->post($this->url(), ['model' => $model, 'max_tokens' => 1, 'messages' => [['role' => 'user', 'content' => 'Hi']]])
                ->status();
        } catch (Throwable) {
            throw ProviderFailure::fromStatus(self::NAME, null);
        }

        if ($status !== 200) {
            throw ProviderFailure::fromStatus(self::NAME, $status);
        }
    }

    private function url(): string
    {
        return config('smackchat.assistant.providers.opencode.url').'/chat/completions';
    }
}

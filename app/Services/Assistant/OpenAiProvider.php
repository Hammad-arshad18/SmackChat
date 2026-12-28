<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\Http;
use SensitiveParameter;
use Throwable;

/** ChatGPT, through the Responses API. Nothing is stored at OpenAI: `store` is off and each request carries it all. */
class OpenAiProvider implements ChatProvider
{
    private const NAME = 'ChatGPT';

    public function __construct(private EventStream $events) {}

    public function ask(ChatRequest $request, callable $onText): ChatReply
    {
        $input = array_map(fn (array $message) => ['role' => $message['role'], 'content' => isset($message['image']) ? [
            ['type' => 'input_image', 'image_url' => 'data:image/jpeg;base64,'.$message['image']],
            ['type' => 'input_text', 'text' => $message['text']],
        ] : $message['text']], $request->history);

        foreach ($request->rounds as $round) {
            // Its own items go back whole and in order: they hold its reasoning, encrypted.
            array_push($input, ...$round['reply']->raw);
            foreach ($round['results'] as $id => $result) {
                $input[] = ['type' => 'function_call_output', 'call_id' => (string) $id, 'output' => $result];
            }
        }

        $body = [
            'model' => $request->model,
            'store' => false,
            'stream' => true,
            'reasoning' => ['effort' => 'medium'],
            'max_output_tokens' => config('smackchat.assistant.max_output_tokens'),
            'instructions' => $request->system,
            'input' => $input,
            'tools' => array_map(fn (array $tool) => [
                'type' => 'function',
                'name' => $tool['name'],
                'description' => $tool['description'],
                'parameters' => $tool['schema'],
                // Most fields are optional, which strict mode has no word for. Every value is checked here anyway.
                'strict' => false,
            ], $request->tools),
        ];

        $text = '';
        $refused = false;
        $final = null;

        foreach ($this->events->post(self::NAME, $this->url('/responses'), $request->key, $body, $request->seconds, $request->tick) as $event) {
            switch ($event['type'] ?? null) {
                case 'response.refusal.delta':
                    $refused = true;
                    // The refusal is written to be read by the person, like the answer.
                case 'response.output_text.delta':
                    $text .= $event['delta'];
                    $onText($event['delta']);
                    break;
                case 'response.completed':
                case 'response.incomplete':
                    $final = $event['response'];
                    break;
                case 'response.failed':
                case 'error':
                    throw new ProviderFailure(self::NAME.' could not finish the answer. Try again in a moment.');
            }
        }

        if ($final === null) {
            throw ProviderFailure::fromStatus(self::NAME, null);
        }

        $cutOff = ($final['status'] ?? null) === 'incomplete';
        $calls = array_values(array_filter($final['output'] ?? [], fn (array $item) => ($item['type'] ?? null) === 'function_call'));

        return new ChatReply(
            text: $text,
            // The last call of an answer that was cut off may be half a call.
            calls: $cutOff ? [] : array_map(fn (array $call) => [
                'id' => $call['call_id'],
                'name' => $call['name'],
                'input' => json_decode($call['arguments'] ?? '', true) ?: [],
            ], $calls),
            raw: $final['output'] ?? [],
            inputTokens: (int) ($final['usage']['input_tokens'] ?? 0),
            outputTokens: (int) ($final['usage']['output_tokens'] ?? 0),
            refused: $refused,
            cutOff: $cutOff,
        );
    }

    public function check(#[SensitiveParameter] string $key, string $model): void
    {
        try {
            $status = Http::withToken($key)
                ->connectTimeout(5)
                ->timeout(15)
                ->withoutRedirecting()
                ->get($this->url('/models/'.rawurlencode($model)))
                ->status();
        } catch (Throwable) {
            throw ProviderFailure::fromStatus(self::NAME, null);
        }

        if ($status !== 200) {
            throw ProviderFailure::fromStatus(self::NAME, $status);
        }
    }

    private function url(string $path): string
    {
        return config('smackchat.assistant.providers.openai.url').$path;
    }
}

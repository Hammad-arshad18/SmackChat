<?php

namespace Tests\Feature;

use App\Services\Assistant\AnswerStopped;
use App\Services\Assistant\ChatProvider;
use App\Services\Assistant\ChatReply;
use App\Services\Assistant\ChatRequest;
use App\Services\Assistant\ClaudeProvider;
use App\Services\Assistant\OpenAiProvider;
use App\Services\Assistant\OpenCodeProvider;
use App\Services\Assistant\ProviderFailure;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What goes to each AI provider and what is read out of its stream. None of it reaches a real one. */
class AssistantProvidersTest extends TestCase
{
    private const KEY = 'sk-test-verysecret';

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // Whatever .env holds.
        config([
            'smackchat.assistant.providers.claude.url' => 'https://api.anthropic.com',
            'smackchat.assistant.providers.openai.url' => 'https://api.openai.com/v1',
            'smackchat.assistant.providers.opencode.url' => 'https://opencode.ai/inference/openai/v1',
        ]);
    }

    public function test_claude_streams_looks_up_and_goes_on(): void
    {
        $claude = $this->claude([
            $this->events([
                ['type' => 'message_start', 'message' => $this->claudeMessage()],
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'signed']],
                ['type' => 'content_block_stop', 'index' => 0],
                ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'get_my_attendance', 'input' => (object) []]],
                ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"from":"2026-']],
                ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '11-01"}']],
                ['type' => 'content_block_stop', 'index' => 1],
                ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use', 'stop_sequence' => null], 'usage' => ['output_tokens' => 9]],
                ['type' => 'message_stop'],
            ]),
            $this->events([
                ['type' => 'message_start', 'message' => $this->claudeMessage()],
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Eight ']],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'hours.']],
                ['type' => 'content_block_stop', 'index' => 0],
                ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 4]],
                ['type' => 'message_stop'],
            ]),
        ]);

        [$first, $second, $pieces] = $this->twoRounds($claude, 'claude-opus-5-6');

        $this->assertSame([['id' => 'toolu_1', 'name' => 'get_my_attendance', 'input' => ['from' => '2026-11-01']]], $first->calls);
        $this->assertSame(['Eight ', 'hours.'], $pieces);
        $this->assertSame('Eight hours.', $second->text);
        $this->assertSame([12, 4], [$second->inputTokens, $second->outputTokens]);

        [$one, $two] = $this->sent;
        $this->assertSame('/v1/messages', $one['path']);
        $this->assertSame('Bearer '.self::KEY, $one['headers']['authorization'][0]);
        $this->assertSame('default', $one['body']['fallbacks']);
        $this->assertSame(['type' => 'object', 'properties' => ['from' => ['type' => 'string']], 'required' => ['from']], $one['body']['tools'][0]['input_schema']);
        $this->assertArrayNotHasKey('temperature', $one['body']);
        // Its thinking goes back as it came, followed by the result.
        $this->assertSame('signed', $two['body']['messages'][1]['content'][0]['signature']);
        $this->assertSame('toolu_1', $two['body']['messages'][1]['content'][1]['id']);
        $this->assertSame([['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => '{"result":"8h"}']], $two['body']['messages'][2]['content']);
        $this->assertSame([$one['body']['system'], $one['body']['tools']], [$two['body']['system'], $two['body']['tools']]);
    }

    public function test_claude_haiku_is_asked_without_a_second_model_and_a_refusal_runs_nothing(): void
    {
        $claude = $this->claude([$this->events([
            ['type' => 'message_start', 'message' => $this->claudeMessage()],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'get_my_attendance', 'input' => (object) []]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'refusal', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ])]);

        $reply = $claude->ask($this->request('claude-haiku-5-5'), fn () => null);

        $this->assertTrue($reply->refused);
        $this->assertSame([], $reply->calls);
        $this->assertArrayNotHasKey('fallbacks', $this->sent[0]['body']);
    }

    public function test_chatgpt_streams_looks_up_and_goes_on(): void
    {
        $reasoning = ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'encrypted_content' => 'sealed'];
        $call = ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'get_my_attendance', 'arguments' => '{"from":"2026-11-01"}'];
        Http::fakeSequence('api.openai.com/*')
            ->push($this->events([
                ['type' => 'response.output_item.done', 'item' => $call],
                ['type' => 'response.completed', 'response' => ['status' => 'completed', 'output' => [$reasoning, $call], 'usage' => ['input_tokens' => 7, 'output_tokens' => 3]]],
            ]))
            ->push($this->events([
                ['type' => 'response.output_text.delta', 'delta' => 'Eight '],
                ['type' => 'response.output_text.delta', 'delta' => 'hours.'],
                ['type' => 'response.completed', 'response' => ['status' => 'completed', 'output' => [], 'usage' => ['input_tokens' => 12, 'output_tokens' => 4]]],
            ]));

        [$first, $second, $pieces] = $this->twoRounds(app(OpenAiProvider::class), 'gpt-6-luna');

        $this->assertSame([['id' => 'call_1', 'name' => 'get_my_attendance', 'input' => ['from' => '2026-11-01']]], $first->calls);
        $this->assertSame(['Eight ', 'hours.'], $pieces);
        $this->assertSame([12, 4], [$second->inputTokens, $second->outputTokens]);
        [$one, $two] = Http::recorded()->map(fn (array $pair) => $pair[0]->data())->all();
        $this->assertFalse($one['store']);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.openai.com/v1/responses' && $request->hasHeader('Authorization', 'Bearer '.self::KEY));
        $this->assertSame([$reasoning, $call, ['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => '{"result":"8h"}']], array_slice($two['input'], 1));
    }

    public function test_opencode_streams_looks_up_and_goes_on(): void
    {
        $delta = fn (array $delta, ?string $reason = null) => ['choices' => [['delta' => $delta, 'finish_reason' => $reason]]];
        Http::fakeSequence('opencode.ai/*')
            ->push($this->events([
                $delta(['reasoning_content' => 'Hmm.']),
                $delta(['tool_calls' => [['index' => 0, 'id' => 'call_1', 'function' => ['name' => 'get_my_attendance', 'arguments' => '{"from":']]]]),
                $delta(['tool_calls' => [['index' => 0, 'function' => ['arguments' => '"2026-11-01"}']]]]),
                $delta([], 'tool_calls'),
                ['choices' => [], 'usage' => ['prompt_tokens' => 7, 'completion_tokens' => 3]],
            ])."data: [DONE]\n\n")
            ->push($this->events([$delta(['content' => 'Eight ']), $delta(['content' => 'hours.']), $delta([], 'stop'), ['choices' => [], 'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 4]]]));

        [$first, $second, $pieces] = $this->twoRounds(app(OpenCodeProvider::class), 'deepseek-v4.1-flash');

        $this->assertSame([['id' => 'call_1', 'name' => 'get_my_attendance', 'input' => ['from' => '2026-11-01']]], $first->calls);
        $this->assertSame(['Eight ', 'hours.'], $pieces);
        $this->assertSame([12, 4], [$second->inputTokens, $second->outputTokens]);
        $two = Http::recorded()->last()[0]->data();
        $this->assertSame('Hmm.', $two['messages'][2]['reasoning_content']);
        $this->assertSame('{"from":"2026-11-01"}', $two['messages'][2]['tool_calls'][0]['function']['arguments']);
        $this->assertSame(['role' => 'tool', 'tool_call_id' => 'call_1', 'content' => '{"result":"8h"}'], $two['messages'][3]);
    }

    /** @return array<string, array{class-string<ChatProvider>}> */
    public static function overHttp(): array
    {
        return ['ChatGPT' => [OpenAiProvider::class], 'OpenCode' => [OpenCodeProvider::class]];
    }

    #[DataProvider('overHttp')]
    public function test_a_refused_key_is_explained_without_quoting_it(string $class): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'Incorrect API key provided: '.self::KEY]], 401)]);

        foreach ([fn () => app($class)->check(self::KEY, 'any'), fn () => app($class)->ask($this->request('any'), fn () => null)] as $try) {
            try {
                $try();
                $this->fail('It should not work.');
            } catch (ProviderFailure $failure) {
                $this->assertSame(401, $failure->status);
                $this->assertStringNotContainsString('sk-', $failure->getMessage());
            }
        }
    }

    #[DataProvider('overHttp')]
    public function test_a_stream_that_breaks_off_is_a_failure(string $class): void
    {
        Http::fake(['*' => Http::response($this->events([['type' => 'response.output_text.delta', 'delta' => 'Half'], ['choices' => [['delta' => ['content' => 'Half']]]]]))]);

        $this->expectException(ProviderFailure::class);
        app($class)->ask($this->request('any'), fn () => null);
    }

    public function test_waiting_for_any_provider_can_be_given_up(): void
    {
        Http::fake(['*' => Http::response($this->events([['type' => 'response.output_text.delta', 'delta' => 'Half']]))]);
        $claude = $this->claude([$this->events([['type' => 'message_start', 'message' => $this->claudeMessage()]])]);
        $leave = fn () => throw new AnswerStopped;

        foreach ([$claude, app(OpenAiProvider::class), app(OpenCodeProvider::class)] as $provider) {
            try {
                $provider->ask($this->request('claude-haiku-5-5', tick: $leave), fn () => null);
                $this->fail('It went on.');
            } catch (AnswerStopped) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_claude_explains_a_refused_key_and_a_broken_stream(): void
    {
        $claude = $this->claude([
            new Response(401, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid '.self::KEY]])),
            $this->events([['type' => 'message_start', 'message' => $this->claudeMessage()]]),
        ]);

        try {
            $claude->check(self::KEY, 'claude-opus-5-6');
            $this->fail('It should not work.');
        } catch (ProviderFailure $failure) {
            $this->assertSame('Claude did not accept the API key.', $failure->getMessage());
        }
        $this->expectException(ProviderFailure::class);
        $claude->ask($this->request('claude-opus-5-6'), fn () => null);
    }

    /** @return array{ChatReply, ChatReply, list<string>} */
    private function twoRounds(ChatProvider $provider, string $model): array
    {
        $pieces = [];
        $keep = function (string $text) use (&$pieces) {
            $pieces[] = $text;
        };
        $first = $provider->ask($this->request($model), $keep);
        $second = $provider->ask($this->request($model, [['reply' => $first, 'results' => [$first->calls[0]['id'] => '{"result":"8h"}']]]), $keep);

        return [$first, $second, $pieces];
    }

    public function test_a_picture_goes_along_as_each_provider_wants_it(): void
    {
        $asked = fn (string $model) => new ChatRequest(self::KEY, $model, 'Look.', [['role' => 'user', 'text' => 'What is this?', 'image' => 'anBlZw==']], [], [], 30, fn () => null);
        $claude = $this->claude([$this->events([
            ['type' => 'message_start', 'message' => $this->claudeMessage()],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ])]);
        $claude->ask($asked('claude-haiku-5-5'), fn () => null);
        $this->assertSame([
            ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => 'anBlZw==']],
            ['type' => 'text', 'text' => 'What is this?'],
        ], $this->sent[0]['body']['messages'][0]['content']);

        Http::fake([
            'api.openai.com/*' => Http::response($this->events([['type' => 'response.completed', 'response' => ['status' => 'completed', 'output' => []]]])),
            'opencode.ai/*' => Http::response($this->events([['choices' => [['delta' => ['content' => 'A page'], 'finish_reason' => 'stop']]]])),
        ]);
        app(OpenAiProvider::class)->ask($asked('gpt-6-luna'), fn () => null);
        app(OpenCodeProvider::class)->ask($asked('some-model'), fn () => null);
        Http::assertSent(fn (Request $request) => ($request['input'][0]['content'] ?? null) === [
            ['type' => 'input_image', 'image_url' => 'data:image/jpeg;base64,anBlZw=='],
            ['type' => 'input_text', 'text' => 'What is this?'],
        ]);
        Http::assertSent(fn (Request $request) => ($request['messages'][1]['content'] ?? null) === [
            ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,anBlZw==']],
            ['type' => 'text', 'text' => 'What is this?'],
        ]);
    }

    private function request(string $model, array $rounds = [], ?\Closure $tick = null): ChatRequest
    {
        return new ChatRequest(self::KEY, $model, 'Be brief.', [['role' => 'user', 'text' => 'How long did I work?']], [[
            'name' => 'get_my_attendance',
            'description' => 'Days.',
            'schema' => ['type' => 'object', 'properties' => (object) ['from' => ['type' => 'string']], 'required' => ['from']],
        ]], $rounds, 30, $tick ?? fn () => null);
    }

    /** @param  list<Response|string>  $answers */
    private function claude(array $answers): ClaudeProvider
    {
        $stack = HandlerStack::create(new MockHandler(array_map(
            fn (Response|string $answer) => is_string($answer) ? new Response(200, ['Content-Type' => 'text/event-stream'], $answer) : $answer,
            $answers,
        )));
        $stack->push(Middleware::tap(function ($request) {
            $this->sent[] = ['path' => $request->getUri()->getPath(), 'headers' => array_change_key_case($request->getHeaders()), 'body' => json_decode((string) $request->getBody(), true)];
        }));
        $claude = new ClaudeProvider;
        $claude->useClient(new Client(['handler' => $stack, 'http_errors' => false]));

        return $claude;
    }

    private function claudeMessage(): array
    {
        return ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-6', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 12, 'output_tokens' => 1]];
    }

    private function events(array $events): string
    {
        return implode('', array_map(fn (array $event) => 'event: '.($event['type'] ?? 'chunk')."\ndata: ".json_encode($event)."\n\n", $events));
    }
}

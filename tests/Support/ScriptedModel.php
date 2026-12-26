<?php

namespace Tests\Support;

use App\Services\Assistant\ChatProvider;
use App\Services\Assistant\ChatReply;
use App\Services\Assistant\ChatRequest;
use App\Services\Assistant\ProviderFailure;
use App\Services\Assistant\Providers;

/** A model that says and asks for exactly what a test wrote down, and remembers what it was told. */
class ScriptedModel extends Providers implements ChatProvider
{
    /** @var list<ChatRequest> */
    public array $asked = [];

    /** @var list<array{string, string}> */
    public array $checked = [];

    public ?ProviderFailure $problem = null;

    /** @var list<ChatReply|ProviderFailure> */
    private array $script = [];

    public static function install(): self
    {
        $model = new self;
        app()->instance(Providers::class, $model);

        return $model;
    }

    public function says(string $text): self
    {
        $this->script[] = new ChatReply($text, [], [], 100, 20);

        return $this;
    }

    /** @param  array<string, mixed>  $input */
    public function calls(string $tool, array $input = [], string $text = ''): self
    {
        $this->script[] = new ChatReply($text, [['id' => 'call_'.count($this->script), 'name' => $tool, 'input' => $input]], [], 100, 20);

        return $this;
    }

    /** @param  array<string, mixed>  $input */
    public function callsMany(string $tool, array $input, int $times): self
    {
        $this->script[] = new ChatReply('', array_map(fn (int $number) => ['id' => "call_{$number}", 'name' => $tool, 'input' => $input], range(1, $times)), [], 100, 20);

        return $this;
    }

    public function fails(ProviderFailure $failure): self
    {
        $this->script[] = $failure;

        return $this;
    }

    /** What the last tool answered, as the model read it. */
    public function lastResult(): string
    {
        $rounds = end($this->asked)->rounds;

        return (string) end(end($rounds)['results']) ?: '';
    }

    public function get(string $provider): ChatProvider
    {
        return $this;
    }

    public function ask(ChatRequest $request, callable $onText): ChatReply
    {
        $this->asked[] = $request;
        $next = array_shift($this->script) ?? new ChatReply('Done.', [], []);

        if ($next instanceof ProviderFailure) {
            throw $next;
        }
        if ($next->text !== '') {
            $onText($next->text);
        }

        return $next;
    }

    public function check(string $key, string $model): void
    {
        $this->checked[] = [$key, $model];

        if ($this->problem) {
            throw $this->problem;
        }
    }
}

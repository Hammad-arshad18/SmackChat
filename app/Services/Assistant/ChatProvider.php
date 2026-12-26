<?php

namespace App\Services\Assistant;

/** One company whose models can answer. It only turns our request into theirs and their stream into ours. */
interface ChatProvider
{
    /**
     * One request to the model.
     *
     * @param  callable(string): void  $onText  gets the answer piece by piece
     *
     * @throws ProviderFailure
     */
    public function ask(ChatRequest $request, callable $onText): ChatReply;

    /**
     * Whether a key works for a model, tried before it is saved.
     *
     * @throws ProviderFailure
     */
    public function check(string $key, string $model): void;
}

<?php

namespace App\Services\Assistant;

use Closure;
use Generator;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;
use Throwable;

/** Posts JSON to a provider and reads the server-sent events it answers with. */
class EventStream
{
    /**
     * @param  array<string, mixed>  $body
     * @param  Closure(): void  $tick  see WatchedStream
     * @return Generator<int, array<string, mixed>>
     *
     * @throws ProviderFailure
     */
    public function post(string $name, string $url, #[SensitiveParameter] string $key, array $body, int $seconds, Closure $tick): Generator
    {
        try {
            $response = Http::withToken($key)
                ->accept('text/event-stream')
                ->connectTimeout(10)
                ->timeout($seconds)
                ->withOptions(['stream' => true, 'read_timeout' => WatchedStream::SECONDS, 'allow_redirects' => false])
                ->post($url, $body);
        } catch (Throwable) {
            throw ProviderFailure::fromStatus($name, null);
        }

        if (! $response->successful()) {
            throw ProviderFailure::fromStatus($name, $response->status());
        }

        try {
            foreach ($this->lines(new WatchedStream($response->toPsrResponse()->getBody(), $tick)) as $line) {
                $data = str_starts_with($line, 'data:') ? json_decode(trim(substr($line, 5)), true) : null;

                if (is_array($data)) {
                    yield $data;
                }
            }
        } catch (AnswerStopped|ProviderFailure $ours) {
            throw $ours;
        } catch (Throwable) {
            throw ProviderFailure::fromStatus($name, null);
        }
    }

    /** @return Generator<int, string> */
    private function lines(WatchedStream $body): Generator
    {
        $buffer = '';

        while (! $body->eof()) {
            $buffer .= $body->next();

            while (($end = strpos($buffer, "\n")) !== false) {
                yield rtrim(substr($buffer, 0, $end), "\r");
                $buffer = substr($buffer, $end + 1);
            }
        }

        if ($buffer !== '') {
            yield $buffer;
        }
    }
}

<?php

namespace App\Services\Assistant;

use Closure;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * A provider's answer that is never waited for in silence. A model can think for a minute without a
 * word; `tick` is called all the same, every few seconds, and can end the wait by throwing.
 */
class WatchedStream implements StreamInterface
{
    use StreamDecoratorTrait;

    /** The longest silence between two ticks: the read timeout of the connection under it. */
    public const SECONDS = 2;

    private StreamInterface $stream;

    public function __construct(StreamInterface $stream, private Closure $tick)
    {
        $this->stream = $stream;
    }

    public function read($length): string
    {
        do {
            ($this->tick)();

            try {
                $piece = $this->stream->read($length);
            } catch (RuntimeException $exception) {
                if ($this->stream->getMetadata('timed_out') !== true) {
                    throw $exception;
                }
                $piece = '';
            }
        } while ($piece === '' && ! $this->stream->eof());

        return $piece;
    }

    /** What has arrived, at once. PHP holds back a longer read until all of it is there. */
    public function next(): string
    {
        $piece = $this->read(1);
        $waiting = $this->stream->getMetadata('unread_bytes');

        return is_int($waiting) && $waiting > 0 ? $piece.$this->stream->read($waiting) : $piece;
    }
}

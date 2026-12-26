<?php

namespace App\Services\Assistant;

use Exception;

/**
 * A provider did not answer. The message is ours, for the owner and admins. The provider's own words
 * are never passed on or logged: they can quote the key.
 * Not a RuntimeException: a client library takes those for a lost connection.
 */
class ProviderFailure extends Exception
{
    public function __construct(string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }

    public static function fromStatus(string $name, ?int $status): self
    {
        return new self(match (true) {
            $status === null => "Could not reach {$name}. Try again in a moment.",
            $status === 401 => "{$name} did not accept the API key.",
            $status === 402 => "The {$name} account has no credit left.",
            $status === 403 => "The {$name} API key may not use this model.",
            $status === 404 => "This {$name} account does not have this model.",
            $status === 429 => "{$name} is getting too many requests for this account, or its credit has run out.",
            $status >= 500 => "{$name} is having problems. Try again in a moment.",
            default => "{$name} did not accept the request.",
        }, $status);
    }
}

<?php

namespace App\Support;

use RuntimeException;

/** An expected API error, rendered as {"error":{"code","message"}} with the given status. */
final class ApiException extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self(404, 'not_found', 'Not found.');
    }

    public static function forbidden(string $message = 'Your role does not allow this action.'): self
    {
        return new self(403, 'forbidden', $message);
    }

    public static function conflict(string $code, string $message): self
    {
        return new self(409, $code, $message);
    }
}

<?php

namespace App\Monitoring\Net;

use RuntimeException;

/** Low-level stream problem (timeout, closed, TLS); the clients turn it into a Failure with a stage. */
final class StreamException extends RuntimeException
{
    public function __construct(public readonly string $kind, string $detail = '')
    {
        parent::__construct($detail);
    }
}

<?php

namespace Tests\Fakes;

use App\Monitoring\Net\Connector;
use App\Monitoring\Net\Endpoint;
use App\Monitoring\Net\LineStream;

final class StaticConnector extends Connector
{
    public function __construct(public readonly ScriptedStream $stream) {}

    public function connect(Endpoint $e, string $protocol): LineStream
    {
        return $this->stream;
    }
}

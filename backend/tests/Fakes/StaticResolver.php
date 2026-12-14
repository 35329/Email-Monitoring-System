<?php

namespace Tests\Fakes;

use App\Monitoring\Net\Resolver;

final class StaticResolver extends Resolver
{
    public function __construct(private readonly array $ips) {}

    public function resolve(string $host): array
    {
        return $this->ips;
    }
}

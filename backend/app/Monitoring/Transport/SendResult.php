<?php

namespace App\Monitoring\Transport;

use Carbon\CarbonImmutable;

final class SendResult
{
    public function __construct(
        public readonly string $code,
        public readonly ?string $enhanced,
        public readonly ?string $response,
        public readonly ?string $tls,
        public readonly CarbonImmutable $acceptedAt,
        public readonly int $durationMs,
    ) {}
}

<?php

namespace App\Monitoring\Transport;

use Carbon\CarbonImmutable;

final class Found
{
    public function __construct(public readonly string $folder, public readonly ?CarbonImmutable $receivedAt, public readonly bool $junk) {}
}

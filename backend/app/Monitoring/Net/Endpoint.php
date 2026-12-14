<?php

namespace App\Monitoring\Net;

use SensitiveParameter;

/** One mail server login. The password lives only in memory while a test runs. */
final class Endpoint
{
    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly string $encryption, // ssl (implicit TLS) | starttls
        public readonly string $username,
        #[SensitiveParameter] public readonly ?string $password,
        public readonly int $timeout = 20,
    ) {}

    public function __debugInfo(): array
    {
        return ['host' => $this->host, 'port' => $this->port, 'encryption' => $this->encryption, 'username' => $this->username, 'password' => '***'];
    }
}

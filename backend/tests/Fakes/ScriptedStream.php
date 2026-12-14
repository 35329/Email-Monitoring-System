<?php

namespace Tests\Fakes;

use App\Monitoring\Net\LineStream;
use App\Monitoring\Net\StreamException;

/** Plays back server lines in order and records everything the client writes. */
final class ScriptedStream implements LineStream
{
    public string $written = '';

    public bool $tls = false;

    /** @param list<string> $lines server output, one entry per line (literals: raw bytes entries) */
    public function __construct(private array $lines, bool $implicitTls = true)
    {
        $this->tls = $implicitTls;
    }

    public function readLine(): string
    {
        if (! $this->lines) {
            throw new StreamException('closed');
        }

        return array_shift($this->lines);
    }

    public function read(int $n): string
    {
        return $this->readLine();
    }

    public function write(string $data): void
    {
        $this->written .= $data;
    }

    public function startTls(): void
    {
        $this->tls = true;
    }

    public function tlsInfo(): ?string
    {
        return $this->tls ? 'TLSv1.3 TEST' : null;
    }

    public function close(): void {}
}

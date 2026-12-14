<?php

namespace App\Monitoring\Net;

interface LineStream
{
    /** One line without the trailing CRLF. Throws StreamException on timeout or close. */
    public function readLine(): string;

    /** Exactly $n bytes (IMAP literals). */
    public function read(int $n): string;

    public function write(string $data): void;

    /** Upgrades the connection to TLS with full certificate verification. */
    public function startTls(): void;

    /** e.g. "TLSv1.3 TLS_AES_256_GCM_SHA384", or null before TLS. */
    public function tlsInfo(): ?string;

    public function close(): void;
}

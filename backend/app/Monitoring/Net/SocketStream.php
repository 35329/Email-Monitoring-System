<?php

namespace App\Monitoring\Net;

final class SocketStream implements LineStream
{
    /** @param resource $stream */
    public function __construct(private $stream, private readonly string $host, private readonly ?string $caFile) {}

    public function readLine(): string
    {
        $line = fgets($this->stream, 16384);
        if ($line === false) {
            $this->fail();
        }

        return rtrim($line, "\r\n");
    }

    public function read(int $n): string
    {
        $data = '';
        while (strlen($data) < $n) {
            $chunk = fread($this->stream, min(8192, $n - strlen($data)));
            if ($chunk === false || $chunk === '') {
                $this->fail();
            }
            $data .= $chunk;
        }

        return $data;
    }

    public function write(string $data): void
    {
        $left = $data;
        while ($left !== '') {
            $n = @fwrite($this->stream, $left);
            if ($n === false || $n === 0) {
                $this->fail();
            }
            $left = substr($left, $n);
        }
    }

    public function startTls(): void
    {
        foreach (Connector::tlsOptions($this->host, $this->caFile) as $key => $value) {
            stream_context_set_option($this->stream, 'ssl', $key, $value);
        }
        $warning = '';
        set_error_handler(function (int $no, string $msg) use (&$warning) {
            $warning .= ' '.$msg;

            return true;
        });
        try {
            $ok = stream_socket_enable_crypto($this->stream, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
        } finally {
            restore_error_handler();
        }
        if ($ok !== true) {
            $kind = preg_match('/certificate verify failed|peer certificate|did not match/i', $warning) ? 'tls_cert' : 'tls_handshake';
            throw new StreamException($kind, trim($warning));
        }
    }

    public function tlsInfo(): ?string
    {
        $crypto = stream_get_meta_data($this->stream)['crypto'] ?? null;

        return $crypto ? trim(($crypto['protocol'] ?? '').' '.($crypto['cipher_name'] ?? '')) : null;
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            @fclose($this->stream);
        }
    }

    private function fail(): never
    {
        $meta = is_resource($this->stream) ? stream_get_meta_data($this->stream) : [];
        throw new StreamException(! empty($meta['timed_out']) ? 'timeout' : 'closed');
    }

    public function __destruct()
    {
        $this->close();
    }
}

<?php

namespace App\Monitoring\Net;

use App\Monitoring\Failure;
use App\Monitoring\MailFailure;
use Composer\CaBundle\CaBundle;

/**
 * Opens mail connections safely:
 * - SSRF guard: the host must resolve only to public addresses, and we connect to the address
 *   we checked (no second DNS lookup an attacker could change in between).
 * - TLS always verified (certificate chain + host name). Never disabled, never downgraded.
 */
class Connector
{
    public function __construct(
        private readonly Resolver $resolver = new Resolver,
        private readonly ?string $caFile = null,
        private readonly bool $allowPrivateAddresses = false,
    ) {}

    public function connect(Endpoint $e, string $protocol): LineStream
    {
        $started = hrtime(true);
        $ips = $this->resolver->resolve($e->host);
        if (! $ips) {
            throw new MailFailure(new Failure('DNS', 'dns', 'dns_nxdomain', host: $e->host, dns: 'no A/AAAA records', durationMs: self::ms($started)));
        }
        if (! $this->allowPrivateAddresses) {
            foreach ($ips as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    throw new MailFailure(new Failure('DNS', 'dns', 'private_address', host: $e->host, dns: 'resolves to a private or reserved address', durationMs: self::ms($started)));
                }
            }
        }
        $dns = implode(', ', $ips);
        $ip = $ips[0];
        $target = str_contains($ip, ':') ? "[{$ip}]" : $ip;
        $scheme = $e->encryption === 'ssl' ? 'tls' : 'tcp';

        $context = stream_context_create(['ssl' => self::tlsOptions($e->host, $this->caFile)]);
        $warning = '';
        set_error_handler(function (int $no, string $msg) use (&$warning) {
            $warning .= ' '.$msg;

            return true;
        });
        try {
            $stream = stream_socket_client("{$scheme}://{$target}:{$e->port}", $errno, $errstr, $e->timeout, STREAM_CLIENT_CONNECT, $context);
        } finally {
            restore_error_handler();
        }
        if ($stream === false) {
            // Drop "tls://1.2.3.4:465" from PHP's text so the scheme is not mistaken for a TLS error.
            $detail = trim(preg_replace('#\b(tls|tcp)://\S+#', '', $errstr.' '.$warning) ?? '');
            $kind = match (true) {
                (bool) preg_match('/certificate verify failed|peer certificate|did not match expected/i', $detail) => 'tls_cert',
                (bool) preg_match('/timed out|timeout|failed to respond/i', $detail) || in_array($errno, [110, 10060], true) => 'timeout',
                (bool) preg_match('/refused|actively refused/i', $detail) || in_array($errno, [111, 10061], true) => 'refused',
                (bool) preg_match('/SSL|TLS|crypto/i', $detail) => 'tls_handshake',
                default => 'connect_error',
            };
            $tlsKind = in_array($kind, ['tls_cert', 'tls_handshake'], true);
            throw new MailFailure(new Failure(
                $tlsKind ? 'TLS' : $protocol, $tlsKind ? 'tls' : 'connect', $kind,
                response: Failure::sanitize(self::stripPaths($detail)), transient: in_array($kind, ['timeout', 'connect_error'], true),
                dns: $dns, durationMs: self::ms($started), host: $e->host,
            ));
        }
        stream_set_timeout($stream, $e->timeout);

        return new SocketStream($stream, $e->host, $this->caFile);
    }

    public static function tlsOptions(string $host, ?string $caFile): array
    {
        $options = [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'peer_name' => $host,
            'SNI_enabled' => true,
            'disable_compression' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ];
        $ca = $caFile ?: CaBundle::getSystemCaRootBundlePath();
        $options[is_dir($ca) ? 'capath' : 'cafile'] = $ca;

        return $options;
    }

    private static function stripPaths(string $text): string
    {
        return preg_replace('/ in [A-Z]?:?[\\\\\/][^ ]+ on line \d+/', '', $text) ?? $text;
    }

    private static function ms(int $started): int
    {
        return (int) ((hrtime(true) - $started) / 1_000_000);
    }
}

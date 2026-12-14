<?php

namespace App\Monitoring;

/**
 * What went wrong during one SMTP/IMAP/DNS/TLS step, in a form the Diagnoser can classify.
 * Built only from server replies and local errors: it never contains credentials.
 */
final class Failure
{
    /**
     * @param  string  $protocol  SMTP | IMAP | DNS | TLS | SYSTEM
     * @param  string  $stage  dns, connect, tls, greeting, ehlo, starttls, auth, mail_from, rcpt_to, data,
     *                         imap_login, imap_select, imap_search, delivery_wait, bounce, credentials, mailbox_config
     * @param  string  $kind  dns_nxdomain, dns_temporary, private_address, refused, timeout, closed, tls_cert,
     *                        tls_handshake, starttls_unavailable, auth_mechanism, smtp_reply, imap_no, imap_bad,
     *                        protocol_error, not_delivered, bounced, missing_password, decrypt_failed, not_configured
     */
    public function __construct(
        public readonly string $protocol,
        public readonly string $stage,
        public readonly string $kind,
        public readonly ?string $code = null,
        public readonly ?string $enhanced = null,
        public readonly ?string $response = null,
        public readonly bool $transient = false,
        public readonly ?string $tls = null,
        public readonly ?string $dns = null,
        public readonly ?int $durationMs = null,
        public readonly ?string $host = null,
        public readonly int $retryCount = 0,
    ) {}

    public function withRetryCount(int $n): self
    {
        $a = $this->toArray();
        $a['retryCount'] = $n;

        return self::fromArray($a);
    }

    public function toArray(): array
    {
        return get_object_vars($this);
    }

    public static function fromArray(array $a): self
    {
        return new self(
            $a['protocol'], $a['stage'], $a['kind'], $a['code'] ?? null, $a['enhanced'] ?? null,
            $a['response'] ?? null, (bool) ($a['transient'] ?? false), $a['tls'] ?? null, $a['dns'] ?? null,
            $a['durationMs'] ?? null, $a['host'] ?? null, (int) ($a['retryCount'] ?? 0),
        );
    }

    /** Server text is untrusted and may be long: one line, printable, at most 300 characters. */
    public static function sanitize(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $text = preg_replace('/[^\x20-\x7E]+/', ' ', $text) ?? '';

        return mb_substr(trim(preg_replace('/\s+/', ' ', $text) ?? ''), 0, 300) ?: null;
    }
}

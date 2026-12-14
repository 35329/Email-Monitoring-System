<?php

namespace App\Monitoring;

use App\Models\EmailAccount;
use App\Models\MonitoringMailbox;
use App\Monitoring\Net\Endpoint;
use App\Support\CredentialCipher;
use Throwable;

/** Decrypts a saved password just in time; the plaintext lives only inside the Endpoint. */
final class Credentials
{
    public function __construct(private readonly CredentialCipher $cipher) {}

    /** @throws MailFailure */
    public function forAccount(EmailAccount $a, string $p): Endpoint
    {
        return $this->endpoint($a, $p, 'email_account', $a->connection_timeout_s);
    }

    /** @throws MailFailure */
    public function forMailbox(MonitoringMailbox $m, string $p, int $timeout): Endpoint
    {
        return $this->endpoint($m, $p, 'monitoring_mailbox', $timeout);
    }

    private function endpoint(EmailAccount|MonitoringMailbox $m, string $p, string $purpose, int $timeout): Endpoint
    {
        $protocol = strtoupper($p);
        $encrypted = $m->{"{$p}_password_enc"};
        if ($encrypted === null) {
            throw new MailFailure(new Failure($protocol, 'credentials', 'missing_password'));
        }
        try {
            $password = $this->cipher->decrypt($encrypted, "{$purpose}.{$p}");
        } catch (Throwable) {
            throw new MailFailure(new Failure($protocol, 'credentials', 'decrypt_failed'));
        }

        return new Endpoint($m->{"{$p}_hostname"}, (int) $m->{"{$p}_port"}, $m->{"{$p}_encryption"}, $m->{"{$p}_username"}, $password, $timeout);
    }
}

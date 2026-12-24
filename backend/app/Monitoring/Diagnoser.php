<?php

namespace App\Monitoring;

/**
 * Deterministic failure classification: the same Failure always gives the same diagnosis.
 * Rules are checked top to bottom; the first match wins. No AI, no network.
 *
 * $side says whose server failed:
 *  - employee:   the mailbox being tested. A real problem for that employee.
 *  - monitoring: the platform's own test mailbox. The employee's result is INCONCLUSIVE.
 */
final class Diagnoser
{
    private const OPERATIONS = [
        'dns' => 'DNS lookup of the mail server',
        'connect' => 'Connection to the mail server',
        'tls' => 'TLS handshake',
        'greeting' => 'Server greeting',
        'ehlo' => 'SMTP EHLO',
        'starttls' => 'STARTTLS upgrade',
        'auth' => 'SMTP authentication',
        'mail_from' => 'SMTP sender (MAIL FROM)',
        'rcpt_to' => 'SMTP recipient (RCPT TO)',
        'data' => 'SMTP message transfer (DATA)',
        'capability' => 'IMAP capability check',
        'imap_login' => 'IMAP login',
        'imap_select' => 'IMAP open inbox',
        'imap_list' => 'IMAP folder list',
        'imap_search' => 'IMAP search for test message',
        'imap_fetch' => 'IMAP search for test message',
        'imap_store' => 'IMAP cleanup of test message',
        'delivery_wait' => 'Waiting for the test message',
        'bounce' => 'Bounce report',
        'credentials' => 'Saved mailbox password',
        'mailbox_config' => 'Monitoring mailbox setup',
    ];

    /** @return array<string, mixed> attributes for App\Models\Diagnostic (without project/account/run) */
    public function diagnose(Failure $f, string $direction, string $side = 'employee'): array
    {
        $rule = $this->classify($f, $direction);
        $operation = self::OPERATIONS[$f->stage] ?? ucfirst(str_replace('_', ' ', $f->stage));

        if ($side === 'monitoring' && $f->stage === 'mailbox_config') {
            return $this->build($f, $operation, [
                'category' => 'MONITORING_INFRASTRUCTURE_FAILURE', 'status' => 'INCONCLUSIVE', 'certainty' => 'CONFIRMED',
                'severity' => 'CRITICAL', 'confidence' => 'HIGH', 'retry' => false,
                'explanation' => 'No monitoring mailbox is set up, so delivery could not be tested. This is not a failure of the employee\'s mailbox.',
                'causes' => ['The platform\'s monitoring mailbox has not been added yet', 'It was removed'],
                'action' => 'A super admin adds the monitoring mailbox under Settings and runs its connection test.',
            ]);
        }
        if ($side === 'monitoring') {
            return $this->build($f, $operation, [
                'category' => 'MONITORING_INFRASTRUCTURE_FAILURE', 'status' => 'INCONCLUSIVE', 'certainty' => 'INCONCLUSIVE',
                'severity' => 'HIGH', 'confidence' => 'HIGH', 'retry' => true,
                'explanation' => "The platform's own monitoring mailbox failed ({$operation}), so this account's "
                    .($direction === 'outgoing' ? 'sending' : 'receiving').' result is unknown. This is not a failure of the employee\'s mailbox. '
                    .'Underlying problem: '.lcfirst($rule['explanation']),
                'causes' => $rule['causes'],
                'action' => 'Check the monitoring mailbox under Settings and run its connection test. '.$rule['action'],
            ]);
        }

        return $this->build($f, $operation, $rule);
    }

    private function build(Failure $f, string $operation, array $r): array
    {
        return [
            'protocol' => in_array($f->protocol, ['SMTP', 'IMAP', 'DNS', 'TLS', 'SYSTEM'], true) ? $f->protocol : 'SYSTEM',
            'operation' => $operation,
            'error_stage' => strtoupper(str_replace('_', ' ', $f->stage)).($f->kind !== 'smtp_reply' ? ' ('.str_replace('_', ' ', $f->kind).')' : ''),
            'category' => $r['category'],
            'status' => $r['status'] ?? 'FAILED',
            'certainty' => $r['certainty'],
            'severity' => $r['severity'],
            'confidence' => $r['confidence'],
            'retry_recommended' => $r['retry'],
            'explanation' => $r['explanation'],
            'possible_causes' => $r['causes'],
            'recommended_action' => $r['action'],
            'technical' => [
                'exception_type' => $f->kind,
                'smtp_response_code' => $f->protocol === 'SMTP' || $f->stage === 'bounce' ? $f->code : null,
                'enhanced_status_code' => $f->enhanced,
                'server_response' => $f->protocol !== 'IMAP' ? $f->response : null,
                'imap_response' => $f->protocol === 'IMAP' ? $f->response : null,
                'dns_result' => $f->dns,
                'tls_result' => $f->tls ?? ($f->protocol === 'TLS' ? 'failed' : null),
                'duration_ms' => $f->durationMs,
                'retry_count' => $f->retryCount,
                'host' => $f->host,
            ],
        ];
    }

    /**
     * The recipient's mailbox is full, whether the server refused at once or the message bounced.
     * The usual codes are 452/552 and x.2.2, but some servers only say it in words: cPanel answers
     * "550 Mailbox is full / Blocks limit exceeded", which Gmail reports as 5.7.0. A full server
     * disk (x.3.x) and a sending limit are different problems.
     */
    public static function isMailboxFull(Failure $f): bool
    {
        if ($f->protocol !== 'SMTP') {
            return false;
        }
        $code = (int) $f->code;
        $fullCode = in_array($code, [452, 552], true);
        $enhanced = $f->enhanced ?? '';
        $text = strtolower($f->response ?? '');

        if (str_ends_with($enhanced, '.2.2') && ($fullCode || $f->kind === 'bounced') || ($code === 552 && $f->kind === 'bounced')) {
            return true;
        }
        if (preg_match('/^[45]\.3\./', $enhanced) || preg_match('/system storage|\b(sending|daily|hourly)\b/', $text)) {
            return false;
        }

        return $fullCode
            ? preg_match('/quota|full|storage/', $text) === 1
            : $code >= 400 && preg_match('/(mailbox|inbox) (is )?(full|over)|mailbox quota|over ?quota|quota (is )?(exceeded|full)|exceeded .{0,30}quota|out of storage|(blocks|inode) limit exceeded/', $text) === 1;
    }

    private function classify(Failure $f, string $direction): array
    {
        // Follow the server that failed, not the test direction: the incoming test also needs the
        // monitoring mailbox's SMTP, and a failure there is a sending problem.
        $sends = match ($f->protocol) {
            'SMTP' => true,
            'IMAP' => false,
            default => $direction === 'outgoing',
        };
        $cannot = $sends ? 'This mailbox cannot send email' : 'This mailbox cannot receive email';
        $code = (int) ($f->code ?? 0);
        $enh = $f->enhanced ?? '';
        $text = strtolower($f->response ?? '');
        $smtp = $f->protocol === 'SMTP';
        $imap = $f->protocol === 'IMAP';

        return match (true) {
            // ---------------------------------------------------------------- setup
            $f->kind === 'missing_password' || $f->kind === 'not_configured' => [
                'category' => 'NOT_CONFIGURED', 'certainty' => 'CONFIRMED', 'severity' => 'MEDIUM', 'confidence' => 'HIGH', 'retry' => false,
                'explanation' => 'The '.($direction === 'outgoing' ? 'sending (SMTP)' : 'receiving (IMAP)').' settings are incomplete, so this direction was not tested.',
                'causes' => ['No password saved for this server', 'The account was added without full settings'],
                'action' => 'Edit the account and enter the missing settings, then run the test again.',
            ],
            $f->kind === 'decrypt_failed' => [
                'category' => 'MONITORING_INFRASTRUCTURE_FAILURE', 'status' => 'INCONCLUSIVE', 'certainty' => 'CONFIRMED', 'severity' => 'CRITICAL', 'confidence' => 'HIGH', 'retry' => false,
                'explanation' => 'The saved password could not be decrypted on the server, so the test could not run.',
                'causes' => ['EHM_CREDENTIAL_KEY in the server .env was changed or lost', 'The database was restored from another installation'],
                'action' => 'Restore the original EHM_CREDENTIAL_KEY, or enter the mailbox passwords again.',
            ],

            // ---------------------------------------------------------------- delivery
            self::isMailboxFull($f) => [
                'category' => 'MAILBOX_FULL', 'certainty' => 'CONFIRMED', 'severity' => 'HIGH', 'confidence' => 'HIGH', 'retry' => false,
                'explanation' => 'The receiving mailbox is full, so new email is refused.',
                'causes' => ['The mailbox reached its storage quota'],
                'action' => 'Free up space in the mailbox or raise its quota in the hosting panel.',
            ],
            $f->kind === 'bounced' => [
                'category' => preg_match('/^5\.1\./', $enh) ? 'MAILBOX_UNAVAILABLE' : 'DELIVERY_FAILURE',
                'certainty' => 'CONFIRMED', 'severity' => 'HIGH', 'confidence' => 'HIGH', 'retry' => false,
                'explanation' => 'The test message was accepted by the sending server but then bounced back as undeliverable.',
                'causes' => ['The recipient mailbox is disabled or missing', 'The receiving server rejected the message after accepting it'],
                'action' => 'Read the bounce reason below and fix the recipient mailbox in the hosting panel.',
            ],
            $f->kind === 'not_delivered' => [
                'category' => 'DELIVERY_FAILURE', 'status' => 'DELAYED', 'certainty' => 'TEMPORARY', 'severity' => 'MEDIUM', 'confidence' => 'MEDIUM', 'retry' => true,
                'explanation' => 'The server accepted the test message, but it did not arrive in the '.($direction === 'outgoing' ? 'monitoring' : 'employee\'s').' mailbox within the waiting time. Accepted is not the same as delivered.',
                'causes' => ['Slow delivery or a queue at the provider', 'The message was filtered or quarantined', 'Forwarding rules move it elsewhere', 'SPF/DKIM/DMARC problems led to silent filtering'],
                'action' => 'Check the next run. If messages keep missing, look for them in quarantine or spam and check the domain\'s SPF, DKIM and DMARC.',
            ],

            // ---------------------------------------------------------------- DNS
            $f->kind === 'private_address' => [
                'category' => 'CONFIGURATION_ERROR', 'certainty' => 'CONFIRMED', 'severity' => 'HIGH', 'confidence' => 'HIGH', 'retry' => false,
                'explanation' => 'The mail server name points to a private or internal network address. For safety the platform only connects to public mail servers.',
                'causes' => ['Wrong server name', 'An internal-only DNS record'],
                'action' => 'Use the public mail server name your provider publishes.',
            ],
            $f->kind === 'dns_nxdomain' => [
                'category' => 'DNS_FAILURE', 'certainty' => 'CONFIRMED', 'severity' => 'HIGH', 'confidence' => 'HIGH', 'retry' => false,
                'explanation' => "{$cannot}: the mail server name ".($f->host ? "\"{$f->host}\" " : '').'does not exist in DNS.',
                'causes' => ['Typing mistake in the server name', 'The domain expired or its DNS records were removed', 'The provider changed its server names'],
                'action' => 'Copy the exact server name from the mail provider (hPanel for Hostinger, cPanel > Email Accounts > Connect Devices for HostGator) and save it again.',
            ],
            $f->kind === 'dns_temporary' => [
                'category' => 'DNS_FAILURE', 'certainty' => 'TEMPORARY', 'severity' => 'MEDIUM', 'confidence' => 'MEDIUM', 'retry' => true,
                'explanation' => 'The mail server name could not be looked up right now.',
                'causes' => ['Temporary DNS outage'], 'action' => 'No action needed if the next test passes.',
            ],

            // ---------------------------------------------------------------- TLS
            $f->kind === 'tls_cert' => [
                'category' => 'TLS_FAILURE', 'certainty' => 'CONFIRMED', 'severity' => 'HIGH', 'confidence' => 'HIGH', 'retry' => false,
                'explanation' => "{$cannot} securely: the server's TLS certificate is not valid for this server name. The platform never ignores certificate errors.",
                'causes' => ['The server name is an alias not covered by the certificate', 'The certificate expired', 'A self-signed certificate'],
                'action' => 'Use the server name printed on the certificate (often the hosting server\'s own name, e.g. gatorXXXX.hostgator.com), or ask the provider to renew the certificate.',
            ],
            $f->kind === 'tls_handshake' => [
                'category' => 'TLS_FAILURE', 'certainty' => 'SUSPECTED', 'severity' => 'HIGH', 'confidence' => 'MEDIUM', 'retry' => true,
                'explanation' => 'The secure (TLS) connection could not be set up.',
                'causes' => ['Port and encryption do not match (465 needs SSL/TLS, 587 needs STARTTLS)', 'The server only supports outdated TLS versions'],
                'action' => 'Check port and encryption against the provider\'s settings.',
            ],
            $f->kind === 'starttls_unavailable' => [
                'category' => 'CONFIGURATION_ERROR', 'certainty' => 'CONFIRMED', 'severity' => 'HIGH', 'confidence' => 'HIGH', 'retry' => false,
                'explanation' => 'The server did not offer STARTTLS on port 587. The platform will not send the login unencrypted.',
                'causes' => ['The provider expects port 465 (SSL/TLS)', 'STARTTLS is disabled on this server'],
                'action' => 'Switch the account to port 465 with SSL/TLS.',
            ],

            // ---------------------------------------------------------------- connection
            $f->kind === 'refused' => [
                'category' => 'CONNECTION_FAILURE', 'certainty' => 'SUSPECTED', 'severity' => 'HIGH', 'confidence' => 'MEDIUM', 'retry' => true,
                'explanation' => "{$cannot}: the mail server refused the connection on this port.",
                'causes' => ['Wrong port', 'The mail service is down', 'The monitoring host blocks this outgoing port'],
                'action' => 'Check the port with the provider. If every account on this provider fails the same way, ask the hosting company whether the port is blocked.',
            ],
            in_array($f->kind, ['timeout', 'connect_error', 'closed'], true) && in_array($f->stage, ['connect', 'greeting'], true) => [
                'category' => 'CONNECTION_FAILURE', 'certainty' => 'TEMPORARY', 'severity' => 'MEDIUM', 'confidence' => 'MEDIUM', 'retry' => true,
                'explanation' => 'The mail server did not answer in time.',
                'causes' => ['Temporary network or provider problem', 'A firewall drops connections to this port', 'Wrong server name or port'],
                'action' => 'No action needed if the next test passes. If it keeps failing, check server name and port.',
            ],

            // ---------------------------------------------------------------- SMTP auth
            $smtp && $f->stage === 'auth' && $f->kind === 'auth_mechanism' => [
                'category' => 'CONFIGURATION_ERROR', 'certainty' => 'CONFIRMED', 'severity' => 'HIGH', 'confidence' => 'HIGH', 'retry' => false,
                'explanation' => 'The server does not offer password login (PLAIN or LOGIN) on this connection.',
                'causes' => ['Wrong port or encryption', 'The provider requires OAuth (not supported in this release)'],
                'action' => 'Check the port and encryption settings with the provider.',
            ],
            $smtp && $f->stage === 'auth' && ($code === 535 || $code === 534 || str_starts_with($enh, '5.7.8') || $code === 530) => [
                'category' => 'AUTHENTICATION_FAILURE', 'certainty' => 'CONFIRMED', 'severity' => 'HIGH', 'confidence' => 'HIGH', 'retry' => false,
                'explanation' => "{$cannot}: the outgoing mail server rejected the saved username or password.",
                'causes' => ['The mailbox password was changed', 'The saved password is incorrect', 'SMTP login is disabled for this mailbox', 'The account is suspended'],
                'action' => 'Ask the employee or mail administrator to confirm the current password, then update it on this account and run the test again.',
            ],

            // ---------------------------------------------------------------- SMTP replies
            $smtp && ($code === 421 || $code === 450 || $code === 451 || str_starts_with($enh, '4.7.')) && preg_match('/rate|limit|too many|exceed|throttl/', $text) => [
                'category' => 'RATE_LIMITED', 'certainty' => 'TEMPORARY', 'severity' => 'MEDIUM', 'confidence' => 'HIGH', 'retry' => true,
                'explanation' => 'The mail server is temporarily limiting this mailbox (too many messages or connections).',
                'causes' => ['The hourly sending limit was reached', 'Many connections in a short time'],
                'action' => 'Wait and test again later. If it repeats daily, check the mailbox\'s sending volume and the provider\'s limits.',
            ],
            $smtp && $f->stage === 'rcpt_to' && $code >= 500 && (preg_match('/^5\.1\.[0-6]/', $enh) || preg_match('/unknown|no such|does not exist|not found|invalid recipient|unrouteable/', $text)) => [
                'category' => 'MAILBOX_UNAVAILABLE', 'certainty' => 'CONFIRMED', 'severity' => 'CRITICAL', 'confidence' => 'HIGH', 'retry' => false,
                'explanation' => 'The recipient mailbox does not exist or is disabled on its mail server.',
                'causes' => ['The email address was deleted or renamed', 'A typing mistake in the address', 'The domain\'s mail is hosted elsewhere'],
                'action' => 'Check that the address exists in the hosting panel and that the domain\'s MX records point to it.',
            ],
            $smtp && $code >= 500 && (str_starts_with($enh, '5.7.') || preg_match('/spf|dmarc|dkim|policy|spam|blocked|relay|blacklist|blocklist/', $text)) => [
                'category' => 'DELIVERY_FAILURE', 'certainty' => 'CONFIRMED', 'severity' => 'HIGH', 'confidence' => 'MEDIUM', 'retry' => false,
                'explanation' => 'The message was refused by a mail policy (authentication, spam or relay rules).',
                'causes' => ['SPF, DKIM or DMARC records of the sending domain are missing or wrong', 'The sending server is on a blocklist', 'The server does not allow relaying for this sender'],
                'action' => 'Check the sending domain\'s SPF, DKIM and DMARC records, and that the "from" address belongs to the logged-in mailbox.',
            ],
            $smtp && $code >= 400 && $code < 500 => [
                'category' => 'TEMPORARY_PROVIDER_FAILURE', 'certainty' => 'TEMPORARY', 'severity' => 'MEDIUM', 'confidence' => 'MEDIUM', 'retry' => true,
                'explanation' => 'The mail server reported a temporary problem and asked to try again later.',
                'causes' => ['Provider maintenance or overload', 'Greylisting'],
                'action' => 'No action needed if the next test passes.',
            ],
            $smtp && $code >= 500 => [
                'category' => 'SMTP_FAILURE', 'certainty' => 'CONFIRMED', 'severity' => 'HIGH', 'confidence' => 'MEDIUM', 'retry' => false,
                'explanation' => "{$cannot}: the mail server permanently rejected the message at the ".strtoupper(str_replace('_', ' ', $f->stage)).' step.',
                'causes' => ['See the server response below for the provider\'s reason'],
                'action' => 'Read the server response and contact the mail provider if it is unclear.',
            ],

            // ---------------------------------------------------------------- IMAP
            $imap && $f->stage === 'imap_login' && ($f->code === 'AUTHENTICATIONFAILED' || $f->code === 'AUTHORIZATIONFAILED' || $f->kind === 'imap_no') && ! $f->transient => [
                'category' => 'AUTHENTICATION_FAILURE', 'certainty' => 'CONFIRMED', 'severity' => 'HIGH', 'confidence' => 'HIGH', 'retry' => false,
                'explanation' => 'The incoming mail server (IMAP) rejected the saved username or password, so the inbox could not be checked.',
                'causes' => ['The mailbox password was changed', 'The saved password is incorrect', 'IMAP access is disabled for this mailbox'],
                'action' => 'Verify the IMAP username and password in the mail provider panel and update them here.',
            ],
            $imap && $f->stage === 'imap_login' && $f->kind === 'auth_mechanism' => [
                'category' => 'CONFIGURATION_ERROR', 'certainty' => 'CONFIRMED', 'severity' => 'HIGH', 'confidence' => 'HIGH', 'retry' => false,
                'explanation' => 'The IMAP server does not allow password login on this connection.',
                'causes' => ['The provider requires OAuth or app passwords'],
                'action' => 'Check the provider\'s IMAP settings.',
            ],
            $imap && in_array($f->code, ['UNAVAILABLE', 'INUSE', 'SERVERBUG'], true) => [
                'category' => 'TEMPORARY_PROVIDER_FAILURE', 'certainty' => 'TEMPORARY', 'severity' => 'MEDIUM', 'confidence' => 'MEDIUM', 'retry' => true,
                'explanation' => 'The IMAP server is temporarily unavailable.',
                'causes' => ['Provider maintenance or overload'], 'action' => 'No action needed if the next test passes.',
            ],
            $imap && $f->code === 'LIMIT' => [
                'category' => 'RATE_LIMITED', 'certainty' => 'TEMPORARY', 'severity' => 'MEDIUM', 'confidence' => 'HIGH', 'retry' => true,
                'explanation' => 'The IMAP server is limiting connections for this mailbox.',
                'causes' => ['Too many devices or apps connected at the same time'],
                'action' => 'Wait and test again. If it repeats, reduce the number of connected apps.',
            ],
            $imap => [
                'category' => 'IMAP_FAILURE', 'certainty' => $f->transient ? 'TEMPORARY' : 'SUSPECTED', 'severity' => 'MEDIUM', 'confidence' => 'MEDIUM', 'retry' => true,
                'explanation' => 'The inbox could not be checked: the IMAP server returned an error ('.(self::OPERATIONS[$f->stage] ?? $f->stage).').',
                'causes' => ['Temporary IMAP problem', 'An unusual server configuration'],
                'action' => 'Run the test again. If it repeats, contact the mail provider with the response below.',
            ],

            default => [
                'category' => 'UNKNOWN_ERROR', 'certainty' => 'SUSPECTED', 'severity' => 'MEDIUM', 'confidence' => 'LOW', 'retry' => true,
                'explanation' => 'The test failed for a reason the platform could not classify.',
                'causes' => ['See the technical details below'],
                'action' => 'Run the test again. If it repeats, share the technical details with the mail provider.',
            ],
        };
    }
}

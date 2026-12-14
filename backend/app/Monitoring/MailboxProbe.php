<?php

namespace App\Monitoring;

use App\Models\MonitoringMailbox;
use App\Monitoring\Transport\MailTransport;

/** SMTP + IMAP login to the monitoring mailbox. Nothing is sent. Updates its status. */
final class MailboxProbe
{
    public static function check(MailTransport $transport, Credentials $credentials, Diagnoser $diagnoser, MonitoringMailbox $mailbox, int $timeout): ?Failure
    {
        $failure = null;
        try {
            $transport->verify($credentials->forMailbox($mailbox, 'smtp', $timeout), $credentials->forMailbox($mailbox, 'imap', $timeout));
        } catch (MailFailure $x) {
            $failure = $x->failure;
        }
        $mailbox->forceFill([
            'status' => $failure ? 'FAILING' : 'OK',
            'last_checked_at' => now(),
            'last_error' => $failure ? mb_substr($diagnoser->diagnose($failure, 'outgoing')['explanation'].' '.($failure->response ?? ''), 0, 500) : null,
        ])->save();

        return $failure;
    }
}

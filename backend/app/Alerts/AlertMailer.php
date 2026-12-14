<?php

namespace App\Alerts;

use App\Models\NotificationLog;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sends plain-text alert emails through Laravel's mailer (MAIL_* in .env: on HostGator a cPanel
 * mailbox over SMTP with TLS). Every attempt is written to notification_logs.
 */
final class AlertMailer
{
    private int $sent = 0;

    public function __construct(private readonly int $maxPerPass = 200) {}

    public function sentCount(): int
    {
        return $this->sent;
    }

    /**
     * @param  string[]  $recipients
     * @param  array{name: string, data: string}|null  $attachment
     */
    public function send(?int $projectId, array $recipients, string $type, ?string $key, string $subject, string $body, ?array $attachment = null): void
    {
        $subject = mb_substr(trim(preg_replace('/[\r\n]+/', ' ', $subject) ?? ''), 0, 250);
        foreach ($recipients as $to) {
            $log = NotificationLog::create([
                'project_id' => $projectId, 'recipient' => $to, 'notification_type' => $type, 'incident_key' => $key,
                'subject' => $subject, 'body' => $body, 'status' => 'PENDING',
            ]);
            $this->deliver($log, $attachment);
        }
    }

    /** Recorded without sending, with the reason (so "why no email?" has an answer). */
    public function suppress(?int $projectId, string $type, ?string $key, string $subject, string $reason): void
    {
        NotificationLog::create([
            'project_id' => $projectId, 'recipient' => '-', 'notification_type' => $type, 'incident_key' => $key,
            'subject' => mb_substr($subject, 0, 250), 'status' => 'SUPPRESSED', 'error' => $reason,
        ]);
    }

    /** Emails left PENDING by an earlier pass that hit the per-pass limit. */
    public function sendPending(): void
    {
        NotificationLog::where('status', 'PENDING')->where('created_at', '>', now()->subDay())
            ->where('notification_type', '!=', 'DAILY_REPORT') // reports carry an attachment; never resent half-built
            ->orderBy('id')->limit(max(0, $this->maxPerPass - $this->sent))->get()
            ->each(fn (NotificationLog $log) => $this->deliver($log, null));
    }

    private function deliver(NotificationLog $log, ?array $attachment): void
    {
        if ($this->sent >= $this->maxPerPass) {
            return; // stays PENDING for the next pass
        }
        $this->sent++;
        try {
            Mail::raw((string) $log->body, function ($m) use ($log, $attachment) {
                $m->to($log->recipient)->subject($log->subject);
                $m->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');
                if ($attachment) {
                    $m->attachData($attachment['data'], $attachment['name'], ['mime' => 'text/csv']);
                }
            });
            $log->update(['status' => 'SENT', 'sent_at' => now(), 'error' => null]);
        } catch (Throwable $e) {
            $log->update(['status' => 'FAILED', 'error' => self::safeError($e)]);
            Log::warning('Alert email failed', ['notification_id' => $log->id, 'exception' => $e::class]);
        }
    }

    /** Mail transport errors can quote the SMTP login name; keep only the reason. */
    public static function safeError(Throwable $e): string
    {
        $msg = preg_replace('/(username|user|login)\s+"[^"]*"/i', '$1 "***"', $e->getMessage()) ?? '';

        return mb_substr(class_basename($e).': '.preg_replace('/\s+/', ' ', $msg), 0, 500);
    }
}

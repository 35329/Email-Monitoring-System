<?php

namespace App\Http;

use App\Models\DeliveryEvent;
use App\Models\Diagnostic;
use App\Models\EmailAccount;
use App\Models\Employee;
use App\Models\MonitoringMailbox;
use App\Models\MonitoringResult;
use App\Models\MonitoringRun;
use App\Models\NotificationLog;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Support\Fmt;

/**
 * JSON shapes of the API, one function per type in frontend/src/types/api.ts.
 * Nothing here ever reads a *_password_enc column: secrets are reported as password_set only.
 */
final class Present
{
    public static function organization(Organization $o): array
    {
        return [
            'id' => $o->id,
            'name' => $o->name,
            'description' => $o->description,
            'status' => $o->status,
            'project_count' => (int) $o->projects_count,
            'email_account_count' => (int) $o->email_accounts_count,
            'created_at' => Fmt::iso($o->created_at),
            'updated_at' => Fmt::iso($o->updated_at),
        ];
    }

    /** Needs organization loaded and the counts from Queries::projects(). */
    public static function project(Project $p): array
    {
        return [
            'id' => $p->id,
            'organization_id' => $p->organization_id,
            'organization_name' => $p->organization->name,
            'name' => $p->name,
            'description' => $p->description,
            'timezone' => $p->timezone,
            'monitoring_enabled' => $p->monitoring_enabled,
            'monitoring_time' => Fmt::hhmm($p->monitoring_time),
            'status' => $p->status,
            'employee_count' => (int) $p->employees_count,
            'email_account_count' => (int) $p->email_accounts_count,
            'health' => [
                'healthy' => (int) $p->healthy_count,
                'degraded' => (int) $p->degraded_count,
                'failed' => (int) $p->failed_count,
                'inconclusive' => (int) $p->inconclusive_count,
                'unknown' => (int) $p->unknown_count,
            ],
            'last_run_at' => Fmt::iso($p->last_run_at),
            'next_run_at' => Fmt::iso($p->next_run_at),
            'created_at' => Fmt::iso($p->created_at),
            'updated_at' => Fmt::iso($p->updated_at),
        ];
    }

    public static function employee(Employee $e): array
    {
        return [
            'id' => $e->id,
            'project_id' => $e->project_id,
            'project_name' => $e->project->name,
            'full_name' => $e->full_name,
            'department' => $e->department,
            'designation' => $e->designation,
            'status' => $e->status,
            'email_account_count' => (int) $e->email_accounts_count,
            'created_at' => Fmt::iso($e->created_at),
            'updated_at' => Fmt::iso($e->updated_at),
        ];
    }

    /** @param EmailAccount|MonitoringMailbox $m */
    private static function server($m, string $p): array
    {
        return [
            'hostname' => $m->{"{$p}_hostname"},
            'port' => (int) $m->{"{$p}_port"},
            'encryption' => $m->{"{$p}_encryption"},
            'username' => $m->{"{$p}_username"},
            'password_set' => $m->{"{$p}_password_enc"} !== null,
        ];
    }

    public static function emailAccount(EmailAccount $a): array
    {
        return [
            'id' => $a->id,
            'project_id' => $a->project_id,
            'project_name' => $a->project->name,
            'employee_id' => $a->employee_id,
            'employee_name' => $a->employee->full_name,
            'department' => $a->employee->department,
            'email_address' => $a->email_address,
            'provider' => $a->provider,
            'provider_label' => $a->provider_label,
            'smtp' => self::server($a, 'smtp'),
            'imap' => self::server($a, 'imap'),
            'authentication_method' => $a->authentication_method,
            'connection_timeout_s' => $a->connection_timeout_s,
            'delivery_timeout_s' => $a->delivery_timeout_s,
            'is_active' => $a->is_active,
            'save_sent_copy' => $a->save_sent_copy,
            'incoming_status' => $a->incoming_status,
            'outgoing_status' => $a->outgoing_status,
            'overall_status' => $a->overall_status,
            'last_checked_at' => Fmt::iso($a->last_checked_at),
            'last_successful_incoming_at' => Fmt::iso($a->last_successful_incoming_at),
            'last_successful_outgoing_at' => Fmt::iso($a->last_successful_outgoing_at),
            'created_at' => Fmt::iso($a->created_at),
            'updated_at' => Fmt::iso($a->updated_at),
        ];
    }

    public static function mailbox(MonitoringMailbox $m): array
    {
        return [
            'id' => $m->id,
            'project_id' => $m->project_id,
            'email_address' => $m->email_address,
            'smtp' => self::server($m, 'smtp'),
            'imap' => self::server($m, 'imap'),
            'status' => $m->status,
            'last_checked_at' => Fmt::iso($m->last_checked_at),
            'last_error' => $m->last_error,
            'updated_at' => Fmt::iso($m->updated_at),
        ];
    }

    public static function run(MonitoringRun $r): array
    {
        return [
            'id' => $r->id,
            'project_id' => $r->project_id,
            'project_name' => $r->project->name,
            'run_type' => $r->run_type,
            'status' => $r->status,
            'started_at' => Fmt::iso($r->started_at),
            'completed_at' => Fmt::iso($r->completed_at),
            'total_accounts' => $r->total_accounts,
            'passed_accounts' => $r->passed_accounts,
            'failed_accounts' => $r->failed_accounts,
            'inconclusive_accounts' => $r->inconclusive_accounts,
            'pending_accounts' => $r->pending_accounts,
            'created_at' => Fmt::iso($r->created_at),
        ];
    }

    /** Needs emailAccount.employee loaded. */
    public static function result(MonitoringResult $r): array
    {
        return [
            'id' => $r->id,
            'run_id' => $r->run_id,
            'project_id' => $r->project_id,
            'email_account_id' => $r->email_account_id,
            'email_address' => $r->emailAccount->email_address,
            'employee_name' => $r->emailAccount->employee->full_name,
            'incoming_status' => $r->incoming_status,
            'outgoing_status' => $r->outgoing_status,
            'overall_status' => $r->overall_status,
            'incoming_response_ms' => $r->incoming_response_ms,
            'outgoing_response_ms' => $r->outgoing_response_ms,
            'incoming_diagnostic_id' => $r->incoming_diagnostic_id,
            'outgoing_diagnostic_id' => $r->outgoing_diagnostic_id,
            'tested_at' => Fmt::iso($r->tested_at),
        ];
    }

    public static function delivery(DeliveryEvent $d): array
    {
        return [
            'id' => $d->id,
            'project_id' => $d->project_id,
            'email_account_id' => $d->email_account_id,
            'email_address' => $d->emailAccount->email_address,
            'test_id' => $d->test_id,
            'direction' => $d->direction,
            'sender' => $d->sender,
            'recipient' => $d->recipient,
            'message_id' => $d->message_id,
            'delivery_status' => $d->delivery_status,
            'smtp_response_code' => $d->smtp_response_code,
            'enhanced_status_code' => $d->enhanced_status_code,
            'smtp_accepted_at' => Fmt::iso($d->smtp_accepted_at),
            'delivered_at' => Fmt::iso($d->delivered_at),
            'delivery_seconds' => $d->delivery_seconds,
            'error_summary' => $d->error_summary,
            'created_at' => Fmt::iso($d->created_at),
        ];
    }

    /** Needs project and emailAccount loaded. */
    public static function diagnostic(Diagnostic $d): array
    {
        $t = $d->technical ?? [];

        return [
            'id' => $d->id,
            'project_id' => $d->project_id,
            'project_name' => $d->project->name,
            'email_account_id' => $d->email_account_id,
            'email_address' => $d->emailAccount?->email_address,
            'monitoring_run_id' => $d->monitoring_run_id,
            'test_id' => $d->test_id,
            'protocol' => $d->protocol,
            'operation' => $d->operation,
            'error_stage' => $d->error_stage,
            'category' => $d->category,
            'status' => $d->status,
            'certainty' => $d->certainty,
            'severity' => $d->severity,
            'confidence' => $d->confidence,
            'retry_recommended' => $d->retry_recommended,
            'explanation' => $d->explanation,
            'possible_causes' => $d->possible_causes ?? [],
            'recommended_action' => $d->recommended_action,
            'technical' => [
                'exception_type' => $t['exception_type'] ?? null,
                'smtp_response_code' => $t['smtp_response_code'] ?? null,
                'enhanced_status_code' => $t['enhanced_status_code'] ?? null,
                'server_response' => $t['server_response'] ?? null,
                'imap_response' => $t['imap_response'] ?? null,
                'dns_result' => $t['dns_result'] ?? null,
                'tls_result' => $t['tls_result'] ?? null,
                'duration_ms' => $t['duration_ms'] ?? null,
                'retry_count' => (int) ($t['retry_count'] ?? 0),
            ],
            'created_at' => Fmt::iso($d->created_at),
        ];
    }

    public static function notification(NotificationLog $n): array
    {
        return [
            'id' => $n->id,
            'project_id' => $n->project_id,
            'project_name' => $n->project?->name,
            'recipient' => $n->recipient,
            'notification_type' => $n->notification_type,
            'incident_key' => $n->incident_key,
            'subject' => $n->subject,
            'status' => $n->status,
            'error' => $n->error,
            'sent_at' => Fmt::iso($n->sent_at),
            'created_at' => Fmt::iso($n->created_at),
        ];
    }

    /** The signed-in user (MeResponse.user). */
    public static function currentUser(User $u): array
    {
        return [
            'id' => $u->id,
            'full_name' => $u->full_name,
            'email' => $u->email,
            'is_super_admin' => $u->is_super_admin,
            'memberships' => $u->memberships->map(fn ($m) => [
                'role' => $m->role,
                'organization_id' => $m->organization_id,
                'project_id' => $m->project_id,
            ])->values()->all(),
        ];
    }

    /** Needs memberships.organization and memberships.project loaded. */
    public static function user(User $u): array
    {
        return [
            'id' => $u->id,
            'full_name' => $u->full_name,
            'email' => $u->email,
            'status' => $u->status,
            'is_super_admin' => $u->is_super_admin,
            'last_login_at' => Fmt::iso($u->last_login_at),
            'memberships' => $u->memberships->map(fn ($m) => [
                'role' => $m->role,
                'organization_id' => $m->organization_id,
                'project_id' => $m->project_id,
                'organization_name' => $m->organization?->name,
                'project_name' => $m->project?->name,
            ])->values()->all(),
            'created_at' => Fmt::iso($u->created_at),
        ];
    }
}

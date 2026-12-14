<?php

namespace App\Http\Controllers;

use App\Http\Present;
use App\Http\ServerSettings;
use App\Models\AppSetting;
use App\Models\MonitoringMailbox;
use App\Monitoring\Credentials;
use App\Monitoring\Diagnoser;
use App\Monitoring\MailboxProbe;
use App\Monitoring\Transport\MailTransport;
use App\Support\Access;
use App\Support\ApiException;
use App\Support\Audit;
use App\Support\CredentialCipher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SettingsController
{
    public const DEFAULTS = [
        'default_timezone' => 'UTC',
        'default_monitoring_time' => '09:00',
        'connection_timeout_s' => 20,
        'delivery_timeout_s' => 300,
        'max_retries' => 2,
        'max_concurrent_connections' => 3,
        'batch_size' => 25,
        'history_retention_days' => 180,
    ];

    public static function monitoringSettings(): array
    {
        $stored = AppSetting::find('monitoring')?->value ?? [];

        return array_merge(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS))
            + ['cron_interval_minutes' => config('ehm.cron_interval_minutes'),
                'last_cron_run_at' => AppSetting::find('cron')?->value['last_tick_at'] ?? null];
    }

    public function monitoring(): array
    {
        return self::monitoringSettings();
    }

    public function saveMonitoring(Request $request): array
    {
        Access::of($request->user())->requireSuper();
        $data = $request->validate([
            'default_timezone' => ['required', 'timezone:all'],
            'default_monitoring_time' => ['required', 'date_format:H:i'],
            'connection_timeout_s' => ['required', 'integer', 'between:5,120'],
            'delivery_timeout_s' => ['required', 'integer', 'between:30,1800'],
            'max_retries' => ['required', 'integer', 'between:0,5'],
            'max_concurrent_connections' => ['required', 'integer', 'between:1,10'],
            'batch_size' => ['required', 'integer', 'between:1,200'],
            'history_retention_days' => ['required', 'integer', 'between:7,3650'],
        ]); // cron_interval_minutes is ignored: it is what the host allows, not a choice.
        AppSetting::updateOrCreate(['key' => 'monitoring'], ['value' => $data]);
        Audit::log($request, 'settings.monitoring_updated', null, $data);

        return self::monitoringSettings();
    }

    public function mailboxes(Request $request): array
    {
        Access::of($request->user())->requireSuper();

        return MonitoringMailbox::orderByRaw('project_id is not null')->orderBy('id')->get()->map(Present::mailbox(...))->all();
    }

    private function validated(Request $request, ?MonitoringMailbox $mailbox): array
    {
        $data = $request->validate([
            'project_id' => ['nullable', 'integer', 'exists:projects,id',
                Rule::unique('monitoring_mailboxes', 'project_id')->ignore($mailbox?->id)],
            'email_address' => ['required', 'email:rfc', 'max:191'],
        ] + ServerSettings::rules(passwordRequired: $mailbox === null));
        ServerSettings::checkPorts($data);
        $data['email_address'] = strtolower($data['email_address']);

        return $data;
    }

    private function save(Request $request, MonitoringMailbox $mailbox, array $data): MonitoringMailbox
    {
        $mailbox->project_id = $data['project_id'] ?? null;
        $mailbox->email_address = $data['email_address'];
        ServerSettings::apply($mailbox, $data, 'monitoring_mailbox', app(CredentialCipher::class));
        if ($mailbox->isDirty()) {
            $mailbox->status = 'UNTESTED'; // new settings have not been checked yet
            $mailbox->last_error = null;
        }
        $mailbox->save();

        return $mailbox;
    }

    public function createMailbox(Request $request): JsonResponse
    {
        Access::of($request->user())->requireSuper();
        $data = $this->validated($request, null);
        if (($data['project_id'] ?? null) === null && MonitoringMailbox::whereNull('project_id')->exists()) {
            throw ApiException::conflict('shared_exists', 'A shared monitoring mailbox already exists. Edit it instead.');
        }
        $mailbox = $this->save($request, new MonitoringMailbox, $data);
        Audit::log($request, 'monitoring_mailbox.created', $mailbox, ['email_address' => $mailbox->email_address]);

        return response()->json(Present::mailbox($mailbox), 201);
    }

    public function updateMailbox(Request $request, int $id): array
    {
        Access::of($request->user())->requireSuper();
        $mailbox = MonitoringMailbox::findOrFail($id);
        $data = $this->validated($request, $mailbox);
        if (($data['project_id'] ?? null) === null && MonitoringMailbox::whereNull('project_id')->whereKeyNot($id)->exists()) {
            throw ApiException::conflict('shared_exists', 'A shared monitoring mailbox already exists.');
        }
        $mailbox = $this->save($request, $mailbox, $data);
        Audit::log($request, 'monitoring_mailbox.updated', $mailbox, ['email_address' => $mailbox->email_address]);

        return Present::mailbox($mailbox);
    }

    public function testMailbox(Request $request, int $id): array
    {
        Access::of($request->user())->requireSuper();
        $mailbox = MonitoringMailbox::findOrFail($id);

        // SMTP and IMAP login only: nothing is sent and no message is read.
        $failure = MailboxProbe::check(app(MailTransport::class), app(Credentials::class), app(Diagnoser::class),
            $mailbox, (int) self::monitoringSettings()['connection_timeout_s']);
        Audit::log($request, 'monitoring_mailbox.tested', $mailbox, ['ok' => $failure === null]);

        return Present::mailbox($mailbox->refresh());
    }
}

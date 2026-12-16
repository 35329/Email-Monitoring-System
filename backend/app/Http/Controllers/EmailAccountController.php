<?php

namespace App\Http\Controllers;

use App\Http\Present;
use App\Http\ServerSettings;
use App\Models\DeliveryEvent;
use App\Models\EmailAccount;
use App\Models\Employee;
use App\Models\MonitoringJob;
use App\Models\MonitoringResult;
use App\Models\Project;
use App\Monitoring\TestQueue;
use App\Support\Access;
use App\Support\ApiException;
use App\Support\Audit;
use App\Support\CredentialCipher;
use App\Support\Listing;
use App\Support\Providers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmailAccountController
{
    private function query(Access $access): Builder
    {
        $query = EmailAccount::query()->with(['project:id,name,organization_id', 'employee:id,full_name,department']);
        $access->scope($query->getQuery(), 'email_accounts.project_id');

        return $query;
    }

    private function find(Access $access, int $id): EmailAccount
    {
        return $this->query($access)->whereKey($id)->firstOrFail();
    }

    public function presets(): array
    {
        return Providers::presets();
    }

    public function index(Request $request): array
    {
        $query = $this->query(Access::of($request->user()));
        if ($q = $request->query('q')) {
            $like = Listing::like((string) $q);
            $query->where(fn ($w) => $w->where('email_address', 'like', $like)
                ->orWhereHas('employee', fn ($e) => $e->where('full_name', 'like', $like)));
        }
        foreach (['project_id', 'employee_id', 'provider', 'overall_status'] as $filter) {
            if (($value = $request->query($filter)) !== null && $value !== '') {
                $query->where("email_accounts.{$filter}", $value);
            }
        }
        if (($active = Listing::bool($request->query('is_active'))) !== null) {
            $query->where('is_active', $active);
        }

        return Listing::page($request, $query, [
            'email_address' => 'email_address', 'overall_status' => 'overall_status',
            'last_checked_at' => 'last_checked_at', 'created_at' => 'created_at', 'provider' => 'provider',
        ], 'email_address', Present::emailAccount(...));
    }

    public function show(Request $request, int $id): array
    {
        return Present::emailAccount($this->find(Access::of($request->user()), $id));
    }

    private function validated(Request $request, Access $access, ?EmailAccount $account): array
    {
        $data = $request->validate([
            'project_id' => ['required', 'integer'],
            'employee_id' => ['required', 'integer'],
            'email_address' => ['required', 'email:rfc', 'max:191',
                Rule::unique('email_accounts', 'email_address')->where('project_id', (int) $request->input('project_id'))->ignore($account?->id)],
            'provider' => ['required', Rule::in(array_keys(Providers::LABELS))],
            'provider_label' => ['nullable', 'string', 'max:100'],
            'connection_timeout_s' => ['required', 'integer', 'between:5,120'],
            'delivery_timeout_s' => ['required', 'integer', 'between:30,1800'],
            'is_active' => ['required', 'boolean'],
            'save_sent_copy' => ['sometimes', 'boolean'],
        ] + ServerSettings::rules(passwordRequired: $account === null));
        ServerSettings::checkPorts($data);

        $project = Project::find($data['project_id']);
        $role = $project ? $access->roleFor($project) : null;
        if ($role === null || $role === 'viewer') {
            throw ValidationException::withMessages(['project_id' => 'Choose a project you manage.']);
        }
        if (! Employee::whereKey($data['employee_id'])->where('project_id', $project->id)->exists()) {
            throw ValidationException::withMessages(['employee_id' => 'Choose an employee of this project.']);
        }
        $data['email_address'] = strtolower($data['email_address']);

        return $data;
    }

    private function fill(EmailAccount $account, array $data): void
    {
        $account->fill(collect($data)->only([
            'project_id', 'employee_id', 'email_address', 'provider', 'provider_label',
            'connection_timeout_s', 'delivery_timeout_s', 'is_active', 'save_sent_copy',
        ])->all());
        ServerSettings::apply($account, $data, 'email_account', app(CredentialCipher::class));
    }

    public function store(Request $request): JsonResponse
    {
        $access = Access::of($request->user());
        $data = $this->validated($request, $access, null);
        $account = new EmailAccount;
        $this->fill($account, $data);
        // Configured but never tested: waiting for the first run.
        $account->incoming_status = 'PENDING';
        $account->outgoing_status = 'PENDING';
        $account->overall_status = 'UNKNOWN';
        $account->save();
        Audit::log($request, 'email_account.created', $account, ['email_address' => $account->email_address]);

        return response()->json(Present::emailAccount($this->find($access, $account->id)), 201);
    }

    public function update(Request $request, int $id): array
    {
        $access = Access::of($request->user());
        $account = $this->find($access, $id);
        $access->require($account->project, 'project_admin');
        $data = $this->validated($request, $access, $account);
        if ((int) $data['project_id'] !== $account->project_id && $this->hasHistory($id)) {
            throw ApiException::conflict('has_history', 'An account with monitoring history cannot move to another project.');
        }
        $model = EmailAccount::findOrFail($id);
        $this->fill($model, $data);
        $model->save();
        Audit::log($request, 'email_account.updated', $model, [
            'changed' => array_keys($model->getChanges()), // names only; the *_enc ones are filtered
        ]);

        return Present::emailAccount($this->find($access, $id));
    }

    private function hasHistory(int $id): bool
    {
        return MonitoringResult::where('email_account_id', $id)->exists()
            || DeliveryEvent::where('email_account_id', $id)->exists()
            || MonitoringJob::where('email_account_id', $id)->exists();
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $access = Access::of($request->user());
        $account = $this->find($access, $id);
        $access->require($account->project, 'project_admin');
        if ($this->hasHistory($id)) {
            throw ApiException::conflict('has_history', 'This account has monitoring history. Deactivate it instead.');
        }
        EmailAccount::whereKey($id)->delete();
        Audit::log($request, 'email_account.deleted', $account, ['email_address' => $account->email_address]);

        return response()->json(null, 204);
    }

    public function activate(Request $request, int $id): array
    {
        return $this->setActive($request, $id, true);
    }

    public function deactivate(Request $request, int $id): array
    {
        return $this->setActive($request, $id, false);
    }

    private function setActive(Request $request, int $id, bool $active): array
    {
        $access = Access::of($request->user());
        $account = $this->find($access, $id);
        $access->require($account->project, 'project_admin');
        EmailAccount::whereKey($id)->update(['is_active' => $active]);
        Audit::log($request, $active ? 'email_account.activated' : 'email_account.deactivated', $account);

        return Present::emailAccount($this->find($access, $id));
    }

    public function testIncoming(Request $request, int $id): JsonResponse
    {
        return $this->queue($request, $id, 'incoming');
    }

    public function testOutgoing(Request $request, int $id): JsonResponse
    {
        return $this->queue($request, $id, 'outgoing');
    }

    public function testAll(Request $request, int $id): JsonResponse
    {
        return $this->queue($request, $id, 'full');
    }

    private function queue(Request $request, int $id, string $type): JsonResponse
    {
        $access = Access::of($request->user());
        $account = $this->find($access, $id);
        $access->require($account->project, 'project_admin');
        $queued = TestQueue::account($account, $type);
        Audit::log($request, 'email_account.test_queued', $account, ['type' => $type, 'run_id' => $queued['run']->id]);

        return response()->json([
            'run_id' => $queued['run']->id,
            'job_ids' => $queued['job_ids'],
            'message' => 'Test queued. It runs at the next scheduler pass (every '.config('ehm.cron_interval_minutes').' minutes).',
        ], 202);
    }
}

<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\EmailAccount;
use App\Models\MonitoringResult;
use App\Models\MonitoringRun;
use App\Support\CredentialCipher;
use Tests\TestCase;

class EmailAccountTest extends TestCase
{
    public function test_lists_show_the_newest_first(): void
    {
        $project = $this->project($this->org());
        $older = $this->account($project, ['email_address' => 'zed@example.com']);
        $newer = $this->account($project, ['email_address' => 'amy@example.com']);
        $older->forceFill(['created_at' => now()->subDay()])->save();
        $admin = $this->member('project_admin', project: $project);

        $ids = $this->actingAs($admin)->getJson("/api/v1/email-accounts?project_id={$project->id}")->assertOk()->json('data.*.id');
        $this->assertSame([$newer->id, $older->id], $ids, 'newest first, not alphabetical');
        $this->assertSame([$newer->id, $older->id], $this->getJson('/api/v1/email-accounts?sort=email_address')->json('data.*.id'), 'A-Z still works when asked');

        $this->employee($project);
        $latest = $this->employee($project);
        $this->assertSame($latest->id, $this->getJson("/api/v1/employees?project_id={$project->id}")->json('data.0.id'));
    }

    public function test_passwords_are_write_only_and_encrypted(): void
    {
        $project = $this->project($this->org());
        $employee = $this->employee($project);
        $admin = $this->member('project_admin', project: $project);

        $res = $this->actingAs($admin)->postJson('/api/v1/email-accounts', $this->accountInput($project, $employee, ['email_address' => 'New.User@Example.com']));
        $res->assertStatus(201)
            ->assertJsonPath('email_address', 'new.user@example.com')
            ->assertJsonPath('smtp.password_set', true)->assertJsonPath('imap.password_set', true)
            ->assertJsonPath('overall_status', 'UNKNOWN');
        $body = $res->getContent();
        $this->assertStringNotContainsString('synthetic-smtp-pw', $body);
        $this->assertStringNotContainsString('_enc', $body);
        $this->assertStringNotContainsString('v1:', $body);

        $row = EmailAccount::findOrFail($res->json('id'));
        $this->assertStringStartsWith('v1:', $row->smtp_password_enc);
        $this->assertSame('synthetic-smtp-pw', app(CredentialCipher::class)->decrypt($row->smtp_password_enc, 'email_account.smtp'));
        $this->assertSame('synthetic-imap-pw', app(CredentialCipher::class)->decrypt($row->imap_password_enc, 'email_account.imap'));

        // Lists never carry secrets either.
        $this->assertStringNotContainsString('v1:', $this->actingAs($admin)->getJson('/api/v1/email-accounts')->getContent());
    }

    public function test_null_password_keeps_the_stored_one_and_a_new_one_replaces_it(): void
    {
        $project = $this->project($this->org());
        $account = $this->account($project);
        $admin = $this->member('project_admin', project: $project);
        $employee = $account->employee()->first();
        $before = $account->smtp_password_enc;

        $input = $this->accountInput($project, $employee, ['email_address' => $account->email_address, 'smtp' => ['password' => null], 'imap' => ['password' => '']]);
        $this->actingAs($admin)->putJson("/api/v1/email-accounts/{$account->id}", $input)->assertOk()->assertJsonPath('smtp.password_set', true);
        $this->assertSame($before, $account->fresh()->smtp_password_enc);

        $input['smtp']['password'] = 'replacement-pw';
        $this->actingAs($admin)->putJson("/api/v1/email-accounts/{$account->id}", $input)->assertOk();
        $this->assertSame('replacement-pw', app(CredentialCipher::class)->decrypt($account->fresh()->smtp_password_enc, 'email_account.smtp'));
    }

    public function test_ports_encryption_and_hosts_are_restricted(): void
    {
        $project = $this->project($this->org());
        $employee = $this->employee($project);
        $admin = $this->member('project_admin', project: $project);
        $post = fn (array $o) => $this->actingAs($admin)->postJson('/api/v1/email-accounts', $this->accountInput($project, $employee, $o));

        $post(['smtp' => ['port' => 25]])->assertStatus(422)->assertJsonValidationErrors(['smtp.port'], 'error.fields');
        $post(['imap' => ['port' => 143]])->assertStatus(422)->assertJsonValidationErrors(['imap.port'], 'error.fields');
        $post(['smtp' => ['port' => 587, 'encryption' => 'ssl']])->assertStatus(422)->assertJsonPath('error.fields', ['smtp.encryption' => ['Port 587 uses STARTTLS.']]);
        $post(['imap' => ['encryption' => 'starttls']])->assertStatus(422)->assertJsonValidationErrors(['imap.encryption'], 'error.fields');
        $post(['smtp' => ['hostname' => '127.0.0.1']])->assertStatus(422)->assertJsonValidationErrors(['smtp.hostname'], 'error.fields');
        $post(['imap' => ['hostname' => 'localhost']])->assertStatus(422)->assertJsonValidationErrors(['imap.hostname'], 'error.fields');
        $post(['smtp' => ['password' => null]])->assertStatus(422)->assertJsonValidationErrors(['smtp.password'], 'error.fields');
        $post(['smtp' => ['port' => 587, 'encryption' => 'starttls']])->assertStatus(201);
    }

    public function test_employee_must_belong_to_the_accounts_project(): void
    {
        $org = $this->org();
        [$p1, $p2] = [$this->project($org), $this->project($org)];
        $admin = $this->member('org_admin', $org);

        $this->actingAs($admin)->postJson('/api/v1/email-accounts', $this->accountInput($p1, $this->employee($p2)))
            ->assertStatus(422)->assertJsonValidationErrors(['employee_id'], 'error.fields');
    }

    public function test_manual_tests_are_queued_once(): void
    {
        $project = $this->project($this->org());
        $account = $this->account($project);
        $admin = $this->member('project_admin', project: $project);

        $this->actingAs($admin)->postJson("/api/v1/email-accounts/{$account->id}/test")->assertStatus(202)->assertJsonStructure(['run_id', 'job_ids', 'message']);
        $this->actingAs($admin)->postJson("/api/v1/email-accounts/{$account->id}/test-incoming")->assertStatus(429)->assertJsonPath('error.code', 'test_already_queued');
        $this->assertSame(1, MonitoringRun::count()); // the failed attempt left nothing behind
    }

    public function test_inactive_accounts_cannot_be_tested(): void
    {
        $project = $this->project($this->org());
        $account = $this->account($project, ['is_active' => false]);
        $this->actingAs($this->superAdmin())->postJson("/api/v1/email-accounts/{$account->id}/test")
            ->assertStatus(409)->assertJsonPath('error.code', 'account_inactive');
    }

    public function test_project_run_is_idempotent_while_queued(): void
    {
        $project = $this->project($this->org());
        $this->account($project);
        $this->account($project);
        $this->account($project, ['is_active' => false]);
        $admin = $this->member('project_admin', project: $project);

        $first = $this->actingAs($admin)->postJson('/api/v1/monitoring/run', ['project_id' => $project->id])->assertStatus(202);
        $this->assertCount(2, $first->json('job_ids'));
        $this->actingAs($admin)->postJson('/api/v1/monitoring/run', ['project_id' => $project->id])
            ->assertStatus(200)->assertJsonPath('run_id', $first->json('run_id'));
        $this->actingAs($admin)->getJson("/api/v1/monitoring/runs/{$first->json('run_id')}")
            ->assertOk()->assertJsonPath('total_accounts', 2)->assertJsonPath('status', 'QUEUED');
    }

    public function test_accounts_with_history_are_deactivated_not_deleted(): void
    {
        $project = $this->project($this->org());
        $account = $this->account($project);
        $fresh = $this->account($project);
        $run = MonitoringRun::create(['project_id' => $project->id, 'run_type' => 'scheduled', 'status' => 'COMPLETED']);
        MonitoringResult::create(['run_id' => $run->id, 'project_id' => $project->id, 'email_account_id' => $account->id,
            'incoming_status' => 'PASS', 'outgoing_status' => 'PASS', 'overall_status' => 'HEALTHY', 'tested_at' => now()]);
        $admin = $this->superAdmin();

        $this->actingAs($admin)->deleteJson("/api/v1/email-accounts/{$account->id}")->assertStatus(409)->assertJsonPath('error.code', 'has_history');
        $this->actingAs($admin)->postJson("/api/v1/email-accounts/{$account->id}/deactivate")->assertOk()->assertJsonPath('is_active', false);
        $this->actingAs($admin)->deleteJson("/api/v1/email-accounts/{$fresh->id}")->assertStatus(204);
    }

    public function test_changes_are_audited_without_secrets(): void
    {
        $project = $this->project($this->org());
        $admin = $this->member('project_admin', project: $project);
        $this->actingAs($admin)->postJson('/api/v1/email-accounts', $this->accountInput($project, $this->employee($project)))->assertStatus(201);

        $log = AuditLog::where('action', 'email_account.created')->firstOrFail();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertStringNotContainsString('synthetic', json_encode($log->metadata));
    }
}

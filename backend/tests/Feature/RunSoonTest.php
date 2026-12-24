<?php

namespace Tests\Feature;

use App\Models\MonitoringMailbox;
use App\Models\MonitoringResult;
use App\Monitoring\Transport\MailTransport;
use App\Support\CredentialCipher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeMailTransport;
use Tests\TestCase;

/** A manual test starts a short pass after the response, instead of waiting for cron. */
class RunSoonTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(MailTransport::class, new FakeMailTransport); // never real email
        $cipher = app(CredentialCipher::class);
        MonitoringMailbox::create([
            'project_id' => null, 'email_address' => 'monitor@example.com',
            'smtp_hostname' => 'smtp.hostinger.com', 'smtp_port' => 465, 'smtp_encryption' => 'ssl', 'smtp_username' => 'monitor@example.com',
            'smtp_password_enc' => $cipher->encrypt('synthetic-monitor-pw', 'monitoring_mailbox.smtp'),
            'imap_hostname' => 'imap.hostinger.com', 'imap_port' => 993, 'imap_encryption' => 'ssl', 'imap_username' => 'monitor@example.com',
            'imap_password_enc' => $cipher->encrypt('synthetic-monitor-pw', 'monitoring_mailbox.imap'),
        ]);
    }

    public function test_a_manual_test_runs_right_after_the_response_when_enabled(): void
    {
        config(['ehm.engine.run_tests_now' => true]);
        $project = $this->project($this->org());
        $account = $this->account($project);

        $this->actingAs($this->member('project_admin', project: $project))
            ->postJson("/api/v1/email-accounts/{$account->id}/test")
            ->assertStatus(202)
            ->assertJsonPath('message', fn (string $m) => str_starts_with($m, 'Test started.'));

        // The pass ran after the response was sent (the test kernel runs deferred work on terminate).
        $this->assertSame('HEALTHY', MonitoringResult::firstOrFail()->overall_status);
        $this->assertSame('HEALTHY', $account->refresh()->overall_status);
    }

    public function test_project_run_now_also_starts_a_pass(): void
    {
        config(['ehm.engine.run_tests_now' => true]);
        $project = $this->project($this->org());
        $this->account($project);

        $this->actingAs($this->member('project_admin', project: $project))
            ->postJson('/api/v1/monitoring/run', ['project_id' => $project->id])
            ->assertStatus(202)
            ->assertJsonPath('message', fn (string $m) => str_contains($m, 'started'));
        $this->assertSame('HEALTHY', MonitoringResult::firstOrFail()->overall_status);
    }

    public function test_when_disabled_the_test_waits_for_cron(): void
    {
        config(['ehm.engine.run_tests_now' => false]);
        $project = $this->project($this->org());
        $account = $this->account($project);

        $this->actingAs($this->member('project_admin', project: $project))
            ->postJson("/api/v1/email-accounts/{$account->id}/test")
            ->assertStatus(202)
            ->assertJsonPath('message', fn (string $m) => str_contains($m, 'next scheduler pass'));

        $this->assertSame(0, MonitoringResult::count());
    }
}

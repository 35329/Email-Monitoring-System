<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    public function test_only_super_admins_read_the_audit_log(): void
    {
        $org = $this->org();
        $this->getJson('/api/v1/audit-logs')->assertStatus(401);
        $this->actingAs($this->member('org_admin', $org))->getJson('/api/v1/audit-logs')->assertStatus(403);
    }

    public function test_lists_newest_first_with_filters_and_never_secrets(): void
    {
        $admin = $this->superAdmin();
        $org = $this->org();
        $this->actingAs($admin)->putJson("/api/v1/organizations/{$org->id}", ['name' => 'Renamed Org', 'status' => 'active'])->assertOk();
        AuditLog::create(['user_id' => $admin->id, 'action' => 'auth.login', 'ip_address' => '203.0.113.9']);

        $all = $this->actingAs($admin)->getJson('/api/v1/audit-logs')->assertOk();
        $all->assertJsonPath('data.0.action', 'auth.login')->assertJsonPath('data.0.user_email', $admin->email);
        $this->assertGreaterThanOrEqual(2, $all->json('meta.total'));

        $this->actingAs($admin)->getJson('/api/v1/audit-logs?action=organization')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.action', 'organization.updated')
            ->assertJsonPath('data.0.subject_type', 'Organization')->assertJsonPath('data.0.subject_id', $org->id);
        $this->actingAs($admin)->getJson('/api/v1/audit-logs?q=203.0.113')->assertJsonPath('meta.total', 1);
        $this->actingAs($admin)->getJson('/api/v1/audit-logs?from=2000-01-01&to=2000-01-02')->assertJsonPath('meta.total', 0);
        $this->actingAs($admin)->getJson('/api/v1/audit-logs?sort=ip_address')->assertStatus(400);
    }

    public function test_secrets_are_dropped_before_they_reach_the_log(): void
    {
        $admin = $this->superAdmin();
        $project = $this->project($this->org());
        $employee = $this->employee($project);
        $this->actingAs($admin)->postJson('/api/v1/email-accounts', $this->accountInput($project, $employee))->assertCreated();

        $body = $this->actingAs($admin)->getJson('/api/v1/audit-logs?action=email_account')->assertOk()->getContent();
        $this->assertStringNotContainsString('synthetic', strtolower($body).'');
        $this->assertDoesNotMatchRegularExpression('/password|_enc/i', $body);
    }
}

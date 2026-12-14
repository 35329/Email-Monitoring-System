<?php

namespace Tests\Feature;

use App\Models\NotificationLog;
use Tests\TestCase;

/** Visibility is decided in the query: out-of-scope rows are 404, never "forbidden". */
class ScopingTest extends TestCase
{
    public function test_project_admin_sees_only_their_project(): void
    {
        $org = $this->org();
        $mine = $this->project($org);
        $other = $this->project($org);
        $a = $this->account($mine);
        $b = $this->account($other);
        $user = $this->member('project_admin', project: $mine);

        $ids = collect($this->actingAs($user)->getJson('/api/v1/email-accounts')->assertOk()->json('data'))->pluck('id');
        $this->assertEquals([$a->id], $ids->all());
        $this->actingAs($user)->getJson("/api/v1/email-accounts/{$b->id}")->assertStatus(404);
        $this->actingAs($user)->getJson("/api/v1/projects/{$other->id}")->assertStatus(404);
        $this->actingAs($user)->putJson("/api/v1/employees/{$b->employee_id}", [])->assertStatus(404);
        $this->actingAs($user)->getJson('/api/v1/projects')->assertJsonPath('meta.total', 1);
    }

    public function test_org_admin_sees_their_organization_only_and_counts_stay_in_scope(): void
    {
        [$orgA, $orgB] = [$this->org(), $this->org()];
        $this->account($this->project($orgA));
        $this->account($this->project($orgB));
        $admin = $this->member('org_admin', $orgA);

        $res = $this->actingAs($admin)->getJson('/api/v1/organizations')->assertOk();
        $this->assertEquals([$orgA->id], collect($res->json('data'))->pluck('id')->all());
        $res->assertJsonPath('data.0.email_account_count', 1);
        $this->actingAs($admin)->getJson("/api/v1/organizations/{$orgB->id}")->assertStatus(404);
        $this->actingAs($admin)->getJson('/api/v1/dashboard/summary')->assertJsonPath('email_accounts', 1)->assertJsonPath('organizations', 1);
    }

    public function test_viewer_cannot_change_anything(): void
    {
        $org = $this->org();
        $project = $this->project($org);
        $account = $this->account($project);
        $viewer = $this->member('viewer', project: $project);

        $this->actingAs($viewer)->getJson("/api/v1/email-accounts/{$account->id}")->assertOk();
        $this->actingAs($viewer)->postJson("/api/v1/email-accounts/{$account->id}/deactivate")->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
        $this->actingAs($viewer)->postJson("/api/v1/email-accounts/{$account->id}/test")->assertStatus(403);
        $this->actingAs($viewer)->postJson('/api/v1/employees', ['project_id' => $project->id, 'full_name' => 'X', 'status' => 'active'])
            ->assertStatus(422)->assertJsonPath('error.fields.project_id.0', 'Choose a project you manage.');
        $this->actingAs($viewer)->putJson("/api/v1/projects/{$project->id}/notification-settings", [])->assertStatus(403);
        $this->actingAs($viewer)->postJson('/api/v1/organizations', ['name' => 'X', 'status' => 'active'])->assertStatus(403);
    }

    public function test_org_admin_creates_projects_only_in_their_organization(): void
    {
        [$orgA, $orgB] = [$this->org(), $this->org()];
        $admin = $this->member('org_admin', $orgA);
        $input = ['name' => 'New', 'description' => null, 'timezone' => 'Asia/Karachi', 'monitoring_enabled' => true, 'monitoring_time' => '09:00', 'status' => 'active'];

        $this->actingAs($admin)->postJson('/api/v1/projects', $input + ['organization_id' => $orgA->id])
            ->assertStatus(201)->assertJsonPath('organization_id', $orgA->id)->assertJsonPath('monitoring_time', '09:00');
        $this->actingAs($admin)->postJson('/api/v1/projects', $input + ['organization_id' => $orgB->id])
            ->assertStatus(422)->assertJsonPath('error.fields.organization_id.0', 'Choose an organization you manage.');
    }

    public function test_project_admin_cannot_edit_the_project_itself(): void
    {
        $org = $this->org();
        $project = $this->project($org);
        $admin = $this->member('project_admin', project: $project);
        $this->actingAs($admin)->deleteJson("/api/v1/projects/{$project->id}")->assertStatus(403);
    }

    public function test_global_notifications_are_for_super_admins_only(): void
    {
        $org = $this->org();
        $project = $this->project($org);
        NotificationLog::create(['project_id' => null, 'recipient' => 'ops@example.com', 'notification_type' => 'MONITORING_INFRASTRUCTURE', 'subject' => 'x']);
        NotificationLog::create(['project_id' => $project->id, 'recipient' => 'ops@example.com', 'notification_type' => 'ACCOUNT_FAILED', 'subject' => 'y']);

        $this->actingAs($this->member('org_admin', $org))->getJson('/api/v1/notifications')->assertJsonPath('meta.total', 1);
        $this->actingAs($this->superAdmin())->getJson('/api/v1/notifications')->assertJsonPath('meta.total', 2);
    }

    public function test_unknown_sort_field_is_a_bad_request(): void
    {
        $this->actingAs($this->superAdmin())->getJson('/api/v1/email-accounts?sort=smtp_password_enc')
            ->assertStatus(400)->assertJsonPath('error.code', 'bad_request');
    }
}

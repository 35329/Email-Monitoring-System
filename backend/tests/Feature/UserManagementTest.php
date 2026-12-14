<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    public function test_invite_creates_user_without_password_and_emails_a_link(): void
    {
        Event::fake([MessageSent::class]);
        $org = $this->org();
        $project = $this->project($org);

        $res = $this->actingAs($this->superAdmin())->postJson('/api/v1/users', [
            'full_name' => 'New Viewer', 'email' => 'Viewer@Example.com', 'status' => 'active',
            'memberships' => [['role' => 'viewer', 'organization_id' => null, 'project_id' => $project->id]],
        ])->assertStatus(201)->assertJsonPath('email', 'viewer@example.com')->assertJsonPath('memberships.0.project_name', $project->name);

        $this->assertNull(User::find($res->json('id'))->password);
        Event::assertDispatched(MessageSent::class, fn (MessageSent $e) => str_contains($e->message->getTextBody(), 'http://localhost:5173/set-password?token='));
        $this->assertStringNotContainsString('token', $res->getContent());
    }

    public function test_membership_shape_is_enforced(): void
    {
        $org = $this->org();
        $this->actingAs($this->superAdmin())->postJson('/api/v1/users', [
            'full_name' => 'X', 'email' => 'x@example.com', 'status' => 'active',
            'memberships' => [['role' => 'org_admin', 'organization_id' => null, 'project_id' => $this->project($org)->id]],
        ])->assertStatus(422)->assertJsonValidationErrors(['memberships.0.role'], 'error.fields');
    }

    public function test_org_admin_cannot_escalate_or_reach_other_organizations(): void
    {
        [$orgA, $orgB] = [$this->org(), $this->org()];
        $admin = $this->member('org_admin', $orgA);
        $make = fn (array $m) => $this->actingAs($admin)->postJson('/api/v1/users', ['full_name' => 'X', 'email' => 'x'.uniqid().'@example.com', 'status' => 'active', 'memberships' => [$m]]);

        $make(['role' => 'org_admin', 'organization_id' => $orgA->id, 'project_id' => null])->assertStatus(422);
        $make(['role' => 'viewer', 'organization_id' => null, 'project_id' => $this->project($orgB)->id])->assertStatus(422);
        $make(['role' => 'project_admin', 'organization_id' => null, 'project_id' => $this->project($orgA)->id])->assertStatus(201);
    }

    public function test_org_admin_cannot_see_super_admins_or_other_org_users(): void
    {
        [$orgA, $orgB] = [$this->org(), $this->org()];
        $admin = $this->member('org_admin', $orgA);
        $super = $this->superAdmin();
        $outsider = $this->member('viewer', $orgB);

        $this->actingAs($admin)->getJson("/api/v1/users/{$super->id}")->assertStatus(404);
        $this->actingAs($admin)->getJson("/api/v1/users/{$outsider->id}")->assertStatus(404);
        $this->actingAs($this->member('project_admin', project: $this->project($orgA)))->getJson('/api/v1/users')->assertStatus(403);
    }

    public function test_org_admin_edit_keeps_access_granted_elsewhere(): void
    {
        [$orgA, $orgB] = [$this->org(), $this->org()];
        [$pA, $pB] = [$this->project($orgA), $this->project($orgB)];
        $admin = $this->member('org_admin', $orgA);
        $user = $this->member('viewer', project: $pB);
        $user->memberships()->create(['role' => 'viewer', 'project_id' => $pA->id]);

        $this->actingAs($admin)->putJson("/api/v1/users/{$user->id}", [
            'full_name' => 'Renamed', 'email' => $user->email, 'status' => 'active',
            'memberships' => [['role' => 'project_admin', 'organization_id' => null, 'project_id' => $pA->id]],
        ])->assertOk();

        $roles = $user->memberships()->get()->map(fn ($m) => "{$m->role}:{$m->project_id}")->sort()->values()->all();
        $this->assertSame(["project_admin:{$pA->id}", "viewer:{$pB->id}"], $roles);
        $this->actingAs($admin)->deleteJson("/api/v1/users/{$user->id}")->assertStatus(403);
    }

    public function test_cannot_deactivate_or_delete_yourself(): void
    {
        $super = $this->superAdmin();
        $this->actingAs($super)->putJson("/api/v1/users/{$super->id}", ['full_name' => 'S', 'email' => $super->email, 'status' => 'inactive', 'memberships' => []])
            ->assertStatus(409)->assertJsonPath('error.code', 'cannot_change_self');
        $this->actingAs($super)->deleteJson("/api/v1/users/{$super->id}")->assertStatus(409);
    }
}

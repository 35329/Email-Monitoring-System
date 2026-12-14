<?php

namespace Tests;

use App\Models\EmailAccount;
use App\Models\Employee;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Support\CredentialCipher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

/**
 * Fixtures use synthetic data only (example.com domains). No test opens a network connection
 * or sends real email: mail uses the array driver.
 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function org(?string $name = null): Organization
    {
        return Organization::create(['name' => $name ?? 'Org '.++$this->seq, 'status' => 'active']);
    }

    protected function project(Organization $org, array $attrs = []): Project
    {
        return Project::create($attrs + [
            'organization_id' => $org->id, 'name' => 'Project '.++$this->seq,
            'timezone' => 'UTC', 'monitoring_enabled' => true, 'monitoring_time' => '09:00', 'status' => 'active',
        ]);
    }

    protected function employee(Project $project): Employee
    {
        return Employee::create(['project_id' => $project->id, 'full_name' => 'Employee '.++$this->seq, 'status' => 'active']);
    }

    protected function account(Project $project, array $attrs = []): EmailAccount
    {
        $cipher = app(CredentialCipher::class);
        $n = ++$this->seq;

        return EmailAccount::create($attrs + [
            'project_id' => $project->id,
            'employee_id' => $attrs['employee_id'] ?? $this->employee($project)->id,
            'email_address' => "user{$n}@example.com", 'provider' => 'hostinger',
            'smtp_hostname' => 'smtp.hostinger.com', 'smtp_port' => 465, 'smtp_encryption' => 'ssl',
            'smtp_username' => "user{$n}@example.com", 'smtp_password_enc' => $cipher->encrypt('synthetic-pw', 'email_account.smtp'),
            'imap_hostname' => 'imap.hostinger.com', 'imap_port' => 993, 'imap_encryption' => 'ssl',
            'imap_username' => "user{$n}@example.com", 'imap_password_enc' => $cipher->encrypt('synthetic-pw', 'email_account.imap'),
            'is_active' => true, 'overall_status' => 'UNKNOWN',
        ]);
    }

    protected function superAdmin(): User
    {
        return User::create(['full_name' => 'Super', 'email' => 'super'.++$this->seq.'@example.com', 'password' => 'synthetic-password-1', 'is_super_admin' => true]);
    }

    /** A user with one membership: org-level when $project is null. */
    protected function member(string $role, ?Organization $org = null, ?Project $project = null): User
    {
        $user = User::create(['full_name' => ucfirst($role), 'email' => $role.++$this->seq.'@example.com', 'password' => 'synthetic-password-1']);
        Membership::create(['user_id' => $user->id, 'role' => $role, 'organization_id' => $project ? null : $org?->id, 'project_id' => $project?->id]);

        return $user;
    }

    protected function accountInput(Project $project, Employee $employee, array $override = []): array
    {
        return array_replace_recursive([
            'project_id' => $project->id, 'employee_id' => $employee->id,
            'email_address' => 'new.user@example.com', 'provider' => 'hostinger', 'provider_label' => null,
            'smtp' => ['hostname' => 'smtp.hostinger.com', 'port' => 465, 'encryption' => 'ssl', 'username' => 'new.user@example.com', 'password' => 'synthetic-smtp-pw'],
            'imap' => ['hostname' => 'imap.hostinger.com', 'port' => 993, 'encryption' => 'ssl', 'username' => 'new.user@example.com', 'password' => 'synthetic-imap-pw'],
            'connection_timeout_s' => 20, 'delivery_timeout_s' => 300, 'is_active' => true,
        ], $override);
    }
}

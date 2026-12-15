<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class PasswordTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutDefer(); // run the after-response email right away
    }

    /** @return Email[] */
    private function sent(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage())->values()->all();
    }

    private function resetLink(): array
    {
        preg_match('#/set-password\?([^\s]+)#', $this->sent()[0]->getTextBody(), $m);
        parse_str($m[1], $q);

        return $q;
    }

    public function test_forgot_password_answers_the_same_for_unknown_and_inactive_users(): void
    {
        $active = User::create(['full_name' => 'A', 'email' => 'a@example.com', 'password' => 'synthetic-password-1']);
        User::create(['full_name' => 'B', 'email' => 'b@example.com', 'password' => 'synthetic-password-1', 'status' => 'inactive']);

        $answers = [];
        foreach (['a@example.com', 'nobody@example.com', 'b@example.com'] as $email) {
            $answers[] = $this->postJson('/api/v1/auth/forgot-password', ['email' => $email])->assertStatus(202)->json();
        }
        $this->assertCount(1, array_unique(array_map('json_encode', $answers)));
        $this->assertCount(1, $this->sent());
        $this->assertSame($active->email, $this->sent()[0]->getTo()[0]->getAddress());
        $this->assertSame('1', $this->resetLink()['reset']);
    }

    public function test_reset_link_sets_a_new_password_once_and_signs_out_everywhere(): void
    {
        $user = User::create(['full_name' => 'A', 'email' => 'a@example.com', 'password' => 'synthetic-password-1']);
        DB::table('sessions')->insert(['id' => 'other-device', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'A@Example.com'])->assertStatus(202);
        $link = $this->resetLink();

        $body = ['email' => $link['email'], 'token' => $link['token'], 'password' => 'brand-new-password-9', 'password_confirmation' => 'brand-new-password-9'];
        $this->postJson('/api/v1/auth/set-password', $body)->assertOk();
        $this->assertTrue(Hash::check('brand-new-password-9', $user->fresh()->password));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->postJson('/api/v1/auth/set-password', $body)->assertStatus(422)->assertJsonPath('error.code', 'invalid_token');
    }

    public function test_password_set_is_credited_to_the_links_user_not_whoever_is_signed_in(): void
    {
        $admin = User::create(['full_name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'synthetic-password-1', 'is_super_admin' => true]);
        $user = User::create(['full_name' => 'A', 'email' => 'a@example.com', 'password' => 'synthetic-password-1']);
        $token = Password::broker()->createToken($user);

        $this->actingAs($admin)->postJson('/api/v1/auth/set-password', ['email' => 'a@example.com', 'token' => $token,
            'password' => 'brand-new-password-9', 'password_confirmation' => 'brand-new-password-9'])->assertOk();
        $entry = AuditLog::where('action', 'auth.password_set')->firstOrFail();
        $this->assertSame([$user->id, $user->id], [$entry->user_id, $entry->subject_id]);
    }

    public function test_reset_links_expire_after_an_hour_but_invitations_last_longer(): void
    {
        $user = User::create(['full_name' => 'A', 'email' => 'a@example.com', 'password' => 'synthetic-password-1']);
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'a@example.com']);
        $link = $this->resetLink();
        $invite = Password::broker()->createToken($user);

        $this->travel(61)->minutes();
        $pw = ['password' => 'brand-new-password-9', 'password_confirmation' => 'brand-new-password-9'];
        $this->postJson('/api/v1/auth/set-password', ['email' => 'a@example.com', 'token' => $link['token']] + $pw)->assertStatus(422);
        $this->postJson('/api/v1/auth/set-password', ['email' => 'a@example.com', 'token' => $invite] + $pw)->assertOk();
    }

    public function test_forgot_password_is_rate_limited_and_sends_at_most_one_email_per_two_minutes(): void
    {
        User::create(['full_name' => 'A', 'email' => 'a@example.com', 'password' => 'synthetic-password-1']);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/forgot-password', ['email' => 'a@example.com'])->assertStatus(202);
        }
        $this->assertCount(1, $this->sent());
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'a@example.com'])->assertStatus(429);
    }

    public function test_change_password_needs_the_current_one_and_ends_other_sessions(): void
    {
        $user = User::create(['full_name' => 'A', 'email' => 'a@example.com', 'password' => 'synthetic-password-1']);
        DB::table('sessions')->insert(['id' => 'other-device', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

        $this->actingAs($user)->postJson('/api/v1/auth/change-password', ['current_password' => 'wrong', 'password' => 'brand-new-password-9', 'password_confirmation' => 'brand-new-password-9'])
            ->assertStatus(422)->assertJsonPath('error.fields.current_password.0', 'The current password is incorrect.');
        $this->actingAs($user)->postJson('/api/v1/auth/change-password', ['current_password' => 'synthetic-password-1', 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertStatus(422);

        $this->actingAs($user)->postJson('/api/v1/auth/change-password', ['current_password' => 'synthetic-password-1', 'password' => 'brand-new-password-9', 'password_confirmation' => 'brand-new-password-9'])
            ->assertOk()->assertJsonPath('user.email', 'a@example.com')->assertJsonMissingPath('user.password');
        $this->assertTrue(Hash::check('brand-new-password-9', $user->fresh()->password));
        $this->assertSame(0, DB::table('sessions')->where('id', 'other-device')->count());
    }

    public function test_change_password_requires_sign_in(): void
    {
        $this->postJson('/api/v1/auth/change-password', [])->assertStatus(401);
    }
}

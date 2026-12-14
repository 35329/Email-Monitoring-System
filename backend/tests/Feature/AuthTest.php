<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class AuthTest extends TestCase
{
    public function test_errors_use_the_contract_envelope(): void
    {
        $this->getJson('/api/v1/auth/me')->assertStatus(401)
            ->assertExactJson(['error' => ['code' => 'unauthenticated', 'message' => 'Sign in to continue.']]);
        $this->actingAs($this->superAdmin())->getJson('/api/v1/nothing-here')->assertStatus(404)->assertJsonPath('error.code', 'not_found');
    }

    public function test_login_returns_user_and_csrf_token_and_never_the_password(): void
    {
        $user = $this->superAdmin();
        $res = $this->postJson('/api/v1/auth/login', ['email' => strtoupper($user->email), 'password' => 'synthetic-password-1']);

        $res->assertOk()->assertJsonPath('user.email', $user->email)->assertJsonStructure(['user' => ['id', 'memberships'], 'csrf_token']);
        $this->assertStringNotContainsString('password', $res->getContent());
        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_wrong_password_unknown_email_and_inactive_user_look_the_same(): void
    {
        $user = $this->superAdmin();
        $inactive = $this->superAdmin();
        $inactive->update(['status' => 'inactive']);

        foreach ([[$user->email, 'wrong-password'], ['nobody@example.com', 'synthetic-password-1'], [$inactive->email, 'synthetic-password-1']] as [$email, $pw]) {
            $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $pw])
                ->assertStatus(401)->assertJsonPath('error.code', 'invalid_credentials');
        }
    }

    public function test_login_is_rate_limited_per_email(): void
    {
        $user = $this->superAdmin();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong'])->assertStatus(401);
        }
        // Even the right password is refused until the window passes.
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'synthetic-password-1'])
            ->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
    }

    public function test_csrf_header_is_required_for_writes(): void
    {
        // Laravel skips CSRF checks in the "testing" environment; switch it off for this test.
        $this->app['env'] = 'local';
        $user = $this->superAdmin();

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'synthetic-password-1'])
            ->assertStatus(419)->assertJsonPath('error.code', 'csrf_failed');

        $token = $this->getJson('/api/v1/auth/csrf')->assertOk()->json('csrf_token');
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'synthetic-password-1'], ['X-CSRF-Token' => $token])
            ->assertOk();
    }

    public function test_deactivated_user_loses_access_on_next_request(): void
    {
        $user = $this->superAdmin();
        $this->actingAs($user)->getJson('/api/v1/auth/me')->assertOk();
        $user->update(['status' => 'inactive']);
        $this->actingAs($user->fresh())->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_invited_user_sets_password_once_with_the_emailed_token(): void
    {
        $user = User::create(['full_name' => 'Invitee', 'email' => 'invitee@example.com']);
        $token = Password::broker()->createToken($user);

        $this->postJson('/api/v1/auth/set-password', ['email' => $user->email, 'token' => 'wrong', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'])
            ->assertStatus(422)->assertJsonPath('error.code', 'invalid_token');
        $this->postJson('/api/v1/auth/set-password', ['email' => $user->email, 'token' => $token, 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_error');
        $this->postJson('/api/v1/auth/set-password', ['email' => $user->email, 'token' => $token, 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'])
            ->assertOk();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'a-long-password-1'])->assertOk();
        // The token is single-use.
        $this->postJson('/api/v1/auth/set-password', ['email' => $user->email, 'token' => $token, 'password' => 'another-password-2', 'password_confirmation' => 'another-password-2'])
            ->assertStatus(422);
    }
}

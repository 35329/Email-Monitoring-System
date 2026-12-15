<?php

namespace App\Http\Controllers;

use App\Http\Present;
use App\Models\User;
use App\Support\ApiException;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class AuthController
{
    /** bcrypt of a random, discarded value: only used to equalize timing for unknown emails. */
    private const DUMMY_HASH = '$2y$12$3sRI2BsGpXI.iGW5M9njH.sAcVocLQ0VMtVOe1E1cug3kWuxbelRu';

    public function csrf(Request $request): JsonResponse
    {
        return response()->json(['csrf_token' => $request->session()->token()]);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'max:191'],
            'password' => ['required', 'string', 'max:500'],
        ]);
        $email = strtolower(trim($data['email']));
        $limits = config('ehm.login');
        $keys = [
            'login:email:'.sha1($email) => $limits['max_attempts_per_email'],
            'login:ip:'.$request->ip() => $limits['max_attempts_per_ip'],
        ];
        foreach ($keys as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw new ApiException(429, 'rate_limited', 'Too many sign-in attempts. Try again in '.ceil(RateLimiter::availableIn($key) / 60).' minutes.');
            }
        }

        $user = User::where('email', $email)->first();
        // Always run one hash check so a missing user takes as long as a wrong password.
        $valid = Hash::check($data['password'], $user?->password ?? self::DUMMY_HASH);
        if (! $user || ! $user->password || ! $valid || $user->status !== 'active') {
            foreach ($keys as $key => $max) {
                RateLimiter::hit($key, $limits['decay_seconds']);
            }
            throw new ApiException(401, 'invalid_credentials', 'Email or password is incorrect.');
        }

        RateLimiter::clear(array_key_first($keys));
        Auth::guard('web')->login($user);
        $request->session()->regenerate(); // new session id and new CSRF token
        $request->session()->regenerateToken();
        $user->forceFill(['last_login_at' => now()])->save();
        Audit::log($request, 'auth.login', $user);

        return $this->me($request);
    }

    public function logout(Request $request): JsonResponse
    {
        Audit::log($request, 'auth.logout', $request->user());
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(null, 204);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load('memberships');

        return response()->json([
            'user' => Present::currentUser($user),
            'csrf_token' => $request->session()->token(),
        ]);
    }

    /**
     * Sets a password from an emailed link: an invitation (72 h) or a "forgot password" reset
     * (60 min). Every existing session of the user ends.
     */
    public function setPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:191'],
            'token' => ['required', 'string', 'max:200'],
            'password' => ['required', 'string', 'confirmed', 'max:500', PasswordRule::min(12)],
        ]);
        $credentials = ['email' => strtolower($data['email']), 'token' => $data['token'],
            'password' => $data['password'], 'password_confirmation' => $request->input('password_confirmation')];
        $done = null;
        foreach (['users', 'resets'] as $broker) {
            $status = Password::broker($broker)->reset($credentials, function (User $user, string $password) use (&$done) {
                $user->forceFill(['password' => Hash::make($password)])->save();
                DB::table('sessions')->where('user_id', $user->id)->delete();
                $done = $user;
            });
            if ($status === Password::PASSWORD_RESET) {
                break;
            }
        }
        if (! $done) {
            throw new ApiException(422, 'invalid_token', 'This link is invalid or has expired. Request a new one from the sign-in page, or ask an administrator.');
        }
        // The link's holder acted, not whoever may be signed in on this browser.
        Audit::log($request, 'auth.password_set', $done, actor: $done);

        return response()->json(['message' => 'Password set. You can sign in now.']);
    }

    /**
     * Emails a reset link to an active user. The answer is the same whether or not the email
     * exists, and the email is sent after the response, so timing does not tell either.
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'max:191']]);
        $email = strtolower(trim($data['email']));
        $key = 'forgot:ip:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw new ApiException(429, 'rate_limited', 'Too many requests. Try again in a few minutes.');
        }
        RateLimiter::hit($key, 900);

        defer(function () use ($email) {
            $user = User::where('email', $email)->where('status', 'active')->first();
            if (! $user) {
                return;
            }
            $broker = Password::broker('resets');
            if ($broker->getRepository()->recentlyCreatedToken($user)) {
                return; // one email per 2 minutes per user
            }
            $token = $broker->createToken($user);
            $link = config('ehm.frontend_url').'/set-password?'.http_build_query(['token' => $token, 'email' => $user->email, 'reset' => 1]);
            Mail::raw(
                "Hello {$user->full_name},\n\nSomeone asked to reset your Email Health Monitor password.\n"
                ."Choose a new password here (valid for 60 minutes, one use):\n\n{$link}\n\n"
                ."If this was not you, ignore this email: your password stays the same.\n",
                fn ($m) => $m->to($user->email)->subject('Reset your Email Health Monitor password'),
            );
        });

        return response()->json(['message' => 'If this address has an account, a reset link is on its way. It is valid for 60 minutes.'], 202);
    }

    /** Signed-in users change their own password. Their other sessions end. */
    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:500'],
            'password' => ['required', 'string', 'confirmed', 'max:500', 'different:current_password', PasswordRule::min(12)],
        ]);
        $user = $request->user();
        $key = 'change-password:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw new ApiException(429, 'rate_limited', 'Too many attempts. Try again in a few minutes.');
        }
        if (! Hash::check($data['current_password'], (string) $user->password)) {
            RateLimiter::hit($key, 900);
            throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
        }
        RateLimiter::clear($key);
        $user->forceFill(['password' => Hash::make($data['password'])])->save();
        DB::table('sessions')->where('user_id', $user->id)->where('id', '!=', $request->session()->getId())->delete();
        $request->session()->regenerate();
        Audit::log($request, 'auth.password_changed', $user);

        return $this->me($request);
    }
}

<?php

namespace App\Http\Controllers;

use App\Http\Present;
use App\Models\User;
use App\Support\ApiException;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password as PasswordRule;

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

    /** Invited users (and password resets) set their password from the emailed link. */
    public function setPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:191'],
            'token' => ['required', 'string', 'max:200'],
            'password' => ['required', 'string', 'confirmed', 'max:500', PasswordRule::min(12)],
        ]);
        $status = Password::broker()->reset(
            ['email' => strtolower($data['email']), 'token' => $data['token'],
                'password' => $data['password'], 'password_confirmation' => $request->input('password_confirmation')],
            function (User $user, string $password) {
                $user->forceFill(['password' => Hash::make($password)])->save();
            },
        );
        if ($status !== Password::PASSWORD_RESET) {
            throw new ApiException(422, 'invalid_token', 'This link is invalid or has expired. Ask an administrator for a new one.');
        }

        return response()->json(['message' => 'Password set. You can sign in now.']);
    }
}

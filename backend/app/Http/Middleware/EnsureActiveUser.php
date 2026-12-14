<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** A user deactivated while signed in loses access on their next request. */
class EnsureActiveUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user !== null && $user->status !== 'active') {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            throw new AuthenticationException;
        }

        return $next($request);
    }
}

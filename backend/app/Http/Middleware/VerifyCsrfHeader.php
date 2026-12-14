<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;

/**
 * Session-bound CSRF token, sent by the dashboard as the X-CSRF-Token header (header names are
 * case-insensitive). No XSRF-TOKEN cookie is set: the token comes from GET /auth/csrf,
 * /auth/me or /auth/login and is kept in memory by the frontend only.
 */
class VerifyCsrfHeader extends ValidateCsrfToken
{
    protected $addHttpCookie = false;
}

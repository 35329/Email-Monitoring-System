<?php

use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\VerifyCsrfHeader;
use App\Support\ApiException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

$error = fn (int $status, string $code, string $message, ?array $fields = null) => response()->json(
    ['error' => array_filter(['code' => $code, 'message' => $message, 'fields' => $fields], fn ($v) => $v !== null)],
    $status,
);

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The API is session-based (HttpOnly cookie) with a CSRF header, not token-based.
        $middleware->api(prepend: [
            SecurityHeaders::class,
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            VerifyCsrfHeader::class,
        ]);
        $middleware->alias(['active' => EnsureActiveUser::class]);
        // Never redirect an API client to a login page.
        $middleware->redirectGuestsTo(fn () => null);
        // Behind HostGator's proxy the client IP (rate limits, audit) arrives in X-Forwarded-For.
        $middleware->trustProxies(at: env('TRUSTED_PROXIES') ? explode(',', env('TRUSTED_PROXIES')) : null);
    })
    ->withExceptions(function (Exceptions $exceptions) use ($error): void {
        $exceptions->dontReport([ApiException::class]);

        $exceptions->render(function (Throwable $e, Request $request) use ($error) {
            if (! $request->is('api/*')) {
                return null;
            }

            return match (true) {
                $e instanceof ApiException => $error($e->status, $e->errorCode, $e->getMessage()),
                $e instanceof ValidationException => $error(422, 'validation_error', 'Some fields need attention.', $e->errors()),
                $e instanceof AuthenticationException => $error(401, 'unauthenticated', 'Sign in to continue.'),
                $e instanceof AuthorizationException => $error(403, 'forbidden', 'Your role does not allow this action.'),
                $e instanceof TokenMismatchException => $error(419, 'csrf_failed', 'Your session expired. Reload the page and try again.'),
                $e instanceof ThrottleRequestsException => $error(429, 'rate_limited', 'Too many requests. Wait a moment and try again.'),
                $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => $error(404, 'not_found', 'Not found.'),
                $e instanceof HttpExceptionInterface && $e->getStatusCode() === 419 => $error(419, 'csrf_failed', 'Your session expired. Reload the page and try again.'),
                $e instanceof HttpExceptionInterface && $e->getStatusCode() === 403 => $error(403, 'forbidden', 'Your role does not allow this action.'),
                $e instanceof HttpExceptionInterface && $e->getStatusCode() === 405 => $error(405, 'method_not_allowed', 'Method not allowed.'),
                $e instanceof HttpExceptionInterface && $e->getStatusCode() < 500 => $error($e->getStatusCode(), 'bad_request', 'The request could not be processed.'),
                // Details go to the server log only, never to the client.
                default => $error(500, 'server_error', 'Something went wrong on the server. The error has been logged.'),
            };
        });
    })->create();

<?php

use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DiagnosticController;
use App\Http\Controllers\EmailAccountController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\MonitoringController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// Prefix /api/v1 (bootstrap/app.php). Contract: docs/api-contract.md.

Route::get('auth/csrf', [AuthController::class, 'csrf']);
Route::post('auth/login', [AuthController::class, 'login']);
Route::post('auth/set-password', [AuthController::class, 'setPassword'])->middleware('throttle:10,1');
Route::post('auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:10,1');

Route::middleware(['auth:web', 'active'])->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::get('auth/me', [AuthController::class, 'me']);
    Route::post('auth/change-password', [AuthController::class, 'changePassword']);

    Route::apiResource('organizations', OrganizationController::class)->whereNumber('organization');
    Route::apiResource('projects', ProjectController::class)->whereNumber('project');
    Route::get('projects/{id}/notification-settings', [ProjectController::class, 'notificationSettings'])->whereNumber('id');
    Route::put('projects/{id}/notification-settings', [ProjectController::class, 'saveNotificationSettings'])->whereNumber('id');
    Route::apiResource('employees', EmployeeController::class)->whereNumber('employee');

    Route::get('email-accounts/provider-presets', [EmailAccountController::class, 'presets']);
    Route::apiResource('email-accounts', EmailAccountController::class)->parameters(['email-accounts' => 'id'])->whereNumber('id');
    Route::prefix('email-accounts/{id}')->whereNumber('id')->group(function () {
        Route::post('activate', [EmailAccountController::class, 'activate']);
        Route::post('deactivate', [EmailAccountController::class, 'deactivate']);
        Route::middleware('throttle:manual-tests')->group(function () {
            Route::post('test-incoming', [EmailAccountController::class, 'testIncoming']);
            Route::post('test-outgoing', [EmailAccountController::class, 'testOutgoing']);
            Route::post('test', [EmailAccountController::class, 'testAll']);
        });
    });

    Route::post('monitoring/run', [MonitoringController::class, 'run'])->middleware('throttle:manual-tests');
    Route::get('monitoring/runs', [MonitoringController::class, 'runs']);
    Route::get('monitoring/runs/{id}', [MonitoringController::class, 'runDetail'])->whereNumber('id');
    Route::get('monitoring/results', [MonitoringController::class, 'resultIndex']);
    Route::get('monitoring/results/{id}', [MonitoringController::class, 'resultShow'])->whereNumber('id');
    Route::get('monitoring/deliveries', [MonitoringController::class, 'deliveries']);

    Route::get('diagnostics', [DiagnosticController::class, 'index']);
    Route::get('diagnostics/{id}', [DiagnosticController::class, 'show'])->whereNumber('id');

    Route::get('dashboard/summary', [DashboardController::class, 'summary']);
    Route::get('dashboard/project/{id}', [DashboardController::class, 'project'])->whereNumber('id');
    Route::get('dashboard/provider-health', [DashboardController::class, 'providerHealth']);

    Route::get('reports/daily', [ReportController::class, 'daily']);
    Route::get('reports/project/{id}', [ReportController::class, 'project'])->whereNumber('id');
    Route::get('reports/export', [ReportController::class, 'export']);

    Route::get('notifications', [NotificationController::class, 'index']);
    Route::get('audit-logs', [AuditLogController::class, 'index']);

    Route::apiResource('users', UserController::class)->whereNumber('user');

    Route::get('settings/monitoring', [SettingsController::class, 'monitoring']);
    Route::put('settings/monitoring', [SettingsController::class, 'saveMonitoring']);
    Route::get('settings/monitoring-mailboxes', [SettingsController::class, 'mailboxes']);
    Route::post('settings/monitoring-mailboxes', [SettingsController::class, 'createMailbox']);
    Route::put('settings/monitoring-mailboxes/{id}', [SettingsController::class, 'updateMailbox'])->whereNumber('id');
    Route::post('settings/monitoring-mailboxes/{id}/test', [SettingsController::class, 'testMailbox'])->whereNumber('id');
});

Route::fallback(fn () => throw new NotFoundHttpException);

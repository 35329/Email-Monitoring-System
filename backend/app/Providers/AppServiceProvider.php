<?php

namespace App\Providers;

use App\Monitoring\Net\Connector;
use App\Monitoring\Net\Resolver;
use App\Monitoring\Transport\MailTransport;
use App\Monitoring\Transport\SocketTransport;
use App\Support\CredentialCipher;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Built lazily: the app still boots (and shows a clear error) when the key is missing.
        $this->app->singleton(CredentialCipher::class, fn () => new CredentialCipher(config('ehm.credential_key')));

        // Real network access for the monitoring engine. Tests bind a fake instead.
        $this->app->bind(MailTransport::class, fn () => new SocketTransport(
            new Connector(new Resolver, config('ehm.engine.ca_file')),
            (string) config('ehm.engine.helo_name'),
        ));
    }

    public function boot(): void
    {
        // Fail loudly in development on N+1 queries, unknown attributes and mass assignment.
        Model::shouldBeStrict(! $this->app->isProduction());

        // Manual tests open real SMTP/IMAP connections: keep them modest per user.
        RateLimiter::for('manual-tests', fn (Request $request) => Limit::perMinute(10)->by((string) $request->user()?->id));
    }
}

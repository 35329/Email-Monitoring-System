<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\MonitoringMailbox;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Checks that an installation is ready for production: `php artisan ehm:doctor`.
 * Reads configuration and the database only. Prints no secret values.
 */
final class Doctor
{
    /** @var list<array{0: string, 1: string, 2: string}> [status OK|WARN|FAIL, check, detail] */
    private array $results = [];

    /** @return list<array{0: string, 1: string, 2: string}> */
    public function run(): array
    {
        $this->php();
        $this->app();
        $this->database();
        $this->keys();
        $this->web();
        $this->mail();
        $this->monitoring();

        return $this->results;
    }

    private function add(string $status, string $check, string $detail = ''): void
    {
        $this->results[] = [$status, $check, $detail];
    }

    private function check(bool $ok, string $check, string $fix, string $okDetail = '', string $failStatus = 'FAIL'): void
    {
        $this->add($ok ? 'OK' : $failStatus, $check, $ok ? $okDetail : $fix);
    }

    private function php(): void
    {
        $this->check(PHP_VERSION_ID >= 80300, 'PHP version (command line)', 'PHP '.PHP_VERSION.' is too old: use 8.3+ (cPanel > MultiPHP Manager, and the ea-php83 path in cron).', PHP_VERSION);
        $missing = array_values(array_filter(['openssl', 'pdo_mysql', 'mbstring', 'sodium', 'ctype', 'tokenizer', 'xml', 'fileinfo'], fn ($e) => ! extension_loaded($e)));
        $this->check(! $missing, 'PHP extensions', 'Missing: '.implode(', ', $missing).' (cPanel > Select PHP Version / MultiPHP INI Editor).');
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        $needed = array_values(array_intersect(['stream_socket_client', 'stream_socket_enable_crypto', 'dns_get_record', 'proc_open'], $disabled));
        $this->check(! array_diff($needed, ['proc_open']), 'PHP network functions', 'Disabled by the host: '.implode(', ', $needed).'. The monitoring engine needs them; ask HostGator support.');
    }

    private function app(): void
    {
        $this->check(app()->isProduction(), 'APP_ENV', 'Set APP_ENV=production.', 'production');
        $this->check(! config('app.debug'), 'APP_DEBUG', 'Set APP_DEBUG=false: debug pages show internals to anyone.');
        $this->check(filled(config('app.key')), 'APP_KEY', 'Run: php artisan key:generate --force');
        $this->check(str_starts_with((string) config('app.url'), 'https://'), 'APP_URL', 'Use the https:// address of the API.', (string) config('app.url'));
        $this->check(is_writable(storage_path()) && is_writable(storage_path('logs')) && is_writable(base_path('bootstrap/cache')),
            'Writable folders', 'storage/ and bootstrap/cache must be writable by your cPanel user (chmod -R u+rwX).');
        $env = base_path('.env');
        if (is_file($env) && DIRECTORY_SEPARATOR === '/') {
            $mode = fileperms($env) & 0o077;
            $this->check($mode === 0, '.env permissions', 'Run: chmod 600 .env (only your user may read it).');
        }
        $this->check(! str_contains(base_path(), 'public_html'), 'Install folder', 'The app is inside public_html: move it outside (e.g. ~/ehm/backend) and point the subdomain at backend/public.', base_path());
        $this->check(app()->configurationIsCached(), 'Config cache', 'Run: php artisan config:cache (faster, and .env is read once).', '', 'WARN');
    }

    private function database(): void
    {
        try {
            $version = DB::selectOne('SELECT VERSION() AS v')->v;
            $this->add('OK', 'Database connection', $version);
        } catch (Throwable $e) {
            $this->add('FAIL', 'Database connection', 'Cannot connect: check DB_* in .env ('.class_basename($e).').');

            return;
        }
        $tz = DB::selectOne('SELECT @@session.time_zone AS tz')->tz;
        $this->check(in_array($tz, ['+00:00', 'UTC'], true), 'Database time zone', "Session time zone is {$tz}; expected +00:00 (config/database.php).", 'UTC');
        $lock = (int) (DB::selectOne("SELECT GET_LOCK('ehm-doctor', 0) AS l")->l ?? 0);
        DB::selectOne("SELECT RELEASE_LOCK('ehm-doctor')");
        $this->check($lock === 1, 'MySQL GET_LOCK', 'GET_LOCK is not available: cron passes could overlap.');
        try {
            $pending = collect(app('migrator')->getMigrationFiles(database_path('migrations')))->keys()
                ->diff(DB::table('migrations')->pluck('migration'))->count();
            $this->check($pending === 0, 'Migrations', "{$pending} pending: run php artisan migrate --force");
        } catch (Throwable) {
            $this->add('FAIL', 'Migrations', 'Not installed: run php artisan migrate --force');
        }
    }

    private function keys(): void
    {
        try {
            $cipher = app(CredentialCipher::class);
            $ok = $cipher->decrypt($cipher->encrypt('doctor', 'doctor'), 'doctor') === 'doctor';
            $this->check($ok, 'Credential key', 'EHM_CREDENTIAL_KEY does not work.', 'set; back it up outside the server');
        } catch (Throwable) {
            $this->add('FAIL', 'Credential key', 'EHM_CREDENTIAL_KEY is missing or invalid: php artisan ehm:credential-key');
        }
        if (Schema::hasTable('monitoring_mailboxes')) {
            $box = MonitoringMailbox::whereNotNull('smtp_password_enc')->first();
            if ($box) {
                try {
                    app(CredentialCipher::class)->decrypt($box->smtp_password_enc, 'monitoring_mailbox.smtp');
                    $this->add('OK', 'Saved passwords readable', 'with the current key');
                } catch (Throwable) {
                    $this->add('FAIL', 'Saved passwords readable', 'Saved mailbox passwords cannot be decrypted: EHM_CREDENTIAL_KEY changed. Restore the original key.');
                }
            }
        }
    }

    private function web(): void
    {
        $front = (string) config('ehm.frontend_url');
        $api = (string) config('app.url');
        $this->check(str_starts_with($front, 'https://'), 'FRONTEND_URL', 'Use the https:// address of the dashboard.', $front);
        $this->check(config('session.secure') === true, 'Secure cookie', 'Set SESSION_SECURE_COOKIE=true.');
        $sameSite = strtolower((string) config('session.same_site'));
        $siteF = self::site((string) parse_url($front, PHP_URL_HOST));
        $siteA = self::site((string) parse_url($api, PHP_URL_HOST));
        if ($siteF === $siteA) {
            $this->add('OK', 'Dashboard and API on one site', "{$siteF} (SameSite={$sameSite})");
        } else {
            $this->check($sameSite === 'none', 'Dashboard and API on one site',
                "Dashboard ({$siteF}) and API ({$siteA}) are on different domains: sign-in cookies will be blocked. Best: put both under one domain (app. and api.). Otherwise set SESSION_SAME_SITE=none.",
                'different domains, SameSite=none', 'FAIL');
        }
    }

    private function mail(): void
    {
        $mailer = (string) config('mail.default');
        $this->check(! in_array($mailer, ['log', 'array'], true), 'Mail', "MAIL_MAILER={$mailer}: alerts and invitations are not delivered. Use smtp.", $mailer);
        if ($mailer === 'smtp') {
            $port = (int) config('mail.mailers.smtp.port');
            $scheme = (string) config('mail.mailers.smtp.scheme');
            $this->check(($port === 465 && $scheme === 'smtps') || ($port === 587 && $scheme !== 'smtps'), 'Mail encryption',
                'Use port 465 with MAIL_SCHEME=smtps, or 587 (STARTTLS) with MAIL_SCHEME=smtp.', "port {$port}");
            $this->check(filled(config('mail.from.address')) && ! str_ends_with((string) config('mail.from.address'), '@example.com'),
                'Mail sender', 'Set MAIL_FROM_ADDRESS to the alerts mailbox.');
        }
    }

    private function monitoring(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }
        $this->check(User::where('is_super_admin', true)->where('status', 'active')->exists(), 'Super admin', 'Create one: php artisan ehm:create-admin you@example.com --name="Your Name"');
        $box = MonitoringMailbox::whereNull('project_id')->first() ?? MonitoringMailbox::first();
        if (! $box) {
            $this->add('WARN', 'Monitoring mailbox', 'Not added yet: sign in, Settings > Monitoring mailboxes. Tests cannot run without it.');
        } else {
            $this->check($box->status === 'OK', 'Monitoring mailbox', "{$box->email_address} is {$box->status}: run its connection test in Settings.".($box->last_error ? " Last error: {$box->last_error}" : ''),
                $box->email_address, $box->status === 'UNTESTED' ? 'WARN' : 'FAIL');
        }
        $last = AppSetting::find('cron')?->value['last_tick_at'] ?? null;
        $limit = 2 * (int) config('ehm.cron_interval_minutes') + 15;
        if (! $last) {
            $this->add('WARN', 'Cron', 'ehm:tick has never run. Add the cron job (docs/deployment.md), then run this again after 15 minutes.');
        } else {
            $age = (int) now()->diffInMinutes($last, true);
            $this->check($age <= $limit, 'Cron', "Last pass {$age} minutes ago: the cron job is not running. Check cPanel > Cron Jobs and storage/logs/cron.log.", "last pass {$age} min ago");
        }
    }

    /** Registrable domain, roughly: last two labels, or three for two-part suffixes like co.uk. */
    public static function site(string $host): string
    {
        $labels = explode('.', strtolower($host));
        $n = count($labels);
        $twoPart = $n >= 3 && strlen($labels[$n - 2]) <= 3 && strlen($labels[$n - 1]) === 2 && in_array($labels[$n - 2], ['co', 'com', 'org', 'net', 'ac', 'gov', 'edu', 'ltd', 'plc'], true);

        return implode('.', array_slice($labels, $twoPart ? -3 : -2));
    }
}

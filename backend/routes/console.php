<?php

use App\Alerts\AlertMailer;
use App\Alerts\Alerts;
use App\Models\User;
use App\Monitoring\Credentials;
use App\Monitoring\Diagnoser;
use App\Monitoring\Helpers;
use App\Monitoring\Imap\ImapClient;
use App\Monitoring\MailFailure;
use App\Monitoring\Net\Connector;
use App\Monitoring\Net\Endpoint;
use App\Monitoring\Net\Resolver;
use App\Monitoring\Smtp\SmtpClient;
use App\Monitoring\Tick;
use App\Monitoring\Transport\MailTransport;
use App\Monitoring\Worker;
use App\Support\CredentialCipher;
use App\Support\Doctor;
use App\Support\MailHostname;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

// Prints a new credential key. It is not written anywhere: put it in .env yourself and back it
// up somewhere safe. Changing it later makes every saved mailbox password unreadable.
Artisan::command('ehm:credential-key', function () {
    $this->line(CredentialCipher::generateKey());
    $this->comment('Set this as EHM_CREDENTIAL_KEY in .env (outside the database) and keep a backup.');
})->purpose('Generate a key for encrypting saved SMTP/IMAP passwords');

// Creates the first super admin. The password is typed at a hidden prompt, never an argument
// (arguments end up in shell history and process lists).
Artisan::command('ehm:create-admin {email} {--name=Administrator}', function (string $email) {
    $email = strtolower(trim($email));
    if (Validator::make(['email' => $email], ['email' => 'required|email:rfc|max:191'])->fails()) {
        $this->error('Enter a valid email address.');

        return 1;
    }
    if (User::where('email', $email)->exists()) {
        $this->error('A user with this email already exists.');

        return 1;
    }
    $password = (string) $this->secret('Password (12+ characters)');
    if (mb_strlen($password) < 12 || $password !== (string) $this->secret('Repeat password')) {
        $this->error('Passwords must match and be at least 12 characters.');

        return 1;
    }
    User::create([
        'full_name' => (string) $this->option('name'),
        'email' => $email,
        'password' => Hash::make($password),
        'is_super_admin' => true,
        'status' => 'active',
    ]);
    $this->info("Super admin {$email} created.");

    return 0;
})->purpose('Create a super admin account');

// The cron entry point. Run every 15 minutes (or whatever the host allows):
//   php /path/to/backend/artisan ehm:tick
// A MySQL lock keeps two passes from running at the same time if one runs long.
Artisan::command('ehm:tick {--seconds= : Time budget for this pass}', function () {
    if (app()->isDownForMaintenance()) {
        $this->line('Maintenance mode (an update is running); skipping this pass.');

        return 0;
    }
    $budget = (int) ($this->option('seconds') ?: config('ehm.engine.pass_seconds'));
    $budget = max(30, min($budget, 3600));
    @set_time_limit($budget + 120);
    $locked = (int) (DB::selectOne("SELECT GET_LOCK('ehm-tick', 0) AS l")->l ?? 0);
    if ($locked !== 1) {
        $this->line('Another pass is still running; nothing to do.');

        return 0;
    }
    try {
        $worker = new Worker(app(MailTransport::class), app(Credentials::class), app(Diagnoser::class),
            pollSeconds: (int) config('ehm.engine.poll_seconds'));
        $alerts = new Alerts(new AlertMailer((int) config('ehm.alerts.max_emails_per_pass')));
        $stats = (new Tick($worker, $alerts, new Helpers))->run($budget);
        $this->line(collect($stats)->map(fn ($v, $k) => "{$k}={$v}")->implode(' '));
        Log::info('ehm:tick finished', $stats);
    } finally {
        DB::selectOne("SELECT RELEASE_LOCK('ehm-tick')");
    }

    return 0;
})->purpose('Run one monitoring pass (schedule, send, check, record)');

// Local development stand-in for cron: runs ehm:tick every EHM_CRON_INTERVAL_MINUTES until
// stopped (Ctrl+C). On a server, use the cron job instead (docs/deployment.md).
Artisan::command('ehm:work', function () {
    $interval = max(1, (int) config('ehm.cron_interval_minutes')) * 60;
    $this->info("Running a monitoring pass every {$interval} s. Stop with Ctrl+C.");
    while (true) {
        $started = time();
        $this->call('ehm:tick');
        sleep(max(1, $interval - (time() - $started)));
    }
})->purpose('Local only: run ehm:tick on a timer instead of cron');

// A sending helper, started by ehm:tick when Settings allow more than one connection.
// Sends queued tests until its time is up; the main pass checks the deliveries.
Artisan::command('ehm:send {--seconds=300}', function () {
    if (app()->isDownForMaintenance()) {
        return 0;
    }
    $seconds = max(10, min((int) $this->option('seconds'), 3000));
    @set_time_limit($seconds + 120);
    $worker = new Worker(app(MailTransport::class), app(Credentials::class), app(Diagnoser::class));
    $stats = $worker->sendOnly($seconds);
    $this->line(now()->toDateTimeString().' helper '.getmypid().': claimed='.$stats['claimed'].' finalized='.$stats['finalized']);

    return 0;
})->purpose('Send queued tests (helper process started by ehm:tick)');

// Connects to a mail server and reads its greeting and capabilities. No login, nothing sent.
// Useful to check TLS and firewalls from the hosting account:  php artisan ehm:probe-server smtp.hostinger.com 465
Artisan::command('ehm:probe-server {host} {port}', function (string $host, string $port) {
    $port = (int) $port;
    $encryption = config('ehm.allowed_ports.smtp')[$port] ?? config('ehm.allowed_ports.imap')[$port] ?? null;
    if ($encryption === null || ! MailHostname::valid($host)) {
        $this->error('Use a public mail host name and port 465, 587 or 993.');

        return 1;
    }
    $connector = new Connector(new Resolver, config('ehm.engine.ca_file'));
    $endpoint = new Endpoint($host, $port, $encryption, '', null, 20);
    try {
        if ($port === 993) {
            $client = new ImapClient($connector);
            $client->open($endpoint);
            $tls = $client->tlsInfo();
            $client->logout();
        } else {
            $client = new SmtpClient($connector, (string) config('ehm.engine.helo_name'));
            $client->open($endpoint);
            $tls = $client->tlsInfo();
            $client->quit();
        }
        $this->info("OK {$host}:{$port} ({$encryption}), {$tls}, certificate verified.");

        return 0;
    } catch (MailFailure $e) {
        $f = $e->failure;
        $this->error("FAILED {$host}:{$port} at {$f->stage}: {$f->kind}".($f->response ? " - {$f->response}" : ''));

        return 1;
    }
})->purpose('Check that a mail server is reachable with verified TLS (no login)');

// Production readiness check. Run after every deployment.
Artisan::command('ehm:doctor', function () {
    $failed = 0;
    foreach ((new Doctor)->run() as [$status, $check, $detail]) {
        $line = sprintf('%-5s %-32s %s', $status, $check, $detail);
        match ($status) {
            'OK' => $this->line($line),
            'WARN' => $this->warn($line),
            default => $this->error($line),
        };
        $failed += $status === 'FAIL' ? 1 : 0;
    }
    $this->newLine();
    $failed ? $this->error("{$failed} problem(s) to fix.") : $this->info('Ready.');

    return $failed ? 1 : 0;
})->purpose('Check that this installation is ready for production');

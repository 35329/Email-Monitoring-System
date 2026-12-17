<?php

// One-time web installer for cPanel hosting WITHOUT SSH. It does in the browser what
// docs/deployment.md does with SSH commands:
//   1. creates ~/ehm/backend/.env from the template and generates APP_KEY and EHM_CREDENTIAL_KEY
//   2. checks the database connection, then creates or updates the tables (migrate --force)
//   3. creates the first super admin (only while there is none)
//   4. caches the configuration and runs ehm:doctor
// Every request needs the secret token below (written in by deployment/build-single-domain.sh).
// Delete this file when you are done (the page has a button for it). Running it again after an
// update is safe: keys and the admin are never replaced, migrations only add.

declare(strict_types=1);

const INSTALL_TOKEN = '__INSTALL_TOKEN__';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

$token = (string) ($_POST['token'] ?? $_GET['token'] ?? '');
if (INSTALL_TOKEN === '__INSTALL'.'_TOKEN__' || strlen(INSTALL_TOKEN) < 32 || ! hash_equals(INSTALL_TOKEN, $token)) {
    http_response_code(404);
    exit('Not found.');
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

/** @var list<array{string,string,string}> $out  [status, title, detail] */
$out = [];
function say(string $status, string $title, string $detail = ''): void
{
    global $out;
    $out[] = [$status, $title, $detail];
}

function envGet(string $env, string $key): string
{
    if (preg_match('/^'.preg_quote($key, '/').'=(.*)$/m', $env, $m)) {
        return trim(trim($m[1]), '"\'');
    }

    return '';
}

function envSet(string $env, string $key, string $value): string
{
    $line = $key.'='.$value;
    $pattern = '/^'.preg_quote($key, '/').'=.*$/m';

    return preg_match($pattern, $env) ? preg_replace_callback($pattern, fn () => $line, $env, 1) : rtrim($env)."\n".$line."\n";
}

// ---------------------------------------------------------------------------------------------
// Where things are
// ---------------------------------------------------------------------------------------------
$backend = null;
foreach ([dirname(__DIR__), dirname(__DIR__, 2), dirname(__DIR__, 3), dirname(__DIR__, 4), dirname(__DIR__, 5)] as $dir) {
    if (is_file($dir.'/ehm/backend/artisan')) {
        $backend = $dir.'/ehm/backend';
        break;
    }
}
$action = (string) ($_POST['action'] ?? '');
$shownKey = null;

// ---------------------------------------------------------------------------------------------
// Requirements (checked before any Laravel code is loaded)
// ---------------------------------------------------------------------------------------------
$ready = true;
if ($backend === null) {
    say('FAIL', 'Backend folder', 'Not found. Extract the backend zip in your home folder (cPanel File Manager): it creates ehm/backend next to public_html.');
    $ready = false;
} else {
    say('OK', 'Backend folder', $backend);
}
if (PHP_VERSION_ID < 80300) {
    say('FAIL', 'PHP version', 'PHP '.PHP_VERSION.' is too old. In cPanel > MultiPHP Manager choose PHP 8.3 or newer for this domain.');
    $ready = false;
} else {
    say('OK', 'PHP version', PHP_VERSION);
}
$missing = array_values(array_filter(
    ['pdo_mysql', 'sodium', 'mbstring', 'openssl', 'intl', 'fileinfo', 'ctype', 'tokenizer', 'dom', 'xml', 'filter'],
    fn ($e) => ! extension_loaded($e),
));
if ($missing) {
    say('FAIL', 'PHP extensions', 'Missing: '.implode(', ', $missing).'. Turn them on in cPanel > Select PHP Version (or MultiPHP INI Editor / ask your host).');
    $ready = false;
} else {
    say('OK', 'PHP extensions', 'all present');
}
if ($backend !== null) {
    $notWritable = [];
    foreach (['', 'storage', 'storage/logs', 'storage/framework', 'storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views', 'storage/app', 'bootstrap/cache'] as $d) {
        if (! is_dir($backend.'/'.$d) || ! is_writable($backend.'/'.$d)) {
            $notWritable[] = 'ehm/backend/'.$d;
        }
    }
    if ($notWritable) {
        say('FAIL', 'Writable folders', 'Not writable: '.implode(', ', $notWritable).'. In File Manager set these folders to permission 755.');
        $ready = false;
    } else {
        say('OK', 'Writable folders', 'storage and bootstrap/cache');
    }
}

// ---------------------------------------------------------------------------------------------
// Step 1: .env and keys (plain PHP, before Laravel boots, so the new keys are used)
// ---------------------------------------------------------------------------------------------
$envFile = $backend !== null ? $backend.'/.env' : null;
$env = '';
if ($ready && $envFile !== null) {
    if (! is_file($envFile)) {
        if (! is_file($backend.'/.env.template')) {
            say('FAIL', '.env', 'ehm/backend/.env.template (the template) is missing: extract the backend zip again.');
            $ready = false;
        } elseif ($action === 'env') {
            copy($backend.'/.env.template', $envFile);
            @chmod($envFile, 0600);
            say('OK', '.env', 'Created ehm/backend/.env from the template.');
        }
    }
    if (is_file($envFile)) {
        $env = (string) file_get_contents($envFile);
        $changed = false;
        if ($action === 'env' && envGet($env, 'APP_KEY') === '') {
            $env = envSet($env, 'APP_KEY', 'base64:'.base64_encode(random_bytes(32)));
            $changed = true;
            say('OK', 'APP_KEY', 'generated');
        }
        if ($action === 'env' && envGet($env, 'EHM_CREDENTIAL_KEY') === '') {
            // Same as `php artisan ehm:credential-key` (App\Support\CredentialCipher::generateKey).
            $shownKey = base64_encode(sodium_crypto_aead_xchacha20poly1305_ietf_keygen());
            $env = envSet($env, 'EHM_CREDENTIAL_KEY', $shownKey);
            $changed = true;
        }
        if ($changed) {
            if (file_put_contents($envFile, $env) === false) {
                say('FAIL', '.env', 'Could not write ehm/backend/.env.');
                $ready = false;
            }
            @chmod($envFile, 0600);
        }
        // A cached configuration would hide .env changes from this page.
        if (is_file($backend.'/bootstrap/cache/config.php')) {
            @unlink($backend.'/bootstrap/cache/config.php');
        }
    }
}

$envReady = $env !== '' && envGet($env, 'APP_KEY') !== '' && envGet($env, 'EHM_CREDENTIAL_KEY') !== '';
$placeholders = [];
if ($env !== '') {
    foreach (['DB_DATABASE' => 'CPUSER_ehm', 'DB_USERNAME' => 'CPUSER_ehm', 'DB_PASSWORD' => '', 'MAIL_HOST' => 'mail.example.com', 'MAIL_USERNAME' => 'alerts@example.com', 'MAIL_PASSWORD' => ''] as $k => $placeholder) {
        if (envGet($env, $k) === $placeholder) {
            $placeholders[] = $k;
        }
    }
}

// ---------------------------------------------------------------------------------------------
// Laravel steps
// ---------------------------------------------------------------------------------------------
$dbOk = false;
$tablesOk = false;
$hasAdmin = false;
$artisanOutput = '';
if ($ready && $envReady) {
    try {
        require $backend.'/vendor/autoload.php';
        $app = require $backend.'/bootstrap/app.php';
        $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
        $kernel->bootstrap();

        try {
            Illuminate\Support\Facades\DB::connection()->getPdo();
            $dbOk = true;
            say('OK', 'Database connection', (string) config('database.connections.mysql.database'));
        } catch (Throwable $e) {
            say('FAIL', 'Database connection', 'Check DB_DATABASE, DB_USERNAME and DB_PASSWORD in ehm/backend/.env (cPanel > MySQL Databases; the user needs ALL PRIVILEGES). Error: '.$e->getMessage());
        }

        if ($dbOk && $action === 'migrate') {
            $code = Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
            $artisanOutput .= "$ php artisan migrate --force\n".Illuminate\Support\Facades\Artisan::output();
            say($code === 0 ? 'OK' : 'FAIL', 'Database tables', $code === 0 ? 'created / up to date' : 'migrate failed, see the output below');
        }

        if ($dbOk) {
            $schema = Illuminate\Support\Facades\Schema::getFacadeRoot();
            $tablesOk = $schema->hasTable('users') && $schema->hasTable('migrations');
            if ($tablesOk) {
                $pending = array_diff(
                    array_map(fn ($f) => basename($f, '.php'), glob($backend.'/database/migrations/*.php') ?: []),
                    Illuminate\Support\Facades\DB::table('migrations')->pluck('migration')->all(),
                );
                if ($pending) {
                    $tablesOk = false;
                    say('WARN', 'Database tables', count($pending).' update(s) not applied yet: run step 2.');
                }
                $hasAdmin = App\Models\User::where('is_super_admin', true)->exists();
            }
        }

        if ($tablesOk && ! $hasAdmin && $action === 'admin') {
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $name = trim((string) ($_POST['name'] ?? '')) ?: 'Administrator';
            $password = (string) ($_POST['password'] ?? '');
            if (Illuminate\Support\Facades\Validator::make(['email' => $email], ['email' => 'required|email:rfc|max:191'])->fails()) {
                say('FAIL', 'Super admin', 'Enter a valid email address.');
            } elseif (mb_strlen($password) < 12 || $password !== (string) ($_POST['password2'] ?? '')) {
                say('FAIL', 'Super admin', 'Passwords must match and be at least 12 characters.');
            } elseif (App\Models\User::where('email', $email)->exists()) {
                say('FAIL', 'Super admin', 'A user with this email already exists.');
            } else {
                // Same as `php artisan ehm:create-admin` (routes/console.php).
                App\Models\User::create([
                    'full_name' => mb_substr($name, 0, 191),
                    'email' => $email,
                    'password' => Illuminate\Support\Facades\Hash::make($password),
                    'is_super_admin' => true,
                    'status' => 'active',
                ]);
                $hasAdmin = true;
                say('OK', 'Super admin', "{$email} created. Sign in with it on the dashboard.");
            }
        }

        if ($action === 'finish') {
            Illuminate\Support\Facades\Artisan::call('config:cache');
            $artisanOutput .= "$ php artisan config:cache\n".Illuminate\Support\Facades\Artisan::output();
            Illuminate\Support\Facades\Artisan::call('ehm:doctor');
            $artisanOutput .= "\n$ php artisan ehm:doctor\n".Illuminate\Support\Facades\Artisan::output();
        }
    } catch (Throwable $e) {
        say('FAIL', 'Laravel', get_class($e).': '.$e->getMessage());
    }
}

if ($action === 'delete') {
    if (@unlink(__FILE__)) {
        exit('<!doctype html><meta charset="utf-8"><title>Installer removed</title><p style="font-family:sans-serif">The installer has been deleted. <a href="/">Open the dashboard</a>.</p>');
    }
    say('FAIL', 'Delete installer', 'Could not delete ehm-install.php: delete it in cPanel File Manager.');
}

// Cron command for cPanel > Cron Jobs (the web PHP binary is not the command-line one).
$cliPhp = '/usr/local/bin/php';
$cpanelPhp = '/opt/cpanel/ea-php'.PHP_MAJOR_VERSION.PHP_MINOR_VERSION.'/root/usr/bin/php';
if (@is_file($cpanelPhp)) {
    $cliPhp = $cpanelPhp;
}
$cron = $backend !== null ? "{$cliPhp} {$backend}/artisan ehm:tick >> {$backend}/storage/logs/cron.log 2>&1" : '';

// ---------------------------------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------------------------------
$colors = ['OK' => '#15803d', 'WARN' => '#b45309', 'FAIL' => '#b91c1c'];
$button = function (string $action, string $label, bool $enabled = true) use ($token): string {
    return '<form method="post"><input type="hidden" name="token" value="'.h($token).'"><input type="hidden" name="action" value="'.h($action).'">'
        .'<button'.($enabled ? '' : ' disabled').'>'.h($label).'</button></form>';
};
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Email Health Monitor: installer</title>
<style>
  body { font-family: system-ui, sans-serif; max-width: 880px; margin: 2rem auto; padding: 0 1rem; color: #111; line-height: 1.5; }
  h1 { font-size: 1.4rem; } h2 { font-size: 1.1rem; margin-top: 2rem; border-top: 1px solid #ddd; padding-top: 1rem; }
  table { border-collapse: collapse; width: 100%; font-size: .9rem; } td { border-bottom: 1px solid #eee; padding: .35rem .5rem; vertical-align: top; }
  pre, code { background: #f4f4f5; border-radius: 4px; } pre { padding: .75rem; overflow-x: auto; font-size: .85rem; white-space: pre-wrap; } code { padding: 0 .25rem; }
  button { padding: .45rem 1rem; font-size: .95rem; cursor: pointer; } button[disabled] { cursor: not-allowed; opacity: .5; }
  form { margin: .5rem 0; } label { display: block; margin: .4rem 0 .1rem; font-size: .9rem; } input[type=text], input[type=email], input[type=password] { width: 100%; max-width: 360px; padding: .35rem; }
  .key { border: 2px solid #b91c1c; padding: 1rem; background: #fef2f2; } .muted { color: #555; font-size: .9rem; }
</style>
</head>
<body>
<h1>Email Health Monitor: installer</h1>
<p class="muted">Delete this file when you are done (button at the bottom). Run it again after each update for step 2 and step 4.</p>

<table>
<?php foreach ($out as [$s, $t, $d]) { ?>
  <tr><td style="color:<?= $colors[$s] ?? '#111' ?>;font-weight:600;width:4rem"><?= h($s) ?></td><td style="width:12rem"><?= h($t) ?></td><td><?= h($d) ?></td></tr>
<?php } ?>
</table>

<?php if ($shownKey !== null) { ?>
<div class="key">
  <strong>Back up this key now</strong> in a password manager, not on the server. It encrypts every saved
  mailbox password. It will not be shown again (it is in <code>ehm/backend/.env</code> as <code>EHM_CREDENTIAL_KEY</code>).
  <pre><?= h($shownKey) ?></pre>
</div>
<?php } ?>

<h2>Step 1: settings file and keys</h2>
<?php if ($envReady) { ?>
  <p>Done: <code>ehm/backend/.env</code> exists and has both keys.</p>
<?php } else { ?>
  <p>Creates <code>ehm/backend/.env</code> from the template and generates <code>APP_KEY</code> and <code>EHM_CREDENTIAL_KEY</code>.</p>
  <?= $button('env', 'Create .env and keys', $ready) ?>
<?php } ?>
<?php if ($envReady && $placeholders) { ?>
  <p style="color:#b91c1c">Still to fill in <code>ehm/backend/.env</code> (cPanel File Manager &gt; right-click &gt; Edit; turn on "Show hidden files"):
  <strong><?= h(implode(', ', $placeholders)) ?></strong>. Then reload this page.</p>
<?php } ?>

<h2>Step 2: database tables</h2>
<p>Creates the tables, or applies the updates of a new version. Safe to run again.</p>
<?= $button('migrate', 'Create / update tables', $dbOk) ?>
<?php if ($envReady && ! $dbOk) { ?><p class="muted">Needs a working database connection (step 1).</p><?php } ?>

<h2>Step 3: first super admin</h2>
<?php if ($hasAdmin) { ?>
  <p>Done: a super admin exists. Add other users from the dashboard (Users page).</p>
<?php } elseif (! $tablesOk) { ?>
  <p class="muted">Available after step 2.</p>
<?php } else { ?>
  <form method="post" autocomplete="off">
    <input type="hidden" name="token" value="<?= h($token) ?>"><input type="hidden" name="action" value="admin">
    <label>Email</label><input type="email" name="email" required>
    <label>Name</label><input type="text" name="name" value="Administrator">
    <label>Password (12+ characters)</label><input type="password" name="password" minlength="12" required>
    <label>Repeat password</label><input type="password" name="password2" minlength="12" required>
    <p><button>Create super admin</button></p>
  </form>
<?php } ?>

<h2>Step 4: finish and check</h2>
<p>Caches the configuration (needed after every <code>.env</code> change) and runs the server check <code>ehm:doctor</code>.
"Cron: never run" is expected until the cron job below has run once, and on this page "Config cache"
shows WARN even though the cache was just written (this page loaded the settings before caching them).</p>
<?= $button('finish', 'Cache configuration and check', $tablesOk) ?>
<?php if ($artisanOutput !== '') { ?><pre><?= h($artisanOutput) ?></pre><?php } ?>

<h2>Step 5: cron job</h2>
<p>cPanel &gt; <strong>Cron Jobs</strong> &gt; Common settings "Once Per Fifteen Minutes" (*/15 * * * *), command:</p>
<pre><?= h($cron) ?></pre>
<p class="muted">If cron.log says the PHP version is too old, ask your host for the PHP 8.3 command-line path and put it at the start.</p>

<h2>Done?</h2>
<p>Open <a href="/">the dashboard</a> and sign in. Then delete this installer:</p>
<?= $button('delete', 'Delete the installer') ?>
</body>
</html>

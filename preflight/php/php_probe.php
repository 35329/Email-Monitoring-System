<?php
/**
 * PHP capability probe for the Email Health Monitor (fallback backend if Python is not
 * usable on HostGator Baby). PHP 7.0+ syntax so it reports even on an old interpreter.
 *
 * CLI (SSH or cron):
 *   php php_probe.php --hostgator-mail-host=mail.yourdomain.com
 *   (optional database check: set PREFLIGHT_DB_* as in preflight.env, see the guide)
 *
 * Web (checks the PHP version the web server uses, which can differ from CLI):
 *   1. Set $PROBE_KEY below to a long random string.
 *   2. Upload to public_html/ehm-probe/php_probe.php
 *   3. Open https://yourdomain.com/ehm-probe/php_probe.php?key=THE_KEY&hg=mail.yourdomain.com
 *   Delete the file afterwards: it reports server details.
 *
 * No passwords are printed or written. TLS certificates are always verified.
 */

$PROBE_KEY = '';  // web mode only; empty = web mode disabled

$cli = (PHP_SAPI === 'cli');
if (!$cli) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    if ($PROBE_KEY === '' || !isset($_GET['key']) || !hash_equals($PROBE_KEY, (string)$_GET['key'])) {
        http_response_code(403);
        echo "Forbidden: set \$PROBE_KEY in the file and pass ?key=\n";
        exit;
    }
}

$results = [];
$fails = 0;

function rec($group, $name, $status, $detail = '')
{
    global $results, $fails;
    $results[] = ['group' => $group, 'check' => $name, 'status' => $status, 'detail' => $detail];
    if ($status === 'FAIL') {
        $fails++;
    }
    $marks = ['PASS' => '[ ok ]', 'FAIL' => '[FAIL]', 'WARN' => '[warn]', 'INFO' => '[info]', 'SKIP' => '[skip]'];
    echo sprintf("%s %-9s %s%s\n", $marks[$status], $group, $name, $detail !== '' ? ' - ' . $detail : '');
    flush();
}

function valid_host($h)
{
    return is_string($h) && strlen($h) <= 253
        && preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $h);
}

// ------------------------------------------------------------------ interpreter

$v = PHP_VERSION;
if (version_compare($v, '8.3.0', '>=')) {
    rec('php', 'version', 'PASS', "$v (the backend uses Laravel 13, which needs 8.3+)");
} elseif (version_compare($v, '8.2.0', '>=')) {
    rec('php', 'version', 'FAIL', "$v (Laravel 13 needs 8.3+: pick 8.3 or newer in cPanel > MultiPHP Manager)");
} else {
    rec('php', 'version', 'FAIL', "$v (too old; check MultiPHP Manager for a newer version)");
}
rec('php', 'SAPI', 'INFO', PHP_SAPI . ($cli ? '' : ' / ' . (isset($_SERVER['SERVER_SOFTWARE']) ? $_SERVER['SERVER_SOFTWARE'] : '')));
rec('php', 'php.ini', 'INFO', (string)php_ini_loaded_file());
rec('php', 'OS', 'INFO', php_uname('s') . ' ' . php_uname('r'));
rec('php', 'OpenSSL', defined('OPENSSL_VERSION_NUMBER') && OPENSSL_VERSION_NUMBER >= 0x10101000 ? 'PASS' : 'FAIL',
    defined('OPENSSL_VERSION_TEXT') ? OPENSSL_VERSION_TEXT : 'openssl extension missing');

if ($cli) {
    $found = [];
    foreach (array_merge(glob('/opt/cpanel/ea-php*/root/usr/bin/php') ?: [], glob('/usr/local/bin/ea-php*') ?: [],
                         glob('/opt/alt/php*/usr/bin/php') ?: []) as $exe) {
        if (is_executable($exe)) {
            $found[] = $exe;
        }
    }
    rec('php', 'other PHP versions', 'INFO', $found ? implode(', ', $found) : 'none visible');
}

// ------------------------------------------------------------------ extensions

$required = ['openssl', 'pdo_mysql', 'mbstring', 'sodium', 'json', 'ctype', 'fileinfo', 'tokenizer',
             'xml', 'dom', 'filter', 'session', 'bcmath'];
$optional = ['curl', 'intl', 'zip', 'imap', 'pcntl', 'iconv'];
$missing = [];
foreach ($required as $ext) {
    if (!extension_loaded($ext)) {
        $missing[] = $ext;
    }
}
rec('ext', 'required', $missing ? 'FAIL' : 'PASS', $missing ? 'missing: ' . implode(', ', $missing) : implode(', ', $required));
$opt = [];
foreach ($optional as $ext) {
    $opt[] = $ext . '=' . (extension_loaded($ext) ? 'yes' : 'no');
}
rec('ext', 'optional', 'INFO', implode(' ', $opt) . ' (imap not required: a pure-PHP IMAP client is used)');

// ------------------------------------------------------------------ restrictions

$disabled = array_filter(array_map('trim', explode(',', (string)ini_get('disable_functions'))));
$critical = array_intersect(['stream_socket_client', 'stream_socket_enable_crypto', 'fsockopen',
                             'stream_select', 'proc_open', 'set_time_limit', 'ignore_user_abort'], $disabled);
rec('limits', 'disable_functions', $critical ? 'FAIL' : 'PASS',
    $critical ? 'blocked: ' . implode(', ', $critical) : ($disabled ? count($disabled) . ' disabled, none critical' : 'none'));
foreach (['max_execution_time', 'memory_limit', 'default_socket_timeout', 'allow_url_fopen',
          'open_basedir', 'date.timezone', 'upload_max_filesize', 'post_max_size'] as $ini) {
    rec('limits', $ini, 'INFO', var_export(ini_get($ini), true));
}
rec('limits', 'default timezone', 'INFO', date_default_timezone_get() . ', UTC now ' . gmdate('Y-m-d H:i:s'));

// ------------------------------------------------------------------ crypto

if (defined('PASSWORD_ARGON2ID')) {
    $h = password_hash('probe', PASSWORD_ARGON2ID);
    rec('crypto', 'argon2id', $h && password_verify('probe', $h) ? 'PASS' : 'FAIL', 'password_hash ARGON2ID');
} else {
    $h = password_hash('probe', PASSWORD_BCRYPT);
    rec('crypto', 'argon2id', 'WARN', 'not compiled in; bcrypt ' . ($h && password_verify('probe', $h) ? 'works' : 'FAILS'));
}
if (function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')) {
    $key = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
    $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    $ct = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt('probe', 'ad', $nonce, $key);
    $pt = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ct, 'ad', $nonce, $key);
    rec('crypto', 'sodium AEAD', $pt === 'probe' ? 'PASS' : 'FAIL', 'XChaCha20-Poly1305 roundtrip');
} else {
    rec('crypto', 'sodium AEAD', 'FAIL', 'libsodium functions missing');
}

// ------------------------------------------------------------------ mail servers

function tls_context($host)
{
    return stream_context_create(['ssl' => [
        'verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false,
        'peer_name' => $host, 'SNI_enabled' => true, 'capture_peer_cert' => true,
        'crypto_method' => defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')
            ? STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0)
            : STREAM_CRYPTO_METHOD_TLS_CLIENT,
    ]]);
}

function read_reply($fp)
{
    $out = '';
    while (($line = fgets($fp, 1024)) !== false) {
        $out .= $line;
        if (strlen($line) < 4 || $line[3] === ' ') {  // last line of a multi-line SMTP reply
            break;
        }
    }
    return $out;
}

function cert_info($fp)
{
    $p = stream_context_get_params($fp);
    if (empty($p['options']['ssl']['peer_certificate'])) {
        return '';
    }
    $c = openssl_x509_parse($p['options']['ssl']['peer_certificate']);
    return ' cert CN=' . (isset($c['subject']['CN']) ? $c['subject']['CN'] : '?') . ' expires ' . gmdate('Y-m-d', $c['validTo_time_t']);
}

function check_smtp($host, $port, $mode)
{
    $name = "$host:$port $mode";
    $t = microtime(true);
    $err = 0;
    $errstr = '';
    $remote = ($mode === 'ssl' ? 'ssl://' : 'tcp://') . "$host:$port";
    $fp = @stream_socket_client($remote, $err, $errstr, 15, STREAM_CLIENT_CONNECT, tls_context($host));
    if (!$fp) {
        rec('smtp', $name, 'FAIL', "connect failed ($err) $errstr" . ($err === 110 || stripos($errstr, 'timed out') !== false ? ' (likely blocked port)' : ''));
        return;
    }
    stream_set_timeout($fp, 15);
    $banner = read_reply($fp);
    fwrite($fp, "EHLO probe.local\r\n");
    $ehlo = read_reply($fp);
    if ($mode === 'starttls') {
        if (stripos($ehlo, 'STARTTLS') === false) {
            rec('smtp', $name, 'FAIL', 'no STARTTLS offered; refusing plaintext');
            fclose($fp);
            return;
        }
        fwrite($fp, "STARTTLS\r\n");
        read_reply($fp);
        $ok = @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if (!$ok) {
            rec('smtp', $name, 'FAIL', 'STARTTLS handshake or certificate verification failed');
            fclose($fp);
            return;
        }
        fwrite($fp, "EHLO probe.local\r\n");
        $ehlo = read_reply($fp);
    }
    fwrite($fp, "QUIT\r\n");
    $auth = preg_match('/^250[ -]AUTH[ =](.*)$/mi', $ehlo, $m) ? trim($m[1]) : 'none';
    $dsn = preg_match('/^250[ -]DSN\b/mi', $ehlo) ? 'yes' : 'no';
    $ms = (int)((microtime(true) - $t) * 1000);
    rec('smtp', $name, substr($banner, 0, 3) === '220' ? 'PASS' : 'WARN',
        "TLS ok, AUTH=$auth DSN=$dsn {$ms}ms" . cert_info($fp));
    fclose($fp);
}

function check_imap($host, $port)
{
    $err = 0;
    $errstr = '';
    $fp = @stream_socket_client("ssl://$host:$port", $err, $errstr, 15, STREAM_CLIENT_CONNECT, tls_context($host));
    if (!$fp) {
        rec('imap', "$host:$port ssl", 'FAIL', "connect failed ($err) $errstr");
        return;
    }
    stream_set_timeout($fp, 15);
    $greeting = (string)fgets($fp, 2048);
    fwrite($fp, "a1 LOGOUT\r\n");
    rec('imap', "$host:$port ssl", strpos($greeting, '* OK') === 0 ? 'PASS' : 'WARN', 'TLS ok' . cert_info($fp));
    fclose($fp);
}

$hg = null;
if ($cli) {
    foreach ($argv as $a) {
        if (strpos($a, '--hostgator-mail-host=') === 0) {
            $hg = substr($a, strlen('--hostgator-mail-host='));
        }
    }
} elseif (isset($_GET['hg'])) {
    $hg = (string)$_GET['hg'];
}
$hosts = ['smtp.hostinger.com' => 'smtp', 'imap.hostinger.com' => 'imap'];
if ($hg !== null) {
    if (valid_host($hg)) {
        $hosts[$hg] = 'both';
    } else {
        rec('config', 'HostGator mail host', 'FAIL', 'not a valid hostname');
    }
} else {
    rec('config', 'HostGator mail host', 'SKIP', 'not given; take it from cPanel Connect Devices');
}
if (!array_intersect(['stream_socket_client'], $disabled)) {
    foreach ($hosts as $host => $kind) {
        if ($kind !== 'imap') {
            check_smtp($host, 465, 'ssl');
            check_smtp($host, 587, 'starttls');
        }
        if ($kind !== 'smtp') {
            check_imap($host, 993);
        }
    }
}

// ------------------------------------------------------------------ MySQL (CLI, optional)

$dbName = getenv('PREFLIGHT_DB_NAME');
if ($cli && $dbName && extension_loaded('pdo_mysql')) {
    try {
        $pdo = new PDO('mysql:host=' . (getenv('PREFLIGHT_DB_HOST') ?: 'localhost') . ';dbname=' . $dbName . ';charset=utf8mb4',
            getenv('PREFLIGHT_DB_USER'), (string)getenv('PREFLIGHT_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 15]);
        rec('mysql', 'PDO connect', 'PASS', (string)$pdo->query('SELECT VERSION()')->fetchColumn());
    } catch (Exception $e) {
        rec('mysql', 'PDO connect', 'FAIL', get_class($e) . ' ' . substr($e->getMessage(), 0, 200));
    }
} else {
    rec('mysql', 'PDO connect', 'SKIP', $cli ? 'PREFLIGHT_DB_* not set (check_mysql.py covers features)' : 'CLI only');
}

// ------------------------------------------------------------------ tooling (CLI)

if ($cli) {
    $composer = null;
    foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $dir) {
        foreach (['composer', 'composer.phar'] as $f) {
            if (is_file("$dir/$f")) {
                $composer = "$dir/$f";
                break 2;
            }
        }
    }
    rec('tooling', 'composer', $composer ? 'INFO' : 'WARN', $composer ?: 'not on PATH (vendor/ can be built locally and uploaded)');
}

$counts = array_count_values(array_column($results, 'status'));
ksort($counts);
$summary = [];
foreach ($counts as $k => $n) {
    $summary[] = "$k=$n";
}
echo "\nSummary: " . implode(', ', $summary) . "\n";
if ($cli) {
    $out = __DIR__ . '/php-report-' . gmdate('Ymd\THis\Z') . '.json';
    file_put_contents($out, json_encode(['php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'results' => $results], JSON_PRETTY_PRINT));
    echo "Report written to $out (no passwords in it)\n";
    exit($fails ? 1 : 0);
}

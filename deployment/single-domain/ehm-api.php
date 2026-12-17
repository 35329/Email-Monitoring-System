<?php

// Front controller for the Laravel API when the dashboard and the API share one domain.
// Same as backend/public/index.php, but the backend lives outside the web root, in ~/ehm/backend.
// The domain's folder can be ~/<domain>, ~/public_html/<domain> (cPanel) or
// ~/domains/<domain>/public_html/<sub> (Hostinger), so the backend is looked for in the parent folders.

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

$backend = null;
foreach ([dirname(__DIR__), dirname(__DIR__, 2), dirname(__DIR__, 3), dirname(__DIR__, 4), dirname(__DIR__, 5)] as $dir) {
    if (is_file($dir.'/ehm/backend/vendor/autoload.php')) {
        $backend = $dir.'/ehm/backend';
        break;
    }
}
if ($backend === null) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo '{"error":{"code":"server_error","message":"Backend not found: extract the backend zip into your home folder (it creates ehm/backend)."}}';
    exit;
}

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = $backend.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require $backend.'/vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once $backend.'/bootstrap/app.php';

$app->handleRequest(Request::capture());

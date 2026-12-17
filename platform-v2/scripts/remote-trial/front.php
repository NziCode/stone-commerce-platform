<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

ini_set('display_errors', '0');
$private = '/home/CPANEL_USER/pilot-next/trial-private';
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/');
if (! str_starts_with($path, '/trial/api/v1/')
    || preg_match('~(?:^|/)(?:home|admin)(?:/|$)~i', $path)
    || ($_SERVER['HTTPS'] ?? '') !== 'on') {
    http_response_code(404);
    exit;
}
header('Cache-Control: no-store, private');

try {
    if (! is_file($private.'/storage/app/b13-ready')) {
        throw new RuntimeException('Trial unavailable.');
    }
    $_ENV['APP_DEBUG'] = $_SERVER['APP_DEBUG'] = 'false';
    require $private.'/vendor/autoload.php';
    require $private.'/guard.php';
    $app = require $private.'/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    checkTrialConfig();
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/trial/index.php';
    $request = Request::capture();
    $app->handleRequest($request);
} catch (Throwable) {
    http_response_code(503);
    header('Content-Type: application/problem+json');
    echo '{"status":503,"title":"سرویس آزمایشی در دسترس نیست."}';
}

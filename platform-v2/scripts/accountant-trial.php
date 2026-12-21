<?php

declare(strict_types=1);

use App\Modules\Core\Domain\Role;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;

$root = dirname(__DIR__);
$presentation = getenv('ACCOUNTANT_TRIAL_PROFILE') === 'presentation';
$directory = $presentation ? 'accountant-presentation' : 'accountant-trial';
$state = $root.'/.tools/'.$directory;
$database = $state.'/trial.sqlite';
$keyFile = $state.'/app-key';
if (! is_dir($state) || is_link($state) || is_link($database) || is_link($keyFile)
    || file_exists($state.'/.disabled') || file_exists($state.'/.disabled.accountant-trial') || file_exists($state.'/cache-config.php')) {
    throw new RuntimeException('Run the trial PowerShell launcher from this checkout.');
}
if (! is_file($keyFile)) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(503);
        return;
    }
    file_put_contents($keyFile, 'base64:'.base64_encode(random_bytes(32)), LOCK_EX);
}
$key = trim(file_get_contents($keyFile));
$environment = [
    'APP_ENV' => 'accountant-trial', 'APP_DEBUG' => 'false', 'APP_KEY' => $key, 'APP_PREVIOUS_KEYS' => '',
    'APP_URL' => 'http://localhost:8765', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'DB_URL' => '',
    'DB_FOREIGN_KEYS' => 'true', 'SESSION_DRIVER' => 'file', 'SESSION_COOKIE' => $presentation ? 'stone_accountant_presentation' : 'stone_accountant_trial',
    'SESSION_DOMAIN' => 'null', 'SESSION_SECURE_COOKIE' => 'false', 'SESSION_SAME_SITE' => 'lax',
    'SANCTUM_STATEFUL_DOMAINS' => 'localhost:8765', 'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'sync',
    'VIEW_COMPILED_PATH' => $state.'/storage/framework/views', 'LOG_CHANNEL' => 'single',
    'WAYBILL_DRIVER_ADVANCE_ACCOUNT_ID' => '17', 'SALES_FX_BRIDGE_ACCOUNT_ID' => '14',
    'SALES_FX_GAIN_ACCOUNT_ID' => '15', 'SALES_FX_LOSS_ACCOUNT_ID' => '16',
    'SALES_GATEWAY_SETTLEMENT_ACCOUNT_ID' => '', 'SALES_CUSTOMER_ADVANCE_ACCOUNT_ID' => '',
];
foreach (['CONFIG', 'EVENTS', 'ROUTES', 'PACKAGES', 'SERVICES'] as $name) {
    $environment["APP_${name}_CACHE"] = '.tools/'.$directory.'/cache-'.strtolower($name).'.php';
}
foreach ($environment as $name => $value) {
    putenv("$name=$value");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

if (PHP_SAPI === 'cli-server') {
    if (($_SERVER['HTTP_HOST'] ?? '') !== 'localhost:8765') {
        http_response_code(403);
        return;
    }
    $path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
    if (! str_starts_with($path, '/api/v1/')) {
        $static = realpath($root.'/apps/accounting/.trial-out');
        $file = str_contains($path, "\0") ? false : realpath($static.$path);
        if ($file !== false && is_dir($file)) {
            $file = realpath($file.'/index.html');
        }
        if ($static === false || $file === false || ! str_starts_with($file, $static.DIRECTORY_SEPARATOR) || ! is_file($file)) {
            http_response_code(404);
            return;
        }
        $type = match (pathinfo($file, PATHINFO_EXTENSION)) {
            'html' => 'text/html; charset=utf-8', 'css' => 'text/css; charset=utf-8',
            'js' => 'text/javascript; charset=utf-8', 'woff2' => 'font/woff2', 'woff' => 'font/woff',
            'svg' => 'image/svg+xml', 'ico' => 'image/x-icon', 'png' => 'image/png', 'txt' => 'text/plain; charset=utf-8',
            default => 'application/octet-stream',
        };
        header('Content-Type: '.$type);
        header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; frame-ancestors 'none'");
        readfile($file);
        return;
    }
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->useEnvironmentPath($state)->loadEnvironmentFrom('.disabled');
$app->useStoragePath($state.'/storage');
if (PHP_SAPI === 'cli-server') {
    $app->handleRequest(Request::capture());
    return;
}

$action = $argv[1] ?? '';
if (! in_array($action, ['start', 'reset'], true)) {
    throw new RuntimeException('Unknown trial action.');
}
if (! file_exists($database)) {
    touch($database);
}
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== $database
    || config('database.connections.sqlite.url') || ! $app->environment('accountant-trial')) {
    throw new RuntimeException('Trial database isolation check failed.');
}
$command = $action === 'reset' ? 'migrate:fresh' : 'migrate';
if ($kernel->call($command, ['--database' => 'sqlite', '--force' => true]) !== 0) {
    throw new RuntimeException('Trial migration failed.');
}

require __DIR__.'/trial-fixture.php';
$passwords = seedAccountantTrial(Role::cases());
if (($argv[2] ?? '') === '--presentation') {
    require __DIR__.'/trial-presentation.php';
    try {
        seedTrialPresentation();
    } catch (Throwable $error) {
        report($error);
        fwrite(STDERR, "Could not seed the presentation database. See its local log.\n");
        exit(1);
    }
}
$loginFile = dirname(__DIR__).'/local-demo-login.txt';
$lines = [];
foreach ($passwords as $email => $password) {
    fwrite(STDOUT, "$email  $password\n");
    $lines[] = "$email  $password";
}
file_put_contents($loginFile, "Local demo login (changes on every launch)\n".implode("\n", $lines)."\n", LOCK_EX);


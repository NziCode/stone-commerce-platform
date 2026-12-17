<?php

declare(strict_types=1);

use App\Modules\Core\Domain\Role;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$options = array_slice($argv, 1);
if (array_diff($options, ['--reset', '--presentation']) || count($options) !== count(array_unique($options))) {
    fwrite(STDERR, "Usage: php setup.php [--reset] [--presentation]\n");
    exit(2);
}
$reset = in_array('--reset', $options, true);
$presentation = in_array('--presentation', $options, true);
umask(0077);
ini_set('display_errors', '0');
$stage = 'environment';
try {
    require __DIR__.'/vendor/autoload.php';
    require __DIR__.'/guard.php';
    require __DIR__.'/trial-fixture.php';
    $envFile = __DIR__.'/.env';
    if (! is_file($envFile) || is_link($envFile) || (PHP_OS_FAMILY !== 'Windows' && (fileperms($envFile) & 0777) !== 0600)) {
        throw new RuntimeException('Expected an ordinary mode-600 .env.');
    }
    $settings = Dotenv\Dotenv::parse(file_get_contents($envFile));
    if (! trialDatabaseName($settings['DB_DATABASE'] ?? null) || ($settings['DB_CONNECTION'] ?? null) !== 'mariadb'
        || ! empty($settings['DB_URL'])) {
        throw new RuntimeException('Only a dedicated MariaDB database ending in _trial is supported.');
    }
    $dir = __DIR__.'/storage/app';
    $lock = fopen($dir.'/b13-setup.lock', 'c');
    if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Trial setup is already running.');
    }
    $credentials = $dir.'/b13-credentials.txt';
    $ready = $dir.'/b13-ready';

    $app = require __DIR__.'/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    checkTrialConfig();
    if (config('database.connections.mariadb.database') !== $settings['DB_DATABASE']
        || config('database.connections.mariadb.username') !== ($settings['DB_USERNAME'] ?? null)) {
        throw new RuntimeException('Environment override changed the database target.');
    }
    $stage = 'database identity';
    if (DB::scalar('SELECT DATABASE()') !== $settings['DB_DATABASE']) {
        throw new RuntimeException('Connected database differs from the declared trial.');
    }
    if (! Schema::hasTable('b13_trial_marker')) {
        if (Schema::getTables() !== [] || file_exists($ready) || file_exists($credentials)) {
            throw new RuntimeException('Refusing to initialize a database containing existing tables.');
        }
        Schema::create('b13_trial_marker', function ($table): void {
            $table->engine = 'InnoDB';
            $table->string('purpose', 40)->primary();
        });
        DB::table('b13_trial_marker')->insert(['purpose' => 'stone-accountant-b13']);
    }
    if (DB::table('b13_trial_marker')->pluck('purpose')->all() !== ['stone-accountant-b13']) {
        throw new RuntimeException('Trial marker does not match.');
    }
    if (! $reset && is_file($ready)) {
        if (! is_file($credentials)) {
            throw new RuntimeException('Credentials are missing. An explicit reset is required.');
        }
        fwrite(STDOUT, "Trial already ready. Data and credentials were preserved.\n");
        exit(0);
    }
    $stage = 'disable trial during setup';
    if (is_file($ready) && ! unlink($ready)) {
        throw new RuntimeException('Could not suspend trial requests.');
    }
    $stage = 'app key';
    if ($reset || empty($settings['APP_KEY'])) {
        $contents = file_get_contents($envFile);
        $key = 'base64:'.base64_encode(random_bytes(32));
        $contents = preg_replace('/^APP_KEY=.*$/m', 'APP_KEY='.$key, $contents, -1, $count);
        if ($count !== 1 || file_put_contents($envFile, $contents, LOCK_EX) === false) {
            throw new RuntimeException('Could not install the application key.');
        }
        config(['app.key' => $key]);
    }
    $stage = 'migrations';
    if ($reset && Schema::hasTable('migrations')
        && $kernel->call('migrate:reset', ['--database' => 'mariadb', '--force' => true]) !== 0) {
        throw new RuntimeException('Migration reset failed.');
    }
    if ($kernel->call('migrate', ['--database' => 'mariadb', '--force' => true]) !== 0) {
        throw new RuntimeException('Migration failed.');
    }
    $stage = 'demo seed and credential file';
    if (DB::table('users')->where('role', Role::Admin->value)->exists()) {
        throw new RuntimeException('Administrators are outside the trial.');
    }
    $passwords = seedAccountantTrial([Role::Accountant, Role::Viewer]);
    if ($presentation) {
        require __DIR__.'/trial-presentation.php';
        seedTrialPresentation();
    }
    $temp = $dir.'/.b13-'.bin2hex(random_bytes(8));
    $handle = fopen($temp, 'xb');
    if (! $handle || ! chmod($temp, 0600)) {
        throw new RuntimeException('Could not protect the credential file.');
    }
    foreach ($passwords as $email => $password) {
        $line = "$email $password\n";
        if (fwrite($handle, $line) !== strlen($line)) {
            throw new RuntimeException('Could not write credentials.');
        }
    }
    fclose($handle);
    if (! rename($temp, $credentials) || file_put_contents($ready, "B13\n", LOCK_EX) === false) {
        throw new RuntimeException('Could not publish trial readiness.');
    }
    fwrite(STDOUT, "Trial ready. Credentials are in private storage/app/b13-credentials.txt.\n");
} catch (Throwable) {
    fwrite(STDERR, "B13 setup stopped at $stage. Check the private configuration and logs.\n");
    exit(1);
}

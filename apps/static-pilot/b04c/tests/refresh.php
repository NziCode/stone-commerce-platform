<?php
declare(strict_types=1);

require __DIR__ . '/../../../../vendor/autoload.php';
require __DIR__ . '/../RefreshPilot.php';
require __DIR__ . '/../database.php';

function check(bool $ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}

$work = $argv[1];
$template = realpath($argv[2]);
$web = $work . '/web';
$private = $work . '/private';
$base = $web . '/b04b-releases/b04c-000000';
mkdir($base, 0755, true);
mkdir($private);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($template, FilesystemIterator::SKIP_DOTS)) as $file) {
    $target = $base . '/' . substr($file->getPathname(), strlen($template) + 1);
    if (!is_dir(dirname($target))) mkdir(dirname($target), 0755, true);
    copy($file->getPathname(), $target);
}
$pointer = "# B04C ACTIVE b04c-000000\nRewriteRule ^ /b04b-releases/b04c-000000/fa/index.html [L]\n";
file_put_contents($web . '/.htaccess', $pointer);
touch($private . '/pilot.sqlite');
$db = pilotDatabase($private . '/pilot.sqlite');
installPilotSchema($db);
$pilot = new RefreshPilot($db, $private, $web);
check(RefreshPilot::renderFixture('B04C-000000', 0, 9) === 'B04C-000009', 'render unit');
check($pilot->save() === 1, 'save');
$lock = fopen($private . '/publish.lock', 'c');
flock($lock, LOCK_EX);
check($pilot->refresh() === null, 'contention must defer');
fclose($lock);
touch($private . '/fail-render');
try {
    $pilot->refresh();
    throw new LogicException('Expected injected failure');
} catch (RuntimeException $exception) {
    check($exception->getMessage() === 'Injected pilot failure', 'expected failure');
}
check(file_get_contents($web . '/.htaccess') === $pointer, 'failure preserves release');
check($db->table('pilot_refresh')->where('version', 1)->value('state') === 'failed', 'failure recorded');
unlink($private . '/fail-render');
check($pilot->refresh() === 1, 'retry');
check($pilot->save() === 2 && $pilot->save() === 3 && $pilot->refresh() === 3, 'latest job wins');
preg_match('/^# B04C ACTIVE (\S+)/', file_get_contents($web . '/.htaccess'), $match);
$release = $web . '/b04b-releases/' . $match[1];
foreach (['fa/stones','en/stones','fa/stones/sample','en/stones/sample'] as $route) {
    foreach (glob($base . '/' . $route . '/*') as $source) {
        if (!is_file($source)) continue;
        $actual = file_get_contents($release . '/' . $route . '/' . basename($source));
        $expected = RefreshPilot::renderFixture(file_get_contents($source), 0, 3);
        check($actual === $expected, 'HTML or RSC mismatch ' . $source);
    }
    $html = file_get_contents($release . '/' . $route . '/index.html');
    foreach (['<title>', 'canonical', 'hrefLang="fa"', 'hrefLang="en"', 'application/ld+json', 'B04C-000003'] as $token) {
        check(str_contains($html, $token), 'contract field ' . $token);
    }
}
file_put_contents($web . '/.rollback', $pointer);
check(rename($web . '/.rollback', $web . '/.htaccess'), 'rollback rename');
check(is_file($base . '/fa/stones/sample/index.html'), 'rollback target');
echo "PASS unit, transaction, contention, failure, retry, latest version, HTML/RSC contract and rollback\n";

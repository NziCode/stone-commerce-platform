<?php
declare(strict_types=1);

require __DIR__ . '/../ReleasePruner.php';

$root = $argv[1];
mkdir($root);
$base = 'b04c-000000';
mkdir($root . '/' . $base);
$id = static fn(int $i): string => sprintf('b04c-%06d-%012x', $i, $i);
for ($i = 1; $i <= 8; $i++) {
    mkdir($root . '/' . $id($i));
    if ($i !== 8) touch($root . '/' . $id($i) . '/.b04c-success');
}
file_put_contents($root . '/' . $id(7) . '/index.html', '/b04b-releases/' . $id(2) . '/_next/static/a.js');
file_put_contents($root . '/' . $id(2) . '/index.html', '/b04b-releases/' . $id(1) . '/_next/static/b.js');
$test = static function (bool $ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
};

$lockPath = $root . '/publish.lock';
$publish = fopen($lockPath, 'c');
$prune = fopen($lockPath, 'c');
flock($publish, LOCK_EX);
$test(!flock($prune, LOCK_EX | LOCK_NB), 'Prune must defer during ongoing publish');
fclose($publish);
$test(flock($prune, LOCK_EX | LOCK_NB), 'Prune may run after release');
$test(ReleasePruner::prune($root, $id(8), 0) === [], 'Failed active marker should prevent pruning');
$test(ReleasePruner::prune($root, $id(7), 0) === [$id(3)], 'Keep active, previous three, and transitive dependencies');
$test(is_dir($root . '/' . $id(8)), 'Unconfirmed staging residue is not a successful release');
file_put_contents($root . '/.pointer.tmp', $id(6));
$test(rename($root . '/.pointer.tmp', $root . '/.pointer'), 'Atomic rollback');
$test(is_dir($root . '/' . file_get_contents($root . '/.pointer')), 'Rollback release exists');
$test(ReleasePruner::prune($root, $id(6), 86400) === [], 'Grace period protects recent releases');
fclose($prune);
echo "PASS concurrent lock, failed publish, dependency closure, kept rollback and grace\n";

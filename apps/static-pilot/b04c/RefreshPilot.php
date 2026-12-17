<?php
declare(strict_types=1);

use Illuminate\Database\Connection;
require_once __DIR__ . '/ReleasePruner.php';

final class RefreshPilot
{
    private const ROUTES = ['fa/stones', 'en/stones', 'fa/stones/sample', 'en/stones/sample'];

    public function __construct(
        private Connection $db,
        private string $private,
        private string $web
    ) {}

    public function save(): int
    {
        return $this->db->transaction(function (): int {
            $this->db->table('pilot_product')->where('id', 1)->increment('revision');
            $version = (int) $this->db->table('pilot_product')->where('id', 1)->value('revision');
            if ($version > 999999) {
                throw new RuntimeException('Fixture revision exhausted');
            }
            $this->db->table('pilot_refresh')->insert(['version' => $version, 'state' => 'pending']);
            return $version;
        });
    }

    public function refresh(): ?int
    {
        $lock = fopen($this->private . '/publish.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            if ($lock) fclose($lock);
            return null;
        }
        try {
            $version = $this->db->table('pilot_refresh')->whereIn('state', ['pending', 'failed'])->max('version');
            if ($version === null) return null;
            $version = (int) $version;
            try {
                $this->publish($version);
                $this->db->table('pilot_refresh')->where('version', '<=', $version)
                    ->whereIn('state', ['pending', 'failed'])->update(['state' => 'published']);
                try {
                    $config = $this->read($this->web . '/.htaccess');
                    if (preg_match('/^# B04C ACTIVE (\S+)$/m', $config, $active)) {
                        $root = $this->web . '/b04b-releases';
                        $marker = $root . '/' . $active[1] . '/.b04c-success';
                        if (!is_file($marker)) $this->write($marker, '');
                        ReleasePruner::prune($root, $active[1]);
                    }
                } catch (Throwable) {
                    error_log('B04d release pruning deferred');
                }
                return $version;
            } catch (Throwable $failure) {
                $this->db->table('pilot_refresh')->where('version', $version)->update(['state' => 'failed']);
                error_log('B04c refresh failed for version ' . $version);
                throw $failure;
            }
        } finally {
            fclose($lock);
        }
    }

    private function publish(int $version): void
    {
        $configPath = $this->web . '/.htaccess';
        $config = file_get_contents($configPath);
        if (!is_string($config) || !preg_match('/^# B04C ACTIVE (b04c-[0-9]{6}(?:-[a-f0-9]{12})?)$/m', $config, $match)) {
            throw new RuntimeException('Missing B04c publication marker');
        }
        $old = $match[1];
        $oldVersion = (int) substr($old, 5, 6);
        if ($oldVersion >= $version) return;
        $new = sprintf('b04c-%06d-%s', $version, bin2hex(random_bytes(6)));
        $from = $this->web . '/b04b-releases/' . $old;
        $to = $this->private . '/' . $new;
        $destination = $this->web . '/b04b-releases/' . $new;
        if (!mkdir($to, 0755)) throw new RuntimeException('Cannot stage release');
        try {
            $this->copyTree($from, $to);
            foreach (self::ROUTES as $route) {
                $clock = hrtime(true);
                $changes = 0;
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
                    $to . '/' . $route, FilesystemIterator::SKIP_DOTS
                )) as $file) {
                    if ($route === 'fa/stones' || $route === 'en/stones') {
                        if (str_starts_with(str_replace(chr(92), '/', $file->getPathname()), str_replace(chr(92), '/', $to) . '/' . $route . '/sample/')) continue;
                    }
                    if (!in_array($file->getExtension(), ['html', 'txt'], true)) continue;
                    $body = $this->read($file->getPathname());
                    $rendered = self::renderFixture($body, $oldVersion, $version);
                    if ($rendered === $body) continue;
                    $this->write($file->getPathname(), $rendered);
                    $changes++;
                }
                if ($changes < 2) throw new RuntimeException('Incomplete HTML/RSC fixture');
                error_log(sprintf('B04c render %s %.3f ms', $route, (hrtime(true) - $clock) / 1e6));
            }
            if (is_file($this->private . '/fail-render')) throw new RuntimeException('Injected pilot failure');
            // Keep the baseline and prior releases available for rollback and cached assets.
            if (!rename($to, $destination)) throw new RuntimeException('Release move failed');
            $temporary = $this->web . '/.b04c-' . bin2hex(random_bytes(8));
            $nextConfig = str_replace(
                ['# B04C ACTIVE ' . $old, '/b04b-releases/' . $old . '/'],
                ['# B04C ACTIVE ' . $new, '/b04b-releases/' . $new . '/'],
                $config
            );
            try {
                $this->write($temporary, $nextConfig);
                if (!rename($temporary, $configPath)) throw new RuntimeException('Switch failed');
            } finally {
                if (is_file($temporary)) unlink($temporary);
            }
        } finally {
            if (is_dir($to)) {
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($to, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                    $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
                }
                rmdir($to);
            }
        }
    }

    public static function renderFixture(string $body, int $from, int $to): string
    {
        if (min($from, $to) < 0 || max($from, $to) > 999999) {
            throw new InvalidArgumentException('Out-of-range revision');
        }
        // Fixed-width safe ASCII keeps Next Flight payload lengths and escaping invariant.
        return str_replace(sprintf('B04C-%06d', $from), sprintf('B04C-%06d', $to), $body);
    }

    private function copyTree(string $from, string $to): void
    {
        foreach (new FilesystemIterator($from) as $entry) {
            $target = $to . '/' . $entry->getFilename();
            if ($entry->getFilename() === '.b04c-success') continue;
            if ($entry->isLink()) throw new RuntimeException('Symlink in release');
            if ($entry->isDir()) {
                if (!mkdir($target, 0755)) throw new RuntimeException('Cannot stage directory');
                $this->copyTree($entry->getPathname(), $target);
            } elseif (!copy($entry->getPathname(), $target)) {
                throw new RuntimeException('Cannot stage file');
            }
        }
    }

    private function read(string $path): string
    {
        $body = file_get_contents($path);
        if ($body === false) throw new RuntimeException('Read failed');
        return $body;
    }

    private function write(string $path, string $body): void
    {
        if (file_put_contents($path, $body) !== strlen($body)) throw new RuntimeException('Write failed');
    }
}

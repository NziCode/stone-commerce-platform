<?php
declare(strict_types=1);

final class ReleasePruner
{
    /** Caller holds the publication/rollback lock. */
    public static function prune(string $root, string $active, int $graceSeconds = 86400): array
    {
        $root = realpath($root);
        if ($root === false) throw new RuntimeException('Invalid release root');
        $pattern = '/^b04c-[0-9]{6}-[a-f0-9]{12}$/D';
        $base = 'b04c-000000';
        $successful = [];
        foreach (new FilesystemIterator($root) as $entry) {
            if (!$entry->isLink() && $entry->isDir() && preg_match($pattern, $entry->getFilename())
                && is_file($entry->getPathname() . '/.b04c-success')) {
                $successful[] = $entry->getFilename();
            }
        }
        if ($active !== $base && !in_array($active, $successful, true)) return [];
        rsort($successful, SORT_STRING);
        $previous = array_values(array_diff($successful, [$active]));
        $keep = array_fill_keys([$base, $active, ...array_slice($previous, 0, 3)], true);
        $now = time();
        foreach ($successful as $id) {
            if ($now - filemtime($root . '/' . $id . '/.b04c-success') < $graceSeconds) $keep[$id] = true;
        }

        if (!array_diff($successful, array_keys($keep))) return [];
        $scan = array_keys($keep);
        for ($i = 0; $i < count($scan); $i++) {
            $directory = $root . '/' . $scan[$i];
            if (!is_dir($directory) || is_link($directory)) return [];
            foreach (self::tree($directory) as $entry) {
                if ($entry->isLink()) return [];
                if (!$entry->isFile() || !in_array($entry->getExtension(), ['html', 'txt', 'js', 'css', 'json'], true)) continue;
                $body = file_get_contents($entry->getPathname());
                if ($body === false) return [];
                // Next emits both ordinary and escaped path prefixes.
                preg_match_all('~b04b-releases/(b04c-[0-9]{6}(?:-[a-f0-9]{12})?)/~', str_replace(chr(92) . '/', '/', $body), $references);
                foreach ($references[1] as $dependency) {
                    if (isset($keep[$dependency])) continue;
                    $keep[$dependency] = true;
                    $scan[] = $dependency;
                }
            }
        }
        $removed = [];
        foreach (array_diff($successful, array_keys($keep)) as $id) {
            $directory = $root . DIRECTORY_SEPARATOR . $id;
            if (is_link($directory) || realpath($directory) !== $directory) continue;
            $entries = iterator_to_array(self::tree($directory), false);
            foreach ($entries as $entry) {
                if ($entry->isLink()) continue 2;
            }
            foreach ($entries as $entry) {
                $ok = $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
                if (!$ok) throw new RuntimeException('Could not prune release');
            }
            if (!rmdir($directory)) throw new RuntimeException('Could not prune release directory');
            $removed[] = $id;
        }
        return $removed;
    }

    private static function tree(string $directory): RecursiveIteratorIterator
    {
        return new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
    }
}

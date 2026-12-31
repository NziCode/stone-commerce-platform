<?php

declare(strict_types=1);

function trialDatabaseName(mixed $name): bool
{
    return is_string($name) && preg_match('/\A[A-Za-z0-9_]+_trial\z/', $name) === 1;
}

function checkTrialConfig(string $base = '/trial'): void
{
    $url = parse_url((string) config('app.url'));
    $host = ($url['host'] ?? '').(isset($url['port']) ? ':'.$url['port'] : '');
    if (config('app.env') !== 'production' || config('app.debug')
        || ($url['scheme'] ?? null) !== 'https' || ($url['path'] ?? '') !== $base
        || config('database.default') !== 'mariadb' || ! trialDatabaseName(config('database.connections.mariadb.database'))
        || config('database.connections.mariadb.url') || ! in_array(config('database.connections.mariadb.host'), ['localhost', '127.0.0.1'], true)
        || config('session.driver') !== 'file' || ! config('session.encrypt') || ! config('session.secure') || ! config('session.http_only')
        || config('session.domain') !== null || config('session.path') !== $base.'/' || config('session.same_site') !== 'lax'
        || config('session.cookie') !== 'stone_pilot_trial_session' || ! in_array($host, config('sanctum.stateful', []), true)
        || config('cache.default') !== 'file' || config('queue.default') !== 'sync') {
        throw new RuntimeException('Unsafe trial configuration.');
    }
}

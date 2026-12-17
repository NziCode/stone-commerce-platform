<?php

declare(strict_types=1);

return [
    'paths' => ['api/v1/*'],
    'allowed_methods' => ['GET', 'POST', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => explode(',', (string) env('SPA_ORIGINS', 'http://localhost:3000')),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Accept', 'Content-Type', 'X-XSRF-TOKEN', 'If-Match', 'Idempotency-Key'],
    'exposed_headers' => ['ETag', 'Location', 'Retry-After', 'Content-Disposition'],
    'max_age' => 600,
    'supports_credentials' => true,
];

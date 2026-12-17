<?php
declare(strict_types=1);

$home = dirname(__DIR__, 2);
$private = $home . '/pilot-next/b04c-private';
header('Cache-Control: no-store');
header('Content-Type: application/json');
$token = is_readable($private . '/admin-token') ? trim((string) file_get_contents($private . '/admin-token')) : '';
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || strlen($token) < 64 ||
    !hash_equals('Bearer ' . $token, $_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
    http_response_code(403);
    echo '{}';
    exit;
}
try {
    require $home . '/pilot-next/b04-api-private/vendor/autoload.php';
    require $private . '/RefreshPilot.php';
    require $private . '/database.php';
    $pilot = new RefreshPilot(pilotDatabase($private . '/pilot.sqlite'), $private, $home . '/public_html/pilot-p00');
    $action = $_GET['action'] ?? '';
    if (!in_array($action, ['save', 'retry'], true)) {
        http_response_code(400);
        echo '{}';
        exit;
    }
    $saved = $action === 'save' ? $pilot->save() : null;
    try {
        echo json_encode(['saved' => $saved, 'published' => $pilot->refresh()], JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        http_response_code(503);
        echo json_encode(['saved' => $saved, 'refresh' => 'failed']);
    }
} catch (Throwable) {
    http_response_code(500);
    echo '{}';
}

<?php
declare(strict_types=1);

header('Access-Control-Allow-Origin: https://pilot.en-tradinggroup.com');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    exit;
}
$path = dirname(__DIR__, 2) . '/pilot-next/b04b-private/offer.json';
$body = is_readable($path) ? file_get_contents($path) : false;
$offer = $body === false ? null : json_decode($body, true);
if (!is_array($offer) || !is_string($offer['amount'] ?? null)
    || !preg_match('/^[0-9]+\.[0-9]{2}$/D', $offer['amount'])
    || !is_bool($offer['available'] ?? null)) {
    http_response_code(503);
    echo '{}';
    exit;
}
echo json_encode(['amount' => $offer['amount'], 'available' => $offer['available']]);

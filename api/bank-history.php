<?php
/**
 * GET /api/bank-history.php?ccy=USD
 * Rate changes of every bank for one currency over the last week:
 * {"now": unixTime, "banks": {"slug": [[unixTime, buy, sell], ...]}}
 */
declare(strict_types=1);

require __DIR__ . '/../app/Store.php';
$config = require __DIR__ . '/../app/config.php';

$ccy = strtoupper((string) ($_GET['ccy'] ?? ''));
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
if (!in_array($ccy, $config['currencies'], true)) {
    http_response_code(400);
    echo '{"error":"unknown currency"}';
    exit;
}
$hist = (new Store($config['storage']))->load('bank_history') ?? [];
header('Cache-Control: public, max-age=300');
echo json_encode(['now' => time(), 'banks' => (object) ($hist[$ccy] ?? [])], JSON_UNESCAPED_UNICODE);

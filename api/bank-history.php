<?php
/**
 * GET /api/bank-history.php?ccy=USD&bank=apexbank
 * Rate changes of one bank (up to a year): {"now": unixTime, "rows": [[unixTime, buy, sell], ...]}
 * Without bank: every bank, last ?days=7|14|30 (default 7): {"now": …, "banks": {"slug": [...]}}
 */
declare(strict_types=1);

require __DIR__ . '/../app/Store.php';
$config = require __DIR__ . '/../app/config.php';

$ccy = strtoupper((string) ($_GET['ccy'] ?? ''));
$bank = (string) ($_GET['bank'] ?? '');
if (!ini_get('zlib.output_compression')) {
    ob_start('ob_gzhandler'); // nginx does not gzip PHP JSON here: branches shrink ~170 KB -> ~30 KB
}
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
if (!in_array($ccy, $config['currencies'], true) || ($bank !== '' && !preg_match('/^[a-z0-9\-]{1,64}$/', $bank))) {
    http_response_code(400);
    echo '{"error":"bad request"}';
    exit;
}
$hist = (new Store($config['storage']))->load('bank_history') ?? [];
header('Cache-Control: public, max-age=300');
$now = time();
if ($bank !== '') {
    echo json_encode(['now' => $now, 'rows' => $hist[$ccy][$bank] ?? []]);
    exit;
}
$days = in_array((int) ($_GET['days'] ?? 7), [7, 14, 30], true) ? (int) $_GET['days'] : 7;
$from = $now - $days * 86400;
$out = [];
foreach ($hist[$ccy] ?? [] as $slug => $rows) {
    $old = array_values(array_filter($rows, fn($r) => $r[0] < $from));
    $new = array_values(array_filter($rows, fn($r) => $r[0] >= $from));
    if ($old) {
        array_unshift($new, $old[count($old) - 1]);
    }
    $out[$slug] = $new;
}
echo json_encode(['now' => $now, 'banks' => (object) $out]);

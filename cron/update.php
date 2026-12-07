<?php
/**
 * Fetches fresh rates and writes storage/rates.json.
 * Run from cron, e.g. every 30 minutes:
 *   php /var/www/<user>/data/www/kurstoday.uz/cron/update.php
 * If one source fails, the previous data of that source is kept.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../app/Http.php';
require __DIR__ . '/../app/Sources.php';
require __DIR__ . '/../app/Store.php';
$config = require __DIR__ . '/../app/config.php';

$store = new Store($config['storage']);
$prev  = $store->load() ?? [];
$now   = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tashkent')))->format(DATE_ATOM);

$data = [
    'cbu'            => $prev['cbu'] ?? null,
    'cbu_updated'    => $prev['cbu_updated'] ?? null,
    'banks'          => $prev['banks'] ?? null,
    'banks_updated'  => $prev['banks_updated'] ?? null,
    'errors'         => [],
];

try {
    $data['cbu'] = Sources::parseCbu(Http::get($config['sources']['cbu'], $config));
    $data['cbu_updated'] = $now;
} catch (Throwable $e) {
    $data['errors'][] = 'cbu: ' . $e->getMessage();
}

try {
    $data['banks'] = Sources::parseBankUz(Http::get($config['sources']['bank'], $config), $config['currencies']);
    $data['banks_updated'] = $now;
} catch (Throwable $e) {
    $data['errors'][] = 'banks: ' . $e->getMessage();
}

$data['checked'] = $now;
$store->save($data);

foreach ($data['errors'] as $err) {
    fwrite(STDERR, "[$now] $err\n");
}
$bankCount = isset($data['banks']['USD']) ? count($data['banks']['USD']) : 0;
echo "[$now] ok: cbu=" . (isset($data['cbu']) ? count($data['cbu']) : 0) . " currencies, banks(USD)=$bankCount\n";
exit($data['errors'] ? 1 : 0);

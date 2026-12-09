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
require __DIR__ . '/../app/Branches.php';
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
    // Per-bank history for the "how did this bank's rate move" charts.
    $bankHist = $store->load('bank_history') ?? [];
    $store->save(Sources::addBankSnapshot($bankHist, $data['banks'], time(), $config['bank_history_seconds']), 'bank_history');
} catch (Throwable $e) {
    $data['errors'][] = 'banks: ' . $e->getMessage();
}

// CBU history for the charts: add today's rates, then backfill a few missing days.
try {
    $history = $store->load('history') ?? [];
    $tracked = $config['cbu_cards'];
    if ($data['cbu']) {
        $history = Sources::addHistory($history, $data['cbu'], $tracked, $config['history_days']);
    }
    $tz = new DateTimeZone('Asia/Tashkent');
    $fetched = 0;
    for ($i = $config['history_days'] - 1; $i >= 1 && $fetched < $config['history_backfill']; $i--) {
        $day = (new DateTimeImmutable("-$i days", $tz))->format('Y-m-d');
        if (isset($history[$day]) || (new DateTimeImmutable($day, $tz))->format('N') >= 6) {
            continue; // have it, or weekend (CBU keeps Friday's rate)
        }
        $fetched++;
        $dayRates = Sources::parseCbu(Http::get(sprintf($config['sources']['cbu_by_date'], $day), $config));
        // CBU returns the rate in force on that day; key it by the requested day.
        foreach ($dayRates as &$r) { $r['date'] = $day; }
        unset($r);
        $history = Sources::addHistory($history, $dayRates, $tracked, $config['history_days']);
    }
    $store->save($history, 'history');
} catch (Throwable $e) {
    $data['errors'][] = 'history: ' . $e->getMessage();
}

// Bank branches from OpenStreetMap: refreshed once a week.
$branchFile = $config['storage'] . '/branches.json';
$forceBranches = in_array('--branches', $argv ?? [], true) && empty(($store->load('branches') ?? [])['items']); // deploy: retry while empty
if ($forceBranches || !is_file($branchFile) || filemtime($branchFile) < time() - $config['branches_max_age']) {
    try {
        $list = null;
        $fails = [];
        foreach ($config['sources']['overpass'] as $endpoint) {
            try {
                $list = Branches::parse(Http::post($endpoint, ['data' => Branches::QUERY], $config));
                break;
            } catch (Throwable $e) {
                $fails[] = parse_url($endpoint, PHP_URL_HOST) . ': ' . $e->getMessage();
            }
        }
        if ($list === null) {
            throw new RuntimeException(implode('; ', $fails));
        }
        $store->save(['updated' => $now, 'items' => $list], 'branches');
    } catch (Throwable $e) {
        $data['errors'][] = 'branches: ' . $e->getMessage();
        if (!is_file($branchFile)) {
            $store->save(['updated' => null, 'items' => []], 'branches');
        }
        // Retry later, not every run: in 1 hour while we have no branches at all, else in 6 hours.
        $empty = empty(($store->load('branches') ?? [])['items']);
        touch($branchFile, time() - $config['branches_max_age'] + ($empty ? 3600 : 6 * 3600));
    }
}

// Keep the latest error of each source with its time, so a later clean run does not hide it.
$data['last_errors'] = $prev['last_errors'] ?? [];
foreach ($data['errors'] as $err) {
    $data['last_errors'][strtok($err, ':')] = ['at' => $now, 'error' => mb_substr($err, 0, 500)];
}
$data['checked'] = $now;
$store->save($data);

foreach ($data['errors'] as $err) {
    fwrite(STDERR, "[$now] $err\n");
}
$bankCount = isset($data['banks']['USD']) ? count($data['banks']['USD']) : 0;
echo "[$now] ok: cbu=" . (isset($data['cbu']) ? count($data['cbu']) : 0) . " currencies, banks(USD)=$bankCount\n";
exit($data['errors'] ? 1 : 0);

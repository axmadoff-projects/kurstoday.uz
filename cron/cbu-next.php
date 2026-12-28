<?php
/**
 * Fast check for tomorrow's CBU rate, every 2 minutes in the daytime (cron line "# kurstoday-cbunext"):
 *   php /var/www/<user>/data/www/kurstoday.uz/cron/cbu-next.php
 * The full update runs only at :00/:30; this one asks cbu.uz for tomorrow's date and, as soon as the CBU
 * has published it, stores it as cbu_next in rates.json and posts it to the Telegram channels (once per date).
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

$tz = new DateTimeZone('Asia/Tashkent');
$local = new DateTimeImmutable('now', $tz);
$hour = (int) $local->format('G');
if ($hour < 9 || $hour >= 22) {
    exit;
}
$store = new Store($config['storage']);
$lockFh = fopen($config['storage'] . '/update.lock', 'c');
if (!$lockFh || !flock($lockFh, LOCK_EX | LOCK_NB)) {
    exit; // the full update is running; it checks tomorrow's rate itself
}

$data = $store->load() ?? [];
$today = $local->format('Y-m-d');
// Ask every time: before publication to catch the first rate, after it to catch a revision by the CBU.
require_once __DIR__ . '/../app/Channel.php';
try {
    $next = Sources::parseCbu(Http::get(sprintf($config['sources']['cbu_by_date'], $local->modify('+1 day')->format('Y-m-d')), $config));
} catch (Throwable $e) {
    echo date('c'), " cbu-next: ", $e->getMessage(), "\n";
    $next = null;
    $err = mb_substr($e->getMessage(), 0, 200);
}
$via = 'cbu.uz';
if ($next === null && !empty($data['cbu'])) {
    try {
        $next = Sources::parseCbuMirror(Http::get($config['sources']['cbu_mirror'], $config), $data['cbu']);
        $via = 'uzrates.uz';
    } catch (Throwable $e) {
        $err .= ' | ' . mb_substr($e->getMessage(), 0, 200);
    }
}
// shown in api/status.php: why tomorrow's rate is or isn't picked up
$store->save(['at' => $local->format(DATE_ATOM), 'got' => $next['USD']['date'] ?? null, 'usd' => $next['USD']['rate'] ?? null, 'via' => $via, 'error' => $err ?? ''], 'cbu_diag');
if ($next && ($next['USD']['date'] ?? '') > $today) {
    $had = $data['cbu_next'] ?? null;
    if (!$had || Channel::nextSig($had) !== Channel::nextSig($next)) {
        $data['cbu_next'] = $next;
        $data['cbu_next_found'] = $local->format(DATE_ATOM);
        $store->save($data);
        echo date('c'), " cbu-next: ", $had ? 'revised' : 'found', " rates for ", $next['USD']['date'], " from $via\n";
    }
}

// Own forecast from the currency exchange (morning opening auction, then the session's weighted average).
require_once __DIR__ . '/../app/Forecast.php';
try {
    $usd = $data['cbu']['USD'] ?? null;
    $hist = $store->load('history') ?? [];
    ksort($hist);
    $series = [];
    foreach ($hist as $d => $row) if ($d <= $today && isset($row['USD'])) $series[] = (float) $row['USD'];
    $usdRate = $usd ? $usd['rate'] / max(1, $usd['nominal'] ?? 1) : null;
    if ($usdRate && (!$series || abs(end($series) - $usdRate) > 0.001)) $series[] = $usdRate;
    $mids = [];
    foreach ($data['banks']['USD'] ?? [] as $b) if (!empty($b['buy']) && !empty($b['sell'])) $mids[] = ($b['buy'] + $b['sell']) / 2;
    sort($mids);
    $mid = $mids ? (count($mids) % 2 ? $mids[intdiv(count($mids), 2)] : ($mids[count($mids) / 2 - 1] + $mids[count($mids) / 2]) / 2) : null;
    $fc = Forecast::run($store, fn(string $u) => Http::get($u, $config), $usdRate, null, array_slice($series, -12), $mid);
    if (!empty($fc['pred'])) {
        echo date('c'), " forecast: ", $fc['pred'], " (", $fc['src'] ?? '', ")\n";
    }
} catch (Throwable $e) {
    echo date('c'), " forecast: ", $e->getMessage(), "\n";
}

// Post once per date (Channel keeps next_sent); still under the lock so the full update cannot post it too.
{
    try {
        if ($d = Channel::fromConfig($config)->runCbuNext()) {
            echo date('c'), " cbu-next: posted $d\n";
        }
        if ($p = Channel::fromConfig($config)->runForecast()) {
            echo date('c'), " forecast: posted $p\n";
        }
    } catch (Throwable $e) {
        echo date('c'), " cbu-next post: ", $e->getMessage(), "\n";
    }
}

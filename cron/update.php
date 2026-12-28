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
require __DIR__ . '/../app/BankSites.php';
require __DIR__ . '/../app/Geo.php';
require __DIR__ . '/../app/IndexNow.php';
$config = require __DIR__ . '/../app/config.php';

// Keep the cron log small: past 1 MB only its last 200 KB stay.
$cronLog = $config['storage'] . '/cron.log';
if (is_file($cronLog) && filesize($cronLog) > 1048576) {
    $tail = (string) file_get_contents($cronLog, false, null, filesize($cronLog) - 204800);
    @file_put_contents($cronLog, substr($tail, (int) strpos($tail, "\n") + 1), LOCK_EX);
}
$store = new Store($config['storage']);
// One writer of rates.json at a time: cron/cbu-next.php (every 5 min) skips its turn while this run holds the lock.
$lockFh = fopen($config['storage'] . '/update.lock', 'c');
if ($lockFh) flock($lockFh, LOCK_EX); // released when the script ends
$prev  = $store->load() ?? [];
$now   = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tashkent')))->format(DATE_ATOM);

$data = [
    'cbu'            => $prev['cbu'] ?? null,
    'cbu_updated'    => $prev['cbu_updated'] ?? null,
    'banks'          => $prev['banks'] ?? null,
    'banks_updated'  => $prev['banks_updated'] ?? null,
    'cbu_next'       => $prev['cbu_next'] ?? null,
    'cbu_next_found' => $prev['cbu_next_found'] ?? null,
    'errors'         => [],
];

try {
    $data['cbu'] = Sources::parseCbu(Http::get($config['sources']['cbu'], $config));
    $data['cbu_updated'] = $now;
} catch (Throwable $e) {
    $data['errors'][] = 'cbu: ' . $e->getMessage();
    // Backup sources: today's rate if ours is older, otherwise tomorrow's if one of them already has it.
    if (!empty($data['cbu'])) {
        $at = new DateTimeImmutable('now', new DateTimeZone('Asia/Tashkent'));
        [$found, $data['cbu_mirrors']] = Sources::cbuMirrors($config, $data['cbu'], $at);
        if ($found && $found['USD']['date'] <= $at->format('Y-m-d')) {
            $data['cbu'] = $found + $data['cbu'];
            $data['cbu_updated'] = $now;
        } elseif ($found) {
            $data['cbu_next'] = $found + ($data['cbu_next'] ?? []);
            $data['cbu_next_found'] ??= $now;
        }
    }
}

// The CBU sets tomorrow's rate during the afternoon. From 11:00 each run asks for tomorrow's date until the answer
// carries it (before publication cbu.uz answers with the current rates). Stored as cbu_next until the day comes.
$local = new DateTimeImmutable('now', new DateTimeZone('Asia/Tashkent'));
$tomorrow = $local->modify('+1 day')->format('Y-m-d');
if (($data['cbu_next']['USD']['date'] ?? '') <= $local->format('Y-m-d')) {
    // cbu.uz did not answer on the new day: the rate announced for it is now the current one.
    if (($data['cbu_next']['USD']['date'] ?? '') > ($data['cbu']['USD']['date'] ?? '')) $data['cbu'] = $data['cbu_next'] + $data['cbu'];
    $data['cbu_next'] = null;
}
if ($data['cbu_next'] === null && (int) $local->format('G') >= 11) {
    try {
        $next = Sources::parseCbu(Http::get(sprintf($config['sources']['cbu_by_date'], $tomorrow), $config));
        if (($next['USD']['date'] ?? '') > $local->format('Y-m-d')) { // tomorrow, or the next working day
            $data['cbu_next'] = $next;
            $data['cbu_next_found'] = $now;
        }
    } catch (Throwable $e) {
        $data['errors'][] = 'cbu_next: ' . $e->getMessage();
    }
}

try {
    $data['banks'] = Sources::parseBankUz(Http::get($config['sources']['bank'], $config), $config['currencies']);
} catch (Throwable $e) {
    $data['errors'][] = 'banks: ' . $e->getMessage();
    // bank.uz failed: keep its last quotes, but only those that did not come from the banks' sites.
    $data['banks'] = array_map(fn($l) => array_filter($l, fn($b) => ($b['src'] ?? '') !== 'site'), $prev['banks'] ?? []);
}

// Banks' own sites: their quotes replace bank.uz ones, which stay as the fallback.
$data['sites'] = $prev['sites'] ?? [];
try {
    $perUnit = [];
    foreach ($data['cbu'] ?? [] as $c) {
        $perUnit[$c['code']] = $c['rate'] / max(1, $c['nominal']);
    }
    $sites = BankSites::fetchAll($config, $perUnit);
    $data['banks'] = BankSites::merge($data['banks'] ?? [], $sites['quotes']);
    foreach ($sites['status'] as $slug => $st) {
        $data['sites'][$slug] = $st + ['at' => $now] + ($st['ok'] ? [] : ['last_ok' => $data['sites'][$slug]['last_ok'] ?? null]);
        if ($st['ok']) {
            $data['sites'][$slug]['last_ok'] = $now;
        }
    }
} catch (Throwable $e) {
    $data['errors'][] = 'sites: ' . $e->getMessage();
}

try {
    if (empty($data['banks']['USD'])) {
        throw new RuntimeException('no bank quotes from any source');
    }
    $data['banks_updated'] = $now;
    // Per-bank history for the "how did this bank's rate move" charts.
    $bankHist = $store->load('bank_history') ?? [];
    $bankHist = Sources::addBankSnapshot($bankHist, $data['banks'], time(), $config['bank_history_seconds']);
    $store->save($bankHist, 'bank_history');
    // Which banks changed their quotes since midnight (Tashkent), for the analytics block.
    $data['moves'] = Sources::dayMoves($bankHist, (new DateTimeImmutable('today', new DateTimeZone('Asia/Tashkent')))->getTimestamp());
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

// CBU archive for the /arxiv/ date pages: today's rates, then a few older days per run (all currencies).
try {
    $tz = new DateTimeZone('Asia/Tashkent');
    $today = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
    $arc = $store->load('cbu_archive') ?? [];
    if ($data['cbu']) {
        $arc = Sources::addArchive($arc, $data['cbu'], $config['archive_days'], $today);
    }
    $asked = 0;
    for ($i = 1; $i < $config['archive_days'] && $asked < $config['archive_backfill']; $i++) {
        $day = (new DateTimeImmutable("-$i days", $tz))->format('Y-m-d');
        if (isset($arc['days'][$day]) || isset($arc['asked'][$day])) {
            continue;
        }
        $asked++;
        // CBU answers with the rates in force that day; a weekend gives Friday's date, so remember we asked.
        $arc = Sources::addArchive($arc, Sources::parseCbu(Http::get(sprintf($config['sources']['cbu_by_date'], $day), $config)), $config['archive_days'], $today);
        $arc['asked'][$day] = 1;
    }
    $store->save($arc, 'cbu_archive');
} catch (Throwable $e) {
    $data['errors'][] = 'archive: ' . $e->getMessage();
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

// IP -> country database for the admin visitor log: refreshed monthly, a failed try is retried after 6 hours.
$geo = new Geo($config['storage'] . '/geo');
$geoTry = $config['storage'] . '/geo/.tried';
if ($geo->isStale() && (!is_file($geoTry) || time() - filemtime($geoTry) > 6 * 3600)) {
    @mkdir(dirname($geoTry), 0775, true);
    @touch($geoTry);
    try {
        echo "[$now] geo: " . $geo->update($config['user_agent']) . " ranges\n";
    } catch (Throwable $e) {
        $data['errors'][] = 'geo: ' . $e->getMessage();
    }
}

// Keep the latest error of each source with its time, so a later clean run does not hide it.
$data['last_errors'] = $prev['last_errors'] ?? [];
foreach ($data['errors'] as $err) {
    $data['last_errors'][strtok($err, ':')] = ['at' => $now, 'error' => mb_substr($err, 0, 500)];
}
$data['checked'] = $now;
// IndexNow (Bing, Yandex): once a day after 09:00 the pages that change daily, plus archive dates not sent yet.
try {
    $nowT = new DateTimeImmutable('now', new DateTimeZone('Asia/Tashkent'));
    $in = $store->load('indexnow') ?? ['day' => '', 'arc' => []];
    if ((int) $nowT->format('G') >= 9 && ($in['day'] ?? '') !== $nowT->format('Y-m-d') && !empty($data['banks'])) {
        $arcDays = array_keys(($store->load('cbu_archive') ?? [])['days'] ?? []);
        $slugs = [];
        foreach ($data['banks'] as $list) foreach ($list as $s => $_) $slugs[$s] = true;
        $site = rtrim($config['site_url'], '/');
        $urls = IndexNow::dailyUrls($site, $config['currencies'], array_keys($slugs), $arcDays ? max($arcDays) : null);
        foreach (array_diff($arcDays, $in['arc'] ?? []) as $d) {
            $urls[] = $site . '/arxiv/' . $d . '/';
            $urls[] = $site . '/ru/arxiv/' . $d . '/';
        }
        IndexNow::submit($site, array_values(array_unique($urls)), $config);
        $store->save(['day' => $nowT->format('Y-m-d'), 'arc' => $arcDays, 'sent' => count($urls)], 'indexnow');
    }
} catch (Throwable $e) {
    $data['errors'][] = 'indexnow: ' . $e->getMessage();
}

$store->save($data);

foreach ($data['errors'] as $err) {
    fwrite(STDERR, "[$now] $err\n");
}
$bankCount = isset($data['banks']['USD']) ? count($data['banks']['USD']) : 0;
$siteOk = count(array_filter($data['sites'], fn($s) => !empty($s['ok'])));
echo "[$now] ok: cbu=" . (isset($data['cbu']) ? count($data['cbu']) : 0) . " currencies, banks(USD)=$bankCount, bank sites ok=$siteOk/" . count(BankSites::SITES) . "\n";
// Scheduled posts to the Telegram channel, right after fresh rates are saved.
try {
    require_once __DIR__ . '/../app/Channel.php';
    foreach (Channel::fromConfig($config)->runSchedule() as $posted) {
        echo "[$now] channel: posted $posted\n";
    }
    if ($nd = Channel::fromConfig($config)->runCbuNext()) {
        echo "[$now] channel: posted CBU rate for $nd\n";
    }
    // the forecast goes first; rate-change alerts only after it (user's rule 12-14)
    if ($p = Channel::fromConfig($config)->runForecast()) {
        echo "[$now] channel: forecast posted ($p)\n";
    }
    $changed = Channel::fromConfig($config)->runAlerts();
    if ($changed) {
        echo "[$now] channel: USD changed in $changed banks, alert posted\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, "[$now] channel: " . $e->getMessage() . "\n");
}
exit($data['errors'] ? 1 : 0);

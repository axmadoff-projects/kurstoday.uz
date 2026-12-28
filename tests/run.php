<?php
// php tests/run.php — parser and page smoke tests, no network.
declare(strict_types=1);
require __DIR__ . '/../app/Sources.php';
require __DIR__ . '/../app/Store.php';
require __DIR__ . '/../app/View.php';
require __DIR__ . '/../app/Branches.php';
require __DIR__ . '/../app/BankSites.php';
require __DIR__ . '/../app/Site.php';
require __DIR__ . '/../app/Stats.php';
require __DIR__ . '/../app/Geo.php';
require __DIR__ . '/../app/IndexNow.php';

$fail = 0;
function check(bool $ok, string $msg): void { global $fail; echo ($ok ? "ok   " : "FAIL ") . $msg . "\n"; if (!$ok) $fail++; }

$cbu = Sources::parseCbu(file_get_contents(__DIR__ . '/fixtures/cbu.json'));
$mc = [];
foreach (['USD' => 12186.46, 'EUR' => 13038.29] as $c => $v) $mc[$c] = ['code' => $c, 'nominal' => 1, 'rate' => $v, 'diff' => 0.0, 'date' => '2026-12-28'];
$mirrors = [
    'uzrates.uz' => '<div class="cb-date">29-12-2026</div><table><tr><td class="x">USD</td><td>12253.71</td><td class="cb-diff">+67.25</td></tr><tr><td>EUR</td><td>13084.51</td><td>+1.00</td></tr></table>',
    'goldenpages.uz' => '<table><thead><tr><th><span>1 USD</span></th><th><span>1 EUR</span></th></tr></thead><tbody><tr class="current-rate"><td>52</td><td class="text-nowrap">29.12.2026 - 29.12.2026</td><td> <span class="text-nowrap">12 253.71</span> <span class="positive"> +67.25 </span> </td><td> <span class="text-nowrap">13 084.51</span> <span class="positive"> +1.00 </span> </td></tr></tbody></table>',
    'spot.uz' => '<time datetime="2026-12-28">x</time><table class="exchange-rates quick-rates"><thead><th>Сегодня, 28 декабря</th><th>Завтра, 29 декабря</th></thead><tbody><tr><td class="currency-name"><span itemprop="currency" >USD</span></td><td class="rate-value"><strong>12 186,46</strong></td><td class="rate-value-diff"><span>+80,23</span></td><td class="rate-value"><strong>12 253,71</strong></td><td class="rate-value-diff"><span>+67,25</span></td><td class="rate-chart"></td></tr></tbody></table>',
];
foreach ($mirrors as $name => $page) {
    $mm = Sources::parseCbuMirror($name, $page, $mc);
    check($mm['USD']['rate'] === 12253.71 && $mm['USD']['date'] === '2026-12-29' && !isset($mm['EUR']), "CBU backup $name: only rows that continue the known rate");
    try { Sources::parseCbuMirror($name, str_replace('67', '11', $page), $mc); check(false, $name); } catch (RuntimeException $e) { check(true, "CBU backup $name: inconsistent page rejected"); }
}
$mx = Sources::parseExchangeMirror(['2026-12-31' => 12253.71], $mc);
check($mx['USD']['date'] === '2027-01-01' && $mx['USD']['diff'] === 67.25, 'CBU backup exchange: next weekday, change from the known rate');
try { Sources::parseExchangeMirror(['2026-12-25' => 12186.46], $mc); check(false, 'old session'); } catch (RuntimeException $e) { check(true, 'CBU backup exchange: old session ignored'); }
check($cbu['USD']['rate'] === 12101.96, 'CBU USD rate');
check($cbu['USD']['date'] === '2026-12-07', 'CBU date parsed');
check($cbu['IRR']['nominal'] === 10, 'CBU nominal');

$banks = Sources::parseBankUz(file_get_contents(__DIR__ . '/fixtures/bankuz.html'), ['USD', 'EUR', 'RUB']);
check(count($banks['USD']) === 3, 'USD: 3 banks incl. hidden rows');
check($banks['USD']['kapitalbank'] === ['name' => 'Kapitalbank', 'buy' => 12070.0, 'sell' => 12160.0], 'USD: buy and sell merged per bank');
check($banks['USD']['nbu']['name'] === 'Национальный банк Узбекистана', 'UTF-8 bank names');
check(!isset($banks['EUR']), 'missing currency skipped');
check($banks['RUB']['asaka-bank']['buy'] === null, '0 сум treated as no quote');
check(Sources::parseNumber('152,50 сум') === 152.5, 'decimal comma');

try { Sources::parseBankUz('<html></html>', ['USD']); check(false, 'empty page throws'); }
catch (RuntimeException) { check(true, 'empty page throws'); }

$config = require __DIR__ . '/../app/config.php';
$data = json_decode(json_encode(['cbu' => $cbu, 'banks' => $banks, 'checked' => date(DATE_ATOM), 'cbu_updated' => date(DATE_ATOM), 'banks_updated' => date(DATE_ATOM)]), true); // same round trip as storage/rates.json
$view = new View('ru', (require __DIR__ . '/../app/i18n.php')['ru'], $config, $data);
$rows = $view->banksBySell('USD');
check($rows[0]['name'] === 'Infinbank' && $rows[0]['sell'] === 12110.0, 'default order: cheapest seller first (after JSON round trip)');
check($view->bankCount() === 5, 'bank count across currencies');
$js = json_decode($view->jsData(), true);
check(count($js['banks']['USD']) === 3 && $js['cbu']['IRR']['r'] === 0.288, 'script data: banks and per-unit CBU rate');
$h = Sources::addHistory([], $cbu, ['USD', 'EUR'], 30);
check($h === ['2026-12-07' => ['USD' => 12101.96, 'EUR' => 13050.1]], 'history keeps tracked currencies by date');
$bh = Sources::addBankSnapshot([], ['USD' => ['a' => ['buy' => 1.0, 'sell' => 2.0]]], 1000, 100);
$bh = json_decode(json_encode($bh), true); // same as reading storage
$bh = Sources::addBankSnapshot($bh, ['USD' => ['a' => ['buy' => 1.0, 'sell' => 2.0]]], 1050, 100);
check(count($bh['USD']['a']) === 1, 'bank history: unchanged quote is not stored twice');
$bh = Sources::addBankSnapshot($bh, ['USD' => ['a' => ['buy' => 1.5, 'sell' => 2.0]]], 1200, 100);
check($bh['USD']['a'] === [[1000, 1, 2], [1200, 1.5, 2.0]], 'bank history: change appended, old start kept as baseline');
$br = Branches::parse(file_get_contents(__DIR__ . '/fixtures/overpass.json'));
$slugs = array_count_values(array_column($br, 'slug'));
check(!isset($slugs['']) && count($br) > 40 && count($br) < 62, 'branches: shops dropped, banks kept');
check(Branches::matchSlug(['name' => 'Капиталбанк']) === 'kapitalbank' && Branches::matchSlug(['name' => 'НБУ']) === 'nbu'
    && Branches::matchSlug(['brand' => 'Asaka Bank']) === 'asaka-bank' && Branches::matchSlug(['name' => 'Some Shop']) === null, 'branches: name matching (Latin and Cyrillic)');
$way = array_values(array_filter($br, fn($b) => $b['name'] === 'Asakabank filiali'));
check($way && $way[0]['lat'] === 41.31, 'branches: ways use their centre');
ob_start(); require __DIR__ . '/../app/page.php'; $html = ob_get_clean();
check(str_contains($html, 'Банки по выгодности') && str_contains($html, 'id="finder"') && substr_count($html, 'class="row"') === 3, 'page renders finder and 3 USD rows');
$sm = $view->summary('USD');
check($sm['sbank'] === 'Infinbank' && $sm['sell'] === 12110.0, 'summary: best seller');
preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $ldm);
$ldj = json_decode($ldm[1] ?? '', true);
check(is_array($ldj) && in_array('FAQPage', array_column($ldj['@graph'], '@type'), true), 'JSON-LD parses and has FAQPage');
check(str_contains($html, 'class="answer') && str_contains($html, 'id="faq"') && str_contains($html, 'og:image'), 'answer, FAQ and og:image rendered');

// Banks' own sites: expected USD buy/sell per fixture (real responses of 2026-12-09, trimmed).
$siteCbu = ['USD' => 12101.96, 'EUR' => 13153.62, 'RUB' => 145.69, 'GBP' => 15732.55, 'KZT' => 26.33];
$expect = [
    'kapitalbank' => [12065, 12155], 'nbu' => [12090, 12170], 'xalq-bank' => [12045, 12140], 'asaka-bank' => [12070, 12130],
    'ipoteka-bank' => [12045, 12175], 'agrobank' => [12080, 12170], 'hamkorbank' => [12060, 12170], 'ipakyulibank' => [12065, 12160],
    'invest-finance-bank' => [12090, 12150], 'anor-bank' => [12090, 12150], 'apexbank' => [12050, 12140], 'hayot-bank' => [12080, 12170],
    'universalbank' => [12080, 12160], 'orient-finans-bank' => [12080, 12180], 'qishloq-qurilish-bank' => [12080, 12175],
    'turonbank' => [12070, 12180], 'ziraat-bank-uzbekistan' => [12050, 12160], 'aloqabank' => [12050, 12160],
    'sanoat-qurilish-bank' => [12050, 12170], 'savdogar-bank' => [12050, 12150], 'tenge-bank' => [12050, 12150],
    'uzkdb-bank' => [12045, 12175], 'asia-alliance-bank' => [12055, 12120], 'trastbank' => [12070, 12170], 'davr-bank' => [12070, 12180],
];
foreach ($expect as $slug => [$b, $s]) {
    $file = glob(__DIR__ . "/fixtures/sites/$slug.*")[0];
    $q = BankSites::parse($slug, file_get_contents($file), $siteCbu, array_keys($siteCbu), strtotime('2026-12-09 20:00'));
    check(($q['USD'] ?? null) == ['buy' => $b, 'sell' => $s], "site $slug: USD $b / $s");
}
$q = BankSites::parse('kapitalbank', file_get_contents(__DIR__ . '/fixtures/sites/kapitalbank.html'), $siteCbu, array_keys($siteCbu));
check($q['RUB'] == ['buy' => 118, 'sell' => 143] && $q['KZT'] == ['buy' => 24, 'sell' => 27], 'site text: "118 143" read as two numbers');
$q = BankSites::parse('savdogar-bank', file_get_contents(__DIR__ . '/fixtures/sites/savdogar-bank.html'), $siteCbu, array_keys($siteCbu));
check($q['RUB'] == ['buy' => 50, 'sell' => 180], 'site text: CBU column skipped');
$q = BankSites::parse('xalq-bank', file_get_contents(__DIR__ . '/fixtures/sites/xalq-bank.json'), $siteCbu, array_keys($siteCbu), strtotime('2026-12-09 20:00'));
check(!isset($q['KZT']), 'site json: quote older than a week ignored');
$q = BankSites::parse('sanoat-qurilish-bank', file_get_contents(__DIR__ . '/fixtures/sites/sanoat-qurilish-bank.json'), $siteCbu, array_keys($siteCbu));
check($q['RUB'] === ['buy' => null, 'sell' => 146.0], 'site json: tiyin converted, 0 = not buying');
check(BankSites::check(12200, 12100, 12101.96) === null && BankSites::check(1210, 1220, 12101.96) === null, 'site quote sanity: buy > sell or far off CBU dropped');
$m = BankSites::merge(['USD' => ['nbu' => ['name' => 'НБУ', 'buy' => 1.0, 'sell' => 2.0], 'x' => ['name' => 'X', 'buy' => 3.0, 'sell' => 4.0]]],
    ['nbu' => ['USD' => ['buy' => 12090.0, 'sell' => 12170.0]], 'trastbank' => ['USD' => ['buy' => 12070.0, 'sell' => 12170.0]]]);
check($m['USD']['nbu']['sell'] === 12170.0 && $m['USD']['nbu']['name'] === 'НБУ' && $m['USD']['x']['sell'] === 4.0 && $m['USD']['trastbank']['name'] === 'Trastbank', 'site merge: replaces, keeps others, adds missing banks');

// ---------- admin: overrides, blocks, stats ----------
$d = ['banks' => ['USD' => ['a' => ['name' => 'A', 'buy' => 100, 'sell' => 110], 'b' => ['name' => 'B', 'buy' => 101, 'sell' => 111]]]];
$o = Site::applyOverrides($d, ['rates' => ['USD' => ['a' => ['sell' => 105, 'until' => 0, 'at' => 1]]], 'hidden' => ['b']]);
check($o['banks']['USD']['a']['sell'] === 105.0 && $o['banks']['USD']['a']['buy'] === 100 && $o['banks']['USD']['a']['src'] === 'manual' && !isset($o['banks']['USD']['b']), 'override: manual sell kept buy, hidden bank removed');
$o = Site::applyOverrides($d, ['rates' => ['USD' => ['a' => ['sell' => 105, 'until' => 50]]]], 100);
check($o['banks']['USD']['a']['sell'] === 110, 'override: expired by time');
$o = Site::applyOverrides($d, ['rates' => ['USD' => ['a' => ['sell' => 105, 'base' => [100.0, 110.0]], 'b' => ['sell' => 105, 'base' => [101, 112]]]]]);
check($o['banks']['USD']['a']['sell'] === 105.0 && $o['banks']['USD']['b']['sell'] === 111, 'override: lasts until the source rate changes');
$bl = Site::normaliseBlocks([['id' => 'cbu', 'on' => false], ['id' => 'x'], ['id' => 'banks', 'on' => true], ['id' => 'cbu']]);
check(array_column($bl, 'id') === ['cbu', 'banks', 'map', 'spread', 'faq'] && $bl[0]['on'] === false, 'blocks: unknown/duplicate dropped, missing appended');
check(Site::visibleBlocks(['blocks' => $bl]) === ['banks', 'map', 'spread', 'faq'], 'blocks: hidden ones skipped');
$sd = sys_get_temp_dir() . '/kt-stats-' . getmypid();
$st = new Stats($sd);
$st->record('1.1.1.1', 'UA', true, '/', 'uz', 'mobile', 'google.com', ['route'], strtotime('2026-12-10 12:00'));
$st->record('1.1.1.1', 'UA', true, '/ru/', 'ru', 'mobile', '', ['route', 'feedback:yes'], strtotime('2026-12-10 12:05'));
$st->record('2.2.2.2', 'UA', false, '/', 'uz', 'desktop', '', ['route'], strtotime('2026-12-10 12:06'));
$day = $st->day('2026-12-10');
check($day['pv'] === 2 && $day['uv'] === 1 && $day['ev']['route'] === 3 && $day['ref'] === ['google.com' => 1] && !isset($day['dev']['desktop']), 'stats: views, one visitor, clicks');
check(!str_contains((string) file_get_contents("$sd/2026-12-10.json"), '1.1.1.1'), 'stats: no IP stored');
check(Stats::isBot('Googlebot/2.1') && !Stats::isBot('Mozilla/5.0 (iPhone)'), 'stats: bots skipped');
array_map('unlink', glob("$sd/*")); rmdir($sd);

$gd = sys_get_temp_dir() . '/kt-geo-' . getmypid();
@mkdir($gd);
$gz = gzopen("$gd/in.csv.gz", 'wb');
for ($i = 1; $i < 224; $i++) { gzwrite($gz, "$i.0.0.0,$i.255.255.255," . ($i === 95 ? 'UZ' : 'US') . "\n"); }
for ($i = 0; $i < 1000; $i++) { gzwrite($gz, sprintf("2001:%x::,2001:%x:ffff::,%s\n", $i, $i, $i === 7 ? 'DE' : 'ZZ')); }
gzclose($gz);
$geo = new Geo($gd);
$geo->build("$gd/in.csv.gz");
check($geo->country('95.46.1.2') === 'UZ' && $geo->country('96.0.0.1') === 'US' && $geo->country('2001:7::5') === 'DE' && $geo->country('2001:8::1') === '' && $geo->country('x') === '', 'geo: v4/v6 lookup, ZZ = unknown');
array_map('unlink', glob("$gd/*")); rmdir($gd);
check(Stats::agent('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Version/17.0 Mobile/15E148 Safari/604.1') === 'Safari 17 · iOS · телефон', 'agent: iPhone Safari');

// CBU archive and bank closing quotes (/arxiv/ pages).
$arc = Sources::addArchive([], $cbu, 400, '2026-12-11');
check(isset($arc['days']['2026-12-07']['USD']) && $arc['days']['2026-12-07']['USD'][0] === 12101.96, 'archive keeps CBU rate by date');
check($arc['names']['USD'][0] !== '', 'archive keeps currency names');
$fut = $cbu; foreach ($fut as &$r) { $r['date'] = '2026-12-12'; } unset($r);
check(!isset(Sources::addArchive($arc, $fut, 400, '2026-12-11')['days']['2026-12-12']), 'archive skips future (tomorrow) rates');
$many = $arc; for ($i = 1; $i <= 5; $i++) { $x = $cbu; foreach ($x as &$r) { $r['date'] = '2026-11-0' . $i; } unset($r); $many = Sources::addArchive($many, $x, 3, '2026-12-11'); }
check(count($many['days']) === 3 && array_key_last($many['days']) === '2026-12-07', 'archive trimmed to newest days');
$h = ['a' => [[100, 1.0, 2.0], [200, 3.0, 4.0]], 'b' => [[300, 5.0, 6.0]]];
check(Sources::closeAt($h, 250) === ['a' => [3.0, 4.0]], 'closeAt: last quote by the time, banks without one left out');
$body = json_decode(IndexNow::body('https://kurstoday.uz', ['https://kurstoday.uz/']), true);
check($body['host'] === 'kurstoday.uz' && is_file(__DIR__ . '/../' . IndexNow::KEY . '.txt') && trim(file_get_contents(__DIR__ . '/../' . IndexNow::KEY . '.txt')) === IndexNow::KEY, 'IndexNow key file matches');
check(count(IndexNow::dailyUrls('https://kurstoday.uz', ['USD'], ['nbu', 'bad slug'], '2026-12-11')) === 14, 'IndexNow daily URLs in both languages');

require_once __DIR__ . '/../app/Channel.php';
$nx = ['USD' => ['rate' => 12172.12, 'nominal' => 1, 'date' => '2026-12-12'], 'EUR' => ['rate' => 13173.89, 'nominal' => 1, 'date' => '2026-12-12']];
$nx2 = $nx; $nx2['USD']['rate'] = 12170.0;
check(Channel::nextSig($nx) === Channel::nextSig($nx) && Channel::nextSig($nx) !== Channel::nextSig($nx2), 'CBU next: revision changes the fingerprint');
check(Channel::alertStart(['on' => true, 'schedule' => [['time' => '13:00', 'kind' => 'top', 'ccy' => 'USD'], ['time' => '09:00', 'kind' => 'series', 'ccy' => 'USD']]]) === '09:00'
    && Channel::alertStart(['on' => true, 'schedule' => [['time' => '08:30', 'kind' => 'top', 'ccy' => 'USD'], ['time' => '09:00', 'kind' => 'series', 'ccy' => 'USD']]]) === '09:00'
    && Channel::alertStart(['on' => false, 'schedule' => []]) === '10:00', 'alerts start at the first morning dollar post, else 10:00');

require_once __DIR__ . '/../app/Forecast.php';
$mk = '<div class="rate">Курс аукциона открытия на УзРВБ: <span>1 USD = </span><b>12 184,50</b> UZS <i>(▲)</i></div>';
check(Forecast::parseOpen($mk) === 12184.5 && Forecast::parseOpen('<div>Курс аукциона открытия на УзРВБ: 1 USD = UZS (▲▼)</div>') === null, 'forecast: opening auction rate parsed, empty value ignored');
$ar = '<table><tr><th>Дата торгов</th><th>Наименование валюты</th><th>Средневзвешенный курс</th><th>Объём</th></tr>'
    . '<tr><td>11.12.2026</td><td>USD</td><td>12172.12</td><td>270920000.00</td></tr><tr><td>11.12.2026</td><td>EUR</td><td>14100.00</td><td>1.00</td></tr>'
    . '<tr><td>10.12.2026</td><td>USD</td><td>12147.71</td><td>223700000.00</td></tr></table>';
check(Forecast::parseArchive($ar) === ['2026-12-11' => 12172.12, '2026-12-10' => 12147.71], 'forecast: exchange archive, USD rows only');
check(Forecast::bias([['open' => 1, 'wavg' => 3], ['open' => 1, 'wavg' => 5]]) === 0.0
    && Forecast::bias([['open' => 10, 'wavg' => 12], ['open' => 10, 'wavg' => 15], ['open' => 10, 'wavg' => 11]]) === 2.0, 'forecast: correction is the median, after 3 days');
check(Forecast::model(110.0, [100, 102, 102, 104, 106, 108, 110], null, null) === 112.0
    && Forecast::model(110.0, [100, 110], null, null) === null
    && Forecast::model(110.0, [100, 102, 104, 106, 108, 110], 120.0, 116.0) === 114.0, 'forecast: market model (momentum, weekend repeats skipped, banks\' intraday move)');
check(Forecast::parseAuction('{ "data": { "day": "14.12.2026", "symbol": "USD/UZS", "price": "12 193,33", "direction": true, "change": "7,56" } }') === ['2026-12-14', 12193.33]
    && Forecast::parseAuction('{"data":null}') === null, 'forecast: exchange auction JSON with its date');
$fdir = sys_get_temp_dir() . '/kt-fc-' . getmypid(); @mkdir($fdir);
$fs = new Store($fdir);
$fs->save(['day' => '2026-12-10', 'hist' => [['day' => '2026-12-07', 'open' => 100.0, 'wavg' => 101.0], ['day' => '2026-12-08', 'open' => 100.0, 'wavg' => 102.0], ['day' => '2026-12-09', 'open' => 100.0, 'wavg' => 103.0]], 'diag' => [], 'open' => ['v' => 12180.0, 'at' => '10:05']], 'forecast');
$at = fn(string $hm) => (new DateTimeImmutable('2026-12-11 ' . $hm, new DateTimeZone('Asia/Tashkent')))->getTimestamp();
$fetch = fn(string $u) => $u === Forecast::MARKET ? str_replace('12 184,50', '12 180,00', $mk) : $ar;
$st = Forecast::run($fs, $fetch, 12147.71, $at('10:10'));
check(empty($st['open']) && empty($st['pred']), 'forecast: yesterday\'s unchanged opening value is not taken right after 10:00');
$st = Forecast::run($fs, fn(string $u) => $u === Forecast::MARKET ? $mk : '<p>none</p>', 12147.71, $at('10:15'));
check(($st['open']['v'] ?? null) === 12184.5 && $st['pred'] === 12186.5 && $st['src'] === 'open', 'forecast: opening rate + learned correction');
$st = Forecast::run($fs, $fetch, 12147.71, $at('15:00'));
check($st['pred'] === 12172.12 && $st['src'] === 'wavg' && count($st['hist']) === 4, 'forecast: the session\'s weighted average replaces it and is remembered');
array_map('unlink', glob($fdir . '/*')); @rmdir($fdir);

echo $fail ? "\n$fail failed\n" : "\nall passed\n";
exit($fail ? 1 : 0);

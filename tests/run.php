<?php
// php tests/run.php — parser and page smoke tests, no network.
declare(strict_types=1);
require __DIR__ . '/../app/Sources.php';
require __DIR__ . '/../app/Store.php';
require __DIR__ . '/../app/View.php';
require __DIR__ . '/../app/Branches.php';

$fail = 0;
function check(bool $ok, string $msg): void { global $fail; echo ($ok ? "ok   " : "FAIL ") . $msg . "\n"; if (!$ok) $fail++; }

$cbu = Sources::parseCbu(file_get_contents(__DIR__ . '/fixtures/cbu.json'));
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

echo $fail ? "\n$fail failed\n" : "\nall passed\n";
exit($fail ? 1 : 0);

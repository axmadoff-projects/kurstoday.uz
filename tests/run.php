<?php
// php tests/run.php — parser and page smoke tests, no network.
declare(strict_types=1);
require __DIR__ . '/../app/Sources.php';
require __DIR__ . '/../app/Store.php';
require __DIR__ . '/../app/View.php';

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
$tb = $view->bankTable('USD');
check($tb['bestBuy'] === 12070.0 && $tb['bestBuyBank'] === 'Kapitalbank', 'best buy = highest (after JSON round trip)');
check($tb['bestSell'] === 12110.0 && $tb['bestSellBank'] === 'Infinbank', 'best sell = lowest');

ob_start(); require __DIR__ . '/../app/page.php'; $html = ob_get_clean();
check(str_contains($html, 'Курсы в банках') && substr_count($html, 'is-best') === 4, 'page renders with 4 best cells (USD 2 + RUB 2)');

echo $fail ? "\n$fail failed\n" : "\nall passed\n";
exit($fail ? 1 : 0);

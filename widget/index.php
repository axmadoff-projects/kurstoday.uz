<?php
/**
 * Embeddable rate informer for other sites: /widget/?c=USD,EUR,RUB&l=ru&t=light
 * Shown in an <iframe> (code from /informer/). The backlink is the plain link placed under the iframe.
 */
declare(strict_types=1);
require __DIR__ . '/../app/Store.php';
require __DIR__ . '/../app/View.php';
require __DIR__ . '/../app/Site.php';
$config = require __DIR__ . '/../app/config.php';
$i18n = require __DIR__ . '/../app/i18n.php';

$ru = ($_GET['l'] ?? '') === 'ru';
$lang = $ru ? 'ru' : 'uz';
$dark = ($_GET['t'] ?? '') === 'dark';
$want = array_values(array_intersect(array_map('strtoupper', explode(',', (string) ($_GET['c'] ?? 'USD,EUR,RUB'))), $config['currencies']));
$want = array_slice($want ?: ['USD', 'EUR', 'RUB'], 0, 5);

$store = new Store($config['storage']);
$data = Site::applyOverrides($store->load() ?? [], $store->load('overrides'));
$view = new View($lang, $i18n[$lang], $config, $data, [], null);
$flags = ['USD' => 'us', 'EUR' => 'eu', 'RUB' => 'ru', 'GBP' => 'gb', 'KZT' => 'kz'];
$rows = [];
foreach ($want as $c) {
    $cb = $view->cbu()[$c] ?? null;
    $buy = $sell = null;
    foreach ($view->banks($c) as $b) {
        if ($b['buy'] !== null && ($buy === null || $b['buy'] > $buy)) $buy = $b['buy'];
        if ($b['sell'] !== null && ($sell === null || $b['sell'] < $sell)) $sell = $b['sell'];
    }
    $rows[] = [$c, $cb ? $cb['rate'] / max(1, $cb['nominal']) : null, $buy, $sell];
}
$time = ($data['checked'] ?? null) ? (new DateTimeImmutable($data['checked']))->setTimezone(new DateTimeZone('Asia/Tashkent'))->format('H:i') : '';
$home = 'https://kurstoday.uz' . ($ru ? '/ru/' : '/');
$f = fn(?float $v) => $v === null ? '—' : $view->num($v, $v >= 1000 || fmod($v, 1.0) == 0.0 ? 0 : 2);
$fc = fn(?float $v) => $v === null ? '—' : $view->num($v, 2);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: public, max-age=300');
header('X-Robots-Tag: noindex');
header("Content-Security-Policy: frame-ancestors *; base-uri 'none'; form-action 'none'");
header('X-Content-Type-Options: nosniff');
?><!DOCTYPE html>
<html lang="<?= $lang ?>"<?= $lang === 'uz' ? ' translate="no"' : '' ?>><head><meta charset="utf-8"><?= $lang === 'uz' ? '<meta name="google" content="notranslate">' : '' ?><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>KursToday</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
html,body{background:transparent}
body{font:13px/1.3 system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:<?= $dark ? '#e8eefc' : '#0f1b33' ?>}
.w{border:1px solid <?= $dark ? '#24324f' : '#e4e9f2' ?>;border-radius:12px;background:<?= $dark ? '#0d1730' : '#fff' ?>;overflow:hidden}
.h{display:flex;justify-content:space-between;align-items:center;padding:8px 12px;background:<?= $dark ? '#13214a' : '#f4f7fd' ?>;font-weight:700}
.h small{font-weight:500;color:<?= $dark ? '#9fb0d4' : '#5f6c85' ?>}
table{width:100%;border-collapse:collapse}
th{font-size:10.5px;font-weight:600;text-transform:uppercase;letter-spacing:0;color:<?= $dark ? '#9fb0d4' : '#5f6c85' ?>;text-align:right;padding:6px 8px 4px}
th:first-child,td:first-child{text-align:left;padding-left:12px}th:last-child,td:last-child{padding-right:12px}
td{padding:7px 8px;text-align:right;font-variant-numeric:tabular-nums;border-top:1px solid <?= $dark ? '#1c2a4a' : '#eef2f8' ?>;white-space:nowrap}
td:first-child{font-weight:700}
td img{width:16px;height:12px;border-radius:2px;vertical-align:-1px;margin-right:6px}
.g{color:<?= $dark ? '#4ade80' : '#0a8346' ?>;font-weight:700}
.f{display:block;padding:7px 12px;font-size:11.5px;color:<?= $dark ? '#9fb0d4' : '#5f6c85' ?>;text-decoration:none;border-top:1px solid <?= $dark ? '#1c2a4a' : '#eef2f8' ?>}
.f b{color:<?= $dark ? '#7aa2ff' : '#1652f0' ?>}
</style></head><body>
<div class="w">
  <div class="h"><span><?= $ru ? 'Курс валют сегодня' : 'Bugungi valyuta kursi' ?></span><small><?= htmlspecialchars($time) ?></small></div>
  <table>
    <tr><th><?= $ru ? 'Валюта' : 'Valyuta' ?></th><th><?= $ru ? 'ЦБ' : 'MB' ?></th><th><?= $ru ? 'Покупает' : 'Oladi' ?></th><th><?= $ru ? 'Продаёт' : 'Sotadi' ?></th></tr>
    <?php foreach ($rows as [$c, $cb, $buy, $sell]): ?>
    <tr><td><img src="/assets/flags/<?= $flags[$c] ?>.svg" alt=""><?= $c ?></td><td><?= $fc($cb) ?></td><td class="g"><?= $f($buy) ?></td><td class="g"><?= $f($sell) ?></td></tr>
    <?php endforeach; ?>
  </table>
  <a class="f" href="<?= $home ?>" target="_blank" rel="noopener"><?= $ru ? 'Лучшие курсы банков — ' : 'Eng yaxshi bank kurslari — ' ?><b>kurstoday.uz</b></a>
</div>
<script>
try { if (navigator.sendBeacon && !/bot|headless/i.test(navigator.userAgent)) { var r = ''; try { r = document.referrer ? new URL(document.referrer).hostname : ''; } catch (e) {}
  navigator.sendBeacon('/api/track.php', new Blob([JSON.stringify({ v: 0, e: ['widget:' + (r || 'direct').slice(0, 40)], l: '<?= $lang ?>' })], { type: 'application/json' })); } } catch (e) {}
</script>
</body></html>

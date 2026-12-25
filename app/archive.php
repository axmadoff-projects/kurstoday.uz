<?php
/**
 * CBU rate archive: /arxiv/ (all dates) and /arxiv/YYYY-MM-DD/ (one date), in uz and /ru/.
 * index.php sets $ARC_DATE (null for the list) and $ru before including this file.
 * Data: storage/cbu_archive.json (cron), bank closing quotes from storage/bank_history.json.
 */
declare(strict_types=1);
require_once __DIR__ . '/Support.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/View.php';
require_once __DIR__ . '/Site.php';
require_once __DIR__ . '/Sources.php';
require_once __DIR__ . '/logo.php';
$config = require __DIR__ . '/config.php';
$i18n = require __DIR__ . '/i18n.php';
$store = new Store($config['storage']);
$config['settings'] = $S = Site::settings($config, $store);
$data = Site::applyOverrides($store->load() ?? [], $store->load('overrides'));
$lang = $ru ? 'ru' : 'uz';
$view = new View($lang, $i18n[$lang], $config, $data, [], null);
$t = $i18n[$lang];
$site = rtrim($config['site_url'], '/');
$e = fn(?string $s) => $view->e($s);
$asset = fn(string $f) => '/assets/' . $f . '?v=' . filemtime(__DIR__ . '/../assets/' . $f);
$pre = $ru ? '/ru/' : '/';
$tg = (string) ($S['tg'][$lang] ?? $S['telegram_url'] ?? '');
$sum = $ru ? 'сум' : 'so‘m';
$tz = new DateTimeZone('Asia/Tashkent');

$arc = $store->load('cbu_archive') ?? [];
$days = $arc['days'] ?? [];
krsort($days);
$names = $arc['names'] ?? [];
$date = $ARC_DATE ?? null;
$notFound = function () use ($ru) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex');
    require __DIR__ . '/404.php';
    exit;
};
if (!$days || ($date !== null && !isset($days[$date]))) {
    $notFound();
}
$path = fn(bool $r, ?string $d = null) => ($r ? '/ru/' : '/') . 'arxiv/' . (($d ?? $date) !== null ? ($d ?? $date) . '/' : '');
$canon = $site . $path($ru);
$dl = fn(string $iso) => $view->dateLong($iso);                                     // 11-dekabr, 2026 / 11 декабря 2026
$dm = fn(string $iso) => preg_replace('/,? \d{4}$/', '', $view->dateLong($iso));    // 11-dekabr / 11 декабря
$main = ['USD', 'EUR', 'RUB', 'GBP', 'KZT', 'CNY'];
$per = fn(array $r) => $r[0] / max(1, $r[1]);                                         // rate for one unit
$ccyName = fn(string $c) => $names[$c][$ru ? 1 : 0] ?? $c;
$sign = fn(float $d) => ($d > 0 ? '+' : ($d < 0 ? '−' : '')) . $view->rate(abs(round($d, 2)));

$ld = ['@context' => 'https://schema.org', '@graph' => []];
$crumbs = [[$ru ? 'Курсы валют' : 'Valyuta kurslari', $site . $pre], [$ru ? 'Архив курсов' : 'Kurslar arxivi', $site . $pre . 'arxiv/']];
$keys = array_keys($days); // newest first

if ($date === null) {
    // ---------- All dates ----------
    $first = end($keys);
    $title = $ru ? 'Архив курсов валют ЦБ Узбекистана по датам | KursToday' : 'Markaziy bank valyuta kurslari arxivi | KursToday';
    $desc = $ru ? 'Официальный курс доллара, евро, рубля и других валют ЦБ Узбекистана на каждую дату с ' . $dl($first) . '. Курсы банков с декабря 2026.'
                : 'O‘zbekiston Markaziy banki dollar, yevro, rubl va boshqa valyutalar kursi ' . $dl($first) . ' sanasidan boshlab har bir kun uchun.';
    $h1 = $ru ? 'Архив курсов валют ЦБ' : 'Valyuta kurslari arxivi';
    $lead = $ru ? 'Выберите дату, чтобы увидеть официальный курс всех валют Центрального банка в этот день, изменение за день и курсы банков.'
                : 'Markaziy bankning shu kundagi barcha valyutalar rasmiy kursi, kunlik o‘zgarish va banklar kursini ko‘rish uchun sanani tanlang.';
    $months = [];
    foreach ($keys as $k) $months[substr($k, 0, 7)][] = $k;
} else {
    // ---------- One date ----------
    $i = array_search($date, $keys, true);
    $newer = $keys[$i - 1] ?? null;
    $older = $keys[$i + 1] ?? null;
    $day = $days[$date];
    $prev = $older !== null ? $days[$older] : [];
    $usd = isset($day['USD']) ? $per($day['USD']) : null;
    // "курс доллара на 3 декабря 2026" is how people search for a date (GSC 12-21)
    $title = $ru ? 'Курс доллара и валют на ' . $dl($date) . ' | KursToday' : 'Dollar va valyuta kursi ' . $dm($date) . ' ' . substr($date, 0, 4) . ' | KursToday';
    $parts = [];
    foreach (['USD', 'EUR', 'RUB'] as $c) {
        if (isset($day[$c])) $parts[] = ($ru ? ['USD' => 'доллар', 'EUR' => 'евро', 'RUB' => 'рубль'][$c] : ['USD' => 'dollar', 'EUR' => 'yevro', 'RUB' => 'rubl'][$c]) . ' ' . $view->num($per($day[$c]), 2);
    }
    $desc = $ru ? 'Официальный курс ЦБ Узбекистана на ' . $dl($date) . ': ' . implode(', ', $parts) . ' сум. Все ' . count($day) . ' валют и изменение за день.'
                : $dl($date) . ' uchun Markaziy bank kursi: ' . implode(', ', $parts) . ' so‘m. Barcha ' . count($day) . ' valyuta va kunlik o‘zgarish.';
    $h1 = $ru ? 'Курс валют на ' . $dl($date) : $dm($date) . ' ' . substr($date, 0, 4) . '-yil valyuta kurslari';
    $dUsd = $usd !== null && isset($prev['USD']) ? $usd - $per($prev['USD']) : null;
    $lead = $usd === null ? '' : ($ru
        ? 'Официальный курс доллара ЦБ Узбекистана на ' . $dl($date) . ': ' . $view->num($usd, 2) . ' сум'
          . ($dUsd !== null ? ($dUsd == 0 ? ', без изменений к ' . $dm($older) : ' (' . $sign($dUsd) . ' сум к ' . $dm($older) . ')') : '') . '.'
        : $dl($date) . ' uchun Markaziy bankning rasmiy dollar kursi: ' . $view->num($usd, 2) . ' so‘m'
          . ($dUsd !== null ? ($dUsd == 0 ? ', ' . $dm($older) . 'ga nisbatan o‘zgarmagan' : ' (' . $dm($older) . 'ga nisbatan ' . $sign($dUsd) . ' so‘m)') : '') . '.');
    $crumbs[] = [$dl($date), $canon];

    // Banks: each bank's last quote by the end of that day (bank history starts in December 2026).
    $endTs = (new DateTimeImmutable($date . ' 23:59:59', $tz))->getTimestamp();
    $bh = $store->load('bank_history') ?? [];
    $bankNames = [];
    foreach ($data['banks'] ?? [] as $list) foreach ($list as $s => $b) $bankNames[$s] ??= View::bankName((string) $s, (string) ($b['name'] ?? $s), $lang);
    $B = [];
    foreach (['USD', 'EUR', 'RUB'] as $c) {
        $rows = [];
        $ref = isset($day[$c]) ? $per($day[$c]) : null;
        $tol = $config['outlier_tolerance'] ?? 0.03;
        foreach (Sources::closeAt($bh[$c] ?? [], $endTs) as $s => [$b, $sl]) {
            if (!isset($bankNames[$s])) continue;
            // Same plausibility rule as the live list: drop quotes far from the CBU rate.
            if ($ref && $b !== null && abs($b / $ref - 1) > $tol) $b = null;
            if ($ref && $sl !== null && abs($sl / $ref - 1) > $tol) $sl = null;
            if ($b === null && $sl === null) continue;
            $rows[] = ['slug' => $s, 'name' => $bankNames[$s], 'buy' => $b, 'sell' => $sl];
        }
        if ($rows) $B[$c] = $rows;
    }
    $bestSell = $bestBuy = null;
    if (isset($B['USD'])) {
        foreach ($B['USD'] as $r) {
            if ($r['sell'] !== null && ($bestSell === null || $r['sell'] < $bestSell['sell'])) $bestSell = $r;
            if ($r['buy'] !== null && ($bestBuy === null || $r['buy'] > $bestBuy['buy'])) $bestBuy = $r;
        }
        usort($B['USD'], fn($a, $b) => ($a['sell'] ?? INF) <=> ($b['sell'] ?? INF));
    }
    $sameMonth = array_values(array_filter($keys, fn($k) => substr($k, 0, 7) === substr($date, 0, 7)));
    sort($sameMonth);

    foreach (['USD', 'EUR', 'RUB'] as $c) {
        if (!isset($day[$c])) continue;
        $ld['@graph'][] = ['@type' => 'ExchangeRateSpecification', 'name' => ($ru ? 'Курс ЦБ ' : 'MB kursi ') . $c . ' ' . $date, 'currency' => $c,
            'currentExchangeRate' => ['@type' => 'UnitPriceSpecification', 'price' => round($per($day[$c]), 4), 'priceCurrency' => 'UZS', 'validFrom' => $date],
            'provider' => ['@type' => 'BankOrCreditUnion', 'name' => $ru ? 'Центральный банк Республики Узбекистан' : 'O‘zbekiston Respublikasi Markaziy banki', 'url' => 'https://cbu.uz/']];
    }
}
$ld['@graph'][] = ['@type' => 'WebPage', '@id' => $canon, 'url' => $canon, 'name' => $title, 'description' => $desc, 'inLanguage' => $lang,
    'isPartOf' => ['@type' => 'WebSite', 'url' => $site . '/', 'name' => 'KursToday']];
$ld['@graph'][] = ['@type' => 'BreadcrumbList', 'itemListElement' => array_map(fn($c, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $c[0], 'item' => $c[1]], $crumbs, array_keys($crumbs))];

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
?><!DOCTYPE html>
<html lang="<?= $lang ?>"<?= $lang === 'uz' ? ' translate="no"' : '' ?>>
<head>
<meta charset="utf-8"><?= $lang === 'uz' ? '<meta name="google" content="notranslate">' : '' ?>
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($title) ?></title>
<meta name="description" content="<?= $e($desc) ?>">
<link rel="canonical" href="<?= $canon ?>">
<link rel="alternate" hreflang="uz" href="<?= $site . $path(false) ?>">
<link rel="alternate" hreflang="ru" href="<?= $site . $path(true) ?>">
<link rel="alternate" hreflang="x-default" href="<?= $site . $path(false) ?>">
<meta property="og:type" content="website">
<meta property="og:site_name" content="KursToday">
<meta property="og:title" content="<?= $e($title) ?>">
<meta property="og:description" content="<?= $e($desc) ?>">
<meta property="og:url" content="<?= $canon ?>">
<meta property="og:image" content="<?= $site ?>/assets/og-<?= $lang ?>.jpg">
<meta name="twitter:card" content="summary_large_image">
<link rel="icon" type="image/svg+xml" href="/logo/favicon.svg">
<link rel="preload" href="/assets/fonts/manrope-<?= $ru ? 'cyrillic' : 'latin' ?>-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= $asset('style.css') ?>">
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
</head>
<body class="info bkp">
<header class="top"><div class="wrap top__in">
  <a class="kt-logo" href="<?= $pre ?>" aria-label="KursToday"><?= kt_logo() ?></a>
  <?php if ($tg !== ''): ?>
  <a class="tg" aria-label="Telegram" href="<?= $e($tg) ?>" target="_blank" rel="noopener" data-track="telegram_header">
    <span class="tg__ic" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M21.5 4.3 2.9 11.5c-1.3.5-1.2 1.2-.2 1.5l4.8 1.5 1.8 5.6c.2.6.4.8.9.8.4 0 .6-.2.9-.5l2.4-2.3 4.9 3.6c.9.5 1.5.2 1.8-.8l3.2-15c.3-1.3-.5-1.9-1.4-1.6Zm-3.4 3.2-8.7 7.9-.3 3.4-1.5-4.8 10-6.3c.5-.3.9-.1.5.2Z" fill="currentColor"/></svg></span>
    <span class="tg__t"><?= $e($t['tg_cta']) ?></span><span class="tg__s">Telegram</span></a>
  <?php endif; ?>
  <nav class="lang" aria-label="Language"<?= $tg === '' ? ' style="margin-left:auto"' : '' ?>>
    <a href="<?= $path(false) ?>" <?= !$ru ? 'aria-current="page"' : '' ?> hreflang="uz">O‘z</a>
    <a href="<?= $path(true) ?>" <?= $ru ? 'aria-current="page"' : '' ?> hreflang="ru">Рус</a>
  </nav>
</div></header>

<main class="info__main">
  <section class="bh">
    <div class="wrap">
      <nav class="ih__crumbs" aria-label="<?= $ru ? 'Навигация' : 'Navigatsiya' ?>">
        <?php foreach ($crumbs as $i => [$cn, $cu]): ?><?php if ($i < count($crumbs) - 1): ?><a href="<?= $e(substr($cu, strlen($site))) ?>"><?= $e($cn) ?></a><span aria-hidden="true">/</span><?php else: ?><span><?= $e($cn) ?></span><?php endif; ?><?php endforeach; ?>
      </nav>
      <h1><?= $e($h1) ?></h1>
      <?php if ($lead !== ''): ?><p class="bh__lead"><?= $e($lead) ?></p><?php endif; ?>
    </div>
  </section>

  <div class="wrap bk">
<?php if ($date === null): ?>
    <?php foreach ($months as $ym => $list): $mi = (int) substr($ym, 5, 2); ?>
    <section class="bk__sec">
      <h2><?= $e(($ru ? ['Январь','Февраль','Март','Апрель','Май','Июнь','Июль','Август','Сентябрь','Октябрь','Ноябрь','Декабрь'][$mi - 1] : ucfirst($t['months'][$mi - 1])) . ' ' . substr($ym, 0, 4)) ?></h2>
      <div class="bt bt--4" role="table">
        <div class="bt__h" role="row"><span role="columnheader"><?= $ru ? 'Дата' : 'Sana' ?></span><span role="columnheader">USD</span><span role="columnheader">EUR</span><span role="columnheader">RUB</span></div>
        <?php foreach ($list as $k): $d = $days[$k]; ?>
        <a class="bt__r" role="row" href="<?= $path($ru, $k) ?>"><span role="cell"><?= $e($dm($k)) ?></span><?php foreach (['USD', 'EUR', 'RUB'] as $c): ?><span role="cell" class="num"><?= isset($d[$c]) ? $view->num($per($d[$c]), 2) : '—' ?></span><?php endforeach; ?></a>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endforeach; ?>
<?php else: ?>
    <ul class="ist bk__kpi">
      <?php foreach (['USD', 'EUR', 'RUB', 'CNY'] as $c): if (!isset($day[$c])) continue; $v = $per($day[$c]); $dv = isset($prev[$c]) ? $v - $per($prev[$c]) : null; ?>
      <li><b><?= $view->num($v, 2) ?></b><span><?= $c ?>, <?= $sum ?><?php if ($dv !== null): ?> · <?= $e($sign($dv)) ?><?php endif; ?></span></li>
      <?php endforeach; ?>
    </ul>

    <?php if (isset($B['USD'])): ?>
    <section class="bk__sec">
      <h2><?= $ru ? 'Курс доллара в банках на ' . $e($dm($date)) : $e($dm($date)) . ' kuni banklarda dollar kursi' ?></h2>
      <p class="bk__note"><?php if ($bestSell): ?><?= $ru ? 'Дешевле всего продавал' : 'Eng arzon sotgan' ?>: <b><?= $e($bestSell['name']) ?></b> — <?= $view->rate($bestSell['sell']) ?> <?= $sum ?>.<?php endif; ?>
        <?php if ($bestBuy): ?> <?= $ru ? 'Дороже всего покупал' : 'Eng qimmat sotib olgan' ?>: <b><?= $e($bestBuy['name']) ?></b> — <?= $view->rate($bestBuy['buy']) ?> <?= $sum ?>.<?php endif; ?>
        <?= $ru ? 'Курсы на конец дня.' : 'Kun oxiridagi kurslar.' ?></p>
      <div class="bt m-cut m-cut--t" role="table" id="arc-banks">
        <div class="bt__h" role="row"><span role="columnheader"><?= $e($t['col_bank']) ?></span><span role="columnheader"><?= $e($t['col_buy']) ?>, USD</span><span role="columnheader"><?= $e($t['col_sell']) ?>, USD</span></div>
        <?php foreach ($B['USD'] as $r): ?>
        <a class="bt__r" role="row" href="<?= $pre ?>bank/<?= $r['slug'] ?>/"><span role="cell"><?= $e($r['name']) ?></span><span role="cell" class="num<?= $bestBuy && $r['buy'] === $bestBuy['buy'] ? ' is-best' : '' ?>"><?= $r['buy'] !== null ? $view->rate($r['buy']) : '—' ?></span><span role="cell" class="num<?= $bestSell && $r['sell'] === $bestSell['sell'] ? ' is-best' : '' ?>"><?= $r['sell'] !== null ? $view->rate($r['sell']) : '—' ?></span></a>
        <?php endforeach; ?>
      </div>
      <button type="button" class="m-more" data-cut="arc-banks"><?= $e(str_replace('{n}', (string) count($B['USD']), $t['show_all'])) ?></button>
    </section>
    <?php endif; ?>

    <section class="bk__sec">
      <h2><?= $ru ? 'Все курсы ЦБ на ' . $e($dl($date)) : $e($dl($date)) . ' uchun barcha MB kurslari' ?></h2>
      <div class="bt bt--4 m-cut m-cut--t" role="table" id="arc-cbu">
        <div class="bt__h" role="row"><span role="columnheader"><?= $ru ? 'Валюта' : 'Valyuta' ?></span><span role="columnheader"><?= $ru ? 'Курс, сум' : 'Kurs, so‘m' ?></span><span role="columnheader"><?= $ru ? 'За единиц' : 'Birlik' ?></span><span role="columnheader"><?= $ru ? 'Изменение' : 'O‘zgarish' ?></span></div>
        <?php
        $order = array_keys($day);
        usort($order, fn($a, $b) => (array_search($a, $main, true) === false ? 99 : array_search($a, $main, true)) <=> (array_search($b, $main, true) === false ? 99 : array_search($b, $main, true)) ?: strcmp($a, $b));
        foreach ($order as $c): $r = $day[$c]; $dv = isset($prev[$c]) ? $r[0] - $prev[$c][0] : null; $link = in_array($c, $config['currencies'], true); ?>
        <div class="bt__r" role="row">
          <span role="cell"><?php if ($link): ?><a href="<?= $pre . strtolower($c) ?>/"><?php endif; ?><b><?= $e($c) ?></b> <?= $e($ccyName($c)) ?><?php if ($link): ?></a><?php endif; ?></span>
          <span role="cell" class="num"><?= $view->num($r[0], 2) ?></span>
          <span role="cell" class="num muted"><?= (int) $r[1] ?></span>
          <span role="cell" class="num <?= $dv > 0 ? 'up' : ($dv < 0 ? 'down' : 'muted') ?>"><?= $dv === null ? '—' : $e($sign($dv)) ?></span>
        </div>
        <?php endforeach; ?>
      </div>
      <?php if (count($day) > 5): ?><button type="button" class="m-more" data-cut="arc-cbu"><?= ($ru ? 'Все валюты' : 'Barcha valyutalar') . ' (' . count($day) . ')' ?></button><?php endif; ?>
      <p class="bk__note"><?= $ru ? 'Источник: Центральный банк Республики Узбекистан' : 'Manba: O‘zbekiston Respublikasi Markaziy banki' ?>, <a href="https://cbu.uz/" target="_blank" rel="noopener nofollow">cbu.uz</a>. <?= $ru ? 'Изменение указано к предыдущей дате курса.' : 'O‘zgarish oldingi kurs sanasiga nisbatan.' ?></p>
    </section>

    <nav class="bk__sec" aria-label="<?= $ru ? 'Другие даты' : 'Boshqa sanalar' ?>">
      <p class="bk__links">
        <?php if ($older): ?><a class="ib" href="<?= $path($ru, $older) ?>">← <?= $e($dm($older)) ?></a><?php endif; ?>
        <a class="ib ib--main" href="<?= $pre ?>usd/"><?= $ru ? 'Курс доллара сегодня' : 'Bugungi dollar kursi' ?></a>
        <?php if ($newer): ?><a class="ib" href="<?= $path($ru, $newer) ?>"><?= $e($dm($newer)) ?> →</a><?php endif; ?>
      </p>
      <h2 class="arc__more"><?= $ru ? 'Другие дни месяца' : 'Oyning boshqa kunlari' ?></h2>
      <div class="bk__grid">
        <?php foreach ($sameMonth as $k): if ($k === $date) continue; ?><a href="<?= $path($ru, $k) ?>"><?= $e($dm($k)) ?></a><?php endforeach; ?>
        <a href="<?= $pre ?>arxiv/"><?= $ru ? 'Весь архив' : 'Butun arxiv' ?></a>
      </div>
    </nav>
<?php endif; ?>

    <?= kt_tg_band($tg, $lang, 'archive') ?>
  </div>
</main>

<footer class="ifoot"><div class="wrap ifoot__in">
  <a class="kt-logo kt-logo--dark" href="<?= $pre ?>" aria-label="KursToday"><?= kt_logo() ?></a>
  <nav>
    <?php foreach ($config['currencies'] as $c): ?><a href="<?= $pre . strtolower($c) ?>/"><?= $c ?></a><?php endforeach; ?>
    <a href="<?= $pre ?>konverter/"><?= $ru ? 'Конвертер' : 'Konvertor' ?></a>
    <a href="<?= $pre ?>arxiv/"><?= $ru ? 'Архив' : 'Arxiv' ?></a>
    <a href="<?= $pre ?>informer/"><?= $ru ? 'Информер для сайта' : 'Sayt uchun informer' ?></a>
    <a href="<?= $pre ?>about/"><?= $ru ? 'О проекте' : 'Loyiha haqida' ?></a>
    <a href="<?= $pre ?>privacy/"><?= $ru ? 'Конфиденциальность' : 'Maxfiylik' ?></a>
  </nav>
  <p>© <?= date('Y') ?> kurstoday.uz</p>
</div></footer>
<script>
(function () { // mobile: "show all" buttons open cut lists
  document.addEventListener('click', function (e) { var b = e.target.closest('.m-more'); if (!b) return; document.getElementById(b.dataset.cut).classList.add('is-open'); b.remove(); });
})();
(function () { // page view, same payload as assets/app.js
  if (!navigator.sendBeacon || /bot|headless/i.test(navigator.userAgent)) return;
  var sid = '', n = 1, ref = '';
  try { sid = sessionStorage.getItem('kt_sid') || ''; if (!sid) { sid = Math.random().toString(36).slice(2, 12); sessionStorage.setItem('kt_sid', sid); n = (+localStorage.getItem('kt_visits') || 0) + 1; localStorage.setItem('kt_visits', n); } else n = +localStorage.getItem('kt_visits') || 1; } catch (e) {}
  try { ref = document.referrer ? new URL(document.referrer).hostname : ''; } catch (e) {}
  navigator.sendBeacon('/api/track.php', new Blob([JSON.stringify({ v: 1, p: location.pathname, l: '<?= $lang ?>', d: matchMedia('(max-width: 760px)').matches ? 'm' : 'd', r: ref, e: [], s: sid,
    ru: document.referrer.slice(0, 300), u: location.search.slice(1, 400), n: n, sc: screen.width + 'x' + screen.height })], { type: 'application/json' }));
})();
</script>
<?= Support::tag($config, $ru) ?></body>
</html>

<?php
/**
 * Converter: /konverter/ and /konverter/{amount}-{ccy}/ (popular amounts), uz and /ru/.
 * index.php sets $ru, $CV_AMOUNT and $CV_CCY (both null for the base page).
 */
declare(strict_types=1);
require_once __DIR__ . '/Support.php';

require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/View.php';
require_once __DIR__ . '/Site.php';
require_once __DIR__ . '/logo.php';
$config = require __DIR__ . '/config.php';
$i18n = require __DIR__ . '/i18n.php';

/** Amount pages that exist (and go to the sitemap). */
const CV_AMOUNTS = ['USD' => [1, 10, 50, 100, 200, 500, 1000], 'EUR' => [1, 10, 100, 500, 1000], 'RUB' => [100, 1000, 5000, 10000]];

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
$dateShort = preg_replace('/,? \d{4}$/', '', $view->dateLong((new DateTimeImmutable('now', $tz))->format('Y-m-d')));
$checked = $data['checked'] ?? null;

$amount = $CV_AMOUNT ?? null;
$ccy = $CV_CCY ?? null;
if ($amount !== null && !in_array($amount, CV_AMOUNTS[$ccy] ?? [], true)) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex');
    require __DIR__ . '/404.php';
    exit;
}
$ccy ??= 'USD';
$amt = $amount ?? 100;
$path = fn(bool $r) => ($r ? '/ru/' : '/') . 'konverter/' . ($amount !== null ? $amount . '-' . strtolower($ccy) . '/' : '');
$canon = $site . $path($ru);

/** "100 долларов" / "100 dollar" */
$label = function (int $a, string $c) use ($ru): string {
    $n = number_format($a, 0, ',', ' ');
    if (!$ru) return $n . ' ' . ['USD' => 'dollar', 'EUR' => 'yevro', 'RUB' => 'rubl'][$c];
    $one = $a % 10 === 1 && $a % 100 !== 11;
    return $n . ' ' . ['USD' => $one ? 'доллар' : 'долларов', 'EUR' => 'евро', 'RUB' => $one ? 'рубль' : 'рублей'][$c];
};
$money = fn(float $v) => number_format(round($v), 0, ',', "\u{00A0}");

$c = $view->cbu()[$ccy] ?? null;
$cbu = $c ? $c['rate'] / max(1, $c['nominal']) : null;
$rows = $view->banks($ccy);
$sellers = array_values(array_filter($rows, fn($r) => $r['sell'] !== null));
$buyers = array_values(array_filter($rows, fn($r) => $r['buy'] !== null));
usort($sellers, fn($a, $b) => $a['sell'] <=> $b['sell'] ?: strnatcasecmp($a['name'], $b['name']));
usort($buyers, fn($a, $b) => $b['buy'] <=> $a['buy'] ?: strnatcasecmp($a['name'], $b['name']));
$bs = $sellers[0] ?? null;
$bb = $buyers[0] ?? null;
$ws = $sellers ? $sellers[count($sellers) - 1] : null;
$L = $label($amt, $ccy);

if ($amount === null) {
    $title = $ru ? 'Конвертер валют в сумы по курсу банков | KursToday' : 'Valyuta konvertori: so‘mga bank kursi bo‘yicha | KursToday';
    $desc = $ru ? "Сколько сумов за доллар, евро или рубль на $dateShort: по курсу ЦБ и по лучшему курсу банков. Обновление каждые 30 минут."
                : "$dateShort: dollar, yevro yoki rubl necha so‘m — MB kursi va eng yaxshi bank kursi bo‘yicha. Har 30 daqiqada yangilanadi.";
    $h1 = $ru ? 'Конвертер валют в сумы' : 'Valyuta konvertori';
} else {
    $title = $ru ? "$L в сумах сегодня, $dateShort | KursToday" : "$L necha so‘m bugun, $dateShort | KursToday";
    $desc = $ru ? "Сколько стоит $L в сумах на $dateShort: по курсу ЦБ и в " . count($sellers) . ' банках Узбекистана. Где купить дешевле и продать дороже.'
                : "$dateShort: $L necha so‘m — MB kursi va " . count($sellers) . ' ta bankda. Qayerda arzon sotib olish va qimmat sotish mumkin.';
    // the answer itself first in the snippet: positions ~10 with 0% CTR (GSC 12-21)
    if ($cbu) $desc = ($ru ? "$L = " . $money($amt * $cbu) . " сум по курсу ЦБ на $dateShort. " : "$L = " . $money($amt * $cbu) . " so‘m, MB kursi, $dateShort. ") . ($ru ? 'Где купить дешевле и продать дороже в ' . count($sellers) . ' банках.' : count($sellers) . ' ta bankda qayerda arzon sotib olish va qimmat sotish mumkin.');
    $h1 = $ru ? "$L в сумах" : "$L necha so‘m";
}
$lead = $bs && $bb
    ? ($ru ? "Сегодня, $dateShort, $L " . ($amt % 10 === 1 && $amt % 100 !== 11 ? 'стоит ' : 'стоят ') . ($cbu ? $money($amt * $cbu) . ' сум по курсу ЦБ. ' : '') . "Купить дешевле всего в {$bs['name']} — {$money($amt * $bs['sell'])} сум, продать дороже всего в {$bb['name']} — {$money($amt * $bb['buy'])} сум."
           : "Bugun, $dateShort, $L " . ($cbu ? 'MB kursi bo‘yicha ' . $money($amt * $cbu) . ' so‘m. ' : '') . "Eng arzon {$bs['name']}da sotib olish mumkin — {$money($amt * $bs['sell'])} so‘m, eng qimmat {$bb['name']} sotib oladi — {$money($amt * $bb['buy'])} so‘m.")
    : '';
$faq = $bs && $bb ? ($ru ? [
    ["Сколько сумов стоят $L сегодня?", ($cbu ? "По курсу ЦБ $L = {$money($amt * $cbu)} сум. " : '') . "В банке купить их можно от {$money($amt * $bs['sell'])} сум ({$bs['name']})."],
    ["Сколько можно сэкономить, если выбрать банк?", $ws ? "Разница между самым дешёвым и самым дорогим банком для $L — {$money($amt * ($ws['sell'] - $bs['sell']))} сум." : ''],
    ['Почему в банке курс отличается от курса ЦБ?', 'Банки продают валюту дороже курса ЦБ и покупают дешевле: разница — их доход. Поэтому сравнивайте банки перед обменом.'],
] : [
    ["$L bugun necha so‘m?", ($cbu ? "MB kursi bo‘yicha $L = {$money($amt * $cbu)} so‘m. " : '') . "Bankda {$money($amt * $bs['sell'])} so‘mdan sotib olish mumkin ({$bs['name']})."],
    ['Bankni tanlab qancha tejash mumkin?', $ws ? "$L uchun eng arzon va eng qimmat bank orasidagi farq — {$money($amt * ($ws['sell'] - $bs['sell']))} so‘m." : ''],
    ['Nega bank kursi MB kursidan farq qiladi?', 'Banklar valyutani MB kursidan qimmatroq sotadi va arzonroq sotib oladi: farq — ularning daromadi. Shuning uchun almashtirishdan oldin banklarni solishtiring.'],
]) : [];
$faq = array_values(array_filter($faq, fn($q) => $q[1] !== ''));

$crumbs = [[$ru ? 'Курсы валют' : 'Valyuta kurslari', $site . $pre], [$ru ? 'Конвертер' : 'Konvertor', $site . $pre . 'konverter/']];
if ($amount !== null) $crumbs[] = [$L, $canon];
$ld = ['@context' => 'https://schema.org', '@graph' => [
    ['@type' => 'WebPage', '@id' => $canon, 'url' => $canon, 'name' => $title, 'description' => $desc, 'inLanguage' => $lang,
     'isPartOf' => ['@type' => 'WebSite', 'url' => $site . '/', 'name' => 'KursToday'], 'dateModified' => $checked],
    ['@type' => 'BreadcrumbList', 'itemListElement' => array_map(fn($c, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $c[0], 'item' => $c[1]], $crumbs, array_keys($crumbs))],
]];
if ($faq) $ld['@graph'][] = ['@type' => 'FAQPage', 'mainEntity' => array_map(fn($q) => ['@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $q[1]]], $faq)];

// Rates for the script: per currency, CBU and every bank's buy/sell.
$js = ['lang' => $lang, 'r' => []];
foreach (array_keys(CV_AMOUNTS) as $k) {
    $cc = $view->cbu()[$k] ?? null;
    $js['r'][$k] = ['c' => $cc ? round($cc['rate'] / max(1, $cc['nominal']), 4) : null,
                    'b' => array_map(fn($r) => [$r['slug'], $r['name'], $r['buy'], $r['sell']], $view->banks($k))];
}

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
      <?php if ($lead !== ''): ?><p class="bh__lead m-sr"><?= $e($lead) ?></p><?php endif; ?>
      <p class="bh__upd"><span class="dot"></span><?= $e(strtr($t['updated_at'], ['{time}' => $view->time($checked)])) ?></p>
    </div>
  </section>

  <div class="wrap bk">
    <form class="cv" id="cv" onsubmit="return false">
      <label class="cv__f"><span><?= $ru ? 'Сумма' : 'Miqdor' ?></span><input id="cv-a" type="text" inputmode="decimal" autocomplete="off" value="<?= $amt ?>"></label>
      <label class="cv__f"><span><?= $ru ? 'Валюта' : 'Valyuta' ?></span>
        <select id="cv-c"><?php foreach (array_keys(CV_AMOUNTS) as $k): ?><option value="<?= $k ?>"<?= $k === $ccy ? ' selected' : '' ?>><?= $k ?> — <?= $e($t['ccy_names'][$k]) ?></option><?php endforeach; ?></select></label>
      <div class="cv__out">
        <div><span><?= $ru ? 'По курсу ЦБ' : 'MB kursi bo‘yicha' ?></span><b id="cv-cbu"><?= $cbu ? $money($amt * $cbu) : '—' ?></b><em><?= $sum ?></em></div>
        <div><span><?= $ru ? 'Купить в банке от' : 'Bankda sotib olish' ?></span><b id="cv-buy" class="c-blue"><?= $bs ? $money($amt * $bs['sell']) : '—' ?></b><em id="cv-buy-b"><?= $e($bs['name'] ?? '') ?></em></div>
        <div><span><?= $ru ? 'Продать в банке до' : 'Bankka sotish' ?></span><b id="cv-sell" class="c-green"><?= $bb ? $money($amt * $bb['buy']) : '—' ?></b><em id="cv-sell-b"><?= $e($bb['name'] ?? '') ?></em></div>
      </div>
    </form>

    <section class="bk__sec">
      <h2 id="cv-h"><?= $ru ? "$L в каждом банке" : "Har bir bankda $L" ?></h2>
      <div class="bt bt--cv m-cut m-cut--t" role="table" id="cv-t">
        <div class="bt__h" role="row"><span role="columnheader"><?= $e($t['col_bank']) ?></span><span role="columnheader"><?= $ru ? 'Вы заплатите' : 'Siz to‘laysiz' ?></span><span role="columnheader"><?= $ru ? 'Вы получите' : 'Siz olasiz' ?></span></div>
        <?php foreach ($sellers as $r): ?>
        <a class="bt__r" role="row" href="<?= $pre ?>bank/<?= $r['slug'] ?>/"><span role="cell"><?= $e($r['name']) ?></span><span role="cell" class="num"><?= $money($amt * $r['sell']) ?></span><span role="cell" class="num"><?= $r['buy'] !== null ? $money($amt * $r['buy']) : '—' ?></span></a>
        <?php endforeach; ?>
      </div>
      <button type="button" class="m-more" data-cut="cv-t"><?= $e(str_replace('{n}', (string) count($sellers), $t['show_all'])) ?></button>
      <p class="bk__note"><?= $ru ? 'Сумма в сумах при наличном обмене в отделении, по курсу банка на ' : 'Filialda naqd almashtirishda so‘mdagi summa, bank kursi bo‘yicha: ' ?><?= $e($view->time($checked)) ?>.</p>
    </section>
    <?= kt_tg_band($tg, $lang, 'converter') ?>

    <nav class="bk__sec bk__all" aria-label="<?= $ru ? 'Популярные суммы' : 'Ommabop summalar' ?>">
      <h2><?= $ru ? 'Популярные суммы' : 'Ommabop summalar' ?></h2>
      <div class="bk__grid m-cut" id="cv-pop">
        <?php foreach (CV_AMOUNTS as $k => $list) foreach ($list as $a): if ($a === $amount && $k === $CV_CCY) continue; ?><a href="<?= $pre ?>konverter/<?= $a ?>-<?= strtolower($k) ?>/"><?= $e($ru ? $label($a, $k) . ' в сумах' : $label($a, $k) . ' necha so‘m') ?></a><?php endforeach; ?>
      </div>
      <button type="button" class="m-more" data-cut="cv-pop"><?= $ru ? 'Все суммы' : 'Barcha summalar' ?></button>
    </nav>

    <?php if ($faq): ?>
    <section class="bk__sec">
      <h2><?= $e($t['faq_title']) ?></h2>
      <div class="faq__list">
        <?php foreach ($faq as $i => [$q, $a]): ?>
        <details class="faq__item"<?= $i === 0 ? ' open' : '' ?>><summary><?= $e($q) ?></summary><p><?= $e($a) ?></p></details>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>
  </div>
</main>

<footer class="ifoot"><div class="wrap ifoot__in">
  <a class="kt-logo kt-logo--dark" href="<?= $pre ?>" aria-label="KursToday"><?= kt_logo() ?></a>
  <nav>
    <?php foreach ($config['currencies'] as $k): ?><a href="<?= $pre . strtolower($k) ?>/"><?= $k ?></a><?php endforeach; ?>
    <a href="<?= $pre ?>bank/"><?= $e($t['all_banks']) ?></a>
    <a href="<?= $pre ?>arxiv/"><?= $ru ? 'Архив' : 'Arxiv' ?></a>
    <a href="<?= $pre ?>informer/"><?= $ru ? 'Информер для сайта' : 'Sayt uchun informer' ?></a>
    <a href="<?= $pre ?>about/"><?= $ru ? 'О проекте' : 'Loyiha haqida' ?></a>
  </nav>
  <p>© <?= date('Y') ?> kurstoday.uz</p>
</div></footer>
<script>
(function () {
  var D = <?= json_encode($js, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>, ru = D.lang === 'ru', pre = ru ? '/ru/' : '/';
  var $ = function (id) { return document.getElementById(id); };
  var money = function (v) { return Math.round(v).toLocaleString('ru-RU').replace(/\s/g, '\u00a0'); };
  var esc = function (s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
  function run() {
    var a = parseFloat(($('cv-a').value || '').replace(/\s/g, '').replace(',', '.')) || 0, c = $('cv-c').value, R = D.r[c] || { b: [] };
    var s = R.b.filter(function (b) { return b[3] != null; }).sort(function (x, y) { return x[3] - y[3]; });
    var bu = R.b.filter(function (b) { return b[2] != null; }).sort(function (x, y) { return y[2] - x[2]; });
    var A = (a % 1 ? a : money(a)) + ' ' + c; $('cv-h').textContent = ru ? A + ' в каждом банке' : 'Har bir bankda ' + A;
    $('cv-cbu').textContent = R.c ? money(a * R.c) : '—';
    $('cv-buy').textContent = s[0] ? money(a * s[0][3]) : '—'; $('cv-buy-b').textContent = s[0] ? s[0][1] : '';
    $('cv-sell').textContent = bu[0] ? money(a * bu[0][2]) : '—'; $('cv-sell-b').textContent = bu[0] ? bu[0][1] : '';
    var t = $('cv-t'), h = t.firstElementChild.outerHTML;
    t.innerHTML = h + s.map(function (b) { return '<a class="bt__r" role="row" href="' + pre + 'bank/' + b[0] + '/"><span role="cell">' + esc(b[1]) + '</span><span role="cell" class="num">' + money(a * b[3]) + '</span><span role="cell" class="num">' + (b[2] != null ? money(a * b[2]) : '—') + '</span></a>'; }).join('');
  }
  document.addEventListener('click', function (e) { var b = e.target.closest('.m-more'); if (!b) return; $(b.dataset.cut).classList.add('is-open'); b.remove(); });
  if (matchMedia('(max-width: 600px)').matches) document.querySelectorAll('.faq__item[open]').forEach(function (d) { d.open = false; });
  $('cv-a').addEventListener('input', run); $('cv-c').addEventListener('change', run);
  if (!navigator.sendBeacon || /bot|headless/i.test(navigator.userAgent)) return;
  var sid = '', n = 1, ref = '';
  try { sid = sessionStorage.getItem('kt_sid') || ''; if (!sid) { sid = Math.random().toString(36).slice(2, 12); sessionStorage.setItem('kt_sid', sid); n = (+localStorage.getItem('kt_visits') || 0) + 1; localStorage.setItem('kt_visits', n); } else n = +localStorage.getItem('kt_visits') || 1; } catch (e) {}
  try { ref = document.referrer ? new URL(document.referrer).hostname : ''; } catch (e) {}
  navigator.sendBeacon('/api/track.php', new Blob([JSON.stringify({ v: 1, p: location.pathname, l: D.lang, d: matchMedia('(max-width: 760px)').matches ? 'm' : 'd', r: ref, e: [], s: sid,
    ru: document.referrer.slice(0, 300), u: location.search.slice(1, 400), n: n, sc: screen.width + 'x' + screen.height })], { type: 'application/json' }));
})();
</script>
<?= Support::tag($config, $ru) ?></body>
</html>

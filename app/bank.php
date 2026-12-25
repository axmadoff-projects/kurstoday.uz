<?php
/**
 * Bank pages: /bank/ (all banks) and /bank/{slug}/ (one bank), in uz and /ru/.
 * index.php sets $BANK_SLUG (null for the list) and $ru before including this file.
 */
declare(strict_types=1);
require_once __DIR__ . '/Support.php';

require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/View.php';
require_once __DIR__ . '/Site.php';
require_once __DIR__ . '/BankSites.php';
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
$fmt = fn(?float $v) => $v === null ? '—' : $view->rate($v);
$sum = $ru ? 'сум' : 'so‘m';
$tz = new DateTimeZone('Asia/Tashkent');
$todayIso = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
$dateShort = preg_replace('/,? \d{4}$/', '', $view->dateLong($todayIso));
$checked = $data['checked'] ?? null;
$timeT = $checked ? (new DateTimeImmutable($checked))->setTimezone($tz)->format('H:i') : '';
$ccys = $view->bankCurrencies();

// Every bank with at least one plausible quote, by slug.
$all = [];
foreach ($ccys as $c) {
    foreach ($view->banks($c) as $b) {
        $all[$b['slug']] ??= $b['name'];
    }
}
uksort($all, fn($a, $b) => strnatcasecmp($all[$a], $all[$b]));

$slug = $BANK_SLUG ?? null;
if ($slug !== null && !isset($all[$slug])) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex');
    require __DIR__ . '/404.php';
    exit;
}
$path = fn(bool $r) => ($r ? '/ru/' : '/') . 'bank/' . ($slug !== null ? $slug . '/' : '');
$canon = $site . $path($ru);

/** Rank of a bank for one currency: by sell (lower is better) and by buy (higher is better). */
$rankOf = function (string $ccy, string $slug) use ($view): array {
    $rows = $view->banks($ccy);
    $sells = array_values(array_filter($rows, fn($r) => $r['sell'] !== null));
    $buys = array_values(array_filter($rows, fn($r) => $r['buy'] !== null));
    usort($sells, fn($a, $b) => $a['sell'] <=> $b['sell']);
    usort($buys, fn($a, $b) => $b['buy'] <=> $a['buy']);
    $me = current(array_filter($rows, fn($r) => $r['slug'] === $slug)) ?: null;
    $rs = $me && $me['sell'] !== null ? 1 + count(array_filter($sells, fn($r) => $r['sell'] < $me['sell'])) : null;
    $rb = $me && $me['buy'] !== null ? 1 + count(array_filter($buys, fn($r) => $r['buy'] > $me['buy'])) : null;
    return ['me' => $me, 'rs' => $rs, 'rb' => $rb, 'ns' => count($sells), 'nb' => count($buys), 'sells' => $sells, 'buys' => $buys];
};
$cbuRate = function (string $ccy) use ($view): ?float {
    $c = $view->cbu()[$ccy] ?? null;
    return $c ? $c['rate'] / max(1, $c['nominal']) : null;
};

$ld = ['@context' => 'https://schema.org', '@graph' => []];
$crumbs = [[$ru ? 'Курсы валют' : 'Valyuta kurslari', $site . $pre], [$ru ? 'Банки' : 'Banklar', $site . $pre . 'bank/']];

if ($slug === null) {
    // ---------- All banks ----------
    $n = count($all);
    $title = $ru ? 'Курсы валют во всех банках Узбекистана | KursToday' : 'O‘zbekiston banklarida valyuta kurslari | KursToday';
    $desc = $ru ? "Курс доллара, евро и рубля в $n банках Узбекистана на $dateShort: покупка и продажа в каждом банке. Обновление каждые 30 минут."
                : "$dateShort: $n ta bankda dollar, yevro va rubl kursi — har bir bankda sotib olish va sotish. Har 30 daqiqada yangilanadi.";
    $h1 = $ru ? 'Курсы валют в банках Узбекистана' : 'O‘zbekiston banklarida valyuta kurslari';
    $lead = $ru ? "Курсы покупки и продажи доллара в $n банках на $dateShort. Откройте банк, чтобы увидеть все валюты, историю курса и сравнение с другими банками."
                : "$dateShort holatiga $n ta bankda dollar sotib olish va sotish kurslari. Barcha valyutalar, kurs tarixi va boshqa banklar bilan solishtirish uchun bankni oching.";
    $usd = [];
    foreach ($view->banks('USD') as $b) $usd[$b['slug']] = $b;
} else {
    // ---------- One bank ----------
    $name = $all[$slug];
    $R = [];
    foreach ($ccys as $c) {
        $r = $rankOf($c, $slug);
        if ($r['me']) $R[$c] = $r;
    }
    $main = isset($R['USD']) ? 'USD' : array_key_first($R);
    $m = $R[$main];
    $gen = $t['ccy_gen'][$main] ?? $main;
    $n = $m['ns'];
    // Short names for titles where the full one reads badly after a preposition.
    $short = ['nbu' => $ru ? 'НБУ' : 'NBU'][$slug] ?? $name;
    $title = $ru ? "Курс {$gen} в $short сегодня, $dateShort | KursToday" : "$short {$gen} kursi bugun, $dateShort | KursToday";
    if (mb_strlen($title) > 60) { // long bank names: drop the date rather than cut the title
        $title = $ru ? "Курс {$gen} в $short сегодня | KursToday" : "$short {$gen} kursi bugun | KursToday";
    }
    $desc = $ru ? "Курс доллара, евро и рубля в $name на $dateShort: покупка и продажа. Сравнение с " . count($all) . " банками и курсом ЦБ, обновление каждые 30 минут."
                : "$dateShort: {$name}’da dollar, yevro va rubl kursi — sotib olish va sotish. " . count($all) . " ta bank va MB kursi bilan solishtiring, har 30 daqiqada yangilanadi.";
    $h1 = $ru ? "Курсы валют в $short сегодня" : "$short valyuta kurslari bugun";
    $me = $m['me'];
    $cb = $cbuRate($main);
    $lead = $ru
        ? "Сегодня, $dateShort, $name продаёт {$t['ccy_acc'][$main]} по {$fmt($me['sell'])} сум и покупает по {$fmt($me['buy'])} сум."
          . ($m['rs'] ? " По курсу продажи это {$m['rs']}-е место из {$m['ns']} банков." : '') . ($cb ? ' Курс ЦБ: ' . $view->num($cb, 2) . ' сум.' : '')
        : "Bugun, $dateShort, $name {$gen}ni {$fmt($me['sell'])} so‘mga sotadi va {$fmt($me['buy'])} so‘mga sotib oladi."
          . ($m['rs'] ? " Sotish kursi bo‘yicha bu {$m['ns']} ta bank orasida {$m['rs']}-o‘rin." : '') . ($cb ? ' MB kursi: ' . $view->num($cb, 2) . ' so‘m.' : '');
    $crumbs[] = [$name, $canon];

    // Daily closing quotes from the bank's history (main currency), newest first.
    $hist = ($store->load('bank_history') ?? [])[$main][$slug] ?? [];
    $days = [];
    foreach ($hist as [$ts, $hb, $hs]) {
        $days[(new DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('Y-m-d')] = [(float) $hb, (float) $hs];
    }
    if ($days) {
        // Carry the last known quote over days without a change, up to today.
        $first = array_key_first($days);
        $d = new DateTimeImmutable($first, $tz);
        $last = null;
        $filled = [];
        while ($d->format('Y-m-d') <= $todayIso) {
            $k = $d->format('Y-m-d');
            $last = $days[$k] ?? $last;
            $filled[$k] = $last;
            $d = $d->modify('+1 day');
        }
        $days = array_slice(array_reverse($filled, true), 0, 10, true);
    }

    // Branch count, if the map data is there.
    $branches = 0;
    $bf = $config['storage'] . '/branches.json';
    if (is_file($bf)) {
        $bj = json_decode((string) file_get_contents($bf), true);
        foreach (($bj['items'] ?? $bj) as $x) if (is_array($x) && ($x['slug'] ?? '') === $slug) $branches++;
    }
    $siteUrl = isset(BankSites::SITES[$slug]) ? 'https://' . parse_url(BankSites::SITES[$slug]['url'], PHP_URL_HOST) . '/' : null;

    $best = $m['sells'][0] ?? null;
    $faq = $ru ? [
        ["Какой курс доллара в $name сегодня?", isset($R['USD']) ? "На $timeT $name продаёт доллар по {$fmt($R['USD']['me']['sell'])} сум и покупает по {$fmt($R['USD']['me']['buy'])} сум." : "Сейчас $name не публикует курс доллара."],
        ["Выгодно ли менять валюту в $name?", $m['rs'] && $best ? "По курсу продажи {$gen} $name на {$m['rs']}-м месте из {$m['ns']} банков. Дешевле всего сейчас продаёт {$best['name']} — {$fmt($best['sell'])} сум." : 'Сравните курс с другими банками в таблице на главной.'],
        ["Как часто обновляется курс $name?", 'KursToday проверяет курс каждые 30 минут' . ($siteUrl ? ' на официальном сайте банка' : '') . '. Перед обменом уточните курс в отделении или приложении банка.'],
    ] : [
        ["{$name}’da bugun dollar kursi qancha?", isset($R['USD']) ? "$timeT holatiga ko‘ra $name dollarni {$fmt($R['USD']['me']['sell'])} so‘mga sotadi va {$fmt($R['USD']['me']['buy'])} so‘mga sotib oladi." : "Hozir $name dollar kursini e’lon qilmayapti."],
        ["{$name}’da valyuta almashtirish foydalimi?", $m['rs'] && $best ? "{$gen} sotish kursi bo‘yicha $name {$m['ns']} ta bank orasida {$m['rs']}-o‘rinda. Hozir eng arzon {$best['name']} sotadi — {$fmt($best['sell'])} so‘m." : 'Kursni bosh sahifadagi jadvalda boshqa banklar bilan solishtiring.'],
        ["$name kursi qanchalik tez-tez yangilanadi?", 'KursToday kursni har 30 daqiqada' . ($siteUrl ? ' bankning rasmiy saytidan' : '') . ' tekshiradi. Almashtirishdan oldin kursni bank filiali yoki ilovasida aniqlang.'],
    ];

    $provider = ['@type' => 'BankOrCreditUnion', 'name' => $name] + ($siteUrl ? ['url' => $siteUrl] : []);
    foreach ($R as $c => $r) {
        foreach (['buy', 'sell'] as $side) {
            if ($r['me'][$side] === null) continue;
            $ld['@graph'][] = ['@type' => 'ExchangeRateSpecification', 'name' => "$name $c " . ($side === 'buy' ? ($ru ? 'покупка' : 'sotib olish') : ($ru ? 'продажа' : 'sotish')),
                'currency' => $c, 'currentExchangeRate' => ['@type' => 'UnitPriceSpecification', 'price' => $r['me'][$side], 'priceCurrency' => 'UZS'], 'provider' => $provider];
        }
    }
    $ld['@graph'][] = ['@type' => 'FAQPage', 'mainEntity' => array_map(fn($q) => ['@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $q[1]]], $faq)];
}
$ld['@graph'][] = ['@type' => 'WebPage', '@id' => $canon, 'url' => $canon, 'name' => $title, 'description' => $desc, 'inLanguage' => $lang,
    'isPartOf' => ['@type' => 'WebSite', 'url' => $site . '/', 'name' => 'KursToday'], 'dateModified' => $checked];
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
      <p class="bh__lead m-sr"><?= $e($lead) ?></p>
      <p class="bh__upd"><span class="dot"></span><?= $e(strtr($t['updated_at'], ['{time}' => $view->time($checked)])) ?></p>
    </div>
  </section>

  <div class="wrap bk">
<?php if ($slug === null): ?>
    <section class="bk__sec">
      <h2><?= $ru ? 'Курс доллара во всех банках' : 'Barcha banklarda dollar kursi' ?></h2>
      <div class="bt m-cut m-cut--t" role="table" id="bk-list">
        <div class="bt__h" role="row"><span role="columnheader"><?= $e($t['col_bank']) ?></span><span role="columnheader"><?= $e($t['col_buy']) ?>, USD</span><span role="columnheader"><?= $e($t['col_sell']) ?>, USD</span></div>
        <?php foreach ($all as $s => $nm): $u = $usd[$s] ?? null; ?>
        <a class="bt__r" role="row" href="<?= $pre ?>bank/<?= $s ?>/"><span role="cell"><?= $e($nm) ?></span><span role="cell" class="num"><?= $fmt($u['buy'] ?? null) ?></span><span role="cell" class="num"><?= $fmt($u['sell'] ?? null) ?></span></a>
        <?php endforeach; ?>
      </div>
      <button type="button" class="m-more" data-cut="bk-list"><?= $e(str_replace('{n}', (string) count($all), $t['show_all'])) ?></button>
    </section>
<?php else: ?>
    <ul class="ist bk__kpi">
      <li><b><?= $fmt($me['sell']) ?></b><span><?= $e($t['col_sell']) ?> <?= $main ?>, <?= $sum ?></span></li>
      <li><b><?= $fmt($me['buy']) ?></b><span><?= $e($t['col_buy']) ?> <?= $main ?>, <?= $sum ?></span></li>
      <li><b><?= $m['rs'] ? $m['rs'] . ' / ' . $m['ns'] : '—' ?></b><span><?= $ru ? 'место по курсу продажи' : 'sotish kursi bo‘yicha o‘rin' ?></span></li>
      <li><b><?= $cb ? $view->num($cb, 2) : '—' ?></b><span><?= $ru ? 'курс ЦБ' : 'MB kursi' ?>, <?= $sum ?></span></li>
    </ul>

    <section class="bk__sec">
      <h2><?= $ru ? "Курсы всех валют в $name" : "{$name}’da barcha valyutalar kursi" ?></h2>
      <div class="bt bt--5" role="table">
        <div class="bt__h" role="row"><span role="columnheader"><?= $ru ? 'Валюта' : 'Valyuta' ?></span><span role="columnheader"><?= $e($t['col_buy']) ?></span><span role="columnheader"><?= $e($t['col_sell']) ?></span><span role="columnheader"><?= $ru ? 'Лучшая продажа' : 'Eng arzon sotish' ?></span><span role="columnheader"><?= $ru ? 'ЦБ' : 'MB' ?></span></div>
        <?php foreach ($R as $c => $r): $bs = $r['sells'][0] ?? null; $cr = $cbuRate($c); ?>
        <div class="bt__r" role="row">
          <span role="cell"><a href="<?= $pre . strtolower($c) ?>/"><b><?= $c ?></b> <?= $e($t['ccy_names'][$c] ?? '') ?></a></span>
          <span role="cell" class="num"><?= $fmt($r['me']['buy']) ?></span>
          <span role="cell" class="num<?= $bs && $r['me']['sell'] !== null && $r['me']['sell'] <= $bs['sell'] ? ' is-best' : '' ?>"><?= $fmt($r['me']['sell']) ?></span>
          <span role="cell" class="num muted"><?= $bs ? $fmt($bs['sell']) . ' · ' . $e($bs['name']) : '—' ?></span>
          <span role="cell" class="num muted"><?= $cr ? $view->num($cr, 2) : '—' ?></span>
        </div>
        <?php endforeach; ?>
      </div>
      <p class="bk__note"><?= $ru ? 'Курсы для наличного обмена в отделениях.' : 'Filiallarda naqd almashtirish kurslari.' ?>
        <?php if ($siteUrl): ?><?= $ru ? 'Источник: официальный сайт' : 'Manba: rasmiy sayt' ?> <a href="<?= $e($siteUrl) ?>" target="_blank" rel="noopener nofollow"><?= $e(parse_url($siteUrl, PHP_URL_HOST)) ?></a>.<?php endif; ?></p>
    </section>

    <?php if (count($days) > 1): ?>
    <section class="bk__sec">
      <h2><?= $ru ? "Как менялся курс {$gen} в $name" : "{$name}’da {$gen} kursi qanday o‘zgardi" ?></h2>
      <div class="bt bt--4" role="table">
        <div class="bt__h" role="row"><span role="columnheader"><?= $ru ? 'Дата' : 'Sana' ?></span><span role="columnheader"><?= $e($t['col_buy']) ?></span><span role="columnheader"><?= $e($t['col_sell']) ?></span><span role="columnheader"><?= $ru ? 'Изменение продажи' : 'Sotish o‘zgarishi' ?></span></div>
        <?php $keys = array_keys($days); foreach ($keys as $i => $k): [$db, $ds] = $days[$k]; $prev = $days[$keys[$i + 1] ?? ''] ?? null; $ch = $prev ? $ds - $prev[1] : null; ?>
        <div class="bt__r" role="row"><span role="cell"><?= $e(preg_replace('/,? \d{4}$/', '', $view->dateLong($k))) ?></span><span role="cell" class="num"><?= $fmt($db) ?></span><span role="cell" class="num"><?= $fmt($ds) ?></span><span role="cell" class="num <?= $ch > 0 ? 'up' : ($ch < 0 ? 'down' : 'muted') ?>"><?= $ch === null ? '—' : ($ch > 0 ? '+' : ($ch < 0 ? '−' : '')) . $view->rate(abs($ch)) ?></span></div>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>

    <section class="bk__sec">
      <h2><?= $ru ? "Где дешевле купить {$t['ccy_acc'][$main]} сегодня" : "Bugun {$gen}ni qayerda arzonroq sotib olish mumkin" ?></h2>
      <ol class="bk__top">
        <?php foreach (array_slice($m['sells'], 0, 5) as $i => $r): ?>
        <li<?= $r['slug'] === $slug ? ' class="is-me"' : '' ?>><span class="bk__n"><?= $i + 1 ?></span><a href="<?= $pre ?>bank/<?= $r['slug'] ?>/"><?= $e($r['name']) ?></a><b class="num"><?= $fmt($r['sell']) ?> <?= $sum ?></b></li>
        <?php endforeach; ?>
      </ol>
      <p class="bk__links"><a class="ib ib--main" href="<?= $pre . strtolower($main) ?>/"><?= $ru ? "Все банки: курс {$gen}" : "Barcha banklar: {$gen} kursi" ?></a>
        <?php if ($branches): ?><a class="ib" href="<?= $pre ?>#map"><?= $ru ? "Отделения на карте: $branches" : "Xaritada filiallar: $branches" ?></a><?php endif; ?></p>
    </section>

    <section class="bk__sec">
      <h2><?= $e($t['faq_title']) ?></h2>
      <div class="faq__list">
        <?php foreach ($faq as $i => [$q, $a]): ?>
        <details class="faq__item"<?= $i === 0 ? ' open' : '' ?>><summary><?= $e($q) ?></summary><p><?= $e($a) ?></p></details>
        <?php endforeach; ?>
      </div>
    </section>
<?php endif; ?>

    <?= kt_tg_band($tg, $lang, 'bank') ?>

    <nav class="bk__sec bk__all" aria-label="<?= $ru ? 'Все банки' : 'Barcha banklar' ?>">
      <h2><?= $slug === null ? ($ru ? 'Банки по алфавиту' : 'Banklar alifbo bo‘yicha') : ($ru ? 'Курсы в других банках' : 'Boshqa banklarda kurslar') ?></h2>
      <div class="bk__grid m-cut" id="bk-all">
        <?php foreach ($all as $s => $nm): if ($s === $slug) continue; ?><a href="<?= $pre ?>bank/<?= $s ?>/"><?= $e($nm) ?></a><?php endforeach; ?>
      </div>
      <button type="button" class="m-more" data-cut="bk-all"><?= $e(str_replace('{n}', (string) count($all), $t['show_all'])) ?></button>
    </nav>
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
(function () { // mobile: "show all" buttons open cut lists; FAQ starts closed
  document.addEventListener('click', function (e) { var b = e.target.closest('.m-more'); if (!b) return; document.getElementById(b.dataset.cut).classList.add('is-open'); b.remove(); });
  if (matchMedia('(max-width: 600px)').matches) document.querySelectorAll('.faq__item[open]').forEach(function (d) { d.open = false; });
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

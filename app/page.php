<?php
require_once __DIR__ . '/Support.php';
require_once __DIR__ . '/logo.php';
require_once __DIR__ . '/Site.php';
/** @var View $view */
$t = $view->t;
$cbu = $view->cbu();
$ccys = $view->bankCurrencies();
$first = $view->pageCcy && in_array($view->pageCcy, $ccys, true) ? $view->pageCcy : ($ccys[0] ?? 'USD');
$today = $view->data['cbu']['USD']['date'] ?? date('Y-m-d');
$site = rtrim($view->config['site_url'], '/');
$nBanks = $view->bankCount();
$flagCodes = ['USD' => 'us', 'EUR' => 'eu', 'RUB' => 'ru', 'GBP' => 'gb', 'KZT' => 'kz', 'CNY' => 'cn', 'UZS' => 'uz'];
// Image flags: emoji flags show as letters ("EU", "KZ") on Windows.
$flag = fn(string $code, string $cls = 'flag') => isset($flagCodes[$code])
    ? '<img class="' . $cls . '" src="/assets/flags/' . $flagCodes[$code] . '.svg" alt="" width="20" height="14">' : '';
$asset = fn(string $f) => '/assets/' . $f . '?v=' . filemtime(__DIR__ . '/../assets/' . $f);
$initial = $view->banksBySell($first);
$S = array_merge(Site::defaults(), $view->config['settings'] ?? []);
$S['blocks'] = Site::normaliseBlocks($S['blocks']);
$blocks = Site::visibleBlocks($S);
$navKey = ['banks' => 'nav_banks', 'map' => 'map_title', 'cbu' => 'nav_cbu', 'spread' => 'nav_ai', 'faq' => 'faq_title'];
$B = [];
// ---------- answer block, FAQ and structured data (server-rendered for search engines) ----------
$fmtR = fn(?float $v) => $v === null ? '—' : $view->rate($v);
$lc = fn(string $s) => mb_strtolower($s);
$checkedAt = $view->data['checked'] ?? null;
$timeT = $checkedAt ? (new DateTimeImmutable($checkedAt))->setTimezone(new DateTimeZone('Asia/Tashkent'))->format('H:i') : '';
$todayT = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tashkent')))->format('Y-m-d');
$dateShort = preg_replace('/,? \d{4}$/', '', $view->dateLong($todayT));
$ccyVars = function (string $code) use ($view, $t, $fmtR, $timeT, $dateShort) {
    $sm = $view->summary($code);
    if (!$sm || $sm['sell'] === null || $sm['buy'] === null) {
        return null;
    }
    return ['name' => $t['ccy_names'][$code] ?? $code, 'gen' => $t['ccy_gen'][$code] ?? $code, 'gen_acc' => $t['ccy_acc'][$code] ?? ($t['ccy_gen'][$code] ?? $code),
        'sbank' => $sm['sbank'], 'sbank_in' => $sm['sbank'], 'sell' => $fmtR($sm['sell']), 'bbank' => $sm['bbank'], 'bbank_in' => $sm['bbank'], 'buy' => $fmtR($sm['buy']),
        'cbu' => $sm['cbu'] ? $view->num($sm['cbu'], 2) : '—', 'avg' => $sm['avg'] !== null ? $view->num($sm['avg'], 2) : null,
        'time' => $timeT, 'date' => $dateShort, 'n' => (string) $view->bankCount(), 'raw' => $sm];
};
$items = [];
foreach (array_slice($ccys, 0, 3) as $code) {
    if ($v = $ccyVars($code)) {
        $items[] = $view->tr('ans_item', ['name' => $lc($v['name']), 'bank' => $v['sbank'], 'rate' => $v['sell']]);
    }
}
$homeVars = ['list' => implode('; ', $items), 'date' => $dateShort, 'n' => (string) $view->bankCount(), 'time' => $timeT];
$pv = $view->pageCcy ? $ccyVars($view->pageCcy) : null;
$usdV = $ccyVars('USD');
$answer = $pv ? $view->tr('ans_ccy', $pv) : ($items ? $view->tr('ans_home', $homeVars) : '');
$fv = $pv ?? $usdV;
$faq = [];
if ($view->data) {
    $faq[] = $pv ? [$view->tr('faq_q1', $pv), $view->tr('faq_a1', $pv)] : [$t['faq_q1h'], $view->tr('faq_a1h', $homeVars)];
    if ($fv) {
        $faq[] = [$t['faq_q2'], $view->tr('faq_a2', $fv) . ($pv && $pv['avg'] !== null ? $view->tr('faq_a2avg', $pv) : '')];
    }
    if ($fv) {
        $fcode = $pv ? $view->pageCcy : 'USD';
        $raw = $fv['raw'];
        $faq[] = [$view->tr('faq_q5', $fv), $view->tr('faq_a5', $fv)];
        if ($raw['wsell'] !== null && $raw['sell'] !== null && $raw['wsell'] > $raw['sell']) {
            [$kMul, $kTxt] = $t['ccy_k'][$fcode] ?? [1000, '1 000'];
            $gap = $raw['wsell'] - $raw['sell'];
            $faq[] = [$t['faq_q6'], $view->tr('faq_a6', $fv + ['wsell' => $fmtR($raw['wsell']), 'gap' => $view->num($gap, fmod($gap, 1.0) == 0.0 ? 0 : 2),
                'gapk' => $view->num($gap * $kMul), 'k' => $kTxt, 'name_l' => $lc($fv['name'])])];
        }
        $nx = $view->cbuNext()[$fcode] ?? null;
        $now = $cbu[$fcode] ?? null;
        if ($nx && $now) {
            $nr = $nx['rate'] / max(1, $nx['nominal']);
            $d = round($nr - $now['rate'] / max(1, $now['nominal']), 2);
            $faq[] = [$t['faq_q7'], $view->tr('faq_a7', $fv + ['ndate' => preg_replace('/,? \d{4}$/', '', $view->dateLong($nx['date'])),
                'nrate' => $view->num($nr, 2), 'ndiff' => ($d > 0 ? '+' : ($d < 0 ? '−' : '')) . $view->num(abs($d), 2), 'name_l' => $lc($fv['name'])])];
        } else {
            $faq[] = [$t['faq_q7'], $t['faq_a7none']];
        }
    }
    $faq[] = [$t['faq_q3'], $t['faq_a3']];
    $faq[] = [$t['faq_q4'], $t['faq_a4']];
    $faq[] = [$t['faq_q8'], $t['faq_a8']];
    $faq[] = [$t['faq_q9'], $t['faq_a9'], ($view->lang === 'ru' ? '/ru' : '') . '/arxiv/'];
}
$pageUrl = $site . $view->url($view->lang);
$homeUrl = $site . $view->url($view->lang, '');
$ld = ['@context' => 'https://schema.org', '@graph' => [
    ['@type' => 'Organization', '@id' => $site . '/#org', 'name' => 'KursToday', 'url' => $site . '/', 'logo' => $site . '/logo/icon-512.png']
        + (!empty($S['telegram_url']) ? ['sameAs' => [$S['telegram_url']]] : []),
    ['@type' => 'WebSite', '@id' => $site . '/#site', 'name' => 'KursToday', 'url' => $site . '/', 'inLanguage' => ['uz', 'ru'], 'publisher' => ['@id' => $site . '/#org']],
    ['@type' => 'WebPage', '@id' => $pageUrl . '#page', 'url' => $pageUrl, 'name' => $view->meta('title'), 'description' => $view->meta('description'),
        'inLanguage' => $view->lang, 'isPartOf' => ['@id' => $site . '/#site']] + ($checkedAt ? ['dateModified' => $checkedAt] : []),
]];
if ($view->pageCcy) {
    $ld['@graph'][] = ['@type' => 'BreadcrumbList', 'itemListElement' => [
        ['@type' => 'ListItem', 'position' => 1, 'name' => 'KursToday', 'item' => $homeUrl],
        ['@type' => 'ListItem', 'position' => 2, 'name' => $view->meta('h1'), 'item' => $pageUrl]]];
}
foreach ($view->pageCcy ? [$view->pageCcy] : array_slice($ccys, 0, 3) as $code) {
    if (isset($cbu[$code])) {
        $ld['@graph'][] = ['@type' => 'ExchangeRateSpecification', 'currency' => $code,
            'currentExchangeRate' => ['@type' => 'UnitPriceSpecification', 'price' => round($cbu[$code]['rate'] / max(1, $cbu[$code]['nominal']), 4), 'priceCurrency' => 'UZS'],
            'name' => $view->lang === 'ru' ? 'Курс ЦБ Республики Узбекистан' : 'O‘zbekiston Respublikasi Markaziy banki kursi'];
    }
}
if ($faq && in_array('faq', $blocks, true)) {
    $ld['@graph'][] = ['@type' => 'FAQPage', 'mainEntity' => array_map(fn($q) => ['@type' => 'Question', 'name' => $q[0],
        'acceptedAnswer' => ['@type' => 'Answer', 'text' => $q[1]]], $faq)];
}
$ogImg = $site . '/assets/og-' . $view->lang . '.jpg';
$notice = !empty($S['notice_on']) ? trim((string) ($S['notice_' . $view->lang] ?? '')) : '';
?><!DOCTYPE html>
<html lang="<?= $t['html_lang'] ?>"<?= $t['html_lang'] === 'uz' ? ' translate="no"' : '' ?>>
<head>
<meta charset="utf-8"><?= $t['html_lang'] === 'uz' ? '<meta name="google" content="notranslate">' : '' ?>
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $view->e($view->meta('title')) ?></title>
<meta name="description" content="<?= $view->e($view->meta('description')) ?>">
<meta name="google-site-verification" content="gsWF2zDxVTYtWdICdcXZ5HaumfnlNgP7dCVwsandZ60">
<meta name="yandex-verification" content="8f08d0e77e8f781b">
<link rel="canonical" href="<?= $site . $view->url($view->lang) ?>">
<link rel="alternate" hreflang="uz" href="<?= $site . $view->url('uz') ?>">
<link rel="alternate" hreflang="ru" href="<?= $site . $view->url('ru') ?>">
<link rel="alternate" hreflang="x-default" href="<?= $site . $view->url('uz') ?>">
<meta property="og:title" content="<?= $view->e($view->meta('title')) ?>">
<meta property="og:description" content="<?= $view->e($view->meta('description')) ?>">
<meta property="og:type" content="website">
<meta property="og:url" content="<?= $site . $view->url($view->lang) ?>">
<meta property="og:site_name" content="KursToday">
<meta property="og:locale" content="<?= $view->lang === 'ru' ? 'ru_RU' : 'uz_UZ' ?>">
<meta property="og:image" content="<?= $ogImg ?>">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:image" content="<?= $ogImg ?>">
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<meta name="theme-color" content="#1652f0">
<link rel="icon" type="image/svg+xml" href="/logo/favicon.svg">
<link rel="icon" type="image/png" sizes="32x32" href="/logo/favicon-32.png">
<link rel="apple-touch-icon" sizes="180x180" href="/logo/apple-touch-icon.png">
<link rel="manifest" href="/site.webmanifest">
<link rel="preload" href="/assets/fonts/manrope-<?= $view->lang === 'ru' ? 'cyrillic' : 'latin' ?>-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= $asset('style.css') ?>">
</head>
<body id="top" data-ccy="<?= $view->e($first) ?>">
<header class="top">
  <div class="wrap top__in">
    <a class="kt-logo" href="<?= $view->url($view->lang, '') ?>" aria-label="<?= $view->e($view->lang === 'ru' ? 'KursToday — главная' : 'KursToday — bosh sahifa') ?>">
      <?= kt_logo() ?>
    </a>
    <nav class="nav" aria-label="Menu">
      <?php foreach ($blocks as $id): ?><a href="#<?= $id ?>"><?= $view->e($t[$navKey[$id]]) ?></a>
      <?php endforeach; ?>
    </nav>
    <?php $tg = (string) ($S['tg'][$view->lang] ?? $S['telegram_url'] ?? ''); ?>
    <a class="tg" aria-label="Telegram" href="<?= $view->e($tg !== '' ? $tg : '#') ?>"<?= $tg !== '' ? ' target="_blank" rel="noopener"' : '' ?> data-track="telegram_header">
      <span class="tg__ic" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M21.5 4.3 2.9 11.5c-1.3.5-1.2 1.2-.2 1.5l4.8 1.5 1.8 5.6c.2.6.4.8.9.8.4 0 .6-.2.9-.5l2.4-2.3 4.9 3.6c.9.5 1.5.2 1.8-.8l3.2-15c.3-1.3-.5-1.9-1.4-1.6Zm-3.4 3.2-8.7 7.9-.3 3.4-1.5-4.8 10-6.3c.5-.3.9-.1.5.2Z" fill="currentColor"/></svg></span>
      <span class="tg__t"><?= $view->e($t['tg_cta']) ?></span><span class="tg__s"><?= $view->e($t['tg_short']) ?></span></a>
    <nav class="lang" aria-label="Language">
      <a href="<?= $view->url('uz') ?>" <?= $view->lang === 'uz' ? 'aria-current="page"' : '' ?> hreflang="uz">O‘z</a>
      <a href="<?= $view->url('ru') ?>" <?= $view->lang === 'ru' ? 'aria-current="page"' : '' ?> hreflang="ru">Рус</a>
    </nav>
  </div>
  <?php if ($cbu && !empty($S['marquee'])): ?>
  <div class="marquee" aria-label="<?= $view->e($t['cbu_title']) ?>">
    <div class="marquee__track">
      <?php for ($k = 0; $k < 2; $k++): ?>
      <ul <?= $k ? 'aria-hidden="true"' : '' ?>>
        <li class="marquee__lbl"><?= $view->e($t['cbu_on']) ?> · <?= $view->e($view->dateLong($today)) ?></li>
        <?php foreach ($view->config['cbu_cards'] as $code): if (!isset($cbu[$code])) continue; $c = $cbu[$code]; ?>
        <li><span class="ticker__code"><?= $flag($code) ?> <?= $code ?></span> <b><?= $view->num($c['rate'], 2) ?></b>
          <span class="<?= $c['diff'] > 0 ? 'up' : ($c['diff'] < 0 ? 'down' : 'flat') ?>"><?= $c['diff'] > 0 ? '▲' : ($c['diff'] < 0 ? '▼' : '•') ?> <?= $view->num(abs($c['diff']), 2) ?></span></li>
        <?php endforeach; ?>
      </ul>
      <?php endfor; ?>
    </div>
  </div>
  <?php endif; ?>
</header>
<?php if ($notice !== ''): ?>
<div class="site-note"><div class="wrap"><?= $view->e($notice) ?></div></div>
<?php endif; ?>

<main>
  <section class="hero">
    <div class="wrap hero__in">
      <div class="hero__head">
        <p class="eyebrow"><span class="dot"></span><?= $view->e(strtr($t['updated_at'], ['{time}' => $view->time($view->data['checked'] ?? null)])) ?><span class="js-next"></span></p>
        <h1><?= $view->e($view->meta('h1')) ?></h1>
        <?php if ($answer !== ''):
          // Same text as before; bank names and amounts only get highlight tags.
          $ansHtml = $view->e($answer);
          $hlBanks = [];
          foreach (array_merge([$pv], array_map($ccyVars, array_slice($ccys, 0, 3))) as $hv) {
              if ($hv) { $hlBanks[$hv['sbank']] = 1; $hlBanks[$hv['bbank']] = 1; }
          }
          $hlBanks = array_keys($hlBanks);
          usort($hlBanks, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
          if ($hlBanks) {
              $ansHtml = preg_replace('~(' . implode('|', array_map(fn($b) => preg_quote($view->e($b), '~'), $hlBanks)) . ')~u', '<b class="hl-bank">$1</b>', $ansHtml);
          }
          $ansHtml = preg_replace('~(\d{1,3}(?:[\x{00A0}\x{202F} ]\d{3})*(?:,\d+)?[\x{00A0} ](?:сум|so‘m|so&#039;m))~u', '<b class="hl-rate">$1</b>', $ansHtml);
        ?><p class="answer m-sr" data-label="<?= $view->e($view->lang === 'ru' ? 'Коротко на сегодня' : 'Bugun qisqacha') ?>"><?= $ansHtml ?></p><?php endif; ?>
        <?php if ($ccys): $usd = $view->bestOf($first); ?>
        <ul class="hstat">
          <li><b data-count="<?= $nBanks ?>"><?= $nBanks ?></b> <?= $view->e($t['stat_banks']) ?></li>
          <li><i class="hstat__b"></i><?= $view->e($t['stat_sell']) ?> <?= $first ?> <b class="c-blue" data-count="<?= $usd['sell'] ?? 0 ?>"><?= $view->rate((float) ($usd['sell'] ?? 0)) ?></b></li>
          <li><i class="hstat__g"></i><?= $view->e($t['stat_buy']) ?> <?= $first ?> <b class="c-green" data-count="<?= $usd['buy'] ?? 0 ?>"><?= $view->rate((float) ($usd['buy'] ?? 0)) ?></b></li>
        </ul>
        <?php endif; ?>
        <?php if (!$view->data): ?>
          <p class="notice"><?= $view->e($t['no_data']) ?></p>
        <?php elseif ($view->isStale()): ?>
          <p class="notice"><?= $view->e($t['stale']) ?></p>
        <?php endif; ?>
      </div>

      <?php if ($ccys): ?>
      <div class="finder term" id="finder"><span class="finder__glow" aria-hidden="true"></span>
        <div class="term__in">
          <div class="seg js-mode" role="radiogroup">
            <span class="seg__thumb" aria-hidden="true"></span>
            <button type="button" role="radio" aria-checked="true" data-mode="buy"><?= $view->e($t['want_buy']) ?></button>
            <button type="button" role="radio" aria-checked="false" data-mode="sell"><?= $view->e($t['want_sell']) ?></button>
          </div>
          <div class="finder__input">
            <label class="sr" for="f-amount"><?= $view->e($t['amount']) ?></label>
            <input id="f-amount" class="js-amount" type="text" inputmode="decimal" autocomplete="off" value="100">
            <div class="unit js-unit" role="radiogroup" aria-label="<?= $view->e($t['unit']) ?>">
              <button type="button" role="radio" aria-checked="true" data-unit="ccy" class="js-unit-ccy"><?= $first ?></button>
              <button type="button" role="radio" aria-checked="false" data-unit="uzs"><?= $view->e($t['sum']) ?></button>
            </div>
            <div class="chips js-ccy" role="radiogroup" aria-label="<?= $view->e($t['currency']) ?>">
              <?php foreach ($ccys as $i => $ccy): ?>
                <button type="button" role="radio" aria-checked="<?= $ccy === $first ? 'true' : 'false' ?>" data-ccy="<?= $ccy ?>"><?= $flag($ccy) ?><?= $ccy ?></button>
              <?php endforeach; ?>
            </div>
          </div>
          <div class="quick" id="f-quick" aria-label="<?= $view->e($t['quick']) ?>"></div>
<?php $rc = $view->rateCard(); if ($rc): $rcd = preg_replace('/,?\s*\d{4}\s*$/u', '', $view->dateLong($rc['date'])); ?>
        <div class="fcast fcast--in fcast--<?= $rc['kind'] ?>" role="note">
          <span class="fcast__ic" aria-hidden="true"><?php if ($rc['kind'] === 'fc'): ?><svg viewBox="0 0 24 24" width="20" height="20"><path d="M3 17l6-6 4 4 8-8" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/><path d="M15 7h6v6" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg><?php else: ?><svg viewBox="0 0 24 24" width="20" height="20"><path d="M3 10l9-6 9 6M5 10v8M9.5 10v8M14.5 10v8M19 10v8M3 20h18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><?php endif; ?></span>
          <span class="fcast__t"><small><?= $view->e(sprintf($t[$rc['kind'] === 'fc' ? 'fc_cap_on' : 'rc_cap_on'], $rcd)) ?></small>
            <b>USD <?= $rc['kind'] === 'fc' ? '≈ ' : '' ?><?= $view->num($rc['v'], $rc['dec']) ?></b> <em class="<?= $rc['d'] > 0 ? 'up' : ($rc['d'] < 0 ? 'down' : '') ?>"><?= $rc['d'] > 0 ? '▲ +' . $view->num($rc['d'], $rc['dec']) : ($rc['d'] < 0 ? '▼ −' . $view->num(abs($rc['d']), $rc['dec']) : $view->e($t['fc_flat'])) ?></em></span>
          <span class="fcast__s"><?= $view->e($rc['kind'] === 'fc' ? ($t['fc_src_' . $rc['src']] ?? '') : $t['rc_src']) ?></span>
        </div>
        <?php endif; ?>
        </div>
        <div class="finder__result term__out" aria-live="polite">
          <div class="win">
            <div class="win__head">
              <p class="finder__label"><span class="win__no">1</span><?= $view->e($t['best_place']) ?></p>
              <p class="finder__save" id="f-save" hidden></p>
            </div>
            <p class="finder__bank" id="f-bank"><?= $view->e($initial[0]['name'] ?? '—') ?></p>
            <p class="finder__total"><span id="f-total-label"><?= $view->e($t['you_pay']) ?></span> <b id="f-total">—</b></p>
            <p class="finder__rate" id="f-rate"></p>
          </div>
          <ol class="finder__alt term__alt" id="f-alt"></ol>
        </div>
      </div>
      <?php endif; ?>
    </div>
  </section>

  <?php ob_start(); ?>
  <?php if ($ccys): ?>
  <section class="wrap block" id="banks" aria-labelledby="banks-h">
    <div class="block__head">
      <div>
        <h2 id="banks-h"><?= $view->e($view->pageCcy ? $view->tr('ccy_banks_title', $pv ?? ['name' => $view->pageCcy, 'gen' => $view->pageCcy]) : $t['banks_title']) ?></h2>
        <p class="block__sub" id="b-sub"><?= $view->e($first) ?> · <?= $view->e($t['want_buy']) ?></p>
      </div>
      <button type="button" class="share" id="b-share">
        <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M8 12l4-4M7 9l-2 2a3 3 0 004 4l2-2M13 11l2-2a3 3 0 00-4-4L9 7" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
        <span><?= $view->e($t['share']) ?></span></button>
    </div>
    <div class="toolbar reveal">
      <div class="seg seg--sm js-mode js-lmode" role="radiogroup">
        <span class="seg__thumb" aria-hidden="true"></span>
        <button type="button" role="radio" aria-checked="true" data-mode="buy"><?= $view->e($t['want_buy']) ?></button>
        <button type="button" role="radio" aria-checked="false" data-mode="sell"><?= $view->e($t['want_sell']) ?></button>
      </div>
      <div class="chips chips--bar js-ccy" role="radiogroup" aria-label="<?= $view->e($t['currency']) ?>">
        <?php foreach ($ccys as $i => $ccy): ?>
          <button type="button" role="radio" aria-checked="<?= $ccy === $first ? 'true' : 'false' ?>" data-ccy="<?= $ccy ?>"><?= $flag($ccy) ?> <?= $ccy ?></button>
        <?php endforeach; ?>
      </div>
      <label class="amount"><span><?= $view->e($t['amount']) ?></span>
        <input class="js-amount" type="text" inputmode="decimal" autocomplete="off" value="100"><em class="js-amount-unit"><?= $first ?></em></label>
    </div>
    <div class="toolbar toolbar--2 reveal">
      <div class="tools">
        <div class="pills" role="radiogroup">
          <button type="button" role="radio" aria-checked="true" data-sort="best"><?= $view->e($t['filter_best']) ?></button>
          <button type="button" role="radio" aria-checked="false" data-sort="spread"><?= $view->e($t['filter_spread']) ?></button>
          <button type="button" role="radio" aria-checked="false" data-sort="az"><?= $view->e($t['filter_az']) ?></button>
        </div>
        <label class="search"><span class="sr"><?= $view->e($t['search']) ?></span>
          <svg viewBox="0 0 20 20" aria-hidden="true"><circle cx="9" cy="9" r="6" fill="none" stroke="currentColor" stroke-width="2"/><path d="M14 14l4 4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
          <input type="search" id="b-search" placeholder="<?= $view->e($t['search']) ?>" autocomplete="off"></label>
      </div>
    </div>

    <div class="list reveal" id="b-list">
      <div class="list__head">
        <span>#</span><span><?= $view->e($t['col_bank']) ?></span>
        <span class="num" title="<?= $view->e($t['buy_hint']) ?>"><?= $view->e($t['col_buy']) ?></span>
        <span class="num" title="<?= $view->e($t['sell_hint']) ?>"><?= $view->e($t['col_sell']) ?></span>
        <span class="num hide-s" title="<?= $view->e($t['spread_hint']) ?>"><?= $view->e($t['col_spread']) ?></span>
      </div>
      <?php foreach ($initial as $i => $b): ?>
      <div class="row">
        <span class="row__rank"><?= $i + 1 ?></span>
        <span class="row__bank"><?= $view->e($b['name']) ?></span>
        <span class="num"><?= $b['buy'] !== null ? $view->rate($b['buy']) : '—' ?></span>
        <span class="num"><?= $b['sell'] !== null ? $view->rate($b['sell']) : '—' ?></span>
        <span class="num hide-s"><?= $b['buy'] !== null && $b['sell'] !== null ? $view->rate($b['sell'] - $b['buy']) : '—' ?></span>
      </div>
      <?php endforeach; ?>
    </div>
    <p class="hint"><?= $view->e($t['hist_hint']) ?></p>
    <button type="button" class="more" id="b-more" hidden></button>
    <?= kt_tg_band($tg, $view->lang, 'banks') ?>
  </section>
  <?php endif; ?>
  <?php $B['banks'] = ob_get_clean(); ob_start(); ?>
  <?php if ($ccys): ?>
  <section class="wrap block" id="map" aria-labelledby="map-h" hidden>
    <div class="block__head">
      <div>
        <h2 id="map-h"><?= $view->e($t['map_title']) ?></h2>
        <p class="block__sub" id="m-sub"><?= $view->e($t['map_lead']) ?></p>
      </div>
      <button type="button" class="locate" id="m-locate">
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4" fill="currentColor"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><circle cx="12" cy="12" r="8" fill="none" stroke="currentColor" stroke-width="2"/></svg>
        <span><?= $view->e($t['map_locate']) ?></span></button>
    </div>
    <div class="mapctl">
      <label class="mapctl__ccy"><span class="sr"><?= $view->e($t['currency']) ?></span>
        <select id="m-ccy"><?php foreach ($ccys as $c): ?><option value="<?= $c ?>"<?= $c === 'USD' ? ' selected' : '' ?>><?= $c ?> · <?= $view->e($t['ccy_names'][$c] ?? $c) ?></option><?php endforeach; ?></select></label>
      <div class="seg seg--sm" id="m-mode" role="radiogroup" data-mode="sell">
        <span class="seg__thumb" aria-hidden="true"></span>
        <button type="button" role="radio" aria-checked="false" data-mode="buy"><?= $view->e($t['want_buy']) ?></button>
        <button type="button" role="radio" aria-checked="true" data-mode="sell"><?= $view->e($t['want_sell']) ?></button>
      </div>
      <p class="mapctl__hint" id="m-hint"></p>
    </div>
    <div class="mapfilter" id="m-filter" hidden></div>
    <div class="mapbox reveal">
      <div id="m-map" class="mapbox__map" role="region" aria-label="<?= $view->e($t['map_title']) ?>"></div>
      <ol class="mapbox__list" id="m-list"></ol>
    </div>
  </section>
  <?php endif; ?>
  <?php $B['map'] = ob_get_clean(); ob_start(); ?>
  <?php if ($cbu): ?>
  <section class="wrap block" id="cbu" aria-labelledby="cbu-h">
    <div class="block__head">
      <div>
        <h2 id="cbu-h"><?= $view->e($t['cbu_title']) ?></h2>
        <p class="block__sub"><?= $view->e($t['cbu_lead']) ?> <?= $view->e($view->dateLong($today)) ?>.</p>
        <?php $nx = $view->cbuNext(); if ($nx && isset($cbu['USD'])): $nd = round($nx['USD']['rate'] - $cbu['USD']['rate'], 2); ?>
        <p class="cbu__next"><?= $view->e(strtr($t['ai_next_cap'], ['{date}' => $view->dateLong($nx['USD']['date'])])) ?>: <b>USD <?= $view->num($nx['USD']['rate'], 2) ?></b> <span class="<?= $nd > 0 ? 'up' : ($nd < 0 ? 'down' : '') ?>"><?= $nd > 0 ? '▲ +' : ($nd < 0 ? '▼ −' : '') ?><?= $view->num(abs($nd), 2) ?></span></p>
        <?php elseif ($fc = $view->forecast()): ?>
        <p class="cbu__next cbu__next--fc"><?= $view->e($t['fc_cap']) ?>: <b>USD ≈ <?= $view->num($fc['v'], 0) ?></b> <span class="<?= $fc['d'] > 0 ? 'up' : ($fc['d'] < 0 ? 'down' : '') ?>"><?= $fc['d'] > 0 ? '▲ +' . $view->num($fc['d'], 0) : ($fc['d'] < 0 ? '▼ −' . $view->num(abs($fc['d']), 0) : $view->e($t['fc_flat'])) ?></span> <small><?= $view->e($t['fc_src_' . $fc['src']] ?? '') ?></small></p>
        <?php endif; ?>
      </div>
    </div>
    <div class="cbu">
      <div class="cbu__cards reveal" role="radiogroup">
        <?php foreach ($view->config['cbu_cards'] as $i => $code): if (!isset($cbu[$code])) continue; $c = $cbu[$code]; ?>
        <button type="button" class="ccard" role="radio" aria-checked="<?= $i === 0 ? 'true' : 'false' ?>" data-code="<?= $code ?>">
          <span class="ccard__top"><?= $flag($code) ?> <?= $c['nominal'] > 1 ? $c['nominal'] . ' ' : '' ?><?= $code ?></span>
          <span class="ccard__rate"><?= $view->num($c['rate'], 2) ?></span>
          <span class="ccard__diff <?= $c['diff'] > 0 ? 'up' : ($c['diff'] < 0 ? 'down' : 'flat') ?>"><?= $c['diff'] > 0 ? '▲ +' : ($c['diff'] < 0 ? '▼ ' : '') ?><?= $view->num($c['diff'], 2) ?></span>
          <svg class="spark" data-spark="<?= $code ?>" viewBox="0 0 100 28" preserveAspectRatio="none" aria-hidden="true"></svg>
        </button>
        <?php endforeach; ?>
      </div>
      <figure class="chart reveal">
        <figcaption><span id="ch-title"><?= $view->e($t['chart_30']) ?> · USD</span> <b id="ch-val"></b></figcaption>
        <svg id="chart" viewBox="0 0 600 220" preserveAspectRatio="none" role="img" aria-label="<?= $view->e($t['chart_30']) ?>"></svg>
        <div class="chart__axis" id="ch-axis"></div>
      </figure>
    </div>

    <details class="all">
      <summary><?= $view->e($t['all_cbu']) ?> (<?= count($cbu) ?>)</summary>
      <table class="tbl">
        <thead><tr><th scope="col"><?= $view->e($t['currency']) ?></th><th scope="col" class="num"><?= $view->e($t['rate']) ?></th><th scope="col" class="num"><?= $view->e($t['change']) ?></th></tr></thead>
        <tbody>
        <?php foreach ($cbu as $c): ?>
          <tr>
            <th scope="row"><b><?= $view->e($c['code']) ?></b> <span class="muted"><?= $c['nominal'] > 1 ? $c['nominal'] . ' · ' : '' ?><?= $view->e($view->cbuName($c)) ?></span></th>
            <td class="num"><?= $view->num($c['rate'], 2) ?></td>
            <td class="num <?= $c['diff'] > 0 ? 'up' : ($c['diff'] < 0 ? 'down' : '') ?>"><?= $c['diff'] > 0 ? '+' : '' ?><?= $view->num($c['diff'], 2) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </details>
  </section>
  <?php endif; ?>
  <?php $B['cbu'] = ob_get_clean(); ob_start(); ?>
  <?php if ($cbu): ?>
  <section class="wrap block mp" id="spread" aria-labelledby="ai-h">
    <div class="block__head mp__head">
      <div>
        <h2 id="ai-h"><?= $view->e($t['ai_title']) ?> <span class="mp__live"><i></i><?= $view->e($t['mp_live']) ?></span></h2>
        <p class="block__sub"><?= $view->e($t['mp_lead']) ?></p>
      </div>
      <div class="mp__ctl">
        <div class="pills pills--sm" id="mp-ccy" role="radiogroup" aria-label="<?= $view->e($t['ai_title']) ?>"></div>
        <div class="pills pills--sm" id="mp-range" role="radiogroup">
          <button type="button" role="radio" aria-checked="false" data-r="day"><?= $view->e($t['mp_today']) ?></button>
          <button type="button" role="radio" aria-checked="true" data-r="7"><?= $view->e($t['mp_week']) ?></button>
          <button type="button" role="radio" aria-checked="false" data-r="14"><?= $view->e($t['mp_2w']) ?></button>
          <button type="button" role="radio" aria-checked="false" data-r="30"><?= $view->e($t['mp_month']) ?></button>
        </div>
        <div class="seg seg--sm js-mode" role="radiogroup">
          <span class="seg__thumb" aria-hidden="true"></span>
          <button type="button" role="radio" aria-checked="true" data-mode="buy"><?= $view->e($t['want_buy']) ?></button>
          <button type="button" role="radio" aria-checked="false" data-mode="sell"><?= $view->e($t['want_sell']) ?></button>
        </div>
      </div>
    </div>
    <div class="mp__kpis">
      <div class="mp__k"><span><?= $view->e($t['mp_k_move']) ?></span><b id="mk-move">—</b><small id="mk-move-n">&nbsp;</small></div>
      <div class="mp__k"><span><?= $view->e($t['mp_k_peak']) ?></span><b id="mk-peak">—</b><small id="mk-peak-n">&nbsp;</small></div>
      <div class="mp__k"><span><?= $view->e($t['mp_k_changes']) ?></span><b id="mk-ch">—</b><small id="mk-ch-n">&nbsp;</small></div>
      <div class="mp__k"><span><?= $view->e($t['mp_k_active']) ?></span><b id="mk-act">—</b><small id="mk-act-n">&nbsp;</small></div>
    </div>
    <div class="mp__grid">
      <div class="mp__card mp__chart">
        <div class="mp__legend"><span class="is-best"><i></i><?= $view->e($t['mp_best']) ?></span><span class="is-med"><i></i><?= $view->e($t['mp_med']) ?></span><span class="is-band"><i></i><?= $view->e($t['mp_band']) ?></span><span class="is-cbu"><i></i><?= $view->e($t['mp_cbu']) ?></span></div>
        <div class="mp__plot" id="mp-plot"><svg id="mp-svg" aria-hidden="true"></svg><div class="mp__tip" id="mp-tip" hidden></div></div>
      </div>
      <div class="mp__card mp__feed">
        <p class="mp__cap"><?= $view->e($t['mp_feed']) ?></p>
        <ol id="mp-feed" aria-live="polite"></ol>
      </div>
    </div>
    <p class="mp__note"><?= $view->e($t['mp_note']) ?></p>
  </section>
  <?php endif; ?>
  <?php $B['spread'] = ob_get_clean(); ob_start(); ?>
  <?php if ($faq): ?>
  <section class="wrap block faq" id="faq" aria-labelledby="faq-h">
    <div class="block__head"><div><h2 id="faq-h"><?= $view->e($t['faq_title']) ?></h2></div></div>
    <div class="faq__list">
      <?php foreach ($faq as $i => $f): [$q, $a] = $f; ?>
      <details class="faq__item"<?= $i === 0 ? ' open' : '' ?>><summary><?= $view->e($q) ?></summary><p><?= $view->e($a) ?><?php if (!empty($f[2])): ?> <a href="<?= $view->e($f[2]) ?>"><?= $view->e($t['faq_more'] ?? '→') ?></a><?php endif ?></p></details>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>
  <?php $B['faq'] = ob_get_clean();
  foreach ($blocks as $id) { echo $B[$id] ?? ''; } ?>
</main>

<footer class="foot">
  <span class="foot__aurora" aria-hidden="true"></span>
  <div class="wrap foot__top">
    <div class="foot__brand">
      <a class="kt-logo kt-logo--dark" href="<?= $view->url($view->lang, '') ?>" aria-label="KursToday"><?= kt_logo() ?></a>
      <p><?= $view->e($view->tr('lead', ['n' => $nBanks])) ?></p>
      <p class="foot__live"><span class="dot"></span><?= $view->e(strtr($t['updated_at'], ['{time}' => $view->time($view->data['checked'] ?? null)])) ?></p>
      <?php if ($tg !== ''): ?><a class="foot__tg" href="<?= $view->e($tg) ?>" target="_blank" rel="noopener" data-track="telegram_footer"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21.5 4.3 2.9 11.5c-1.3.5-1.2 1.2-.2 1.5l4.8 1.5 1.8 5.6c.2.6.4.8.9.8.4 0 .6-.2.9-.5l2.4-2.3 4.9 3.6c.9.5 1.5.2 1.8-.8l3.2-15c.3-1.3-.5-1.9-1.4-1.6Zm-3.4 3.2-8.7 7.9-.3 3.4-1.5-4.8 10-6.3c.5-.3.9-.1.5.2Z" fill="currentColor"/></svg><?= $view->e($t['tg_cta']) ?></a><?php endif; ?>
    </div>
    <nav class="foot__col" aria-label="<?= $view->e($t['ccy_links']) ?>">
      <b><?= $view->e($t['ccy_links']) ?></b>
      <?php foreach ($ccys as $code): ?>
        <a href="<?= $view->url($view->lang, $code) ?>"><?= $flag($code) ?> <?= $view->e($view->tr('ccy_h1', ['name' => $t['ccy_names'][$code] ?? $code, 'gen' => $t['ccy_gen'][$code] ?? $code])) ?></a>
      <?php endforeach; ?>
    </nav>
    <nav class="foot__col" aria-label="<?= $view->e($t['foot_nav']) ?>">
      <b><?= $view->e($t['foot_nav']) ?></b>
      <?php foreach ($blocks as $id): ?><a href="#<?= $id ?>"><?= $view->e($t[$navKey[$id]]) ?></a>
      <?php endforeach; ?>
      <a href="<?= $view->lang === 'ru' ? '/ru/' : '/' ?>konverter/"><?= $view->lang === 'ru' ? 'Конвертер валют' : 'Valyuta konvertori' ?></a>
      <a href="<?= $view->lang === 'ru' ? '/ru/' : '/' ?>bank/"><?= $view->e($t['all_banks']) ?></a>
      <a href="<?= $view->lang === 'ru' ? '/ru/' : '/' ?>arxiv/"><?= $view->lang === 'ru' ? 'Архив курсов ЦБ' : 'MB kurslari arxivi' ?></a>
      <a href="<?= $view->lang === 'ru' ? '/ru/' : '/' ?>informer/"><?= $view->lang === 'ru' ? 'Информер для сайта' : 'Sayt uchun informer' ?></a>
      <a href="<?= $view->url($view->lang === 'ru' ? 'uz' : 'ru', $view->pageCcy) ?>"><?= $view->lang === 'ru' ? 'O‘zbekcha' : 'Русский' ?></a>
    </nav>
    <div class="foot__col foot__rates">
      <b><?= $view->e($t['cbu_on']) ?> · <?= $view->e($view->dateLong($today)) ?></b>
      <?php foreach ($view->config['cbu_cards'] as $code): if (!isset($cbu[$code])) continue; $c = $cbu[$code]; $d = (float) $c['diff']; ?>
        <span class="foot__rate"><?= $flag($code) ?><em><?= $code ?></em><b><?= $view->rate($c['rate'] / max(1, $c['nominal'])) ?></b><i class="<?= $d > 0 ? 'up' : ($d < 0 ? 'down' : 'flat') ?>"><?= $d > 0 ? '▲' : ($d < 0 ? '▼' : '•') ?> <?= $view->rate(abs($d)) ?></i></span>
      <?php endforeach; ?>
    </div>
  </div>
  <?php $fb = []; foreach ($ccys as $c) foreach ($view->banks($c) as $b) $fb[$b['slug']] ??= $b['name']; uasort($fb, 'strnatcasecmp'); if ($fb): ?>
  <nav class="wrap foot__banks" aria-label="<?= $view->e($t['all_banks']) ?>"><a href="<?= $view->lang === 'ru' ? '/ru/' : '/' ?>bank/"><b><?= $view->e($t['all_banks']) ?>:</b></a><?php foreach ($fb as $s => $nm): ?> <a href="<?= $view->lang === 'ru' ? '/ru/' : '/' ?>bank/<?= $s ?>/"><?= $view->e($nm) ?></a><?php endforeach; ?></nav>
  <?php endif; ?>
  <div class="wrap foot__bot">
    <p>© <?= date('Y') ?> kurstoday.uz</p>
    <p class="foot__src"><?= $view->e($t['source_cbu']) ?> <a href="https://cbu.uz" target="_blank" rel="noopener">cbu.uz</a> · <a href="<?= $view->lang === 'ru' ? '/ru/' : '/' ?>about/"><?= $view->lang === 'ru' ? 'О проекте' : 'Loyiha haqida' ?></a> · <a href="<?= $view->lang === 'ru' ? '/ru/' : '/' ?>privacy/"><?= $view->lang === 'ru' ? 'Конфиденциальность' : 'Maxfiylik' ?></a></p>
    <a class="foot__up" href="#top" aria-label="<?= $view->e($t['foot_up']) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 19V5M5 12l7-7 7 7" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg></a>
  </div>
</footer>
<script>window.KURS = <?= $view->jsData() ?>;</script>
<script src="<?= $asset('app.js') ?>" defer></script>
<?= Support::tag($view->config, $view->lang === 'ru') ?></body>
</html>

<?php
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
?><!DOCTYPE html>
<html lang="<?= $t['html_lang'] ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $view->e($view->meta('title')) ?></title>
<meta name="description" content="<?= $view->e($view->meta('description')) ?>">
<link rel="canonical" href="<?= $site . $view->url($view->lang) ?>">
<link rel="alternate" hreflang="uz" href="<?= $site . $view->url('uz') ?>">
<link rel="alternate" hreflang="ru" href="<?= $site . $view->url('ru') ?>">
<link rel="alternate" hreflang="x-default" href="<?= $site . $view->url('uz') ?>">
<meta property="og:title" content="<?= $view->e($view->meta('title')) ?>">
<meta property="og:description" content="<?= $view->e($view->meta('description')) ?>">
<meta property="og:type" content="website">
<meta property="og:url" content="<?= $site . $view->url($view->lang) ?>">
<meta name="theme-color" content="#1652f0">
<link rel="icon" type="image/svg+xml" href="/logo/favicon.svg">
<link rel="icon" type="image/png" sizes="32x32" href="/logo/favicon-32.png">
<link rel="apple-touch-icon" sizes="180x180" href="/logo/apple-touch-icon.png">
<link rel="manifest" href="/site.webmanifest">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="<?= $asset('style.css') ?>">
</head>
<body data-ccy="<?= $view->e($first) ?>">
<header class="top">
  <div class="wrap top__in">
    <a class="kt-logo" href="<?= $view->url($view->lang, '') ?>" aria-label="<?= $view->e($view->lang === 'ru' ? 'KursToday — главная' : 'KursToday — bosh sahifa') ?>">
      <img class="kt-logo__full" src="/logo/logo-dark-bg.svg" alt="KursToday" width="175" height="34">
      <img class="kt-logo__mark" src="/logo/mark-header.svg" alt="" width="34" height="34">
    </a>
    <nav class="nav" aria-label="Menu">
      <a href="#banks"><?= $view->e($t['nav_banks']) ?></a>
      <a href="#map"><?= $view->e($t['map_title']) ?></a>
      <a href="#conv"><?= $view->e($t['nav_conv']) ?></a>
      <a href="#cbu"><?= $view->e($t['nav_cbu']) ?></a>
    </nav>
    <?php if ($ccys): $bu = $view->bestOf($first); ?>
    <a class="live" href="#banks"><span class="dot"></span><span class="live__k"><?= $first ?></span>
      <span><?= $view->e($t['live_sell']) ?> <b><?= $view->rate((float) ($bu['sell'] ?? 0)) ?></b></span>
      <span class="live__sep"></span>
      <span><?= $view->e($t['live_buy']) ?> <b><?= $view->rate((float) ($bu['buy'] ?? 0)) ?></b></span></a>
    <?php endif; ?>
    <nav class="lang" aria-label="Language">
      <a href="<?= $view->url('uz') ?>" <?= $view->lang === 'uz' ? 'aria-current="page"' : '' ?> hreflang="uz">O‘z</a>
      <a href="<?= $view->url('ru') ?>" <?= $view->lang === 'ru' ? 'aria-current="page"' : '' ?> hreflang="ru">Рус</a>
    </nav>
  </div>
  <?php if ($cbu): ?>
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

<main>
  <section class="hero">
    <div class="wrap hero__in">
      <div class="hero__text">
        <p class="eyebrow"><span class="dot"></span><?= $view->e($t['updated']) ?> <?= $view->e($view->time($view->data['checked'] ?? null)) ?></p>
        <h1><?= $view->e($view->meta('h1')) ?></h1>
        <p class="lead"><?= $view->e($view->tr('lead', ['n' => $nBanks])) ?></p>
        <?php if ($ccys): $usd = $view->bestOf($first); ?>
        <ul class="stats">
          <li><b data-count="<?= $nBanks ?>"><?= $nBanks ?></b><span><?= $view->e($t['stat_banks']) ?></span></li>
          <li><b data-count="<?= $usd['sell'] ?? 0 ?>"><?= $view->rate((float) ($usd['sell'] ?? 0)) ?></b><span><?= $view->e($t['stat_sell']) ?> <?= $first ?></span></li>
          <li><b data-count="<?= $usd['buy'] ?? 0 ?>"><?= $view->rate((float) ($usd['buy'] ?? 0)) ?></b><span><?= $view->e($t['stat_buy']) ?> <?= $first ?></span></li>
        </ul>
        <?php endif; ?>
        <?php if (!$view->data): ?>
          <p class="notice"><?= $view->e($t['no_data']) ?></p>
        <?php elseif ($view->isStale()): ?>
          <p class="notice"><?= $view->e($t['stale']) ?></p>
        <?php endif; ?>
      </div>

      <?php if ($ccys): ?>
      <div class="finder" id="finder"><span class="finder__glow" aria-hidden="true"></span>
        <div class="seg js-mode" role="radiogroup">
          <span class="seg__thumb" aria-hidden="true"></span>
          <button type="button" role="radio" aria-checked="true" data-mode="buy"><?= $view->e($t['want_buy']) ?></button>
          <button type="button" role="radio" aria-checked="false" data-mode="sell"><?= $view->e($t['want_sell']) ?></button>
        </div>
        <div class="finder__input">
          <label class="sr" for="f-amount"><?= $view->e($t['amount']) ?></label>
          <input id="f-amount" class="js-amount" type="text" inputmode="decimal" autocomplete="off" value="100">
          <div class="chips js-ccy" role="radiogroup" aria-label="<?= $view->e($t['currency']) ?>">
            <?php foreach ($ccys as $i => $ccy): ?>
              <button type="button" role="radio" aria-checked="<?= $ccy === $first ? 'true' : 'false' ?>" data-ccy="<?= $ccy ?>"><?= $flag($ccy) ?><?= $ccy ?></button>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="finder__result" aria-live="polite">
          <p class="finder__label"><?= $view->e($t['best_place']) ?></p>
          <p class="finder__bank" id="f-bank"><?= $view->e($initial[0]['name'] ?? '—') ?></p>
          <p class="finder__total"><span id="f-total-label"><?= $view->e($t['you_pay']) ?></span> <b id="f-total">—</b></p>
          <p class="finder__rate" id="f-rate"></p>
          <p class="finder__save" id="f-save" hidden></p>
        </div>
        <ol class="finder__alt" id="f-alt"></ol>
      </div>
      <?php endif; ?>
    </div>
  </section>

  <?php if ($ccys): ?>
  <section class="wrap block" id="banks" aria-labelledby="banks-h">
    <div class="block__head">
      <div>
        <h2 id="banks-h"><?= $view->e($t['banks_title']) ?></h2>
        <p class="block__sub" id="b-sub"><?= $view->e($first) ?> · <?= $view->e($t['want_buy']) ?></p>
      </div>
      <button type="button" class="share" id="b-share">
        <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M8 12l4-4M7 9l-2 2a3 3 0 004 4l2-2M13 11l2-2a3 3 0 00-4-4L9 7" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
        <span><?= $view->e($t['share']) ?></span></button>
    </div>
    <div class="toolbar reveal">
      <div class="seg seg--sm js-mode" role="radiogroup">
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
        <input class="js-amount" type="text" inputmode="decimal" autocomplete="off" value="100"></label>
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
  </section>
  <?php endif; ?>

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
    <div class="mapfilter" id="m-filter" hidden></div>
    <div class="mapbox reveal">
      <div id="m-map" class="mapbox__map" role="region" aria-label="<?= $view->e($t['map_title']) ?>"></div>
      <ol class="mapbox__list" id="m-list"></ol>
    </div>
  </section>
  <?php endif; ?>

  <?php if ($cbu): ?>
  <section class="band" id="conv" aria-labelledby="conv-h">
    <div class="wrap conv">
      <div class="conv__intro">
        <h2 id="conv-h"><?= $view->e($t['conv_title']) ?></h2>
        <p class="block__sub"><?= $view->e($t['conv_lead']) ?></p>
      </div>
      <div class="conv__box reveal">
        <div class="conv__row">
          <label class="field"><span><?= $view->e($t['from']) ?></span>
            <span class="field__in"><input id="c-amount" type="text" inputmode="decimal" value="1000" autocomplete="off">
            <span class="sel"><?= $flag($ccys[0] ?? 'USD', 'flag js-flag') ?><select id="c-from" aria-label="<?= $view->e($t['from']) ?>">
              <?php foreach (array_merge($ccys, ['UZS']) as $code): ?><option value="<?= $code ?>"><?= $code ?></option><?php endforeach; ?>
            </select></span></span></label>
          <button type="button" class="swap" id="c-swap" aria-label="<?= $view->e($t['swap']) ?>" title="<?= $view->e($t['swap']) ?>">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 4L3 8l4 4M3 8h14M17 20l4-4-4-4M21 16H7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </button>
          <label class="field"><span><?= $view->e($t['to']) ?></span>
            <span class="field__in"><span class="sel"><?= $flag('UZS', 'flag js-flag') ?><select id="c-to" aria-label="<?= $view->e($t['to']) ?>">
              <?php foreach (array_merge(['UZS'], $ccys) as $code): ?><option value="<?= $code ?>"><?= $code ?></option><?php endforeach; ?>
            </select></span></span></label>
        </div>
        <div class="conv__out">
          <div class="out out--best"><span><?= $view->e($t['by_best']) ?></span><b id="c-best">—</b><small id="c-best-bank"></small></div>
          <div class="out"><span><?= $view->e($t['by_cbu']) ?></span><b id="c-cbu">—</b><small id="c-cbu-rate"></small></div>
        </div>
      </div>
    </div>
  </section>

  <section class="wrap block" id="cbu" aria-labelledby="cbu-h">
    <div class="block__head">
      <div>
        <h2 id="cbu-h"><?= $view->e($t['cbu_title']) ?></h2>
        <p class="block__sub"><?= $view->e($t['cbu_lead']) ?> <?= $view->e($view->dateLong($today)) ?>.</p>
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
</main>

<footer class="foot">
  <div class="wrap foot__in">
    <a class="kt-logo kt-logo--foot" href="<?= $view->url($view->lang, '') ?>"><img src="/logo/logo-light-bg.svg" alt="KursToday" width="144" height="28"></a>
    <nav class="foot__links" aria-label="<?= $view->e($t['ccy_links']) ?>">
      <b><?= $view->e($t['ccy_links']) ?>:</b>
      <?php foreach ($ccys as $code): ?>
        <a href="<?= $view->url($view->lang, $code) ?>"><?= $flag($code) ?> <?= $view->e($view->tr('ccy_h1', ['name' => $t['ccy_names'][$code] ?? $code, 'gen' => $t['ccy_gen'][$code] ?? $code])) ?></a>
      <?php endforeach; ?>
    </nav>
    <p><?= $view->e($t['sources']) ?></p>
    <p class="muted">© <?= date('Y') ?> kurstoday.uz</p>
  </div>
</footer>
<script>window.KURS = <?= $view->jsData() ?>;</script>
<script src="<?= $asset('app.js') ?>" defer></script>
</body>
</html>

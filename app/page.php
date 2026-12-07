<?php
/** @var View $view */
$t = $view->t;
$cbu = $view->cbu();
$hasBanks = !empty($view->data['banks']);
$today = $view->data['cbu']['USD']['date'] ?? date('Y-m-d');
$other = $view->lang === 'ru' ? 'uz' : 'ru';
$site = rtrim($view->config['site_url'], '/');
?><!DOCTYPE html>
<html lang="<?= $t['html_lang'] ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $view->e($t['title']) ?></title>
<meta name="description" content="<?= $view->e($t['description']) ?>">
<link rel="canonical" href="<?= $site . $view->url($view->lang) ?>">
<link rel="alternate" hreflang="uz" href="<?= $site ?>/">
<link rel="alternate" hreflang="ru" href="<?= $site ?>/ru/">
<link rel="alternate" hreflang="x-default" href="<?= $site ?>/">
<meta property="og:title" content="<?= $view->e($t['title']) ?>">
<meta property="og:description" content="<?= $view->e($t['description']) ?>">
<meta property="og:type" content="website">
<meta property="og:url" content="<?= $site . $view->url($view->lang) ?>">
<meta name="theme-color" content="#0b3d2e">
<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
<link rel="stylesheet" href="/assets/style.css?v=<?= filemtime(__DIR__ . '/../assets/style.css') ?>">
</head>
<body>
<header class="top">
  <div class="wrap top__in">
    <a class="logo" href="<?= $view->url($view->lang) ?>">kurs<b>today</b><span>.uz</span></a>
    <nav class="lang" aria-label="Language">
      <a href="/" <?= $view->lang === 'uz' ? 'aria-current="page"' : '' ?> hreflang="uz">O'z</a>
      <a href="/ru/" <?= $view->lang === 'ru' ? 'aria-current="page"' : '' ?> hreflang="ru">Рус</a>
    </nav>
  </div>
</header>

<main class="wrap">
  <section class="hero">
    <h1><?= $view->e($t['h1']) ?></h1>
    <p class="lead"><?= $view->e($t['lead']) ?></p>
    <p class="meta"><?= $t['date_from'] !== '' ? $view->e($t['date_from']) . ' ' : '' ?><time datetime="<?= $view->e($today) ?>"><?= $view->e($view->dateLong($today)) ?></time>
      · <?= $view->e($t['updated']) ?>: <?= $view->e($view->time($view->data['checked'] ?? null)) ?></p>
    <?php if (!$view->data): ?>
      <p class="notice"><?= $view->e($t['no_data']) ?></p>
    <?php elseif ($view->isStale()): ?>
      <p class="notice"><?= $view->e($t['stale']) ?></p>
    <?php endif; ?>
  </section>

  <?php if ($cbu): ?>
  <section aria-labelledby="cbu-h">
    <h2 id="cbu-h"><?= $view->e($t['cbu']) ?></h2>
    <div class="cards">
      <?php foreach ($view->config['cbu_cards'] as $code): if (!isset($cbu[$code])) continue; $c = $cbu[$code]; ?>
        <div class="card">
          <div class="card__code"><?= $c['nominal'] > 1 ? $c['nominal'] . ' ' : '' ?><?= $view->e($code) ?></div>
          <div class="card__rate"><?= $view->num($c['rate'], 2) ?> <small><?= $view->e($t['sum']) ?></small></div>
          <div class="card__diff <?= $c['diff'] > 0 ? 'up' : ($c['diff'] < 0 ? 'down' : '') ?>">
            <?= $c['diff'] > 0 ? '▲ +' : ($c['diff'] < 0 ? '▼ ' : '') ?><?= $view->num($c['diff'], 2) ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php if ($hasBanks): ?>
  <section aria-labelledby="banks-h" class="banks">
    <div class="banks__head">
      <h2 id="banks-h"><?= $view->e($t['banks']) ?></h2>
      <div class="tabs" role="tablist">
        <?php foreach ($view->config['currencies'] as $i => $ccy): if (empty($view->data['banks'][$ccy])) continue; ?>
          <button role="tab" type="button" id="tab-<?= $ccy ?>" aria-controls="panel-<?= $ccy ?>" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>" data-ccy="<?= $ccy ?>"><?= $ccy ?></button>
        <?php endforeach; ?>
      </div>
    </div>

    <?php foreach ($view->config['currencies'] as $i => $ccy): if (empty($view->data['banks'][$ccy])) continue; $tb = $view->bankTable($ccy); ?>
    <div class="panel" role="tabpanel" id="panel-<?= $ccy ?>" aria-labelledby="tab-<?= $ccy ?>" <?= $i === 0 ? '' : 'hidden' ?>>
      <div class="best">
        <div class="best__item">
          <span class="best__label"><?= $view->e($t['best_buy']) ?></span>
          <strong><?= $view->rate((float) $tb['bestBuy']) ?></strong> <small><?= $view->e($t['sum']) ?></small>
          <span class="best__bank"><?= $view->e($tb['bestBuyBank']) ?></span>
        </div>
        <div class="best__item">
          <span class="best__label"><?= $view->e($t['best_sell']) ?></span>
          <strong><?= $view->rate((float) $tb['bestSell']) ?></strong> <small><?= $view->e($t['sum']) ?></small>
          <span class="best__bank"><?= $view->e($tb['bestSellBank']) ?></span>
        </div>
        <?php if (isset($cbu[$ccy])): ?>
        <div class="best__item best__item--cbu">
          <span class="best__label"><?= $view->e($t['cbu_short']) ?></span>
          <strong><?= $view->num($cbu[$ccy]['rate'], 2) ?></strong> <small><?= $view->e($t['sum']) ?></small>
          <span class="best__bank"><?= count($tb['rows']) ?> <?= $view->e($t['banks_count']) ?></span>
        </div>
        <?php endif; ?>
      </div>

      <table class="rates" data-sortable>
        <thead>
          <tr>
            <th scope="col"><button type="button" data-sort="name"><?= $view->e($t['bank']) ?></button></th>
            <th scope="col" class="num"><button type="button" data-sort="buy" title="<?= $view->e($t['buy_hint']) ?>"><?= $view->e($t['buy']) ?></button></th>
            <th scope="col" class="num"><button type="button" data-sort="sell" title="<?= $view->e($t['sell_hint']) ?>"><?= $view->e($t['sell']) ?></button></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($tb['rows'] as $r):
            $isBuy = $r['buy'] !== null && $r['buy'] === $tb['bestBuy'];
            $isSell = $r['sell'] !== null && $r['sell'] === $tb['bestSell']; ?>
          <tr data-name="<?= $view->e(mb_strtolower($r['name'])) ?>" data-buy="<?= $r['buy'] ?? '' ?>" data-sell="<?= $r['sell'] ?? '' ?>">
            <th scope="row"><?= $view->e($r['name']) ?></th>
            <td class="num<?= $isBuy ? ' is-best' : '' ?>"><?= $r['buy'] !== null ? $view->rate($r['buy']) : '—' ?></td>
            <td class="num<?= $isSell ? ' is-best' : '' ?>"><?= $r['sell'] !== null ? $view->rate($r['sell']) : '—' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>

  <?php if ($cbu): ?>
  <section aria-labelledby="conv-h" class="conv">
    <h2 id="conv-h"><?= $view->e($t['converter']) ?></h2>
    <form class="conv__form" onsubmit="return false">
      <label><span><?= $view->e($t['amount']) ?></span>
        <input type="number" inputmode="decimal" min="0" step="any" value="100" id="conv-amount"></label>
      <label><span><?= $view->e($t['currency']) ?></span>
        <select id="conv-ccy">
          <?php foreach ($view->config['currencies'] as $ccy): if (!isset($cbu[$ccy])) continue; ?>
            <option value="<?= $ccy ?>"><?= $ccy ?></option>
          <?php endforeach; ?>
        </select></label>
    </form>
    <dl class="conv__out">
      <div><dt><?= $view->e($t['by_cbu']) ?></dt><dd id="conv-cbu">—</dd></div>
      <div><dt><?= $view->e($t['best_buy']) ?></dt><dd id="conv-buy">—</dd></div>
      <div><dt><?= $view->e($t['best_sell']) ?></dt><dd id="conv-sell">—</dd></div>
    </dl>
  </section>

  <section class="all">
    <details>
      <summary><?= $view->e($t['all_cbu']) ?></summary>
      <table class="rates rates--all">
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
  <div class="wrap">
    <p><?= $view->e($t['sources']) ?></p>
    <p class="muted">© <?= date('Y') ?> kurstoday.uz</p>
  </div>
</footer>
<script>window.KURS = <?= $view->jsData() ?>; window.KURS_SUM = <?= json_encode($t['sum'], JSON_UNESCAPED_UNICODE) ?>;</script>
<script src="/assets/app.js?v=<?= filemtime(__DIR__ . '/../assets/app.js') ?>" defer></script>
</body>
</html>

<?php
/** Not found page: a split-flap exchange board that spins through currency signs and lands on 404. @var bool $ru */
$asset = fn(string $f) => '/assets/' . $f . '?v=' . filemtime(__DIR__ . '/../assets/' . $f);
$home = $ru ? '/ru/' : '/';
// Today's CBU rates, so the page still gives something useful.
$nfRates = [];
try {
    require_once __DIR__ . '/Store.php';
    $nfCfg = require __DIR__ . '/config.php';
    $nfCbu = ((new Store($nfCfg['storage']))->load() ?? [])['cbu'] ?? [];
    foreach (['USD', 'EUR', 'RUB'] as $k) if (isset($nfCbu[$k])) $nfRates[$k] = [$nfCbu[$k]['rate'] / max(1, $nfCbu[$k]['nominal']), (float) $nfCbu[$k]['diff']];
} catch (Throwable) {}
?><!DOCTYPE html>
<html lang="<?= $ru ? 'ru' : 'uz' ?>"<?= !$ru ? ' translate="no"' : '' ?>>
<head>
<meta charset="utf-8"><?= !$ru ? '<meta name="google" content="notranslate">' : '' ?>
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $ru ? 'Страница не найдена' : 'Sahifa topilmadi' ?> | KursToday</title>
<link rel="icon" type="image/svg+xml" href="/logo/favicon.svg">
<link rel="stylesheet" href="<?= $asset('style.css') ?>">
</head>
<body class="nf">
  <div class="nf__bg" aria-hidden="true">
    <svg viewBox="0 0 1440 320" preserveAspectRatio="none">
      <defs><linearGradient id="nfg" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#1652f0" stop-opacity=".16"/><stop offset="1" stop-color="#1652f0" stop-opacity="0"/></linearGradient></defs>
      <path class="nf__area" d="M0 250 L90 232 L180 241 L270 205 L360 214 L450 178 L540 190 L630 150 L720 166 L810 128 L900 142 L990 104 L1080 120 L1170 86 L1260 98 L1350 62 L1440 70 L1440 320 L0 320Z" fill="url(#nfg)"/>
      <path class="nf__line" d="M0 250 L90 232 L180 241 L270 205 L360 214 L450 178 L540 190 L630 150 L720 166 L810 128 L900 142 L990 104 L1080 120 L1170 86 L1260 98 L1350 62 L1440 70" fill="none" stroke="#1652f0" stroke-opacity=".35" stroke-width="2" vector-effect="non-scaling-stroke" pathLength="1"/>
    </svg>
  </div>
  <main class="nf__box">
    <div class="nf__panel">
      <a class="nf__logo" href="<?= $home ?>"><img src="/logo/favicon.svg" alt="KursToday" width="40" height="40"></a>
      <p class="nf__label"><?= $ru ? 'Ошибка' : 'Xato' ?> · <?= $ru ? 'страница не найдена' : 'sahifa topilmadi' ?></p>
      <div class="nf__board" id="nf-board" role="img" aria-label="404"></div>
    </div>
    <h1><?= $ru ? 'Такой страницы нет' : 'Bunday sahifa yo‘q' ?></h1>
    <p class="nf__text"><?= $ru ? 'Возможно, адрес изменился. Актуальные курсы — на главной.' : 'Manzil o‘zgargan bo‘lishi mumkin. Dolzarb kurslar — bosh sahifada.' ?></p>
    <p class="nf__links">
      <a class="nf__btn" href="<?= $home ?>"><?= $ru ? 'На главную' : 'Bosh sahifa' ?></a>
      <a class="nf__btn nf__btn--line" href="<?= $home ?>bank/"><?= $ru ? 'Все банки' : 'Barcha banklar' ?></a>
    </p>
    <?php if ($nfRates): ?>
    <div class="nf__rates">
      <span class="nf__rates-t"><?= $ru ? 'Курс ЦБ сегодня' : 'Bugungi MB kursi' ?></span>
      <?php foreach ($nfRates as $k => [$r, $d]): ?><a href="<?= $home . strtolower($k) ?>/"><b><?= $k ?></b><?= number_format($r, 2, ',', ' ') ?><i class="<?= $d > 0 ? 'up' : ($d < 0 ? 'down' : '') ?>"><?= $d > 0 ? '▲' : ($d < 0 ? '▼' : '•') ?></i></a><?php endforeach; ?>
    </div>
    <?php endif; ?>
  </main>
<script>
(function () { // split-flap tiles flip once through currency signs and stop on 404
  var board = document.getElementById('nf-board'), SIGNS = ['$', '€', '₽', '£', '₸', '¥'];
  var calm = matchMedia('(prefers-reduced-motion: reduce)').matches;
  function tile(ch) {
    var el = document.createElement('div'); el.className = 'sf'; el._c = ch;
    el.innerHTML = '<span class="sf__h sf__t"><i>' + ch + '</i></span><span class="sf__h sf__b"><i>' + ch + '</i></span><span class="sf__h sf__t sf__ft"><i>' + ch + '</i></span><span class="sf__h sf__b sf__fb"><i>' + ch + '</i></span>';
    return el;
  }
  function set(el, sel, ch) { el.querySelector(sel + ' i').textContent = ch; }
  function flip(el, next, done) {
    var cur = el._c;
    set(el, '.sf__t:not(.sf__ft)', next); set(el, '.sf__b:not(.sf__fb)', cur); set(el, '.sf__ft', cur); set(el, '.sf__fb', next);
    el.classList.remove('go'); void el.offsetWidth; el.classList.add('go');
    setTimeout(function () { set(el, '.sf__b:not(.sf__fb)', next); el._c = next; done(); }, 170);
  }
  ['4', '0', '4'].forEach(function (target, i) {
    var el = tile(calm ? target : SIGNS[i]); board.appendChild(el);
    if (calm) return;
    var seq = SIGNS.concat(SIGNS.slice(0, i + 2), [target]);
    setTimeout(function step() { var n = seq.shift(); flip(el, n, function () { if (seq.length) setTimeout(step, 20); else el.classList.add('is-set'); }); }, 350 + i * 180);
  });
})();
</script>
</body>
</html>

<?php
/** Not found page: a split-flap exchange board that spins through currency signs and lands on 404. @var bool $ru */
$asset = fn(string $f) => '/assets/' . $f . '?v=' . filemtime(__DIR__ . '/../assets/' . $f);
$home = $ru ? '/ru/' : '/';
?><!DOCTYPE html>
<html lang="<?= $ru ? 'ru' : 'uz' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $ru ? 'Страница не найдена' : 'Sahifa topilmadi' ?> | KursToday</title>
<link rel="icon" type="image/svg+xml" href="/logo/favicon.svg">
<link rel="stylesheet" href="<?= $asset('style.css') ?>">
</head>
<body class="nf">
  <main class="nf__box">
    <a class="nf__logo" href="<?= $home ?>"><img src="/logo/favicon.svg" alt="KursToday" width="40" height="40"></a>
    <div class="nf__board" id="nf-board" role="img" aria-label="404"></div>
    <h1><?= $ru ? 'Страница не найдена' : 'Sahifa topilmadi' ?></h1>
    <p class="nf__text"><?= $ru ? 'Возможно, адрес изменился. Актуальные курсы — на главной.' : 'Manzil o‘zgargan bo‘lishi mumkin. Dolzarb kurslar — bosh sahifada.' ?></p>
    <p class="nf__links">
      <a class="nf__btn" href="<?= $home ?>"><?= $ru ? 'На главную' : 'Bosh sahifa' ?></a>
      <a class="nf__link" href="<?= $home ?>bank/"><?= $ru ? 'Все банки' : 'Barcha banklar' ?></a>
    </p>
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
    var seq = SIGNS.slice(i + 1).concat([target]);
    setTimeout(function step() { var n = seq.shift(); flip(el, n, function () { if (seq.length) setTimeout(step, 30); }); }, 300 + i * 160);
  });
})();
</script>
</body>
</html>

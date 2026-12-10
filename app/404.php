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
  <div class="nf__bg" aria-hidden="true"></div>
  <main class="nf__box">
    <a class="nf__logo" href="<?= $home ?>"><img src="/logo/favicon.svg" alt="KursToday" width="44" height="44"></a>
    <p class="nf__label"><span class="dot"></span><?= $ru ? 'Табло обмена · курс страницы' : 'Ayirboshlash tablosi · sahifa kursi' ?></p>
    <div class="nf__board" id="nf-board" role="img" aria-label="404"></div>
    <div class="nf__row" aria-hidden="true">
      <span>USD → UZS</span><b id="nf-rate">0,00</b><em>▼ 100%</em>
    </div>
    <h1><?= $ru ? 'Такой страницы нет' : 'Bunday sahifa yo‘q' ?></h1>
    <p class="nf__text"><?= $ru ? 'Курс этой страницы упал до нуля. Зато на главной — свежие курсы во всех банках.' : 'Bu sahifaning kursi nolga tushdi. Bosh sahifada esa barcha banklarning yangi kurslari.' ?></p>
    <p class="nf__links">
      <a class="nf__btn" href="<?= $home ?>"><?= $ru ? 'К курсам валют' : 'Valyuta kurslariga' ?></a>
      <a class="nf__btn nf__btn--ghost" href="<?= $home ?>usd/"><?= $ru ? 'Курс доллара' : 'Dollar kursi' ?></a>
      <a class="nf__btn nf__btn--ghost" href="<?= $home ?>konverter/"><?= $ru ? 'Конвертер' : 'Konvertor' ?></a>
    </p>
  </main>
  <div class="nf__tape" aria-hidden="true"><div><?php for ($k = 0; $k < 2; $k++): ?><span>USD <b>404</b></span><span>EUR <b>404</b></span><span>RUB <b>404</b></span><span>GBP <b>404</b></span><span>KZT <b>404</b></span><span>CNY <b>404</b></span><span>JPY <b>404</b></span><span>TRY <b>404</b></span><?php endfor; ?></div></div>
<script>
(function () {
  var board = document.getElementById('nf-board'), bg = document.querySelector('.nf__bg');
  var SIGNS = ['$', '€', '₽', '£', '₸', '¥', '₩', '₺', 'S', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
  var calm = matchMedia('(prefers-reduced-motion: reduce)').matches;
  // Floating currency signs in the background.
  for (var i = 0; i < 22; i++) {
    var s = document.createElement('i');
    s.textContent = SIGNS[i % 8];
    s.style.left = (Math.random() * 100) + '%';
    s.style.fontSize = (18 + Math.random() * 46) + 'px';
    s.style.animationDuration = (14 + Math.random() * 18) + 's';
    s.style.animationDelay = (-Math.random() * 30) + 's';
    s.style.opacity = (0.06 + Math.random() * 0.12).toFixed(2);
    bg.appendChild(s);
  }
  function tile(ch) {
    var el = document.createElement('div');
    el.className = 'sf';
    el.innerHTML = '<span class="sf__h sf__t"><i>' + ch + '</i></span><span class="sf__h sf__b"><i>' + ch + '</i></span>' +
      '<span class="sf__h sf__t sf__ft"><i>' + ch + '</i></span><span class="sf__h sf__b sf__fb"><i>' + ch + '</i></span>';
    el._c = ch;
    return el;
  }
  function set(el, part, ch) { el.querySelector(part + ' i').textContent = ch; }
  function flip(el, next, done) {
    var cur = el._c;
    set(el, '.sf__t:not(.sf__ft)', next); set(el, '.sf__b:not(.sf__fb)', cur);
    set(el, '.sf__ft', cur); set(el, '.sf__fb', next);
    el.classList.remove('go'); void el.offsetWidth; el.classList.add('go');
    setTimeout(function () { set(el, '.sf__b:not(.sf__fb)', next); el._c = next; done && done(); }, 150);
  }
  function spin(el, target, steps, delay) {
    setTimeout(function step() {
      if (steps-- <= 0) { flip(el, target, function () { el.classList.add('is-set'); }); return; }
      flip(el, SIGNS[Math.floor(Math.random() * SIGNS.length)], function () { setTimeout(step, 10); });
    }, delay);
  }
  var tiles = ['4', '0', '4'].map(function (c) { var t = tile(calm ? c : '$'); board.appendChild(t); return t; });
  function run() {
    if (calm) return;
    tiles.forEach(function (t, i) { t.classList.remove('is-set'); spin(t, ['4', '0', '4'][i], 10 + i * 5, 250 + i * 120); });
  }
  run();
  board.addEventListener('click', run);
  // Rate counter falls to zero, like the page's "rate".
  var rate = document.getElementById('nf-rate'), v = 12150, fmt = function (x) { return x.toLocaleString('ru-RU', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
  if (calm) rate.textContent = fmt(0);
  else (function tick() { v = v > 1 ? v * 0.86 : 0; rate.textContent = fmt(v); if (v) setTimeout(tick, 40); })();
  // Board tilts a little after the pointer.
  if (!calm) addEventListener('pointermove', function (e) {
    var x = e.clientX / innerWidth - 0.5, y = e.clientY / innerHeight - 0.5;
    board.style.transform = 'rotateY(' + (x * 10).toFixed(2) + 'deg) rotateX(' + (-y * 8).toFixed(2) + 'deg)';
  });
})();
</script>
</body>
</html>

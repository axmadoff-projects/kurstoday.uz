(function () {
  'use strict';
  var D = window.KURS || {};
  var T = D.t || {};
  var $ = function (id) { return document.getElementById(id); };
  var LIMIT = 10;

  // ---------- helpers ----------
  function fmt(v, dec) {
    if (v == null || !isFinite(v)) return '—';
    return new Intl.NumberFormat('ru-RU', { minimumFractionDigits: dec || 0, maximumFractionDigits: dec || 0 }).format(v).replace(/ /g, ' ');
  }
  function rate(v) { return v == null ? '—' : fmt(v, v % 1 ? 2 : 0); }
  function money(v, code) {
    if (code === 'UZS') return fmt(v, 0) + ' ' + T.sum;
    return fmt(v, 2) + ' ' + code;
  }
  function parseAmount(s) {
    var v = parseFloat(String(s).replace(/[\s  ]/g, '').replace(',', '.'));
    return isFinite(v) && v >= 0 ? v : 0;
  }
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function tr(s, vars) { return String(s).replace(/\{(\w+)\}/g, function (_, k) { return vars[k]; }); }
  var PALETTE = ['#1652f0', '#0e9f55', '#0b7a8a', '#4b3fd6', '#1d7fe0', '#12805c', '#2f5bd3', '#0f6e9e'];
  function avatar(name) {
    var h = 0; for (var i = 0; i < name.length; i++) h = (h * 31 + name.charCodeAt(i)) >>> 0;
    var words = name.replace(/[^\p{L}\p{N} ]/gu, '').split(/\s+/).filter(Boolean);
    var ini = words.length > 1 ? words[0][0] + words[1][0] : (words[0] || '?').slice(0, 2);
    return '<span class="ava" style="background:' + PALETTE[h % PALETTE.length] + '">' + esc(ini.toUpperCase()) + '</span>';
  }
  function radio(group, btn) {
    group.querySelectorAll('[role="radio"]').forEach(function (b) { b.setAttribute('aria-checked', b === btn ? 'true' : 'false'); });
  }
  function banksOf(ccy) {
    return (D.banks[ccy] || []).map(function (b) { return { name: b[0], buy: b[1], sell: b[2] }; });
  }

  // ---------- state ----------
  var ccys = Object.keys(D.banks || {});
  var S = { mode: 'buy', ccy: ccys[0], amount: 100, sort: 'best', q: '', all: false };

  // key rate for the user's action: buying currency -> bank sells (lower is better); selling -> bank buys (higher is better)
  function keyOf(b) { return S.mode === 'buy' ? b.sell : b.buy; }
  function better(a, b) { return S.mode === 'buy' ? a - b : b - a; }

  function ranked() {
    var list = banksOf(S.ccy);
    list.forEach(function (b) { b.spread = b.buy != null && b.sell != null ? b.sell - b.buy : null; });
    var cmpNull = function (x, y, f) { if (x == null) return y == null ? 0 : 1; if (y == null) return -1; return f(x, y); };
    list.sort(function (a, b) {
      if (S.sort === 'az') return a.name.localeCompare(b.name);
      if (S.sort === 'spread') return cmpNull(a.spread, b.spread, function (x, y) { return x - y; }) || cmpNull(keyOf(a), keyOf(b), better);
      return cmpNull(keyOf(a), keyOf(b), better) || a.name.localeCompare(b.name);
    });
    return list;
  }

  function stats(list) {
    var keys = list.map(keyOf).filter(function (v) { return v != null; });
    var spreads = list.map(function (b) { return b.spread; }).filter(function (v) { return v != null; });
    var best = keys.length ? (S.mode === 'buy' ? Math.min.apply(null, keys) : Math.max.apply(null, keys)) : null;
    var worst = keys.length ? (S.mode === 'buy' ? Math.max.apply(null, keys) : Math.min.apply(null, keys)) : null;
    return { best: best, worst: worst, minSpread: spreads.length ? Math.min.apply(null, spreads) : null };
  }

  // ---------- finder ----------
  function renderFinder(list, st) {
    if (!$('f-bank')) return;
    var byBest = list.slice().filter(function (b) { return keyOf(b) != null; })
      .sort(function (a, b) { return better(keyOf(a), keyOf(b)); });
    var top = byBest[0];
    var tops = byBest.filter(function (b) { return keyOf(b) === st.best; });
    $('f-bank').textContent = top ? top.name + (tops.length > 1 ? ' +' + (tops.length - 1) : '') : '—';
    $('f-total-label').textContent = S.mode === 'buy' ? T.you_pay : T.you_get;
    $('f-total').textContent = top ? money(S.amount * st.best, 'UZS') : '—';
    $('f-rate').textContent = top ? T.rate_at + ' ' + rate(st.best) + ' ' + T.sum + ' · ' + T.cbu_on + ' ' + rate(D.cbu[S.ccy] && D.cbu[S.ccy].r) : '';
    var save = top ? Math.abs(st.worst - st.best) * S.amount : 0;
    $('f-save').hidden = !(save > 0);
    $('f-save').textContent = tr(T.save_vs_worst, { x: money(save, 'UZS') });
    var alt = byBest.filter(function (b) { return keyOf(b) !== st.best; }).slice(0, 3);
    $('f-alt').innerHTML = alt.map(function (b, i) {
      return '<li><span><em>' + (tops.length + i + 1) + '</em>' + esc(b.name) + '</span><b>' + money(S.amount * keyOf(b), 'UZS') + '</b></li>';
    }).join('');
  }

  // ---------- bank list ----------
  function renderList(list, st) {
    var box = $('b-list'); if (!box) return;
    var q = S.q.trim().toLowerCase();
    var rows = q ? list.filter(function (b) { return b.name.toLowerCase().indexOf(q) !== -1; }) : list;
    var shown = S.all || q ? rows : rows.slice(0, LIMIT);
    var keyCol = S.mode === 'buy' ? 'sell' : 'buy';
    var head = '<div class="list__head"><span>#</span><span>' + esc(T.col_bank || '') + '</span>' +
      '<span class="num' + (keyCol === 'buy' ? ' is-key' : ' not-key') + '" title="' + esc(T.buy_hint) + '">' + esc(T.col_buy) + '</span>' +
      '<span class="num' + (keyCol === 'sell' ? ' is-key' : ' not-key') + '" title="' + esc(T.sell_hint) + '">' + esc(T.col_sell) + '</span>' +
      '<span class="num hide-s" title="' + esc(T.spread_hint) + '">' + esc(T.col_spread) + '</span>' +
      '<span class="num">' + esc(T.col_total) + ' · ' + fmt(S.amount, S.amount % 1 ? 2 : 0) + ' ' + S.ccy + '</span></div>';
    var html = shown.map(function (b) {
      var k = keyOf(b);
      var isTop = k != null && k === st.best;
      var isFair = b.spread != null && b.spread === st.minSpread;
      var rank = list.indexOf(b) + 1;
      var total = k != null ? S.amount * k : null;
      var diff = k != null && st.best != null ? Math.abs(k - st.best) * S.amount : 0;
      var cell = function (v, col) {
        return '<span class="num' + (col === keyCol ? ' is-key' + (isTop ? ' is-top' : '') : ' not-key') + '">' + (v == null ? '<span class="muted">' + esc(T.no_quote) + '</span>' : rate(v)) + '</span>';
      };
      return '<div class="row' + (isTop ? ' row--top' : '') + (k == null ? ' row--dim' : '') + '">' +
        '<span class="row__rank">' + rank + '</span>' +
        '<span class="row__bank">' + avatar(b.name) + '<span>' + esc(b.name) +
          (isTop ? '<span class="tag tag--best">' + esc(T.best_badge) + '</span>' : '') +
          (isFair && !isTop ? '<span class="tag tag--fair">' + esc(T.fair_badge) + '</span>' : '') + '</span></span>' +
        cell(b.buy, 'buy') + cell(b.sell, 'sell') +
        '<span class="num hide-s">' + (b.spread == null ? '—' : rate(b.spread)) + '</span>' +
        '<span class="row__total">' + (total == null ? '—' : '<b>' + fmt(total, 0) + '</b>' + (diff > 0 ? '<small>' + (S.mode === 'buy' ? '+' : '−') + fmt(diff, 0) + '</small>' : '')) + '</span>' +
        '</div>';
    }).join('');
    box.innerHTML = head + (html || '<div class="empty">' + esc(T.no_results) + '</div>');
    var more = $('b-more');
    more.hidden = !!q || rows.length <= LIMIT;
    more.textContent = S.all ? T.show_less : tr(T.show_all, { n: rows.length });
    $('b-sub').textContent = S.ccy + ' · ' + (S.mode === 'buy' ? T.want_buy : T.want_sell);
  }

  function render() {
    if (!S.ccy) return;
    var list = ranked();
    var st = stats(list);
    renderFinder(list, st);
    renderList(list, st);
  }

  // ---------- events ----------
  var finder = $('finder');
  if (finder) {
    var seg = finder.querySelector('.seg');
    seg.addEventListener('click', function (e) {
      var b = e.target.closest('[data-mode]'); if (!b) return;
      radio(seg, b); S.mode = b.dataset.mode; render();
    });
    var chips = finder.querySelector('.chips');
    chips.addEventListener('click', function (e) {
      var b = e.target.closest('[data-ccy]'); if (!b) return;
      radio(chips, b); S.ccy = b.dataset.ccy; render();
    });
    $('f-amount').addEventListener('input', function () { S.amount = parseAmount(this.value); render(); });
  }
  var pills = document.querySelector('.pills');
  if (pills) pills.addEventListener('click', function (e) {
    var b = e.target.closest('[data-sort]'); if (!b) return;
    radio(pills, b); S.sort = b.dataset.sort; render();
  });
  if ($('b-search')) $('b-search').addEventListener('input', function () { S.q = this.value; render(); });
  if ($('b-more')) $('b-more').addEventListener('click', function () { S.all = !S.all; render(); });

  // ---------- converter ----------
  function bestRate(ccy, side) { // side: 'buy' (bank buys from you, max) or 'sell' (bank sells to you, min)
    var list = banksOf(ccy).filter(function (b) { return b[side] != null; });
    if (!list.length) return null;
    list.sort(function (a, b) { return side === 'buy' ? b.buy - a.buy : a.sell - b.sell; });
    return { v: list[0][side], name: list[0].name };
  }
  function convert() {
    if (!$('c-amount')) return;
    var a = parseAmount($('c-amount').value), from = $('c-from').value, to = $('c-to').value;
    var r = function (c) { return c === 'UZS' ? 1 : (D.cbu[c] && D.cbu[c].r); };
    var cbu = r(from) && r(to) ? a * r(from) / r(to) : null;
    $('c-cbu').textContent = cbu == null ? '—' : money(cbu, to);
    $('c-cbu-rate').textContent = from === to ? '' : '1 ' + (from === 'UZS' ? to : from) + ' = ' + rate(r(from === 'UZS' ? to : from)) + ' ' + T.sum;
    var best = null, note = '';
    if (from === to) { best = a; }
    else if (to === 'UZS') { var x = bestRate(from, 'buy'); if (x) { best = a * x.v; note = x.name + ' · ' + rate(x.v); } }
    else if (from === 'UZS') { var y = bestRate(to, 'sell'); if (y) { best = a / y.v; note = y.name + ' · ' + rate(y.v); } }
    else {
      var s1 = bestRate(from, 'buy'), s2 = bestRate(to, 'sell');
      if (s1 && s2) { best = a * s1.v / s2.v; note = s1.name + ' → ' + s2.name; }
    }
    $('c-best').textContent = best == null ? '—' : money(best, to);
    $('c-best-bank').textContent = note;
  }
  if ($('c-amount')) {
    ['c-amount', 'c-from', 'c-to'].forEach(function (id) { $(id).addEventListener('input', convert); });
    $('c-swap').addEventListener('click', function () {
      var f = $('c-from'), t = $('c-to'), fv = f.value, tv = t.value;
      if (f.querySelector('option[value="' + tv + '"]') && t.querySelector('option[value="' + fv + '"]')) { f.value = tv; t.value = fv; convert(); }
    });
  }

  // ---------- charts ----------
  var H = D.hist || { dates: [] };
  function series(code) {
    var out = [];
    (H.dates || []).forEach(function (d, i) { var v = (H[code] || [])[i]; if (v != null) out.push({ d: d, v: v }); });
    return out;
  }
  function pathFor(pts, w, h, pad) {
    var vs = pts.map(function (p) { return p.v; });
    var min = Math.min.apply(null, vs), max = Math.max.apply(null, vs), span = max - min || 1;
    return pts.map(function (p, i) {
      var x = pts.length === 1 ? w / 2 : (i / (pts.length - 1)) * w;
      var y = pad + (1 - (p.v - min) / span) * (h - pad * 2);
      return [x, y];
    });
  }
  function dShort(iso) { var p = iso.split('-'); return +p[2] + ' ' + (D.months || [])[+p[1] - 1]; }

  document.querySelectorAll('[data-spark]').forEach(function (svg) {
    var pts = series(svg.dataset.spark);
    if (pts.length < 2) { svg.style.display = 'none'; return; }
    var xy = pathFor(pts, 100, 28, 2);
    var up = pts[pts.length - 1].v >= pts[0].v;
    svg.innerHTML = '<polyline fill="none" stroke="' + (up ? '#0e9f55' : '#d9443a') + '" stroke-width="2" vector-effect="non-scaling-stroke" points="' + xy.map(function (p) { return p.join(','); }).join(' ') + '"/>';
  });

  function drawChart(code) {
    var svg = $('chart'); if (!svg) return;
    var pts = series(code);
    $('ch-title').textContent = (T.chart_30 || document.getElementById('ch-title').textContent.split(' · ')[0]) + ' · ' + code;
    var fig = svg.closest('figure');
    if (pts.length < 2) { fig.style.display = 'none'; return; }
    fig.style.display = '';
    var W = 600, Hh = 220, xy = pathFor(pts, W, Hh, 16);
    var line = xy.map(function (p) { return p.join(','); }).join(' ');
    var area = '0,' + Hh + ' ' + line + ' ' + W + ',' + Hh;
    var vs = pts.map(function (p) { return p.v; });
    svg.innerHTML =
      '<defs><linearGradient id="g" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#1652f0" stop-opacity=".22"/><stop offset="1" stop-color="#1652f0" stop-opacity="0"/></linearGradient></defs>' +
      [0.25, 0.5, 0.75].map(function (f) { return '<line x1="0" x2="' + W + '" y1="' + Hh * f + '" y2="' + Hh * f + '" stroke="#e4e9f2" stroke-dasharray="4 6" vector-effect="non-scaling-stroke"/>'; }).join('') +
      '<polygon fill="url(#g)" points="' + area + '"/>' +
      '<polyline fill="none" stroke="#1652f0" stroke-width="2.5" stroke-linejoin="round" vector-effect="non-scaling-stroke" points="' + line + '"/>' +
      '<line id="ch-cursor" y1="0" y2="' + Hh + '" stroke="#0e1a33" stroke-opacity=".25" vector-effect="non-scaling-stroke" visibility="hidden"/>';
    var last = pts[pts.length - 1];
    $('ch-val').textContent = rate(last.v) + ' ' + T.sum;
    $('ch-axis').innerHTML = '<span>' + dShort(pts[0].d) + '</span><span>min ' + rate(Math.min.apply(null, vs)) + ' · max ' + rate(Math.max.apply(null, vs)) + '</span><span>' + dShort(last.d) + '</span>';
    svg.onmousemove = function (e) {
      var r = svg.getBoundingClientRect();
      var i = Math.round(((e.clientX - r.left) / r.width) * (pts.length - 1));
      i = Math.max(0, Math.min(pts.length - 1, i));
      var c = $('ch-cursor'); c.setAttribute('x1', xy[i][0]); c.setAttribute('x2', xy[i][0]); c.setAttribute('visibility', 'visible');
      $('ch-val').textContent = dShort(pts[i].d) + ': ' + rate(pts[i].v) + ' ' + T.sum;
    };
    svg.onmouseleave = function () { $('ch-cursor').setAttribute('visibility', 'hidden'); $('ch-val').textContent = rate(last.v) + ' ' + T.sum; };
  }
  var cards = document.querySelector('.cbu__cards');
  if (cards) {
    T.chart_30 = $('ch-title').textContent.split(' · ')[0];
    cards.addEventListener('click', function (e) {
      var b = e.target.closest('[data-code]'); if (!b) return;
      radio(cards, b); drawChart(b.dataset.code);
    });
    drawChart('USD');
  }

  render();
  convert();
})();

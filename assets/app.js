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
  var REDUCED = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  // Animate a number inside el from its previous value to `to`, formatted by f.
  function countTo(el, to, f) {
    if (!el) return;
    var from = el._v == null ? to : el._v;
    el._v = to;
    if (REDUCED || from === to || to == null || !isFinite(to) || !isFinite(from)) { el.textContent = f(to); return; }
    var t0 = performance.now(), dur = 600;
    cancelAnimationFrame(el._raf);
    (function step(now) {
      var k = Math.min(1, (now - t0) / dur), e = 1 - Math.pow(1 - k, 3);
      el.textContent = f(from + (to - from) * e);
      if (k < 1) el._raf = requestAnimationFrame(step);
    })(t0);
  }
  function radio(group, btn) {
    group.querySelectorAll('[role="radio"]').forEach(function (b) { b.setAttribute('aria-checked', b === btn ? 'true' : 'false'); });
  }
  function banksOf(ccy) {
    return (D.banks[ccy] || []).map(function (b) { return { name: b[0], buy: b[1], sell: b[2], slug: b[3] }; });
  }

  // ---------- state ----------
  var ccys = Object.keys(D.banks || {});
  var S = { mode: 'buy', ccy: document.body.dataset.ccy && ccys.indexOf(document.body.dataset.ccy) !== -1 ? document.body.dataset.ccy : ccys[0], amount: 100, sort: 'best', q: '', all: false, open: null, range: 'day' };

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
    var name = top ? top.name : '—';
    if ($('f-bank').textContent !== name) {
      $('f-bank').textContent = name;
      var res = $('f-bank').parentNode; res.classList.remove('flash'); void res.offsetWidth; res.classList.add('flash');
    }
    $('f-total-label').textContent = S.mode === 'buy' ? T.you_pay : T.you_get;
    if (top) countTo($('f-total'), S.amount * st.best, function (v) { return money(Math.round(v), 'UZS'); }); else $('f-total').textContent = '—';
    $('f-rate').textContent = top ? T.rate_at + ' ' + rate(st.best) + ' ' + T.sum + ' · ' + T.cbu_on + ' ' + rate(D.cbu[S.ccy] && D.cbu[S.ccy].r) : '';
    var save = top ? Math.abs(st.worst - st.best) * S.amount : 0;
    $('f-save').hidden = !(save > 0);
    $('f-save').textContent = tr(T.save_vs_worst, { x: money(save, 'UZS') });
    // Next banks after the winner; banks with the same best rate come first and are marked.
    var alt = byBest.slice(1, 4);
    $('f-alt').innerHTML = alt.map(function (b, i) {
      var tie = keyOf(b) === st.best;
      return '<li' + (tie ? ' class="tie"' : '') + '><span><em>' + (i + 2) + '</em>' + esc(b.name) +
        (tie ? ' <i>' + esc(T.same_rate) + '</i>' : '') + '</span><b>' + money(S.amount * keyOf(b), 'UZS') + '</b></li>';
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
      return '<div class="row' + (isTop ? ' row--top' : '') + (k == null ? ' row--dim' : '') + (S.open === b.slug ? ' is-open' : '') + '" data-key="' + esc(b.name) + '" data-slug="' + esc(b.slug) + '" tabindex="0" role="button" aria-expanded="' + (S.open === b.slug) + '">' +
        '<span class="row__rank">' + rank + '</span>' +
        '<span class="row__bank">' + avatar(b.name) + '<span>' + esc(b.name) +
          (isTop ? '<span class="tag tag--best">' + esc(T.best_badge) + '</span>' : '') +
          (isFair && !isTop ? '<span class="tag tag--fair">' + esc(T.fair_badge) + '</span>' : '') + '</span></span>' +
        cell(b.buy, 'buy') + cell(b.sell, 'sell') +
        '<span class="num hide-s">' + (b.spread == null ? '—' : rate(b.spread)) + '</span>' +
        '<span class="row__total">' + (total == null ? '—' : '<b>' + fmt(total, 0) + '</b>' + (diff > 0 ? '<small>' + (S.mode === 'buy' ? '+' : '−') + fmt(diff, 0) + '</small>' : '')) + '</span>' +
        '</div>';
    }).join('');
    // FLIP: remember where each bank row was, swap the markup, then slide rows from old to new place.
    var before = {};
    box.querySelectorAll('.row[data-key]').forEach(function (r) { before[r.dataset.key] = r.getBoundingClientRect().top; });
    box.innerHTML = head + (html || '<div class="empty">' + esc(T.no_results) + '</div>');
    if (!REDUCED) {
      box.querySelectorAll('.row[data-key]').forEach(function (r, i) {
        var old = before[r.dataset.key];
        if (old == null) { r.style.animationDelay = Math.min(i, 12) * 25 + 'ms'; r.classList.add('enter'); return; }
        var dy = old - r.getBoundingClientRect().top;
        if (!dy) return;
        r.style.transform = 'translateY(' + dy + 'px)';
        r.style.transition = 'none';
        requestAnimationFrame(function () { requestAnimationFrame(function () {
          r.style.transition = 'transform .5s cubic-bezier(.2,.8,.2,1)'; r.style.transform = '';
        }); });
      });
    }
    if (S.open) openDetail();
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
    if (typeof drawMap === 'function' && M && M.map) drawMap();
  }

  // ---------- events ----------
  // Every buy/sell switch, currency picker and amount field on the page shows the same state.
  function syncControls(except) {
    document.querySelectorAll('.js-mode').forEach(function (g) {
      g.dataset.mode = S.mode;
      radio(g, g.querySelector('[data-mode="' + S.mode + '"]'));
    });
    document.querySelectorAll('.js-ccy').forEach(function (g) {
      var b = g.querySelector('[data-ccy="' + S.ccy + '"]'); if (b) radio(g, b);
    });
    document.querySelectorAll('.js-amount').forEach(function (i) {
      if (i !== except && parseAmount(i.value) !== S.amount) i.value = String(S.amount).replace('.', ',');
    });
  }
  function update(except) { syncControls(except); render(); saveHash(); }
  document.addEventListener('click', function (e) {
    var m = e.target.closest('.js-mode [data-mode]');
    if (m) { S.mode = m.dataset.mode; update(); return; }
    var c = e.target.closest('.js-ccy [data-ccy]');
    if (c) { S.ccy = c.dataset.ccy; update(); }
  });
  document.querySelectorAll('.js-amount').forEach(function (i) {
    i.addEventListener('input', function () { S.amount = parseAmount(this.value); update(this); });
  });

  // State in the address (#USD-sell-500), so a link opens the same view.
  function saveHash() {
    var h = '#' + S.ccy + '-' + S.mode + '-' + S.amount;
    if (location.hash !== h && history.replaceState) history.replaceState(null, '', h);
  }
  (function readHash() {
    var m = /^#([A-Z]{3})-(buy|sell)-([\d.]+)$/.exec(location.hash);
    if (!m || ccys.indexOf(m[1]) === -1) return;
    S.ccy = m[1]; S.mode = m[2]; S.amount = parseFloat(m[3]) || S.amount;
  })();
  var share = $('b-share');
  if (share) share.addEventListener('click', function () {
    saveHash();
    var label = share.querySelector('span'), old = label.textContent;
    var done = function () { share.classList.add('is-done'); label.textContent = T.copied; setTimeout(function () { share.classList.remove('is-done'); label.textContent = old; }, 1800); };
    if (navigator.clipboard) navigator.clipboard.writeText(location.href).then(done, done); else done();
  });
  var pills = document.querySelector('.pills');
  if (pills) pills.addEventListener('click', function (e) {
    var b = e.target.closest('[data-sort]'); if (!b) return;
    radio(pills, b); S.sort = b.dataset.sort; render();
  });
  if ($('b-search')) $('b-search').addEventListener('input', function () { S.q = this.value; render(); });
  if ($('b-more')) $('b-more').addEventListener('click', function () { S.all = !S.all; render(); });

  // ---------- bank rate history ----------
  var HC = {};
  function loadHist(ccy) {
    if (!HC[ccy]) HC[ccy] = fetch('/api/bank-history.php?ccy=' + ccy).then(function (r) { return r.json(); }).catch(function () { return { banks: {} }; });
    return HC[ccy];
  }
  function openDetail() {
    var row = document.querySelector('#b-list .row[data-slug="' + S.open + '"]');
    if (!row) return;
    var box = document.createElement('div');
    box.className = 'detail';
    box.innerHTML = '<div class="detail__head"><b>' + esc(T.hist_title) + '</b><div class="pills pills--sm">' +
      '<button type="button" data-range="day" aria-checked="' + (S.range === 'day') + '" role="radio">' + esc(T.hist_day) + '</button>' +
      '<button type="button" data-range="week" aria-checked="' + (S.range === 'week') + '" role="radio">' + esc(T.hist_week) + '</button></div></div>' +
      '<div class="detail__body"><p class="muted">' + esc(T.hist_loading) + '</p></div>';
    row.after(box);
    var ccy = S.ccy, slug = S.open;
    loadHist(ccy).then(function (h) {
      if (S.open !== slug || S.ccy !== ccy || !box.isConnected) return;
      box.querySelector('.detail__body').innerHTML = histChart((h.banks || {})[slug] || [], h.now || Date.now() / 1000);
    });
  }
  function histChart(rows, now) {
    var from = now - (S.range === 'day' ? 86400 : 7 * 86400);
    var inWin = rows.filter(function (r) { return r[0] >= from; });
    var before = rows.filter(function (r) { return r[0] < from; }).pop();
    var pts = (before ? [[from, before[1], before[2]]] : []).concat(inWin);
    if (pts.length < 1 || (pts.length === 1 && now - pts[0][0] < 3600)) return '<p class="muted">' + esc(T.hist_empty) + '</p>';
    var t0 = pts[0][0], W = 600, H = 150, pad = 12;
    var vals = []; pts.forEach(function (p) { if (p[1] != null) vals.push(p[1]); if (p[2] != null) vals.push(p[2]); });
    if (!vals.length) return '<p class="muted">' + esc(T.hist_empty) + '</p>';
    var min = Math.min.apply(null, vals), max = Math.max.apply(null, vals), span = max - min || Math.max(1, max * 0.002);
    var X = function (t) { return (t - t0) / Math.max(1, now - t0) * W; };
    var Y = function (v) { return pad + (1 - (v - min) / span) * (H - pad * 2); };
    function step(i) {
      var d = '', prev = null;
      pts.forEach(function (p, k) {
        var v = p[i]; if (v == null) { prev = null; return; }
        var x = X(p[0]), y = Y(v);
        d += prev == null ? 'M' + x + ',' + y : 'H' + x + 'V' + y;
        prev = v;
        if (k === pts.length - 1) d += 'H' + W;
      });
      return d;
    }
    var changes = inWin.length - (before ? 0 : 1);
    var fmtT = function (t) { var d = new Date(t * 1000); return S.range === 'day' ? d.toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit' }) : d.getDate() + ' ' + (D.months || [])[d.getMonth()]; };
    return '<svg class="detail__chart" viewBox="0 0 ' + W + ' ' + H + '" preserveAspectRatio="none">' +
      '<path class="hl hl--buy" d="' + step(1) + '"/><path class="hl hl--sell" d="' + step(2) + '"/></svg>' +
      '<div class="detail__foot"><span>' + fmtT(t0) + '</span>' +
      '<span><i class="lg lg--buy"></i>' + esc(T.col_buy) + ' <i class="lg lg--sell"></i>' + esc(T.col_sell) + ' · ' + tr(T.hist_changes, { n: Math.max(0, changes) }) + ' · ' + rate(min) + '–' + rate(max) + '</span>' +
      '<span>' + fmtT(now) + '</span></div>';
  }
  document.addEventListener('click', function (e) {
    var rg = e.target.closest('.detail [data-range]');
    if (rg) { S.range = rg.dataset.range; render(); return; }
    var row = e.target.closest('#b-list .row[data-slug]');
    if (!row) return;
    S.open = S.open === row.dataset.slug ? null : row.dataset.slug;
    render();
  });
  document.addEventListener('keydown', function (e) {
    if ((e.key === 'Enter' || e.key === ' ') && e.target.matches && e.target.matches('#b-list .row[data-slug]')) { e.preventDefault(); e.target.click(); }
  });


  // ---------- branch map ----------
  var M = { items: null, map: null, layer: null, me: null, markers: [] };
  function loadScript(src) { return new Promise(function (ok, no) { var el = document.createElement('script'); el.src = src; el.onload = ok; el.onerror = no; document.head.appendChild(el); }); }
  function loadLeaflet() {
    if (window.L) return Promise.resolve();
    var css = document.createElement('link'); css.rel = 'stylesheet'; css.href = '/assets/vendor/leaflet/leaflet.css'; document.head.appendChild(css);
    return loadScript('/assets/vendor/leaflet/leaflet.js');
  }
  function km(a, b) {
    var R = 6371, dLat = (b[0] - a[0]) * Math.PI / 180, dLon = (b[1] - a[1]) * Math.PI / 180;
    var x = Math.sin(dLat / 2) * Math.sin(dLat / 2) + Math.cos(a[0] * Math.PI / 180) * Math.cos(b[0] * Math.PI / 180) * Math.sin(dLon / 2) * Math.sin(dLon / 2);
    return 2 * R * Math.asin(Math.sqrt(x));
  }
  // Quote of a branch's bank for the current currency and action.
  function quoteMap() {
    var q = {}; banksOf(S.ccy).forEach(function (b) { q[b.slug] = b; });
    return q;
  }
  function drawMap() {
    if (!M.map) return;
    var q = quoteMap(), st = stats(ranked());
    var vals = Object.keys(q).map(function (k) { return keyOf(q[k]); }).filter(function (v) { return v != null; });
    var worst = st.worst, best = st.best;
    M.layer.clearLayers(); M.markers = [];
    M.items.forEach(function (it) {
      var b = q[it.slug], k = b ? keyOf(b) : null;
      // 0 = best, 1 = worst
      var pos = k == null || best == null || worst === best ? 1 : Math.abs(k - best) / Math.abs(worst - best);
      var isBest = k != null && k === best;
      var color = k == null ? '#a9b4c8' : isBest ? '#0e9f55' : pos < .35 ? '#1652f0' : pos < .7 ? '#6b8cf5' : '#b9c7f3';
      var m = L.circleMarker([it.lat, it.lon], { radius: isBest ? 9 : 6, color: '#fff', weight: 2, fillColor: color, fillOpacity: 1 });
      var name = b ? b.name : it.name;
      var dest = it.lat + ',' + it.lon;
      m.bindPopup('<div class="pop"><b>' + esc(name) + '</b>' + (it.addr ? '<span class="muted">' + esc(it.addr) + '</span>' : '') +
        '<div class="r' + (isBest ? ' best' : '') + '">' + (k == null ? esc(T.no_quote) : rate(k) + ' ' + esc(T.sum)) + '</div>' +
        (k != null ? '<div class="muted">' + esc(T.col_total) + ': ' + money(S.amount * k, 'UZS') + '</div>' : '') +
        '<a target="_blank" rel="noopener" href="https://www.google.com/maps/dir/?api=1&destination=' + dest + '">' + esc(T.map_route) + ' · Google</a>' +
        '<a target="_blank" rel="noopener" href="https://yandex.uz/maps/?rtext=~' + dest + '&rtt=auto">Yandex</a></div>');
      m.addTo(M.layer);
      if (isBest) m.bringToFront();
      M.markers.push({ m: m, it: it, k: k, isBest: isBest, name: name });
    });
    listNear();
  }
  // Side list: branches near the map centre (or the user), best quote first, then distance.
  function listNear() {
    var c = M.me || [M.map.getCenter().lat, M.map.getCenter().lng];
    var near = M.markers.filter(function (x) { return x.k != null; })
      .map(function (x) { x.d = km(c, [x.it.lat, x.it.lon]); return x; })
      .filter(function (x) { return x.d < 5; })
      .sort(function (a, b) { return better(a.k, b.k) || a.d - b.d; })
      .slice(0, 12);
    $('m-list').innerHTML = '<li class="head">' + esc(T.map_near) + ' · ' + S.ccy + '</li>' + near.map(function (x, i) {
      return '<li data-i="' + M.markers.indexOf(x) + '"><b>' + esc(x.name) + '</b><span class="r' + (x.isBest ? ' best' : '') + '">' + rate(x.k) + '</span>' +
        '<small>' + (x.it.addr ? esc(x.it.addr) + ' · ' : '') + fmt(x.d, 1) + ' ' + esc(T.map_km) + '</small></li>';
    }).join('');
  }
  function initMap() {
    if (M.map) return;
    loadLeaflet().then(function () {
      M.map = L.map('m-map', { scrollWheelZoom: false, preferCanvas: true }).setView([41.3111, 69.2797], 12);
      L.tileLayer('https://{s}.basemaps.cartocdn.com/rastertiles/voyager/{z}/{x}/{y}{r}.png', {
        maxZoom: 19, subdomains: 'abcd',
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> &copy; <a href="https://carto.com/attributions">CARTO</a>'
      }).addTo(M.map);
      M.layer = L.layerGroup().addTo(M.map);
      M.map.on('moveend', function () { if (!M.me) listNear(); });
      drawMap();
    });
  }
  var mapSec = $('map');
  if (mapSec) {
    fetch('/api/branches.php?v=' + (D.bv || 0)).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.items || !d.items.length) return;
      M.items = d.items;
      mapSec.hidden = false;
      if ('IntersectionObserver' in window) {
        var mo = new IntersectionObserver(function (es) { if (es[0].isIntersecting) { mo.disconnect(); initMap(); } }, { rootMargin: '300px' });
        mo.observe(mapSec);
      } else initMap();
    }).catch(function () {});
    $('m-list').addEventListener('click', function (e) {
      var li = e.target.closest('li[data-i]'); if (!li) return;
      var x = M.markers[+li.dataset.i]; M.map.setView([x.it.lat, x.it.lon], 16); x.m.openPopup();
    });
    $('m-locate').addEventListener('click', function () {
      var btn = this;
      if (!navigator.geolocation) { $('m-sub').textContent = T.map_denied; return; }
      btn.classList.add('is-busy');
      initMap();
      navigator.geolocation.getCurrentPosition(function (p) {
        btn.classList.remove('is-busy');
        M.me = [p.coords.latitude, p.coords.longitude];
        var go = function () {
          if (!M.map) return setTimeout(go, 100);
          M.map.setView(M.me, 14);
          L.marker(M.me, { icon: L.divIcon({ className: '', html: '<div class="me-dot"></div>', iconSize: [16, 16] }) }).addTo(M.map);
          listNear();
        };
        go();
      }, function () { btn.classList.remove('is-busy'); $('m-sub').textContent = T.map_denied; }, { enableHighAccuracy: true, timeout: 10000 });
    });
  }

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
    var FLAG = { USD: 'us', EUR: 'eu', RUB: 'ru', GBP: 'gb', KZT: 'kz', CNY: 'cn', UZS: 'uz' };
    [['c-from', from], ['c-to', to]].forEach(function (p) {
      var img = $(p[0]).parentNode.querySelector('.js-flag');
      if (img && FLAG[p[1]]) img.src = '/assets/flags/' + FLAG[p[1]] + '.svg';
    });
    if (cbu == null) $('c-cbu').textContent = '—'; else countTo($('c-cbu'), cbu, function (v) { return money(v, to); });
    $('c-cbu-rate').textContent = from === to ? '' : '1 ' + (from === 'UZS' ? to : from) + ' = ' + rate(r(from === 'UZS' ? to : from)) + ' ' + T.sum;
    var best = null, note = '';
    if (from === to) { best = a; }
    else if (to === 'UZS') { var x = bestRate(from, 'buy'); if (x) { best = a * x.v; note = x.name + ' · ' + rate(x.v); } }
    else if (from === 'UZS') { var y = bestRate(to, 'sell'); if (y) { best = a / y.v; note = y.name + ' · ' + rate(y.v); } }
    else {
      var s1 = bestRate(from, 'buy'), s2 = bestRate(to, 'sell');
      if (s1 && s2) { best = a * s1.v / s2.v; note = s1.name + ' → ' + s2.name; }
    }
    if (best == null) $('c-best').textContent = '—'; else countTo($('c-best'), best, function (v) { return money(v, to); });
    $('c-best-bank').textContent = note;
  }
  if ($('c-amount')) {
    ['c-amount', 'c-from', 'c-to'].forEach(function (id) { $(id).addEventListener('input', convert); });
    $('c-swap').addEventListener('click', function () {
      var f = $('c-from'), t = $('c-to'), fv = f.value, tv = t.value;
      if (f.querySelector('option[value="' + tv + '"]') && t.querySelector('option[value="' + fv + '"]')) { f.value = tv; t.value = fv; convert(); }
      this.classList.toggle('spin');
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
      '<polygon class="area" fill="url(#g)" points="' + area + '"/>' +
      '<polyline class="line" fill="none" stroke="#1652f0" stroke-width="2.5" stroke-linejoin="round" vector-effect="non-scaling-stroke" points="' + line + '"/>' +
      '<circle class="end" cx="' + xy[xy.length - 1][0] + '" cy="' + xy[xy.length - 1][1] + '" r="5" fill="#1652f0" stroke="#fff" stroke-width="2"/>' +
      '<line id="ch-cursor" y1="0" y2="' + Hh + '" stroke="#0e1a33" stroke-opacity=".25" vector-effect="non-scaling-stroke" visibility="hidden"/>';
    svg.classList.remove('draw'); void svg.getBoundingClientRect(); svg.classList.add('draw');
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

  // Reveal blocks as they scroll into view; count up the hero numbers once.
  if ('IntersectionObserver' in window && !REDUCED) {
    var io = new IntersectionObserver(function (es) {
      es.forEach(function (e) { if (e.isIntersecting) { e.target.classList.add('in'); io.unobserve(e.target); } });
    }, { threshold: 0.12 });
    document.querySelectorAll('.reveal').forEach(function (el) { io.observe(el); });
  } else {
    document.querySelectorAll('.reveal').forEach(function (el) { el.classList.add('in'); });
  }
  document.querySelectorAll('[data-count]').forEach(function (el) {
    var to = parseFloat(el.dataset.count); if (!to) return;
    el._v = 0; el.textContent = '0';
    countTo(el, to, function (v) { return to >= 100 ? fmt(Math.round(v), 0) : fmt(v, to % 1 ? 2 : 0); });
  });

  syncControls();
  render();
  convert();
})();

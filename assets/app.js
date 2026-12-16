// ---------- anonymous usage stats: one page view + batched clicks to /api/track.php ----------
(function () {
  'use strict';
  if (!navigator.sendBeacon || /bot|headless/i.test(navigator.userAgent)) return;
  var q = [], timer = 0;
  var path = location.pathname.replace(/index\.php$/, '') || '/';
  // Visit id for this tab (grouping clicks into one visit) and how many visits this browser has made.
  var sid = '', visitNo = 1;
  try {
    sid = sessionStorage.getItem('kt_sid') || '';
    if (!sid) {
      sid = Math.random().toString(36).slice(2, 12);
      sessionStorage.setItem('kt_sid', sid);
      visitNo = (+localStorage.getItem('kt_visits') || 0) + 1;
      localStorage.setItem('kt_visits', visitNo);
    } else visitNo = +localStorage.getItem('kt_visits') || 1;
  } catch (e) {}
  function send(view) {
    if (!view && !q.length) return;
    var ref = '';
    try { ref = document.referrer ? new URL(document.referrer).hostname : ''; } catch (e) {}
    var body = { v: view ? 1 : 0, p: path, l: document.documentElement.lang === 'ru' ? 'ru' : 'uz',
      d: matchMedia('(max-width: 760px)').matches ? 'm' : 'd', r: view ? ref : '', e: q.splice(0, 40), s: sid };
    if (view) {
      body.ru = document.referrer.slice(0, 300); body.u = location.search.slice(1, 400);
      body.n = visitNo; body.sc = screen.width + 'x' + screen.height;
    }
    navigator.sendBeacon('/api/track.php', new Blob([JSON.stringify(body)], { type: 'application/json' }));
  }
  function track(name) {
    q.push(String(name).slice(0, 60));
    clearTimeout(timer); timer = setTimeout(function () { send(false); }, 4000);
  }
  window.ktTrack = track;
  send(true);
  addEventListener('pagehide', function () { send(false); });
  document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') send(false); });

  // What a click on an element means, most specific first.
  var RULES = [
    ['[data-track]', function (el) { return el.dataset.track; }],
    ['#b-list .row[data-slug]', function (el) { return el.classList.contains('is-open') ? null : 'bank_open:' + el.dataset.slug; }],
    ['.js-mode [data-mode]', function (el) { return 'mode:' + el.dataset.mode; }],
    ['.js-ccy [data-ccy]', function (el) { return 'currency:' + el.dataset.ccy; }],
    ['.js-unit [data-unit]', function (el) { return 'unit:' + el.dataset.unit; }],
    ['#f-quick button', function () { return 'quick_amount'; }],
    ['#ai-tabs [data-tab]', function (el) { return 'analytics_tab:' + el.dataset.tab; }],
    ['.ccard[data-code]', function (el) { return 'cbu_card:' + el.dataset.code; }],
    ['.nav a, .foot a[href^="#"]', function (el) { return 'nav:' + el.getAttribute('href').replace('#', ''); }],
    ['.lang a', function (el) { return 'lang:' + el.getAttribute('hreflang'); }],
    ['#b-share', function () { return 'share_link'; }],
    ['#b-more', function () { return 'show_all_banks'; }],
    ['#m-locate', function () { return 'map_locate'; }],
    ['.pills button', function (el) { return 'sort:' + (el.dataset.sort || ''); }],
    ['.all summary', function () { return 'cbu_all'; }]
  ];
  document.addEventListener('click', function (e) {
    for (var i = 0; i < RULES.length; i++) {
      var el = e.target.closest && e.target.closest(RULES[i][0]);
      if (el) { var n = RULES[i][1](el); if (n) track(n.replace(/[^A-Za-z0-9_:#.\-]/g, '_')); return; }
    }
  }, true);
})();

(function () {
  'use strict';
  var D = window.KURS || {};
  // When rates were last checked, "21:00" in Tashkent time: shown next to each bank's source.
  var SRC_TIME = D.checked ? new Date(D.checked).toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Tashkent' }) : '';
  var T = D.t || {};
  var $ = function (id) { return document.getElementById(id); };
  var LIMIT = matchMedia('(max-width: 600px)').matches ? 5 : 10;

  // ---------- helpers ----------
  function fmt(v, dec) {
    if (v == null || !isFinite(v)) return '—';
    return new Intl.NumberFormat('ru-RU', { minimumFractionDigits: dec || 0, maximumFractionDigits: dec || 0 }).format(v).replace(/[  ]/g, ' ');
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
    return (D.banks[ccy] || []).map(function (b) { return { name: b[0], buy: b[1], sell: b[2], slug: b[3], site: !!b[4] }; });
  }

  // ---------- state ----------
  var ccys = Object.keys(D.banks || {});
  var S = { mode: 'buy', ccy: document.body.dataset.ccy && ccys.indexOf(document.body.dataset.ccy) !== -1 ? document.body.dataset.ccy : ccys[0], amount: 100, unit: 'ccy', sort: 'best', q: '', all: false, open: null, range: 'day' };

  // key rate for the user's action: buying currency -> bank sells (lower is better); selling -> bank buys (higher is better)
  // The bank list has its own buy/sell switch (S.lmode), independent of the finder above it.
  function listMode() { return S.lmode || S.mode; }
  function withMode(m, fn) { var o = S.mode; S.mode = m; try { return fn(); } finally { S.mode = o; } }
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

  // What the user pays/gets at a bank rate k. Amount in currency -> sums; amount in sums -> currency.
  function tot(k) { return k == null ? null : S.unit === 'uzs' ? S.amount / k : S.amount * k; }
  function totFmt(v) { return S.unit === 'uzs' ? money(v, S.ccy) : money(Math.round(v), 'UZS'); }
  function amountLabel() { return S.unit === 'uzs' ? fmt(S.amount, 0) + ' ' + T.sum : fmt(S.amount, S.amount % 1 ? 2 : 0) + ' ' + S.ccy; }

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
    $('f-total-label').textContent = S.unit === 'uzs' ? (S.mode === 'buy' ? T.you_receive : T.you_need) : (S.mode === 'buy' ? T.you_pay : T.you_get);
    if (top) countTo($('f-total'), tot(st.best), totFmt); else $('f-total').textContent = '—';
    $('finder').classList.toggle('is-sell', S.mode === 'sell');
    $('f-rate').textContent = top ? T.rate_at + ' ' + rate(st.best) + ' ' + T.sum + ' · ' + T.cbu_on + ' ' + rate(D.cbu[S.ccy] && D.cbu[S.ccy].r) : '';
    var save = top ? Math.abs(tot(st.worst) - tot(st.best)) : 0;
    $('f-save').hidden = !(save > 0.004);
    $('f-save').textContent = tr(T.save_short, { x: totFmt(save) });
    $('f-save').title = tr(T.save_vs_worst, { x: totFmt(save) });
    // Quick amounts: typical sums for the chosen unit.
    var qv = S.unit === 'uzs' ? [1e6, 5e6, 10e6, 50e6] : [100, 500, 1000, 5000];
    var qk = S.unit + S.ccy + S.amount;
    if ($('f-quick') && $('f-quick')._k !== qk) {
      $('f-quick')._k = qk;
      $('f-quick').innerHTML = '<span>' + esc(T.quick) + '</span>' + qv.map(function (v) {
        return '<button type="button" data-amt="' + v + '"' + (v === S.amount ? ' aria-pressed="true"' : '') + '>' + fmt(v, 0) + (S.unit === 'uzs' ? '' : ' ' + esc(S.ccy)) + '</button>';
      }).join('');
    }
    // Next banks after the winner; banks with the same best rate come first and are marked.
    var alt = byBest.slice(1, 5);
    // Wider gaps between digit groups: "1 213 000" instead of a tight "1213000".
    var spaced = function (s) { return esc(s).replace(/[\u00a0\u202f]/g, '<span class="gap"></span>'); };
    var range = st.worst != null && st.best != null ? Math.abs(tot(st.worst) - tot(st.best)) : 0;
    $('f-alt').innerHTML = alt.map(function (b, i) {
      var k = keyOf(b);
      var tie = k === st.best;
      var d = Math.abs(tot(k) - tot(st.best));
      // buy: you pay more (or, counting in sums, get less currency); sell: you get less (or need more currency)
      var word = S.unit === 'uzs' ? (S.mode === 'buy' ? T.alt_less : T.alt_more) : (S.mode === 'buy' ? T.alt_dearer : T.alt_less);
      var close = range > 0 ? Math.max(6, Math.round(100 - d / range * 100)) : 100;
      return '<li class="alt' + (tie ? ' tie' : '') + '" style="--d:' + (i * 80) + 'ms;--w:' + close + '%">' +
        '<em class="alt__rank">' + (i + 2) + '</em>' +
        '<span class="alt__who"><strong class="alt__name">' + esc(b.name) + '</strong>' +
          
          '<span class="alt__bar" aria-hidden="true"><span></span></span></span>' +
        '<span class="alt__rate">' + spaced(rate(k)) + '</span>' +
        '<span class="alt__tag' + (tie ? ' alt__tag--tie' : '') + '">' + (tie ? '<span class="alt__l">' + esc(T.same_rate) + '</span><span class="alt__s">=</span>' : '<span class="alt__l">' + spaced(tr(word, { x: totFmt(d) })) + '</span><span class="alt__s">' + ((S.mode === 'buy') === (S.unit !== 'uzs') ? '+' : '−') + spaced(totFmt(d)) + '</span>') + '</span></li>';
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
      '<span class="num">' + esc(T.col_total) + ' · ' + amountLabel() + '</span></div>';
    var html = shown.map(function (b) {
      var k = keyOf(b);
      var isTop = k != null && k === st.best;
      var isFair = b.spread != null && b.spread === st.minSpread;
      var rank = list.indexOf(b) + 1;
      var total = tot(k);
      var diff = k != null && st.best != null ? Math.abs(tot(k) - tot(st.best)) : 0;
      var dec = S.unit === 'uzs' ? 2 : 0;
      // In sums mode buying gets you less currency at a worse bank, selling needs more of it.
      var word = S.unit === 'uzs' ? (S.mode === 'buy' ? T.alt_less : T.alt_more) : (S.mode === 'buy' ? T.alt_dearer : T.alt_less);
      var cell = function (v, col) {
        return '<span class="num' + (col === keyCol ? ' is-key' + (isTop ? ' is-top' : '') : ' not-key') + '">' + (v == null ? '<span class="muted">' + esc(T.no_quote) + '</span>' : rate(v)) + '</span>';
      };
      return '<div class="row' + (isTop ? ' row--top' : '') + (k == null ? ' row--dim' : '') + (S.open === b.slug ? ' is-open' : '') + '" data-key="' + esc(b.name) + '" data-slug="' + esc(b.slug) + '" tabindex="0" role="button" aria-expanded="' + (S.open === b.slug) + '">' +
        '<span class="row__rank">' + rank + '</span>' +
        '<span class="row__bank">' + avatar(b.name) + '<span class="row__who"><span class="row__nm">' + esc(b.name) +
          (isTop ? '<span class="tag tag--best">' + esc(T.best_badge) + '</span>' : '') +
          (isFair && !isTop ? '<span class="tag tag--fair">' + esc(T.fair_badge) + '</span>' : '') + '</span>' +
          (SRC_TIME ? '<small class="src' + (b.site ? ' src--site' : '') + '"><i aria-hidden="true"></i>' + esc(tr(b.site ? T.upd_at : T.chk_at, { t: SRC_TIME })) + '</small>' : '') + '</span></span>' +
        cell(b.buy, 'buy') + cell(b.sell, 'sell') +
        '<span class="num hide-s">' + (b.spread == null ? '—' : rate(b.spread)) + '</span>' +
        '<span class="row__total">' + (total == null ? '—' : '<b>' + fmt(total, dec) + '</b>' + (diff > 0.004 ? '<small>' + esc(tr(word, { x: totFmt(diff) })) + '</small>' : '')) + '</span>' +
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
    $('b-sub').textContent = S.ccy + ' · ' + (S.mode === 'buy' ? T.want_buy : T.want_sell) + (SRC_TIME ? ' · ' + tr(T.upd_at, { t: SRC_TIME }) : '');
  }

  function render() {
    if (!S.ccy) return;
    if (!S.lmode) S.lmode = S.mode;
    var list = ranked();
    var st = stats(list);
    renderFinder(list, st);
    var lm = listMode();
    if (lm === S.mode) renderList(list, st);
    else withMode(lm, function () { var l = ranked(); renderList(l, stats(l)); });
    renderSpread(list, st);
    renderAI(list, st);
    mpRender(false);
    if (typeof drawMap === 'function' && M && M.map) drawMap();
  }

  // ---------- events ----------
  // Every buy/sell switch, currency picker and amount field on the page shows the same state.
  function syncControls(except) {
    document.querySelectorAll('.js-mode').forEach(function (g) {
      var m = g.classList.contains('js-lmode') ? listMode() : S.mode;
      g.dataset.mode = m;
      radio(g, g.querySelector('[data-mode="' + m + '"]'));
    });
    document.querySelectorAll('.js-ccy').forEach(function (g) {
      var b = g.querySelector('[data-ccy="' + S.ccy + '"]'); if (b) radio(g, b);
    });
    document.querySelectorAll('.js-unit').forEach(function (g) {
      radio(g, g.querySelector('[data-unit="' + S.unit + '"]'));
      g.querySelector('.js-unit-ccy').textContent = S.ccy;
    });
    document.querySelectorAll('.js-amount-unit').forEach(function (el) { el.textContent = S.unit === 'uzs' ? T.sum : S.ccy; });
    document.querySelectorAll('.js-amount').forEach(function (i) {
      if (i !== except && parseAmount(i.value) !== S.amount) i.value = group(String(S.amount).replace('.', ','));
    });
  }
  // Amount fields show thousands separated by spaces (1 000 000); the caret stays after the same digit.
  function group(v) {
    var m = String(v).replace(/[^\d.,]/g, '').replace('.', ',').split(',');
    var int = (m[0] || '').replace(/^0+(?=\d)/, '').replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
    return m.length > 1 ? int + ',' + m.slice(1).join('').slice(0, 2) : int;
  }
  function fmtInput(el) {
    var pos = el.selectionStart == null ? el.value.length : el.selectionStart;
    var digitsBefore = el.value.slice(0, pos).replace(/[^\d,.]/g, '').length;
    var out = group(el.value);
    if (out === el.value) return;
    el.value = out;
    var k = 0, i = 0;
    while (i < out.length && k < digitsBefore) { if (/[\d,]/.test(out[i])) k++; i++; }
    try { el.setSelectionRange(i, i); } catch (e) {}
  }
  function update(except) { syncControls(except); render(); saveHash(); }
  document.addEventListener('click', function (e) {
    var m = e.target.closest('.js-mode [data-mode]');
    if (m) {
      if (m.closest('.js-lmode')) S.lmode = m.dataset.mode; else S.mode = m.dataset.mode;
      update(); return;
    }
    var c = e.target.closest('.js-ccy [data-ccy]');
    if (c) { S.ccy = c.dataset.ccy; update(); return; }
    var u = e.target.closest('.js-unit [data-unit]');
    if (u && u.dataset.unit !== S.unit) {
      // Keep the same money: 100 USD <-> 1 212 000 sum at the best rate.
      var k = stats(ranked()).best;
      if (k) S.amount = S.unit === 'ccy' ? Math.round(S.amount * k / 1000) * 1000 : Math.round(S.amount / k);
      S.unit = u.dataset.unit;
      syncControls(); render(); saveHash();
    }
  });
  document.querySelectorAll('.js-amount').forEach(function (i) {
    i.value = group(i.value);
    i.addEventListener('input', function () { fmtInput(this); S.amount = parseAmount(this.value); update(this); });
  });

  // State in the address (#USD-sell-500), so a link opens the same view.
  function saveHash() {
    var h = '#' + S.ccy + '-' + S.mode + '-' + S.amount + (S.unit === 'uzs' ? '-uzs' : '');
    if (location.hash !== h && history.replaceState) history.replaceState(null, '', h);
  }
  (function readHash() {
    var m = /^#([A-Z]{3})-(buy|sell)-([\d.]+)(-uzs)?$/.exec(location.hash);
    if (!m || ccys.indexOf(m[1]) === -1) return;
    S.ccy = m[1]; S.mode = m[2]; S.amount = parseFloat(m[3]) || S.amount; if (m[4]) S.unit = 'uzs';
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
  if ($('f-quick')) $('f-quick').addEventListener('click', function (e) {
    var btn = e.target.closest('[data-amt]'); if (!btn) return;
    var inp = $('f-amount'); inp.value = btn.dataset.amt; inp.dispatchEvent(new Event('input', { bubbles: true }));
  });
  if ($('b-search')) $('b-search').addEventListener('input', function () { S.q = this.value; render(); });
  if ($('b-more')) $('b-more').addEventListener('click', function () { S.all = !S.all; render(); });

  // ---------- spread: every bank as a dot on one axis ----------
  function renderSpread(list, st) {
    var ax = $('sp-axis'); if (!ax) return;
    var cbu = D.cbu[S.ccy] && D.cbu[S.ccy].r;
    var pts = list.filter(function (b) { return keyOf(b) != null; });
    if (!pts.length) { ax.hidden = true; return; }
    ax.hidden = false;
    var vals = pts.map(keyOf).concat(cbu ? [cbu] : []);
    var lo = Math.min.apply(null, vals), hi = Math.max.apply(null, vals), pad = (hi - lo) * 0.06 || 1;
    lo -= pad; hi += pad;
    // Buying: cheapest (best) on the left. Selling: highest (best) on the left.
    var X = function (v) { var p = (v - lo) / (hi - lo) * 100; return S.mode === 'buy' ? p : 100 - p; };
    // Stack banks that share a rate.
    var seen = {}, dots = ax._dots || (ax._dots = {});
    var keep = {};
    pts.sort(function (a, b) { return better(keyOf(a), keyOf(b)) || a.name.localeCompare(b.name); }).forEach(function (b, i) {
      var k = keyOf(b), lvl = seen[k] = (seen[k] || 0) + 1;
      var el = dots[b.slug];
      if (!el) {
        el = dots[b.slug] = document.createElement('button');
        el.type = 'button'; el.className = 'sp__dot'; el.dataset.slug = b.slug;
        el.style.left = (cbu ? X(cbu) : 50) + '%'; el.style.setProperty('--lvl', 0);
        el.innerHTML = '<span class="sp__tip"></span>';
        ax.appendChild(el);
      }
      keep[b.slug] = 1;
      el.classList.toggle('is-best', k === st.best);
      el.classList.toggle('is-worst', k === st.worst && st.worst !== st.best);
      el.style.transitionDelay = (REDUCED ? 0 : Math.min(i, 30) * 18) + 'ms';
      el.querySelector('.sp__tip').innerHTML = '<b>' + esc(b.name) + '</b>' + rate(k) + ' ' + esc(T.sum);
      el.setAttribute('aria-label', b.name + ' ' + rate(k));
      if (ax._live) requestAnimationFrame(function () { el.style.left = X(k) + '%'; el.style.setProperty('--lvl', lvl - 1); });
    });
    Object.keys(dots).forEach(function (s) { if (!keep[s]) { dots[s].remove(); delete dots[s]; } });
    var cl = ax.querySelector('.sp__cbu');
    if (!cl) { cl = document.createElement('div'); cl.className = 'sp__cbu'; ax.appendChild(cl); }
    cl.hidden = !cbu;
    if (cbu) { cl.style.left = X(cbu) + '%'; cl.innerHTML = '<span>' + esc(T.sp_cbu) + ' ' + rate(cbu) + '</span>'; }
    var maxLvl = Math.max.apply(null, Object.keys(seen).map(function (k) { return seen[k]; }));
    ax.style.setProperty('--rows', Math.max(3, maxLvl));
    // Best and worst quotes are labelled under their own dots, not at the axis ends.
    $('sp-lo').textContent = rate(st.best); $('sp-lo').style.left = X(st.best) + '%';
    $('sp-hi').textContent = rate(st.worst); $('sp-hi').style.left = X(st.worst) + '%';
    // Key numbers.
    var gap = Math.abs(st.worst - st.best);
    $('sp-gap').textContent = rate(gap) + ' ' + T.sum;
    $('sp-gap-n').textContent = tr(T.sp_per, { a: fmt(1000, 0) + ' ' + S.ccy, x: money(gap * 1000, 'UZS') });
    // Banks that moved their quote today (the one that matters for the chosen operation).
    var mv = dayMoves();
    $('sp-avg').innerHTML = mv ? '<i class="up">▲</i> ' + mv.up + ' <i class="down">▼</i> ' + mv.down : '—';
    $('sp-avg-n').textContent = tr(T.sp_moves_n, { kind: S.mode === 'buy' ? T.ai_k_sell : T.ai_k_buy });
    var ws = cbuSeries(S.ccy);
    if (ws.length > 5) {
      var wd = ws[ws.length - 1] - ws[Math.max(0, ws.length - 6)];
      $('sp-near').textContent = sgn(Math.round(wd * 100) / 100, 2) + ' ' + T.sum;
      $('sp-near-n').textContent = sgn(pct(ws[ws.length - 1], ws[Math.max(0, ws.length - 6)]), 2) + '%';
    }
  }
  // Today's quote changes for the current currency and operation: {up, down, n}.
  function dayMoves() {
    var m = D.moves && D.moves[S.ccy]; if (!m) return null;
    var k = S.mode === 'buy' ? 'sell' : 'buy', up = (m[k + '_up'] || []).length, down = (m[k + '_down'] || []).length;
    return { up: up, down: down, n: up + down };
  }
  // Tomorrow's CBU rate (shown on the chart once the CBU has published it): {d, r, date} or null.
  function drawNext() {
    var nx = D.cbuNext && (D.cbuNext[S.ccy] || null);
    if (!nx) return null;
    return { d: Math.round(nx.d * 100) / 100, r: nx.r, date: nx.date };
  }
  var spAx = $('sp-axis');
  // Dots start on the CBU line and fly to their places when the block scrolls into view.
  if (spAx) {
    if ('IntersectionObserver' in window && !REDUCED) {
      var spo = new IntersectionObserver(function (es) { if (es[0].isIntersecting) { spo.disconnect(); spAx._live = true; render(); } }, { threshold: .35 });
      spo.observe(spAx);
    } else spAx._live = true;
  }
  if (spAx) spAx.addEventListener('click', function (e) {
    var d = e.target.closest('.sp__dot'); if (!d) return;
    S.open = d.dataset.slug; S.all = true; render();
    var row = document.querySelector('#b-list .row[data-slug="' + d.dataset.slug + '"]');
    if (row) row.scrollIntoView({ behavior: REDUCED ? 'auto' : 'smooth', block: 'center' });
  });

  // Next scheduled refresh: cron runs at :00 and :30 Tashkent time.
  (function nextUpdate() {
    var els = document.querySelectorAll('.js-next'); if (!els.length) return;
    var slot = 1800000, next = Math.ceil((Date.now() + 1) / slot) * slot;
    var t = new Intl.DateTimeFormat('ru-RU', { hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Tashkent' }).format(new Date(next));
    els.forEach(function (el) { el.textContent = ' · ' + tr(T.next_upd, { t: t }); });
    setTimeout(nextUpdate, next - Date.now() + 1000);
  })();

  // ---------- analytics ----------
  var AI = { tab: 'sum', live: false };
  function cbuSeries(code) {
    var out = []; (H.dates || []).forEach(function (d, i) { var v = (H[code] || [])[i]; if (v != null) out.push(v); });
    return out;
  }
  function pct(a, b) { return b ? (a - b) / b * 100 : 0; }
  function sgn(v, dec) { return (v > 0 ? '+' : v < 0 ? '−' : '') + fmt(Math.abs(v), dec); }
  // Benefit index: for every currency and both actions, 100 = this bank has the best rate, 0 = the worst.
  function bankIndex() {
    var acc = {};
    ccys.forEach(function (c) {
      var bs = banksOf(c);
      ['sell', 'buy'].forEach(function (side) {
        var v = bs.map(function (b) { return b[side]; }).filter(function (x) { return x != null; });
        if (v.length < 3) return;
        var best = side === 'sell' ? Math.min.apply(null, v) : Math.max.apply(null, v);
        var worst = side === 'sell' ? Math.max.apply(null, v) : Math.min.apply(null, v);
        bs.forEach(function (b) {
          if (b[side] == null) return;
          var a = acc[b.slug] || (acc[b.slug] = { name: b.name, slug: b.slug, sum: 0, n: 0, wins: 0 });
          a.sum += worst === best ? 100 : 100 * Math.abs(worst - b[side]) / Math.abs(worst - best);
          a.n++; if (b[side] === best) a.wins++;
        });
      });
    });
    return Object.keys(acc).map(function (k) { var a = acc[k]; a.score = a.sum / a.n; return a; })
      .filter(function (a) { return a.n >= 2; })
      .sort(function (a, b) { return b.score - a.score || b.wins - a.wins; });
  }
  function bars(el, rows) {
    el.innerHTML = rows.map(function (r, i) {
      return '<li style="--w:' + Math.max(2, Math.min(100, r.w)).toFixed(1) + '%;--d:' + (i * 55) + 'ms" data-slug="' + esc(r.slug || '') + '">' +
        '<em>' + (i + 1) + '</em><span class="bars__n"><b>' + esc(r.name) + '</b>' + (r.tag ? '<small>' + esc(r.tag) + '</small>' : '') + '</span>' +
        '<span class="bars__t"><span class="bars__f"></span></span><b class="bars__v" data-v="' + r.n + '">' + (AI.live ? '0' : r.v) + '</b></li>';
    }).join('');
    el.classList.remove('go'); void el.offsetWidth; if (AI.live) { el.classList.add('go'); countBars(el); }
  }
  // Scores count up together with the bars.
  function countBars(el) {
    var vs = el.querySelectorAll('.bars__v');
    if (REDUCED) { vs.forEach(function (v) { v.textContent = v.dataset.v; }); return; }
    var t0 = null;
    (function step(t) {
      t0 = t0 || t; var k = Math.min(1, (t - t0) / 1100), e = 1 - Math.pow(1 - k, 3);
      vs.forEach(function (v) { v.textContent = Math.round(+v.dataset.v * e); });
      if (k < 1) requestAnimationFrame(step);
    })(performance.now());
  }

  // ---------- CBU 30-day chart (summary tab) ----------
  var CH = { ccy: null, pick: false };
  function chCodes() { return ['USD', 'EUR', 'RUB', 'KZT', 'GBP', 'CNY'].filter(function (c) { return cbuSeries(c).length > 5; }); }
  function chPoints(code) {
    var out = []; (H.dates || []).forEach(function (d, i) { var v = (H[code] || [])[i]; if (v != null) out.push({ d: d, v: v }); });
    return out;
  }
  function dShort(iso) { var d = new Date(iso + 'T00:00:00'); return d.getDate() + ' ' + ((D.months || [])[d.getMonth()] || '').slice(0, 3); }
  function drawPulse(anim) {
    var plot = $('ch-plot'), svg = $('ch-svg'); if (!plot || !svg) return;
    var codes = chCodes();
    if (!CH.pick || codes.indexOf(CH.ccy) < 0) CH.ccy = codes.indexOf(S.ccy) >= 0 ? S.ccy : codes[0];
    var box = $('ch-ccy');
    box.innerHTML = codes.slice(0, 5).map(function (c) { return '<button type="button" role="radio" aria-checked="' + (c === CH.ccy) + '" data-c="' + c + '">' + c + '</button>'; }).join('');
    var pts = chPoints(CH.ccy); if (pts.length < 2) return;
    var nxR = D.cbuNext && D.cbuNext[CH.ccy];
    var all = pts.concat(nxR ? [{ d: nxR.date, v: nxR.r, next: true }] : []);
    var W = plot.clientWidth || 600, Hh = plot.clientHeight || 220, pl = 4, pr = 54, pt = 14, pb = 26;
    // Rebuild only when something visible changed; re-renders elsewhere on the page must not restart the animation.
    var key = [CH.ccy, W, Hh, pts.length, pts[pts.length - 1].v, nxR ? nxR.r : ''].join('|');
    if (key === CH.key && !anim) return;
    CH.key = key;
    var vs = all.map(function (p) { return p.v; }), lo = Math.min.apply(null, vs), hi = Math.max.apply(null, vs);
    var pad = (hi - lo) * 0.15 || hi * 0.002; lo -= pad; hi += pad;
    var X = function (i) { return pl + i / (all.length - 1) * (W - pl - pr); };
    var Y = function (v) { return pt + (1 - (v - lo) / (hi - lo)) * (Hh - pt - pb); };
    var line = pts.map(function (p, i) { return (i ? 'L' : 'M') + X(i).toFixed(1) + ' ' + Y(p.v).toFixed(1); }).join(' ');
    var area = line + ' L' + X(pts.length - 1).toFixed(1) + ' ' + (Hh - pb) + ' L' + X(0).toFixed(1) + ' ' + (Hh - pb) + ' Z';
    var last = pts.length - 1, iMin = 0, iMax = 0;
    pts.forEach(function (p, i) { if (p.v < pts[iMin].v) iMin = i; if (p.v > pts[iMax].v) iMax = i; });
    var grid = '';
    for (var g = 0; g < 4; g++) {
      var gv = lo + (hi - lo) * (g + .5) / 4, gy = Y(gv).toFixed(1);
      grid += '<line class="ch__g" x1="' + pl + '" x2="' + (W - pr + 6) + '" y1="' + gy + '" y2="' + gy + '"/><text class="ch__gl" x="' + (W - pr + 10) + '" y="' + gy + '" dy="4">' + fmt(gv, gv > 1000 ? 0 : 2) + '</text>';
    }
    var ticks = '';
    [0, Math.round(last / 2), last].forEach(function (i, k) { ticks += '<text class="ch__xl" x="' + X(i).toFixed(1) + '" y="' + (Hh - 6) + '" text-anchor="' + (k === 0 ? 'start' : k === 2 ? 'end' : 'middle') + '">' + dShort(pts[i].d) + '</text>'; });
    var nxs = '';
    if (nxR) {
      var ax = X(all.length - 1).toFixed(1), ay = Y(nxR.r).toFixed(1);
      nxs = '<path class="ch__nx" d="M' + X(last).toFixed(1) + ' ' + Y(pts[last].v).toFixed(1) + ' L' + ax + ' ' + ay + '"/><circle class="ch__nxd" cx="' + ax + '" cy="' + ay + '" r="4.5"/>';
    }
    var mk = function (i, cls) { return '<circle class="ch__mk ' + cls + '" cx="' + X(i).toFixed(1) + '" cy="' + Y(pts[i].v).toFixed(1) + '" r="3"/>'; };
    svg.setAttribute('viewBox', '0 0 ' + W + ' ' + Hh);
    svg.innerHTML = '<defs><linearGradient id="ch-fill" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="#1652f0" stop-opacity=".16"/><stop offset="1" stop-color="#1652f0" stop-opacity="0"/></linearGradient></defs>' +
      grid + ticks + '<path class="ch__a" d="' + area + '"/><path class="ch__l" d="' + line + '" pathLength="1"/>' + nxs + mk(iMin, 'is-min') + mk(iMax, 'is-max') +
      '<circle class="ch__pulse" cx="' + X(last).toFixed(1) + '" cy="' + Y(pts[last].v).toFixed(1) + '" r="5"/><circle class="ch__dot" cx="' + X(last).toFixed(1) + '" cy="' + Y(pts[last].v).toFixed(1) + '" r="4.5"/>' +
      '<g class="ch__x" style="display:none"><line y1="' + pt + '" y2="' + (Hh - pb) + '"/><circle r="5"/></g>';
    if (anim && !REDUCED) { var cl = $('ch'); cl.classList.remove('is-in'); void cl.offsetWidth; cl.classList.add('is-in'); }
    // Header: today's rate and its change since the day before.
    var now = pts[last].v, prev = pts[last - 1].v, dd = Math.round((now - prev) * 100) / 100;
    rollTo($('ch-now'), now, 2);
    var dEl = $('ch-d'); dEl.textContent = (dd > 0 ? '▲ ' : dd < 0 ? '▼ ' : '') + sgn(dd, 2); dEl.className = dd > 0 ? 'up' : dd < 0 ? 'down' : '';
    $('ch-min').innerHTML = esc(T.ai_ch_min) + ' <b>' + rate(Math.round(pts[iMin].v * 100) / 100) + '</b> · ' + dShort(pts[iMin].d);
    $('ch-max').innerHTML = esc(T.ai_ch_max) + ' <b>' + rate(Math.round(pts[iMax].v * 100) / 100) + '</b> · ' + dShort(pts[iMax].d);
    var nd = nxR ? Math.round((nxR.r - now) * 100) / 100 : 0;
    $('ch-tom').innerHTML = nxR ? esc(T.ai_ch_tom) + ' <b class="' + (nd > 0 ? 'up' : nd < 0 ? 'down' : '') + '">' + rate(Math.round(nxR.r * 100) / 100) + ' (' + sgn(nd, 2) + ')</b>' : '';
    CH.geo = { all: all, X: X, Y: Y, W: W, pt: pt, pb: pb, Hh: Hh };
  }
  // Number rolls from its previous value to the new one.
  function rollTo(el, v, dec) {
    if (!el) return;
    var from = el._v != null ? el._v : v * 0.985; el._v = v;
    if (REDUCED || !AI.live) { el.textContent = rate(Math.round(v * 100) / 100); return; }
    var t0 = null;
    (function step(t) {
      t0 = t0 || t; var k = Math.min(1, (t - t0) / 900), e = 1 - Math.pow(1 - k, 3), x = from + (v - from) * e;
      el.textContent = fmt(x, k < 1 ? dec : (Math.round(v * 100) % 100 ? dec : 0));
      if (k < 1) requestAnimationFrame(step);
    })(performance.now());
  }
  (function chartEvents() {
    var plot = $('ch-plot'); if (!plot) return;
    var tip = $('ch-tip');
    function at(e) {
      var g = CH.geo; if (!g) return;
      var r = plot.getBoundingClientRect(), x = (e.touches ? e.touches[0].clientX : e.clientX) - r.left;
      var i = Math.round((x - g.X(0)) / (g.X(1) - g.X(0))); i = Math.max(0, Math.min(g.all.length - 1, i));
      var p = g.all[i], cx = g.X(i), cy = g.Y(p.v), xg = $('ch-svg').querySelector('.ch__x');
      xg.style.display = ''; xg.querySelector('line').setAttribute('x1', cx); xg.querySelector('line').setAttribute('x2', cx);
      xg.querySelector('circle').setAttribute('cx', cx); xg.querySelector('circle').setAttribute('cy', cy);
      var prev = g.all[i - 1], d = prev ? Math.round((p.v - prev.v) * 100) / 100 : null;
      tip.innerHTML = '<small>' + esc(p.next ? T.ai_ch_tom : dShort(p.d)) + '</small><b>' + rate(Math.round(p.v * 100) / 100) + '</b>' + (d != null ? '<i class="' + (d > 0 ? 'up' : d < 0 ? 'down' : '') + '">' + sgn(d, 2) + '</i>' : '');
      tip.hidden = false;
      var tw = tip.offsetWidth; tip.style.left = Math.max(0, Math.min(r.width - tw, cx - tw / 2)) + 'px'; tip.style.top = Math.max(0, cy - 62) + 'px';
    }
    function off() { tip.hidden = true; var xg = $('ch-svg').querySelector('.ch__x'); if (xg) xg.style.display = 'none'; }
    plot.addEventListener('pointermove', at); plot.addEventListener('pointerdown', at); plot.addEventListener('pointerleave', off);
    $('ch-ccy').addEventListener('click', function (e) { var b = e.target.closest('[data-c]'); if (!b) return; CH.ccy = b.dataset.c; CH.pick = true; drawPulse(true); });
    var rt; window.addEventListener('resize', function () { clearTimeout(rt); rt = setTimeout(function () { drawPulse(false); }, 150); });
  })();

  // ---------- market pulse (analytics v5): how bank rates moved today / over 7 days ----------
  var MP = { ccy: null, pick: false, range: '7', data: {}, live: false, key: '' };
  var TZ = 5 * 3600; // Asia/Tashkent
  function mpHM(t) { var d = new Date((t + TZ) * 1000); return ('0' + d.getUTCHours()).slice(-2) + ':' + ('0' + d.getUTCMinutes()).slice(-2); }
  function mpDay(t) { var d = new Date((t + TZ) * 1000); return d.getUTCDate() + ' ' + ((D.months || [])[d.getUTCMonth()] || ''); }
  function mpShort(t) { var d = new Date((t + TZ) * 1000); return ('0' + d.getUTCDate()).slice(-2) + '.' + ('0' + (d.getUTCMonth() + 1)).slice(-2) + ' ' + mpHM(t); }
  function mpDays() { return MP.range === 'day' ? 7 : +MP.range; }
  function mpLoad(ccy) {
    var d = mpDays(), key = ccy + '|' + d;
    if (!MP.data[key]) MP.data[key] = fetch('/api/bank-history.php?ccy=' + ccy + '&days=' + d).then(function (r) { return r.json(); })
      .catch(function () { delete MP.data[key]; return { banks: {} }; });
    return MP.data[key];
  }
  // Bank's value (index k of [t, buy, sell]) in effect at time t.
  function mpAt(rows, t, k) { var v = null; for (var i = 0; i < rows.length && rows[i][0] <= t; i++) v = rows[i][k]; return v; }
  function mpCalc(h, ccy) {
    var now = h.now || Math.floor(Date.now() / 1000), k = S.mode === 'buy' ? 2 : 1, low = S.mode === 'buy';
    var day0 = Math.floor((now + TZ) / 86400) * 86400 - TZ, from = MP.range !== 'day' ? now - mpDays() * 86400 : day0 + 7 * 3600;
    if (now - from < 2 * 3600) from = now - 12 * 3600;
    var first = Infinity; Object.keys(h.banks || {}).forEach(function (s) { var r = h.banks[s]; if (r.length > 1) first = Math.min(first, r[1][0]); else if (r.length) first = Math.min(first, r[0][0]); });
    if (first < now - 3600 && first > from) from = first;
    var cbu = D.cbu[ccy] && D.cbu[ccy].r;
    var names = {}; banksOf(ccy).forEach(function (b) { names[b.slug] = b.name; });
    var banks = Object.keys(h.banks || {}).filter(function (s) { return names[s]; });
    var ok = function (v) { return v > 0 && (!cbu || Math.abs(v - cbu) / cbu < 0.03); };
    var N = 140, pts = [];
    for (var i = 0; i <= N; i++) {
      var t = from + (now - from) * i / N, vs = [];
      banks.forEach(function (s) { var v = mpAt(h.banks[s], t, k); if (ok(v)) vs.push(v); });
      if (!vs.length) continue;
      vs.sort(function (a, b) { return a - b; });
      var m = vs.length >> 1, med = vs.length % 2 ? vs[m] : (vs[m - 1] + vs[m]) / 2;
      pts.push({ t: t, best: low ? vs[0] : vs[vs.length - 1], worst: low ? vs[vs.length - 1] : vs[0], med: med, n: vs.length });
    }
    // Every change of the chosen side within the period.
    var ev = [], cnt = {};
    banks.forEach(function (s) {
      var rows = h.banks[s], prev = null;
      rows.forEach(function (r) {
        var v = r[k];
        if (prev != null && v !== prev && ok(v) && ok(prev) && r[0] >= from) { ev.push({ t: r[0], s: s, name: names[s], a: prev, b: v }); cnt[s] = (cnt[s] || 0) + 1; }
        if (v != null) prev = v;
      });
    });
    ev.sort(function (a, b) { return b.t - a.t || a.name.localeCompare(b.name); });
    // Best price of the period: when it was first reached and by whom.
    var peak = null;
    banks.forEach(function (s) {
      var rows = h.banks[s], v0 = mpAt(rows, from, k);
      if (ok(v0) && (!peak || (low ? v0 < peak.v : v0 > peak.v))) peak = { v: v0, t: from, s: s };
      rows.forEach(function (r) { if (r[0] > from && ok(r[k]) && (!peak || (low ? r[k] < peak.v : r[k] > peak.v))) peak = { v: r[k], t: r[0], s: s }; });
    });
    var act = Object.keys(cnt).sort(function (a, b) { return cnt[b] - cnt[a] || names[a].localeCompare(names[b]); })[0];
    return { now: now, from: from, pts: pts, ev: ev, cnt: cnt, act: act, names: names, peak: peak, total: banks.length, cbu: cbu, low: low };
  }
  function mpTime(t, from) { return MP.range !== 'day' ? mpDay(t) + ', ' + mpHM(t) : mpHM(t); }
  function mpDraw(c, anim) {
    var plot = $('mp-plot'), svg = $('mp-svg'); if (!plot || !svg) return;
    var P = c.pts;
    if (P.length < 2) { svg.innerHTML = ''; plot.setAttribute('data-empty', T.mp_none); MP.geo = null; return; }
    plot.removeAttribute('data-empty');
    var W = plot.clientWidth || 700, H = plot.clientHeight || 240, pl = 2, pr = 58, pt = 10, pb = 24;
    var vs = []; P.forEach(function (p) { vs.push(p.best, p.worst); }); if (c.cbu && MP.range === 'day') vs.push(c.cbu);
    var lo = Math.min.apply(null, vs), hi = Math.max.apply(null, vs), pad = (hi - lo) * 0.12 || hi * 0.001; lo -= pad; hi += pad;
    var X = function (t) { return pl + (t - c.from) / (c.now - c.from) * (W - pl - pr); };
    var Y = function (v) { return pt + (1 - (v - lo) / (hi - lo)) * (H - pt - pb); };
    var path = function (key) { return P.map(function (p, i) { return (i ? 'L' : 'M') + X(p.t).toFixed(1) + ' ' + Y(p[key]).toFixed(1); }).join(' '); };
    var band = path('best') + ' ' + P.slice().reverse().map(function (p) { return 'L' + X(p.t).toFixed(1) + ' ' + Y(p.worst).toFixed(1); }).join(' ') + ' Z';
    var grid = '';
    for (var g = 0; g < 4; g++) { var gv = lo + (hi - lo) * (g + .5) / 4, gy = Y(gv).toFixed(1); grid += '<line class="mp__g" x1="0" x2="' + (W - pr + 6) + '" y1="' + gy + '" y2="' + gy + '"/><text class="mp__gl" x="' + (W - pr + 10) + '" y="' + gy + '" dy="4">' + fmt(gv, gv > 1000 ? 0 : 2) + '</text>'; }
    var ticks = '', tl = [];
    if (MP.range !== 'day') {
      var span = (c.now - c.from) / 86400, step = (span > 9 ? Math.ceil(span / 7) : 1) * 86400, mid = step === 86400 ? 43200 : 0;
      for (var dt = Math.ceil((c.from + TZ) / 86400) * 86400 - TZ; dt < c.now; dt += step) tl.push([dt + mid < c.now ? dt + mid : dt, mpDay(dt), 'middle']);
      tl = tl.filter(function (x) { return X(x[0]) > 30 && X(x[0]) < W - pr - 30; });
    } else {
      for (var j = 0; j <= 5; j++) { var tt = c.from + (c.now - c.from) * j / 5; tl.push([tt, mpHM(Math.round(tt / 1800) * 1800), j === 0 ? 'start' : j === 5 ? 'end' : 'middle']); }
    }
    tl.forEach(function (x) { ticks += '<text class="mp__gl" x="' + X(x[0]).toFixed(1) + '" y="' + (H - 5) + '" text-anchor="' + x[2] + '">' + x[1] + '</text>'; });
    var cb = c.cbu && MP.range === 'day' && c.cbu > lo && c.cbu < hi ? '<line class="mp__cbu" x1="0" x2="' + (W - pr + 6) + '" y1="' + Y(c.cbu).toFixed(1) + '" y2="' + Y(c.cbu).toFixed(1) + '"/>' : '';
    var L = P[P.length - 1];
    svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H);
    svg.innerHTML = grid + ticks + cb + '<path class="mp__band" d="' + band + '"/>' +
      '<path class="mp__med" d="' + path('med') + '" pathLength="1"/><path class="mp__best" d="' + path('best') + '" pathLength="1"/>' +
      '<circle class="mp__pulse" cx="' + X(L.t).toFixed(1) + '" cy="' + Y(L.best).toFixed(1) + '" r="5"/><circle class="mp__dot" cx="' + X(L.t).toFixed(1) + '" cy="' + Y(L.best).toFixed(1) + '" r="4.5"/>' +
      '<g class="mp__x" style="display:none"><line y1="' + pt + '" y2="' + (H - pb) + '"/><circle class="b" r="4.5"/><circle class="m" r="3.5"/></g>';
    if (anim && !REDUCED) { var card = plot.parentNode; card.classList.remove('is-in'); void card.offsetWidth; card.classList.add('is-in'); }
    MP.geo = { c: c, X: X, Y: Y, pt: pt, pb: pb, H: H, W: W, pr: pr };
  }
  function mpCount(el, v, txt) {
    if (!el) return;
    if (REDUCED || !MP.live || typeof v !== 'number') { el.textContent = txt != null ? txt : rate(v); return; }
    var from = el._v != null ? el._v : 0; el._v = v; var t0 = null;
    (function step(t) {
      t0 = t0 || t; var q = Math.min(1, (t - t0) / 800), e = 1 - Math.pow(1 - q, 3), x = from + (v - from) * e;
      el.textContent = q < 1 ? (txt && /^[+−]/.test(txt) ? (x > 0 ? '+' : x < 0 ? '−' : '') + fmt(Math.abs(Math.round(x)), 0) : fmt(Math.round(x), 0)) : txt;
      if (q < 1) requestAnimationFrame(step);
    })(performance.now());
  }
  function mpRender(anim) {
    if (!$('mp-plot')) return;
    var codes = Object.keys(D.banks || {}).filter(function (x) { return (D.banks[x] || []).length > 3; }).slice(0, 5);
    if (!MP.pick || codes.indexOf(MP.ccy) < 0) MP.ccy = codes.indexOf(S.ccy) >= 0 ? S.ccy : codes[0];
    $('mp-ccy').innerHTML = codes.map(function (x) { return '<button type="button" role="radio" aria-checked="' + (x === MP.ccy) + '" data-c="' + x + '">' + x + '</button>'; }).join('');
    if (!MP.live) return;
    var ccy = MP.ccy, mode = S.mode, range = MP.range;
    mpLoad(ccy).then(function (h) {
      if (ccy !== MP.ccy || mode !== S.mode || range !== MP.range) return;
      var key = [ccy, mode, range, h.now].join('|');
      if (key === MP.key && !anim) return;
      MP.key = key;
      var c = mpCalc(h, ccy);
      mpDraw(c, true);
      var P = c.pts, f = P[0], l = P[P.length - 1];
      // KPIs
      if (f && l) {
        var d = l.best - f.best, good = c.low ? d < 0 : d > 0;
        var mv = $('mk-move'); mpCount(mv, d, d ? sgn(d, d % 1 ? 2 : 0) : '0'); mv.className = d ? (good ? 'is-good' : 'is-bad') : '';
        $('mk-move-n').textContent = tr(T.mp_k_move_n, { a: rate(f.best), b: rate(l.best) });
      } else { $('mk-move').textContent = '—'; $('mk-move-n').textContent = T.mp_none; }
      if (c.peak) { mpCount($('mk-peak'), c.peak.v, rate(c.peak.v)); $('mk-peak-n').textContent = tr(T.mp_k_peak_n, { t: c.peak.t <= c.from ? (MP.range !== 'day' ? mpDay(c.from) : mpHM(c.from)) : mpTime(c.peak.t), bank: c.names[c.peak.s] }); }
      var nb = Object.keys(c.cnt).length;
      mpCount($('mk-ch'), c.ev.length, String(c.ev.length)); $('mk-ch-n').textContent = tr(T.mp_k_changes_n, { n: nb, m: c.total });
      if (c.act) { $('mk-act').textContent = c.names[c.act]; $('mk-act-n').textContent = tr(T.mp_k_active_n, { n: c.cnt[c.act] }); }
      else { $('mk-act').textContent = '—'; $('mk-act-n').textContent = ' '; }
      // Feed
      var ol = $('mp-feed');
      ol.innerHTML = c.ev.length ? c.ev.slice(0, 40).map(function (e, i) {
        var dd = e.b - e.a, good = c.low ? dd < 0 : dd > 0;
        return '<li style="--i:' + Math.min(i, 12) + '"><time>' + esc(MP.range !== 'day' ? mpShort(e.t) : mpHM(e.t)) + '</time><b>' + esc(e.name) + '</b>' +
          '<em class="' + (good ? 'is-good' : 'is-bad') + '">' + (dd > 0 ? '▲' : '▼') + ' ' + rate(Math.abs(dd)) + '</em><span class="mp__v">' + rate(e.a) + ' → <strong>' + rate(e.b) + '</strong></span></li>';
      }).join('') : '<li class="mp__empty">' + esc(tr(T.mp_feed_none, { ccy: ccy })) + '</li>';
      ol.classList.toggle('is-week', MP.range !== 'day'); ol.scrollTop = 0;
      if (!REDUCED) { ol.classList.remove('go'); void ol.offsetWidth; ol.classList.add('go'); }
    });
  }
  (function mpInit() {
    var sec = $('spread'), plot = $('mp-plot'); if (!sec || !plot) return;
    var tip = $('mp-tip');
    var go = function () { MP.live = true; sec.classList.add('is-live'); mpRender(true); };
    if ('IntersectionObserver' in window && !REDUCED) {
      var io = new IntersectionObserver(function (es) { if (es[0].isIntersecting) { io.disconnect(); go(); } }, { rootMargin: '0px 0px -15% 0px' });
      io.observe(sec);
    } else setTimeout(go, 0);
    $('mp-ccy').addEventListener('click', function (e) { var b = e.target.closest('[data-c]'); if (!b) return; MP.ccy = b.dataset.c; MP.pick = true; mpRender(true); });
    $('mp-range').addEventListener('click', function (e) {
      var b = e.target.closest('[data-r]'); if (!b) return; MP.range = b.dataset.r;
      $('mp-range').querySelectorAll('[data-r]').forEach(function (x) { x.setAttribute('aria-checked', x === b); });
      mpRender(true);
    });
    function at(e) {
      var g = MP.geo; if (!g) return;
      var r = plot.getBoundingClientRect(), x = (e.touches ? e.touches[0].clientX : e.clientX) - r.left, P = g.c.pts, best = 0, bd = 1e9;
      P.forEach(function (p, i) { var dx = Math.abs(g.X(p.t) - x); if (dx < bd) { bd = dx; best = i; } });
      var p = P[best], px = g.X(p.t), cross = plot.querySelector('.mp__x');
      cross.style.display = ''; cross.querySelector('line').setAttribute('x1', px); cross.querySelector('line').setAttribute('x2', px);
      var cb = cross.querySelector('.b'), cm = cross.querySelector('.m');
      cb.setAttribute('cx', px); cb.setAttribute('cy', g.Y(p.best)); cm.setAttribute('cx', px); cm.setAttribute('cy', g.Y(p.med));
      tip.hidden = false;
      tip.innerHTML = '<small>' + esc(mpTime(p.t)) + '</small><span class="b">' + esc(T.mp_best) + ' <b>' + rate(p.best) + '</b></span><span class="m">' + esc(T.mp_med) + ' <b>' + rate(Math.round(p.med)) + '</b></span><span class="w">' + esc(T.mp_worst) + ' <b>' + rate(p.worst) + '</b></span>';
      var tw = tip.offsetWidth; tip.style.left = Math.max(0, Math.min(g.W - g.pr - tw, px - tw / 2)) + 'px'; tip.style.top = '0px';
    }
    function off() { tip.hidden = true; var c = plot.querySelector('.mp__x'); if (c) c.style.display = 'none'; }
    plot.addEventListener('pointermove', at); plot.addEventListener('pointerdown', at); plot.addEventListener('pointerleave', off);
    var rt; window.addEventListener('resize', function () { clearTimeout(rt); rt = setTimeout(function () { if (MP.live) { MP.key = ''; mpRender(false); } }, 200); });
  })();
  function renderAI(list, st) {
    if (!$('ai-story')) return;
    var cbu = D.cbu[S.ccy] && D.cbu[S.ccy].r;
    var name = (T.ccy_names || {})[S.ccy] || S.ccy;
    var ok = list.filter(function (b) { return keyOf(b) != null; }).sort(function (a, b) { return better(keyOf(a), keyOf(b)); });
    var lines = [];
    var nx = drawNext();
    if (nx && Math.abs(nx.d) >= 0.01) lines.push(['📅', tr(nx.d > 0 ? T.ai_s_next_up : T.ai_s_next_down, { ccy: S.ccy, d: rate(Math.abs(nx.d)), r: rate(Math.round(nx.r * 100) / 100) })]);
    if (ok.length) {
      var ties = ok.filter(function (b) { return keyOf(b) === st.best; }).length - 1;
      lines.push(['🏆', tr(T.ai_s_best, { mode: S.mode === 'buy' ? T.ai_m_buy : T.ai_m_sell, ccy: S.ccy, bank: ok[0].name, rate: rate(st.best) }) + (ties === 1 ? ' ' + T.ai_s_tie1 : ties > 1 ? ' ' + tr(T.ai_s_tie, { n: ties }) : '')]);
      var gap = Math.abs(st.worst - st.best);
      lines.push(['↔', tr(T.ai_s_gap, { gap: rate(gap), amt: fmt(1000, 0) + ' ' + S.ccy, x: money(gap * 1000, 'UZS') })]);
      if (cbu) {
        var avg = ok.reduce(function (a, b) { return a + keyOf(b); }, 0) / ok.length, dp = pct(avg, cbu);
        var dir = S.mode === 'buy' ? (dp >= 0 ? T.ai_dearer : T.ai_cheaper) : (dp >= 0 ? T.ai_buy_hi : T.ai_buy_lo);
        lines.push(['📊', tr(T.ai_s_avg, { ccy: S.ccy, p: fmt(Math.abs(dp), 2), dir: dir })]);
      }
    }
    var ser = cbuSeries(S.ccy);
    if (ser.length > 5) {
      var now = ser[ser.length - 1], wk = ser[Math.max(0, ser.length - 6)], d = now - wk;
      lines.push([d > 0 ? '📈' : d < 0 ? '📉' : '➖', tr(T.ai_s_week, { dir: d > 0 ? T.ai_up : d < 0 ? T.ai_down : T.ai_flat, d: rate(Math.abs(Math.round(d * 100) / 100)), p: fmt(Math.abs(pct(now, wk)), 2) })]);
      var n = 0, up = ser[ser.length - 1] >= ser[ser.length - 2];
      for (var i = ser.length - 1; i > 0 && (up ? ser[i] >= ser[i - 1] : ser[i] <= ser[i - 1]); i--) n++;
      if (n >= 2) lines.push(['🔁', tr(T.ai_s_streak, { dir: up ? T.ai_grow : T.ai_fall, n: n })]);
      var lo = Math.min.apply(null, ser), hi = Math.max.apply(null, ser), pos = hi > lo ? (now - lo) / (hi - lo) : .5;
      if (!nx) lines.push(['🎯', tr(T.ai_s_range, { pos: pos > .75 ? T.ai_g_high : pos < .25 ? T.ai_g_low : T.ai_g_mid })]);
      AI.gauge = { pos: pos, now: now, lo: lo, hi: hi };
    } else AI.gauge = null;
    var idx = bankIndex();
    var mv = dayMoves(), kind = S.mode === 'buy' ? T.ai_k_sell : T.ai_k_buy;
    if (mv) lines.push(['🔄', mv.n ? tr(T.ai_s_moves, { ccy: S.ccy, kind: kind, n: mv.n, up: mv.up, down: mv.down }) : tr(T.ai_s_nomoves, { ccy: S.ccy, kind: kind })]);
    var key = JSON.stringify(lines);
    if (key !== AI.key) { AI.key = key; AI.lines = lines; if (AI.live) typeStory(); }
    drawGauge();
    drawPulse(false);
    if ($('k-best')) {
      $('k-best-cap').textContent = T.ai_k_best + ' · ' + S.ccy;
      if (ok.length) { rollTo($('k-best'), st.best, 2); $('k-best-n').textContent = ok[0].name + ' · ' + (S.mode === 'buy' ? T.ai_m_buy : T.ai_m_sell); }
    }
    // Trends of the CBU rate.
    var tl = $('ai-trend-list');
    if (tl) {
      var codes = Object.keys(D.cbu || {}).filter(function (c) { return cbuSeries(c).length > 5; });
      var rows = codes.map(function (c) {
        var sr = cbuSeries(c), last = sr[sr.length - 1];
        return { c: c, last: last, w: pct(last, sr[Math.max(0, sr.length - 6)]), m: pct(last, sr[0]), sr: sr };
      });
      var mx = Math.max.apply(null, rows.map(function (r) { return Math.max(Math.abs(r.w), Math.abs(r.m)); }).concat([0.1]));
      var FL = { USD: 'us', EUR: 'eu', RUB: 'ru', GBP: 'gb', KZT: 'kz', CNY: 'cn', JPY: 'jp', CHF: 'ch' };
      var bar = function (v) { return '<span class="tr__bar"><span class="tr__f ' + (v > 0 ? 'up' : 'down') + '" style="--w:' + (Math.abs(v) / mx * 50).toFixed(1) + '%"></span></span><b class="' + (v > 0 ? 'up' : v < 0 ? 'down' : '') + '">' + sgn(v, 2) + '%</b>'; };
      tl.innerHTML = '<div class="tr__h"><span></span><span>' + esc(T.ai_7d) + '</span><span>' + esc(T.ai_30d) + '</span></div>' + rows.map(function (r, i) {
        var lo = Math.min.apply(null, r.sr), hi = Math.max.apply(null, r.sr), sp = hi - lo || 1;
        var pts = r.sr.map(function (v, k) { return (k / (r.sr.length - 1) * 100).toFixed(1) + ',' + (28 - (v - lo) / sp * 24).toFixed(1); }).join(' ');
        return '<div class="tr__r" style="--d:' + i * 60 + 'ms"><span class="tr__c">' + (FL[r.c] ? '<img class="flag" src="/assets/flags/' + FL[r.c] + '.svg" alt="">' : '') + '<b>' + r.c + '</b><small>' + rate(r.last) + '</small>' +
          '<svg viewBox="0 0 100 30" preserveAspectRatio="none"><polyline points="' + pts + '"/></svg></span>' +
          '<span class="tr__v" data-l="' + esc(T.ai_7d) + '">' + bar(r.w) + '</span><span class="tr__v" data-l="' + esc(T.ai_30d) + '">' + bar(r.m) + '</span></div>';
      }).join('');
      tl.classList.remove('go'); void tl.offsetWidth; if (AI.live) tl.classList.add('go');
    }
    // Benefit ranking.
    if ($('ai-rank-list')) bars($('ai-rank-list'), idx.slice(0, 10).map(function (a) {
      return { name: a.name, slug: a.slug, w: a.score, v: fmt(a.score, 0), n: Math.round(a.score), tag: a.wins ? tr(T.ai_best_n, { n: a.wins, m: a.n }) : '' };
    }));
  }
  function drawGauge() {
    var g = AI.gauge, needle = $('ai-needle'); if (!needle) return;
    var p = g && AI.live ? g.pos : 0;
    needle.style.transform = 'rotate(' + (-90 + p * 180) + 'deg)';
    $('ai-arc').setAttribute('stroke-dasharray', (p * 100).toFixed(1) + ' 100');
    if (g) {
      $('ai-gv').textContent = rate(Math.round(g.now * 100) / 100);
      $('ai-gt').textContent = g.pos > .75 ? T.ai_g_high : g.pos < .25 ? T.ai_g_low : T.ai_g_mid;
      $('ai-gmin').textContent = 'min ' + rate(Math.round(g.lo * 100) / 100);
      $('ai-gmax').textContent = 'max ' + rate(Math.round(g.hi * 100) / 100);
    }
  }
  // Story lines appear one by one, typed.
  function typeStory() {
    var ul = $('ai-story'); if (!ul || !AI.lines) return;
    var run = AI.run = (AI.run || 0) + 1;
    ul.innerHTML = AI.lines.map(function (l, i) { return '<li><i>' + (i < 9 ? '0' : '') + (i + 1) + '</i><span></span></li>'; }).join('');
    var spans = ul.querySelectorAll('li span'), lis = ul.querySelectorAll('li');
    if (REDUCED) { spans.forEach(function (sp, i) { sp.textContent = AI.lines[i][1]; lis[i].classList.add('in'); }); return; }
    var li = 0, ch = 0;
    (function tick() {
      if (run !== AI.run || li >= spans.length) { if (lis[li - 1]) lis[li - 1].classList.add('done'); return; }
      lis[li].classList.add('in');
      var txt = AI.lines[li][1];
      ch = Math.min(txt.length, ch + 3);
      spans[li].textContent = txt.slice(0, ch);
      if (ch >= txt.length) { lis[li].classList.add('done'); li++; ch = 0; setTimeout(tick, 160); } else setTimeout(tick, 14);
    })();
  }
  var aiTabs = $('ai-tabs');
  function moveInk() {
    var b = aiTabs.querySelector('[aria-selected="true"]'), ink = aiTabs.querySelector('.ai__ink');
    if (b && ink) { ink.style.width = b.offsetWidth + 'px'; ink.style.transform = 'translateX(' + b.offsetLeft + 'px)'; }
  }
  if (aiTabs) {
    aiTabs.addEventListener('click', function (e) {
      var b = e.target.closest('[data-tab]'); if (!b) return;
      AI.tab = b.dataset.tab;
      aiTabs.querySelectorAll('[data-tab]').forEach(function (x) { x.setAttribute('aria-selected', x === b); });
      document.querySelectorAll('.ai__panel').forEach(function (p) { p.hidden = p.id !== 'ai-' + AI.tab; });
      moveInk();
      aiTabs.scrollTo({ left: b.offsetLeft - (aiTabs.clientWidth - b.offsetWidth) / 2, behavior: REDUCED ? 'auto' : 'smooth' });
      // Replay the panel's entrance.
      var panel = $('ai-' + AI.tab);
      panel.querySelectorAll('.bars, .tr').forEach(function (el) { el.classList.remove('go'); void el.offsetWidth; el.classList.add('go'); if (el.classList.contains('bars')) countBars(el); });
      if (AI.tab === 'spread' && spAx && !spAx._live) { spAx._live = true; render(); }
      if (AI.tab === 'sum') { drawPulse(true); typeStory(); }
    });
    window.addEventListener('resize', moveInk);
    setTimeout(moveInk, 50);
    var aiSec = $('spread');
    var go = function () {
      AI.live = true; $('spread').classList.add('is-live'); moveInk(); typeStory(); drawGauge(); drawPulse(true);
      document.querySelectorAll('.ai .bars, .ai .tr').forEach(function (el) { el.classList.add('go'); if (el.classList.contains('bars')) countBars(el); });
    };
    if ('IntersectionObserver' in window && !REDUCED) {
      var aio = new IntersectionObserver(function (es) { if (es[0].isIntersecting) { aio.disconnect(); go(); } }, { threshold: .1 });
      aio.observe(aiSec);
    } else setTimeout(go, 0); // after the first render has filled the data
    ['ai-rank-list'].forEach(function (id) {
      if ($(id)) $(id).addEventListener('click', function (e) {
        var li = e.target.closest('li[data-slug]'); if (!li || !li.dataset.slug) return;
        S.open = li.dataset.slug; S.all = true; render();
        var row = document.querySelector('#b-list .row[data-slug="' + li.dataset.slug + '"]');
        if (row) row.scrollIntoView({ behavior: REDUCED ? 'auto' : 'smooth', block: 'center' });
      });
    });
  }

  // ---------- bank rate history ----------
  // Route in Yandex Maps: opens the app on phones where it is installed, otherwise the website.
  function routeUrl(dest) { return 'https://yandex.uz/maps/?rtext=~' + dest + '&rtt=auto'; }
  var RANGES = [['day', 1], ['week', 7], ['fortnight', 14], ['month', 30]];
  var HC = {};
  function loadHist(ccy, slug) {
    var k = ccy + '/' + slug;
    if (!HC[k]) HC[k] = fetch('/api/bank-history.php?ccy=' + ccy + '&bank=' + encodeURIComponent(slug))
      .then(function (r) { return r.json(); }).catch(function () { delete HC[k]; return { rows: [] }; });
    return HC[k];
  }
  function bankName(slug) { var b = banksOf(S.ccy).filter(function (x) { return x.slug === slug; })[0]; return b ? b.name : slug; }
  function openDetail() {
    var row = document.querySelector('#b-list .row[data-slug="' + S.open + '"]');
    if (!row) return;
    var box = document.createElement('div');
    box.className = 'detail';
    box.innerHTML = '<div class="detail__head"><b>' + esc(T.hist_title) + '</b><div class="pills pills--sm" role="radiogroup">' +
      RANGES.map(function (r) { return '<button type="button" data-range="' + r[0] + '" aria-checked="' + (S.range === r[0]) + '" role="radio">' + esc(T['hist_' + r[0]]) + '</button>'; }).join('') +
      '</div></div><div class="detail__body"><p class="muted">' + esc(T.hist_loading) + '</p></div>' +
      '<div class="detail__near"></div>' +
      '<a class="detail__page" data-track="bank_page" href="' + (D.lang === 'ru' ? '/ru/' : '/') + 'bank/' + encodeURIComponent(S.open) + '/">' + esc(T.bank_page) + ' →</a>';
    row.after(box);
    var ccy = S.ccy, slug = S.open;
    loadHist(ccy, slug).then(function (h) {
      if (S.open !== slug || S.ccy !== ccy || !box.isConnected) return;
      box._h = h;
      drawHist(box);
    });
    renderNearBank(box, slug);
  }
  function fmtTime(t, days) {
    var d = new Date(t * 1000), mon = (D.months || [])[d.getMonth()] || '';
    var hm = ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2);
    if (days <= 1) return hm;
    if (days <= 7) return d.getDate() + ' ' + mon.slice(0, 3) + ', ' + hm;
    return d.getDate() + ' ' + mon.slice(0, 3) + (days > 90 ? ' ' + d.getFullYear() : '');
  }
  // Value of a step series (rows sorted by time) at moment t.
  function at(rows, t, i) { var v = null; for (var k = 0; k < rows.length && rows[k][0] <= t; k++) v = rows[k][i]; return v; }
  function cbuAt(t) {
    var day = new Date(t * 1000), key = day.getFullYear() + '-' + ('0' + (day.getMonth() + 1)).slice(-2) + '-' + ('0' + day.getDate()).slice(-2);
    var v = null; (H.dates || []).forEach(function (d, i) { if (d <= key && (H[S.ccy] || [])[i] != null) v = H[S.ccy][i]; });
    return v;
  }
  function niceStep(span) {
    var raw = span / 4, p = Math.pow(10, Math.floor(Math.log10(raw))), n = raw / p;
    return (n <= 1 ? 1 : n <= 2 ? 2 : n <= 5 ? 5 : 10) * p;
  }
  function drawHist(box) {
    var body = box.querySelector('.detail__body'), h = box._h || {}, rows = h.rows || [];
    var now = h.now || Date.now() / 1000, days = (RANGES.filter(function (r) { return r[0] === S.range; })[0] || RANGES[0])[1];
    var from = now - days * 86400;
    if (!rows.length) { body.innerHTML = '<p class="muted">' + esc(T.hist_empty) + '</p>'; return; }
    var t0 = Math.max(from, rows[0][0]);
    if (now - t0 < 1800) t0 = now - 1800;
    var inWin = rows.filter(function (r) { return r[0] > t0; });
    var pts = [[t0, at(rows, t0, 1), at(rows, t0, 2)]].concat(inWin);
    // CBU reference: daily steps inside the window.
    var cb = [], cbs = []; var dayStart = new Date(t0 * 1000); dayStart.setHours(0, 0, 0, 0);
    for (var d = dayStart.getTime() / 1000; d <= now; d += 86400) { var c = cbuAt(Math.max(d, t0)); if (c != null) cb.push([Math.max(d, t0), c]); }
    var vals = [];
    pts.forEach(function (p) { if (p[1] != null) vals.push(p[1]); if (p[2] != null) vals.push(p[2]); });
    cb.forEach(function (p) { vals.push(p[1]); });
    if (!vals.length) { body.innerHTML = '<p class="muted">' + esc(T.hist_empty) + '</p>'; return; }
    var min = Math.min.apply(null, vals), max = Math.max.apply(null, vals);
    var padV = Math.max((max - min) * 0.15, max * 0.0015);
    var lo = min - padV, hi = max + padV, stepV = niceStep(hi - lo);
    lo = Math.floor(lo / stepV) * stepV; hi = Math.ceil(hi / stepV) * stepV;
    var W = Math.max(280, body.clientWidth), Hh = W < 500 ? 190 : 230, L0 = 52, R0 = 8, T0 = 10, B0 = 26;
    var X = function (t) { return L0 + (t - t0) / (now - t0) * (W - L0 - R0); };
    var Y = function (v) { return T0 + (1 - (v - lo) / (hi - lo)) * (Hh - T0 - B0); };
    var grid = '';
    for (var g = lo; g <= hi + stepV / 2; g += stepV) grid += '<line x1="' + L0 + '" x2="' + (W - R0) + '" y1="' + Y(g) + '" y2="' + Y(g) + '"/><text x="' + (L0 - 8) + '" y="' + (Y(g) + 4) + '" text-anchor="end">' + rate(g) + '</text>';
    var xt = '';
    var nX = W < 500 ? 3 : 5;
    for (var i = 0; i < nX; i++) {
      var tt = t0 + (now - t0) * i / (nX - 1);
      xt += '<text x="' + X(tt) + '" y="' + (Hh - 6) + '" text-anchor="' + (i === 0 ? 'start' : i === nX - 1 ? 'end' : 'middle') + '">' + esc(fmtTime(tt, days)) + '</text>';
    }
    function step(list, idx) {
      var dd = '', prev = null;
      list.forEach(function (p) {
        var v = p[idx]; if (v == null) { prev = null; return; }
        dd += prev == null ? 'M' + X(p[0]) + ',' + Y(v) : 'H' + X(p[0]) + 'V' + Y(v);
        prev = v;
      });
      return dd + (prev != null ? 'H' + X(now) : '');
    }
    var area = step(pts, 2); area = area ? area + 'V' + (Hh - B0) + 'H' + X(t0) + 'Z' : '';
    var first = pts[0], last = pts[pts.length - 1];
    var delta = function (i) {
      if (first[i] == null || last[i] == null) return '';
      var dv = last[i] - first[i];
      return dv ? '<em class="' + (dv > 0 ? 'up' : 'down') + '">' + (dv > 0 ? '▲ +' : '▼ ') + rate(dv) + '</em>' : '<em>0</em>';
    };
    var sells = pts.map(function (p) { return p[2]; }).filter(function (v) { return v != null; });
    var note = '';
    body.innerHTML =
      '<div class="hstats">' +
        '<div><span>' + esc(T.col_buy) + '</span><b class="c-buy">' + (last[1] != null ? rate(last[1]) : '—') + '</b>' + delta(1) + '</div>' +
        '<div><span>' + esc(T.col_sell) + '</span><b class="c-sell">' + (last[2] != null ? rate(last[2]) : '—') + '</b>' + delta(2) + '</div>' +
        '<div><span>' + esc(T.hist_minmax) + '</span><b>' + (sells.length ? rate(Math.min.apply(null, sells)) + ' – ' + rate(Math.max.apply(null, sells)) : '—') + '</b></div>' +
        '<div><span>' + esc(T.hist_changes_l) + '</span><b>' + inWin.length + '</b></div>' +
      '</div>' +
      '<div class="hchart"><svg width="' + W + '" height="' + Hh + '" viewBox="0 0 ' + W + ' ' + Hh + '">' +
        '<defs><linearGradient id="hg" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#0e9f55" stop-opacity=".16"/><stop offset="1" stop-color="#0e9f55" stop-opacity="0"/></linearGradient></defs>' +
        '<g class="hgrid">' + grid + '</g><g class="hx">' + xt + '</g>' +
        (area ? '<path d="' + area + '" fill="url(#hg)"/>' : '') +
        (cb.length ? '<path class="hl hl--cbu" d="' + step(cb.map(function (p) { return [p[0], p[1]]; }), 1) + '"/>' : '') +
        '<path class="hl hl--buy" d="' + step(pts, 1) + '"/><path class="hl hl--sell" d="' + step(pts, 2) + '"/>' +
        '<g class="hcur" style="display:none"><line y1="' + T0 + '" y2="' + (Hh - B0) + '"/><circle class="d-buy" r="4.5"/><circle class="d-sell" r="4.5"/></g>' +
      '</svg><div class="htip" hidden></div></div>' +
      '<div class="detail__foot"><span><i class="lg lg--buy"></i>' + esc(T.col_buy) + '<i class="lg lg--sell"></i>' + esc(T.col_sell) + (cb.length ? '<i class="lg lg--cbu"></i>' + esc(T.hist_cbu) : '') + '</span></div>' + note;
    var wrap = body.querySelector('.hchart'), cur = wrap.querySelector('.hcur'), tip = wrap.querySelector('.htip');
    function move(e) {
      var r = wrap.getBoundingClientRect(), x = Math.min(W - R0, Math.max(L0, e.clientX - r.left));
      var t = t0 + (x - L0) / (W - L0 - R0) * (now - t0);
      var b = at(pts, t, 1), s = at(pts, t, 2), c = cbuAt(t);
      cur.style.display = '';
      cur.querySelector('line').setAttribute('x1', x); cur.querySelector('line').setAttribute('x2', x);
      [['.d-buy', b], ['.d-sell', s]].forEach(function (q) { var el = cur.querySelector(q[0]); el.style.display = q[1] == null ? 'none' : ''; if (q[1] != null) { el.setAttribute('cx', x); el.setAttribute('cy', Y(q[1])); } });
      tip.hidden = false;
      tip.innerHTML = '<b>' + esc(fmtTime(t, days > 1 ? 7 : 1)) + '</b>' +
        '<span><i class="lg lg--buy"></i>' + esc(T.col_buy) + ' <b>' + (b != null ? rate(b) : '—') + '</b></span>' +
        '<span><i class="lg lg--sell"></i>' + esc(T.col_sell) + ' <b>' + (s != null ? rate(s) : '—') + '</b></span>' +
        (c != null ? '<span><i class="lg lg--cbu"></i>' + esc(T.hist_cbu) + ' <b>' + rate(c) + '</b></span>' : '') +
        (b != null && s != null ? '<span class="muted">' + esc(T.col_spread) + ' ' + rate(s - b) + '</span>' : '');
      var tw = tip.offsetWidth;
      tip.style.left = Math.min(W - tw, Math.max(0, x + (x > W / 2 ? -tw - 12 : 12))) + 'px';
    }
    wrap.addEventListener('pointermove', move);
    wrap.addEventListener('pointerdown', move);
    wrap.addEventListener('pointerleave', function () { cur.style.display = 'none'; tip.hidden = true; });
  }
  var rsT;
  window.addEventListener('resize', function () {
    clearTimeout(rsT);
    rsT = setTimeout(function () { var b = document.querySelector('.detail'); if (b && b._h) drawHist(b); }, 150);
  });

  // Nearest branches of the opened bank, with a jump to the map.
  function renderNearBank(box, slug) {
    var el = box.querySelector('.detail__near');
    if (!M.items) { M.wait = function () { if (box.isConnected) renderNearBank(box, slug); }; return; }
    var own = M.items.filter(function (it) { return it.slug === slug; });
    if (!own.length) { el.innerHTML = ''; return; }
    var c = M.me || (M.map ? [M.map.getCenter().lat, M.map.getCenter().lng] : [41.3111, 69.2797]);
    var near = own.map(function (it) { return { it: it, d: km(c, [it.lat, it.lon]) }; })
      .sort(function (a, b) { return a.d - b.d; }).slice(0, 3);
    el.innerHTML = '<div class="near__head"><b>' + esc(tr(T.near_title, { bank: bankName(slug) })) + '</b>' +
      '<span class="muted">' + esc(M.me ? T.near_from_me : T.near_from_center) + '</span></div>' +
      '<ul class="near">' + near.map(function (x) {
        var dest = x.it.lat + ',' + x.it.lon;
        return '<li><div><b>' + esc(x.it.addr || x.it.name) + '</b><small>' + fmt(x.d, 1) + ' ' + esc(T.map_km) + (x.it.hours ? ' · ' + esc(x.it.hours) : '') + '</small></div>' +
          '<button type="button" class="btn-s" data-onmap="' + M.items.indexOf(x.it) + '">' + esc(T.near_show) + '</button>' +
          '<a class="btn-s btn-s--g" target="_blank" rel="noopener" data-track="route" href="' + routeUrl(dest) + '">' + esc(T.map_route) + '</a></li>';
      }).join('') + '</ul>' +
      '<div class="near__foot"><button type="button" class="btn-s btn-s--b" data-allmap="' + esc(slug) + '">' + esc(tr(T.near_all, { n: own.length })) + '</button>' +
      (M.me ? '' : '<button type="button" class="btn-s" data-locate>' + esc(T.map_locate) + '</button>') + '</div>';
  }

  document.addEventListener('click', function (e) {
    var rg = e.target.closest('.detail [data-range]');
    if (rg) {
      S.range = rg.dataset.range;
      var box = rg.closest('.detail');
      box.querySelectorAll('[data-range]').forEach(function (b) { b.setAttribute('aria-checked', b === rg); });
      if (box._h) drawHist(box);
      return;
    }
    var om = e.target.closest('[data-onmap]');
    if (om) { showOnMap(S.open, M.items[+om.dataset.onmap]); return; }
    var am = e.target.closest('[data-allmap]');
    if (am) { showOnMap(am.dataset.allmap); return; }
    if (e.target.closest('.detail [data-locate]')) { $('m-locate').click(); return; }
    if (e.target.closest('.detail')) return;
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
  // Base map: OpenFreeMap vector tiles drawn by MapLibre (?map=old: OSM raster tiles); falls back to raster if they do not load.
  var VECTOR = !/(^|[?&])map=old(&|$)/.test(location.search);
  function rasterLayer(map) {
    return L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 19,
      attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'
    }).addTo(map);
  }
  function baseLayer(map) {
    if (!VECTOR) return rasterLayer(map);
    var css = document.createElement('link'); css.rel = 'stylesheet'; css.href = '/assets/vendor/maplibre/maplibre-gl.css'; document.head.appendChild(css);
    var done = false, fallback = function () { if (done) return; done = true; if (gl) map.removeLayer(gl); rasterLayer(map); }, gl = null;
    var timer = setTimeout(fallback, 8000);
    loadScript('/assets/vendor/maplibre/maplibre-gl.js').then(function () { return loadScript('/assets/vendor/maplibre/leaflet-maplibre-gl.js'); }).then(function () {
      if (done) return;
      gl = L.maplibreGL({
        style: 'https://tiles.openfreemap.org/styles/positron',
        attribution: '&copy; <a href="https://www.openmaptiles.org/" target="_blank" rel="noopener">OpenMapTiles</a> &copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>'
      }).addTo(map);
      var m = gl.getMaplibreMap();
      m.once('load', function () { if (!done) { done = true; clearTimeout(timer); } });
      m.on('error', function (e) { if (!m.loaded() && e && e.error && /style|fetch|Failed/i.test(String(e.error.message || ''))) { clearTimeout(timer); fallback(); } });
    }).catch(function () { clearTimeout(timer); fallback(); });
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
  // The map keeps its own currency and operation (default: selling USD, what people in Uzbekistan do most).
  var MS = { ccy: (D.banks.USD ? 'USD' : Object.keys(D.banks)[0]), mode: 'sell' };
  function withMS(fn) { var o = { m: S.mode, c: S.ccy }; S.mode = MS.mode; S.ccy = MS.ccy; try { return fn(); } finally { S.mode = o.m; S.ccy = o.c; } }
  function drawMap() { return withMS(drawMap_); }
  function listNear() { return withMS(listNear_); }
  function mapHint() {
    var h = $('m-hint'); if (!h) return;
    h.textContent = MS.mode === 'buy' ? T.map_hint_buy.replace('{ccy}', MS.ccy) : T.map_hint_sell.replace('{ccy}', MS.ccy);
  }
  (function () {
    var sel = $('m-ccy'), seg = $('m-mode'); if (!sel || !seg) return;
    if (!D.banks[sel.value]) sel.value = MS.ccy;
    mapHint();
    sel.addEventListener('change', function () { MS.ccy = sel.value; mapHint(); if (M.map) drawMap(); });
    seg.addEventListener('click', function (e) {
      var b = e.target.closest('[data-mode]'); if (!b) return;
      MS.mode = b.dataset.mode; seg.dataset.mode = MS.mode; radio(seg, b); mapHint(); if (M.map) drawMap();
    });
  })();
  function drawMap_() {
    if (!M.map) return;
    var q = quoteMap(), st = stats(ranked());
    var vals = Object.keys(q).map(function (k) { return keyOf(q[k]); }).filter(function (v) { return v != null; });
    var worst = st.worst, best = st.best;
    M.layer.clearLayers(); M.markers = [];
    M.items.forEach(function (it) {
      if (M.only && it.slug !== M.only) return;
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
        '<a target="_blank" rel="noopener" data-track="route" href="' + routeUrl(dest) + '">' + esc(T.map_route) + '</a></div>');
      m.addTo(M.layer);
      if (isBest) m.bringToFront();
      M.markers.push({ m: m, it: it, k: k, isBest: isBest, name: name });
    });
    listNear_();
  }
  // Side list: branches near the map centre (or the user), best quote first, then distance.
  function listNear_() {
    var c = M.me || [M.map.getCenter().lat, M.map.getCenter().lng];
    var near = M.markers.filter(function (x) { return M.only || x.k != null; })
      .map(function (x) { x.d = km(c, [x.it.lat, x.it.lon]); return x; })
      .filter(function (x) { return M.only || x.d < 5; })
      .sort(function (a, b) { return M.only ? a.d - b.d : better(a.k, b.k) || a.d - b.d; })
      .slice(0, M.only ? 30 : 12);
    var f = $('m-filter');
    if (f) {
      f.hidden = !M.only;
      if (M.only) f.innerHTML = '<span>' + esc(tr(T.map_only, { bank: bankName(M.only) })) + '</span><button type="button" id="m-all">' + esc(T.map_all) + ' ×</button>';
    }
    $('m-list').innerHTML = '<li class="head">' + esc(M.only ? bankName(M.only) : T.map_near) + ' · ' + S.ccy + '</li>' + near.map(function (x, i) {
      if (x.k == null) return '<li data-i="' + M.markers.indexOf(x) + '"><b>' + esc(x.it.addr || x.name) + '</b><span></span><small>' + fmt(x.d, 1) + ' ' + esc(T.map_km) + '</small></li>';
      return '<li data-i="' + M.markers.indexOf(x) + '"><b>' + esc(x.name) + '</b><span class="r' + (x.isBest ? ' best' : '') + '">' + rate(x.k) + '</span>' +
        '<small>' + (x.it.addr ? esc(x.it.addr) + ' · ' : '') + fmt(x.d, 1) + ' ' + esc(T.map_km) + '</small></li>';
    }).join('');
  }
  function initMap() {
    if (M.ready) return M.ready;
    return M.ready = loadLeaflet().then(function () {
      M.map = L.map('m-map', { scrollWheelZoom: false, preferCanvas: true }).setView([41.3111, 69.2797], 12);
      M.map.attributionControl.setPrefix(false); // no "Leaflet" prefix with a flag; the map data credit stays
      // The data credit is required: it shows on load, then folds into a small "i" after 5 s or the first move (allowed by the OSM attribution guidelines).
      var ac = M.map.attributionControl.getContainer(), fold = function () { ac.classList.add('is-min'); };
      ac.classList.add('kt-attr');
      ac.title = '© OpenStreetMap';
      ac.addEventListener('click', function (e) { if (!e.target.closest('a')) ac.classList.toggle('is-min'); }); // Leaflet rewrites the box's HTML, so the "i" is CSS
      setTimeout(fold, 5000); M.map.once('movestart', fold);
      baseLayer(M.map);
      M.layer = L.layerGroup().addTo(M.map);
      M.map.on('moveend', function () { if (!M.me) listNear(); });
      drawMap();
    });
  }
  // Show only one bank's branches: near the user / map centre, or one given branch.
  function showOnMap(slug, it) {
    if (!mapSec || !M.items) return;
    M.only = slug;
    mapSec.scrollIntoView({ behavior: REDUCED ? 'auto' : 'smooth', block: 'start' });
    initMap().then(function () {
      drawMap();
      if (it) {
        var mk = M.markers.filter(function (x) { return x.it === it; })[0];
        M.map.setView([it.lat, it.lon], 16);
        if (mk) setTimeout(function () { mk.m.openPopup(); }, 300);
        return;
      }
      var c = M.me || [41.3111, 69.2797];
      var pts = M.markers.map(function (x) { return [x.it.lat, x.it.lon, km(c, [x.it.lat, x.it.lon])]; })
        .sort(function (a, b) { return a[2] - b[2]; }).slice(0, 8).map(function (p) { return [p[0], p[1]]; });
      if (M.me) pts.push(M.me);
      if (pts.length) M.map.fitBounds(pts, { padding: [40, 40], maxZoom: 15 });
    });
  }
  var mapSec = $('map');
  if (mapSec) {
    fetch('/api/branches.php?v=' + (D.bv || 0)).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.items || !d.items.length) return;
      M.items = d.items;
      mapSec.hidden = false;
      if (M.wait) { M.wait(); M.wait = null; }
      if ('IntersectionObserver' in window) {
        var mo = new IntersectionObserver(function (es) { if (es[0].isIntersecting) { mo.disconnect(); initMap(); } }, { rootMargin: '300px' });
        mo.observe(mapSec);
      } else initMap();
    }).catch(function () {});
    mapSec.addEventListener('click', function (e) {
      if (!e.target.closest('#m-all')) return;
      M.only = null; drawMap();
    });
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
          if (M.only) drawMap(); else listNear();
          var dt = document.querySelector('.detail'); if (dt && S.open) renderNearBank(dt, S.open);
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
    $('c-amount').value = group($('c-amount').value);
    $('c-amount').addEventListener('input', function () { fmtInput(this); });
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

// Mobile: FAQ answers start closed (the text stays in the page).
if (window.matchMedia && matchMedia('(max-width: 600px)').matches) {
  document.querySelectorAll('.faq__item[open]').forEach(function (d) { d.open = false; });
}

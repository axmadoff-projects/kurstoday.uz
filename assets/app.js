(function () {
  'use strict';

  // Currency tabs
  var tabs = document.querySelectorAll('.tabs [role="tab"]');
  tabs.forEach(function (tab) {
    tab.addEventListener('click', function () {
      tabs.forEach(function (t) {
        var on = t === tab;
        t.setAttribute('aria-selected', on ? 'true' : 'false');
        document.getElementById(t.getAttribute('aria-controls')).hidden = !on;
      });
      var sel = document.getElementById('conv-ccy');
      if (sel && sel.querySelector('option[value="' + tab.dataset.ccy + '"]')) {
        sel.value = tab.dataset.ccy;
        convert();
      }
    });
  });

  // Sortable bank tables
  document.querySelectorAll('table[data-sortable]').forEach(function (table) {
    var buttons = table.querySelectorAll('thead button[data-sort]');
    buttons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var key = btn.dataset.sort;
        // Default direction: best first (buy: high→low, sell: low→high, name: A→Z).
        var dir = btn.dataset.dir ? (btn.dataset.dir === 'asc' ? 'desc' : 'asc') : (key === 'buy' ? 'desc' : 'asc');
        buttons.forEach(function (b) { delete b.dataset.dir; });
        btn.dataset.dir = dir;
        var body = table.tBodies[0];
        var rows = Array.prototype.slice.call(body.rows);
        rows.sort(function (a, b) {
          var x = a.dataset[key], y = b.dataset[key];
          if (key !== 'name') {
            // Empty values always go last.
            if (x === '') return 1;
            if (y === '') return -1;
            x = parseFloat(x); y = parseFloat(y);
            return dir === 'asc' ? x - y : y - x;
          }
          return dir === 'asc' ? x.localeCompare(y) : y.localeCompare(x);
        });
        rows.forEach(function (r) { body.appendChild(r); });
      });
    });
  });

  // Converter
  var data = window.KURS || {};
  var sum = window.KURS_SUM || '';
  var amount = document.getElementById('conv-amount');
  var ccy = document.getElementById('conv-ccy');
  var fmt = new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 0 });

  function out(id, rate) {
    var el = document.getElementById(id);
    if (!el) return;
    var a = parseFloat(amount.value);
    el.textContent = rate && a >= 0 ? fmt.format(a * rate) + ' ' + sum : '—';
  }

  function convert() {
    if (!amount || !ccy) return;
    var d = data[ccy.value] || {};
    out('conv-cbu', d.cbu);
    out('conv-buy', d.bestBuy);
    out('conv-sell', d.bestSell);
  }

  if (amount && ccy) {
    amount.addEventListener('input', convert);
    ccy.addEventListener('change', convert);
    convert();
  }
})();

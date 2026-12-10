/* KursToday support chat: launcher in the bottom-right corner, messages go to the team's Telegram group via api/chat.php */
(function () {
  'use strict';
  var me = document.currentScript, LANG = me && me.dataset.lang === 'ru' ? 'ru' : 'uz';
  var T = {
    ru: {
      title: 'Поддержка KursToday', sub: 'Обычно отвечаем в течение 15 минут', open: 'Открыть чат поддержки', close: 'Закрыть',
      hello: 'Здравствуйте! Задайте вопрос о курсах, банках или работе сайта. Ответим здесь же.',
      nudge: 'Есть вопрос по курсам? Напишите нам', name: 'Имя', contact: 'Телефон или @telegram',
      optional: 'необязательно, чтобы мы могли связаться', ph: 'Напишите сообщение…', send: 'Отправить',
      sent: 'Отправлено. Ответ придёт сюда: окно можно закрыть, мы покажем ответ сразу, как он появится.', reply: 'Новый ответ поддержки', you: 'Вы', op: 'Поддержка',
      closed: 'Обращение закрыто. Напишите, если появится новый вопрос.',
      err: 'Не удалось отправить. Попробуйте ещё раз.', slow: 'Слишком часто. Подождите минуту.', off: 'Чат временно недоступен.',
      q: ['Где выгоднее купить доллар?', 'Курс на сайте не совпадает с банком', 'Реклама и сотрудничество']
    },
    uz: {
      title: 'KursToday yordam', sub: 'Odatda 15 daqiqa ichida javob beramiz', open: 'Yordam chatini ochish', close: 'Yopish',
      hello: 'Assalomu alaykum! Kurslar, banklar yoki sayt haqida savol bering. Javob shu yerga keladi.',
      nudge: 'Kurslar bo‘yicha savol bormi? Bizga yozing', name: 'Ism', contact: 'Telefon yoki @telegram',
      optional: 'ixtiyoriy, siz bilan bog‘lanishimiz uchun', ph: 'Xabar yozing…', send: 'Yuborish',
      sent: 'Yuborildi. Oynani yopishingiz mumkin: javob kelishi bilan uni ko‘rsatamiz.', reply: 'Yordamdan yangi javob', you: 'Siz', op: 'Yordam',
      closed: 'Murojaat yopildi. Yangi savol bo‘lsa, yozing.',
      err: 'Yuborib bo‘lmadi. Qayta urinib ko‘ring.', slow: 'Juda tez. Bir daqiqa kuting.', off: 'Chat vaqtincha ishlamayapti.',
      q: ['Dollarni qayerda arzon olsa bo‘ladi?', 'Saytdagi kurs bankdagidan farq qiladi', 'Reklama va hamkorlik']
    }
  }[LANG];
  var KEY = 'kt_chat', API = '/api/chat.php';
  var st = {};
  try { st = JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) {}
  function save() { try { localStorage.setItem(KEY, JSON.stringify(st)); } catch (e) {} }
  function token() {
    if (!/^[a-f0-9]{32}$/.test(st.t || '')) {
      var a = new Uint8Array(16); (window.crypto || window.msCrypto).getRandomValues(a);
      st.t = Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join(''); save();
    }
    return st.t;
  }
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function linkify(s) { return esc(s).replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" rel="nofollow noopener">$1</a>').replace(/\n/g, '<br>'); }
  function hhmm(t) { var d = new Date(t * 1000); return ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2); }
  var ICON = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3h11A2.5 2.5 0 0 1 20 5.5v8a2.5 2.5 0 0 1-2.5 2.5H10l-4.2 3.6c-.5.4-1.3.1-1.3-.6V16A2.5 2.5 0 0 1 4 13.5z" fill="currentColor"/><path d="M8 8.5h8M8 11.5h5" stroke="#1652f0" stroke-width="1.7" stroke-linecap="round"/></svg>';
  var X = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>';
  var LOGO = '<img src="/logo/favicon.svg" alt="" width="34" height="34">';

  var root = document.createElement('div');
  root.className = 'ktc';
  root.innerHTML =
    '<div class="ktc__nudge" hidden><button type="button" class="ktc__nx" aria-label="' + esc(T.close) + '">' + X + '</button>' + LOGO + '<p>' + esc(T.nudge) + '</p></div>' +
    '<section class="ktc__panel" role="dialog" aria-label="' + esc(T.title) + '" hidden>' +
      '<header class="ktc__head">' + LOGO + '<div><b>' + esc(T.title) + '</b><small><i></i>' + esc(T.sub) + '</small></div>' +
        '<button type="button" class="ktc__x" aria-label="' + esc(T.close) + '">' + X + '</button></header>' +
      '<div class="ktc__body" aria-live="polite"><div class="ktc__msg ktc__msg--o"><p>' + esc(T.hello) + '</p></div><div class="ktc__list"></div>' +
        '<div class="ktc__quick">' + T.q.map(function (q) { return '<button type="button">' + esc(q) + '</button>'; }).join('') + '</div></div>' +
      '<form class="ktc__form" novalidate>' +
        '<div class="ktc__who"><input name="n" maxlength="40" placeholder="' + esc(T.name) + '" autocomplete="given-name"><input name="c" maxlength="60" placeholder="' + esc(T.contact) + '" autocomplete="tel"><small>' + esc(T.optional) + '</small></div>' +
        '<input class="ktc__hp" name="hp" tabindex="-1" autocomplete="off" aria-hidden="true">' +
        '<div class="ktc__row"><textarea name="x" rows="1" maxlength="1000" placeholder="' + esc(T.ph) + '" aria-label="' + esc(T.ph) + '"></textarea>' +
        '<button type="submit" class="ktc__send" aria-label="' + esc(T.send) + '"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12l16-8-6 16-2.5-6.5z" fill="currentColor"/></svg></button></div>' +
        '<p class="ktc__note" hidden></p></form>' +
    '</section>' +
    '<button type="button" class="ktc__btn" aria-label="' + esc(T.open) + '" aria-expanded="false">' + ICON + '<span class="ktc__badge" hidden>0</span><span class="ktc__bell" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 3a6 6 0 0 0-6 6v3.5L4.5 15v1.5h15V15L18 12.5V9a6 6 0 0 0-6-6zM9.8 19a2.3 2.3 0 0 0 4.4 0z" fill="currentColor"/></svg></span><span class="ktc__shine" aria-hidden="true"></span><span class="ktc__ring"></span></button>';
  document.body.appendChild(root);

  var $ = function (s) { return root.querySelector(s); };
  var panel = $('.ktc__panel'), btn = $('.ktc__btn'), list = $('.ktc__list'), form = $('.ktc__form'), ta = form.x, note = $('.ktc__note'), badge = $('.ktc__badge'), nudge = $('.ktc__nudge');
  var msgs = [], n = 0, timer = null, isOpen = false, busy = false, loaded = false, title0 = document.title, blink = null;

  // An answer came while the chat was closed: open it, ring the bell, and mark the browser tab until the visitor looks.
  function notify() {
    root.classList.add('has-reply');
    if (!document.hidden) { open(true); return; }
    var on = false;
    clearInterval(blink);
    blink = setInterval(function () { on = !on; document.title = on ? '🔔 ' + T.reply : title0; }, 1200);
  }
  function stopNotify() { clearInterval(blink); blink = null; document.title = title0; root.classList.remove('has-reply'); }

  function draw() {
    list.innerHTML = msgs.map(function (m) {
      if (m.f === 's') return '<p class="ktc__sys">' + esc(T.closed) + '</p>';
      return '<div class="ktc__msg ktc__msg--' + (m.f === 'u' ? 'u' : 'o') + (m.pending ? ' is-pending' : '') + '"><p>' + linkify(m.x) + '</p><small>' + (m.f === 'u' ? '' : esc(T.op) + ' · ') + hhmm(m.t) + '</small></div>';
    }).join('');
    var has = msgs.length > 0 || !!st.id;
    $('.ktc__quick').hidden = has;
    $('.ktc__who').hidden = has;
    var body = $('.ktc__body'); body.scrollTop = body.scrollHeight;
  }
  function unread() {
    var k = msgs.filter(function (m) { return m.f === 'o'; }).length - (st.seen || 0);
    badge.hidden = isOpen || k <= 0; badge.textContent = k;
    root.classList.toggle('has-reply', !badge.hidden);
    btn.classList.toggle('has-unread', !badge.hidden);
  }
  function poll() {
    if (!st.id || document.hidden) return schedule();
    fetch(API + '?t=' + token() + '&after=' + n, { cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d || !d.ok) return;
      if (d.msgs && d.msgs.length) {
        var fresh = loaded && d.msgs.some(function (m) { return m.f === 'o'; });
        msgs = msgs.filter(function (m) { return !m.pending; }).concat(d.msgs); n = d.n; draw();
        if (fresh && !isOpen) { notify(); }
      }
      // Came back to the site (or another page) with an unread answer: show it too.
      if (!loaded && !isOpen && msgs.filter(function (m) { return m.f === 'o'; }).length > (st.seen || 0)) notify();
      loaded = true;
      if (isOpen) { st.seen = msgs.filter(function (m) { return m.f === 'o'; }).length; save(); }
      unread();
    }).catch(function () {}).then(schedule);
  }
  function schedule() { clearTimeout(timer); if (st.id) timer = setTimeout(poll, isOpen ? 4000 : 10000); }

  function open(v) {
    isOpen = v; panel.hidden = !v; btn.setAttribute('aria-expanded', v); root.classList.toggle('is-open', v);
    nudge.hidden = true; sessionStorage.setItem('kt_nudge', '1');
    if (v) {
      stopNotify();
      if (st.n) form.n.value = st.n; if (st.c) form.c.value = st.c;
      st.seen = msgs.filter(function (m) { return m.f === 'o'; }).length; save(); unread();
      setTimeout(function () { ta.focus(); }, 60);
      poll();
    } else schedule();
  }
  btn.addEventListener('click', function () { open(!isOpen); });
  $('.ktc__x').addEventListener('click', function () { open(false); btn.focus(); });
  nudge.addEventListener('click', function (e) { if (e.target.closest('.ktc__nx')) { nudge.hidden = true; sessionStorage.setItem('kt_nudge', '1'); return; } open(true); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && isOpen) open(false); });
  $('.ktc__quick').addEventListener('click', function (e) { var b = e.target.closest('button'); if (b) { ta.value = b.textContent; ta.focus(); grow(); } });
  function grow() { ta.style.height = 'auto'; ta.style.height = Math.min(ta.scrollHeight, 120) + 'px'; }
  ta.addEventListener('input', grow);
  ta.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit')); } });
  function say(text) { note.hidden = !text; note.textContent = text || ''; }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var x = ta.value.trim(); if (!x || busy) return;
    busy = true; say('');
    st.n = form.n.value.trim(); st.c = form.c.value.trim(); save();
    var mine = { f: 'u', t: Date.now() / 1000, x: x, pending: true };
    msgs.push(mine); draw(); ta.value = ''; grow();
    fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({
      t: token(), x: x, n: st.n, c: st.c, hp: form.hp.value, p: location.pathname.toLowerCase(), l: LANG, d: matchMedia('(max-width: 600px)').matches ? 'm' : 'd'
    }) }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d || !d.ok) throw d || {};
      var first = !st.id; st.id = d.id; save();
      mine.pending = false; n = d.n; draw();
      if (first) say(T.sent);
      schedule();
    }).catch(function (d) {
      msgs.splice(msgs.indexOf(mine), 1); draw(); ta.value = x; grow();
      say(d && d.error === 'slow' ? T.slow : d && d.error === 'off' ? T.off : T.err);
    }).then(function () { busy = false; });
  });

  // Existing conversation: load it quietly so unread replies show on the button.
  if (st.id) poll();
  // A gentle hint once per visit, after the visitor has looked around a little.
  if (!sessionStorage.getItem('kt_nudge')) setTimeout(function () { if (!isOpen) { nudge.hidden = false; root.classList.add('nudged'); } }, 9000);
  document.addEventListener('visibilitychange', function () {
    if (document.hidden || !st.id) return;
    if (blink) { open(true); }
    poll();
  });
})();

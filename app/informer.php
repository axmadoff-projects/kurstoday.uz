<?php
/**
 * /informer/ and /ru/informer/: free rate widget for other sites (configurator + embed code).
 * The widget itself is /widget/ (iframe); the embed code adds a plain backlink under it.
 */
declare(strict_types=1);
require_once __DIR__ . '/Support.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/View.php';
require_once __DIR__ . '/Site.php';
require_once __DIR__ . '/logo.php';
$config = require __DIR__ . '/config.php';
$i18n = require __DIR__ . '/i18n.php';
$store = new Store($config['storage']);
$config['settings'] = $S = Site::settings($config, $store);
$lang = $ru ? 'ru' : 'uz';
$t = $i18n[$lang];
$view = new View($lang, $t, $config, $store->load() ?? [], [], null);
$site = rtrim($config['site_url'], '/');
$e = fn(?string $s) => $view->e($s);
$asset = fn(string $f) => '/assets/' . $f . '?v=' . filemtime(__DIR__ . '/../assets/' . $f);
$pre = $ru ? '/ru/' : '/';
$tg = (string) ($S['tg'][$lang] ?? $S['telegram_url'] ?? '');
$path = fn(bool $r) => ($r ? '/ru/' : '/') . 'informer/';
$canon = $site . $path($ru);
$title = $ru ? 'Информер курса валют для сайта — бесплатно | KursToday' : 'Sayt uchun valyuta kursi informeri — bepul | KursToday';
$desc = $ru ? 'Бесплатный виджет курса доллара, евро и рубля для вашего сайта: курс ЦБ Узбекистана и лучшие курсы банков, обновление каждые 30 минут. Код за минуту.'
            : 'Saytingiz uchun bepul dollar, yevro va rubl kursi vidjeti: Markaziy bank kursi va eng yaxshi bank kurslari, har 30 daqiqada yangilanadi.';
$h1 = $ru ? 'Информер курса валют для вашего сайта' : 'Saytingiz uchun valyuta kursi informeri';
$lead = $ru ? 'Покажите посетителям актуальный курс доллара, евро и рубля: официальный курс ЦБ и лучшие курсы покупки и продажи в банках Узбекистана. Бесплатно, без регистрации.'
            : 'Saytingiz tashrifchilariga dollar, yevro va rubl kursini ko‘rsating: Markaziy bank rasmiy kursi va O‘zbekiston banklaridagi eng yaxshi kurslar. Bepul, ro‘yxatdan o‘tmasdan.';
$crumbs = [[$ru ? 'Курсы валют' : 'Valyuta kurslari', $site . $pre], [$ru ? 'Информер' : 'Informer', $canon]];
$ld = ['@context' => 'https://schema.org', '@graph' => [
    ['@type' => 'WebPage', '@id' => $canon, 'url' => $canon, 'name' => $title, 'description' => $desc, 'inLanguage' => $lang, 'isPartOf' => ['@type' => 'WebSite', 'url' => $site . '/', 'name' => 'KursToday']],
    ['@type' => 'BreadcrumbList', 'itemListElement' => array_map(fn($c, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $c[0], 'item' => $c[1]], $crumbs, array_keys($crumbs))],
]];
$faq = $ru ? [
    ['Сколько это стоит?', 'Нисколько. Информер бесплатный, регистрация не нужна.'],
    ['Как часто обновляется курс?', 'Каждые 30 минут: курс ЦБ с cbu.uz и курсы банков с их официальных сайтов.'],
    ['Замедлит ли информер мой сайт?', 'Нет. Он загружается отдельно (iframe) и лениво, когда до него доходит прокрутка. Весит несколько килобайт.'],
    ['Можно ли изменить вид?', 'Да: выберите валюты, язык и светлую или тёмную тему выше, код обновится сам. Ширина подстраивается под ваш блок.'],
] : [
    ['Bu qancha turadi?', 'Hech narsa. Informer bepul, ro‘yxatdan o‘tish shart emas.'],
    ['Kurs qanchalik tez-tez yangilanadi?', 'Har 30 daqiqada: Markaziy bank kursi cbu.uz’dan, bank kurslari ularning rasmiy saytlaridan.'],
    ['Informer saytimni sekinlashtiradimi?', 'Yo‘q. U alohida (iframe) va faqat sahifa unga yetib kelganda yuklanadi. Hajmi bir necha kilobayt.'],
    ['Ko‘rinishini o‘zgartirsa bo‘ladimi?', 'Ha: yuqorida valyutalar, til va yorug‘ yoki qorong‘i mavzuni tanlang, kod o‘zi yangilanadi. Kengligi blokingizga moslashadi.'],
];
$ld['@graph'][] = ['@type' => 'FAQPage', 'mainEntity' => array_map(fn($q) => ['@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $q[1]]], $faq)];
$L = $ru ? ['ccy' => 'Валюты', 'lang' => 'Язык', 'theme' => 'Тема', 'light' => 'Светлая', 'dark' => 'Тёмная', 'code' => 'Код для вставки', 'copy' => 'Скопировать код', 'copied' => 'Скопировано', 'preview' => 'Так он будет выглядеть', 'how' => 'Вставьте код в HTML вашего сайта там, где должен быть информер: в боковую колонку, подвал или статью.', 'link' => 'Курс валют в банках Узбекистана', 'ititle' => 'Курс валют']
         : ['ccy' => 'Valyutalar', 'lang' => 'Til', 'theme' => 'Mavzu', 'light' => 'Yorug‘', 'dark' => 'Qorong‘i', 'code' => 'Joylash uchun kod', 'copy' => 'Kodni nusxalash', 'copied' => 'Nusxalandi', 'preview' => 'Informer shunday ko‘rinadi', 'how' => 'Kodni saytingiz HTML’iga informer turishi kerak bo‘lgan joyga qo‘ying: yon ustun, pastki qism yoki maqola ichiga.', 'link' => 'O‘zbekiston banklarida valyuta kursi', 'ititle' => 'Valyuta kursi'];

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
?><!DOCTYPE html>
<html lang="<?= $lang ?>"<?= $lang === 'uz' ? ' translate="no"' : '' ?>>
<head>
<meta charset="utf-8"><?= $lang === 'uz' ? '<meta name="google" content="notranslate">' : '' ?>
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($title) ?></title>
<meta name="description" content="<?= $e($desc) ?>">
<link rel="canonical" href="<?= $canon ?>">
<link rel="alternate" hreflang="uz" href="<?= $site . $path(false) ?>">
<link rel="alternate" hreflang="ru" href="<?= $site . $path(true) ?>">
<link rel="alternate" hreflang="x-default" href="<?= $site . $path(false) ?>">
<meta property="og:type" content="website">
<meta property="og:site_name" content="KursToday">
<meta property="og:title" content="<?= $e($title) ?>">
<meta property="og:description" content="<?= $e($desc) ?>">
<meta property="og:url" content="<?= $canon ?>">
<meta property="og:image" content="<?= $site ?>/assets/og-<?= $lang ?>.jpg">
<meta name="twitter:card" content="summary_large_image">
<link rel="icon" type="image/svg+xml" href="/logo/favicon.svg">
<link rel="preload" href="/assets/fonts/manrope-<?= $ru ? 'cyrillic' : 'latin' ?>-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= $asset('style.css') ?>">
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
</head>
<body class="info bkp">
<header class="top"><div class="wrap top__in">
  <a class="kt-logo" href="<?= $pre ?>" aria-label="KursToday"><?= kt_logo() ?></a>
  <?php if ($tg !== ''): ?>
  <a class="tg" aria-label="Telegram" href="<?= $e($tg) ?>" target="_blank" rel="noopener" data-track="telegram_header">
    <span class="tg__ic" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M21.5 4.3 2.9 11.5c-1.3.5-1.2 1.2-.2 1.5l4.8 1.5 1.8 5.6c.2.6.4.8.9.8.4 0 .6-.2.9-.5l2.4-2.3 4.9 3.6c.9.5 1.5.2 1.8-.8l3.2-15c.3-1.3-.5-1.9-1.4-1.6Zm-3.4 3.2-8.7 7.9-.3 3.4-1.5-4.8 10-6.3c.5-.3.9-.1.5.2Z" fill="currentColor"/></svg></span>
    <span class="tg__t"><?= $e($t['tg_cta']) ?></span><span class="tg__s">Telegram</span></a>
  <?php endif; ?>
  <nav class="lang" aria-label="Language"<?= $tg === '' ? ' style="margin-left:auto"' : '' ?>>
    <a href="<?= $path(false) ?>" <?= !$ru ? 'aria-current="page"' : '' ?> hreflang="uz">O‘z</a>
    <a href="<?= $path(true) ?>" <?= $ru ? 'aria-current="page"' : '' ?> hreflang="ru">Рус</a>
  </nav>
</div></header>

<main class="info__main">
  <section class="bh">
    <div class="wrap">
      <nav class="ih__crumbs" aria-label="<?= $ru ? 'Навигация' : 'Navigatsiya' ?>">
        <a href="<?= $pre ?>"><?= $e($crumbs[0][0]) ?></a><span aria-hidden="true">/</span><span><?= $e($crumbs[1][0]) ?></span>
      </nav>
      <h1><?= $e($h1) ?></h1>
      <p class="bh__lead"><?= $e($lead) ?></p>
    </div>
  </section>

  <div class="wrap bk">
    <section class="bk__sec inf" id="inf" data-site="<?= $e($site) ?>" data-link="<?= $e($L['link']) ?>" data-title="<?= $e($L['ititle']) ?>" data-copied="<?= $e($L['copied']) ?>">
      <div class="inf__cfg">
        <fieldset><legend><?= $e($L['ccy']) ?></legend>
          <?php foreach ($config['currencies'] as $c): ?><label class="inf__chk"><input type="checkbox" name="c" value="<?= $c ?>"<?= in_array($c, ['USD', 'EUR', 'RUB'], true) ? ' checked' : '' ?>> <?= $c ?></label><?php endforeach; ?>
        </fieldset>
        <fieldset><legend><?= $e($L['lang']) ?></legend>
          <label class="inf__chk"><input type="radio" name="l" value="uz"<?= !$ru ? ' checked' : '' ?>> O‘zbekcha</label><label class="inf__chk"><input type="radio" name="l" value="ru"<?= $ru ? ' checked' : '' ?>> Русский</label>
        </fieldset>
        <fieldset><legend><?= $e($L['theme']) ?></legend>
          <label class="inf__chk"><input type="radio" name="t" value="light" checked> <?= $e($L['light']) ?></label><label class="inf__chk"><input type="radio" name="t" value="dark"> <?= $e($L['dark']) ?></label>
        </fieldset>
        <label class="inf__lbl" for="inf-code"><?= $e($L['code']) ?></label>
        <textarea id="inf-code" class="inf__code" rows="6" readonly spellcheck="false"></textarea>
        <button type="button" class="ib ib--main inf__copy" id="inf-copy"><?= $e($L['copy']) ?></button>
        <p class="bk__note"><?= $e($L['how']) ?></p>
      </div>
      <div class="inf__prev">
        <p class="inf__lbl"><?= $e($L['preview']) ?></p>
        <div id="inf-box"></div>
      </div>
    </section>

    <section class="bk__sec">
      <h2><?= $e($t['faq_title']) ?></h2>
      <div class="faq__list">
        <?php foreach ($faq as $i => [$q, $a]): ?>
        <details class="faq__item"<?= $i === 0 ? ' open' : '' ?>><summary><?= $e($q) ?></summary><p><?= $e($a) ?></p></details>
        <?php endforeach; ?>
      </div>
    </section>
  </div>
</main>

<footer class="ifoot"><div class="wrap ifoot__in">
  <a class="kt-logo kt-logo--dark" href="<?= $pre ?>" aria-label="KursToday"><?= kt_logo() ?></a>
  <nav>
    <?php foreach ($config['currencies'] as $c): ?><a href="<?= $pre . strtolower($c) ?>/"><?= $c ?></a><?php endforeach; ?>
    <a href="<?= $pre ?>konverter/"><?= $ru ? 'Конвертер' : 'Konvertor' ?></a>
    <a href="<?= $pre ?>arxiv/"><?= $ru ? 'Архив' : 'Arxiv' ?></a>
    <a href="<?= $pre ?>informer/"><?= $ru ? 'Информер для сайта' : 'Sayt uchun informer' ?></a>
    <a href="<?= $pre ?>about/"><?= $ru ? 'О проекте' : 'Loyiha haqida' ?></a>
    <a href="<?= $pre ?>privacy/"><?= $ru ? 'Конфиденциальность' : 'Maxfiylik' ?></a>
  </nav>
  <p>© <?= date('Y') ?> kurstoday.uz</p>
</div></footer>
<script>
(function () { // informer configurator: builds the embed code and the preview from the same string
  var root = document.getElementById('inf'); if (!root) return;
  var site = root.dataset.site, code = document.getElementById('inf-code'), box = document.getElementById('inf-box');
  var LINK = { ru: 'Курс валют в банках Узбекистана', uz: 'O‘zbekiston banklarida valyuta kursi' }, TITLE = { ru: 'Курс валют', uz: 'Valyuta kursi' };
  function build() {
    var c = [].slice.call(root.querySelectorAll('input[name=c]:checked')).map(function (i) { return i.value; });
    if (!c.length) { root.querySelector('input[name=c]').checked = true; c = ['USD']; }
    var l = root.querySelector('input[name=l]:checked').value, t = root.querySelector('input[name=t]:checked').value;
    var h = 92 + 32 * c.length, src = site + '/widget/?c=' + c.join(',') + '&l=' + l + (t === 'dark' ? '&t=dark' : '');
    var html = '<iframe src="' + src + '" width="320" height="' + h + '" style="border:0;max-width:100%" loading="lazy" title="' + TITLE[l] + '"></iframe>\n'
      + '<p style="margin:4px 0 0;font:12px/1.4 Arial,sans-serif"><a href="' + site + (l === 'ru' ? '/ru/' : '/') + '">' + LINK[l] + '</a></p>';
    code.value = html; box.innerHTML = html;
  }
  root.addEventListener('change', build); build();
  code.addEventListener('focus', function () { code.select(); });
  document.getElementById('inf-copy').addEventListener('click', function () {
    var b = this, txt = b.textContent;
    (navigator.clipboard ? navigator.clipboard.writeText(code.value) : Promise.reject()).catch(function () { code.select(); document.execCommand('copy'); })
      .then(function () { b.textContent = root.dataset.copied; setTimeout(function () { b.textContent = txt; }, 1800); });
  });
})();
(function () { // page view, same payload as assets/app.js
  if (!navigator.sendBeacon || /bot|headless/i.test(navigator.userAgent)) return;
  var sid = '', n = 1, ref = '';
  try { sid = sessionStorage.getItem('kt_sid') || ''; if (!sid) { sid = Math.random().toString(36).slice(2, 12); sessionStorage.setItem('kt_sid', sid); n = (+localStorage.getItem('kt_visits') || 0) + 1; localStorage.setItem('kt_visits', n); } else n = +localStorage.getItem('kt_visits') || 1; } catch (e) {}
  try { ref = document.referrer ? new URL(document.referrer).hostname : ''; } catch (e) {}
  navigator.sendBeacon('/api/track.php', new Blob([JSON.stringify({ v: 1, p: location.pathname, l: '<?= $lang ?>', d: matchMedia('(max-width: 760px)').matches ? 'm' : 'd', r: ref, e: [], s: sid,
    ru: document.referrer.slice(0, 300), u: location.search.slice(1, 400), n: n, sc: screen.width + 'x' + screen.height })], { type: 'application/json' }));
})();
</script>
<?= Support::tag($config, $ru) ?></body>
</html>

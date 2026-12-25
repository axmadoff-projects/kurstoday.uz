<?php
/**
 * Info pages: /about/, /privacy/ (and /ru/...). Stubs set $INFO_PAGE and $PAGE_LANG.
 */
declare(strict_types=1);
require_once __DIR__ . '/Support.php';

require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Site.php';
require_once __DIR__ . '/logo.php';
$config = require __DIR__ . '/config.php';
$store = new Store($config['storage']);
$S = Site::settings($config, $store);
$ru = ($PAGE_LANG ?? '') === 'ru';
$page = $INFO_PAGE ?? 'about';
$tg = (string) ($S['tg'][$ru ? 'ru' : 'uz'] ?? $S['telegram_url'] ?? '');
$rates = $store->load() ?? [];
$nBanks = 0; $seen = [];
foreach ($config['currencies'] as $c) foreach ($rates['banks'][$c] ?? [] as $slug => $_) $seen[$slug] = true;
$nBanks = count($seen) ?: 20;
$nCcy = count($config['currencies']);
$e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$asset = fn(string $f) => '/assets/' . $f . '?v=' . filemtime(__DIR__ . '/../assets/' . $f);
$site = rtrim($config['site_url'], '/');
$url = fn(bool $r) => ($r ? '/ru/' : '/') . $page . '/';

$C = [
  'about' => [
    'ru' => ['О проекте KursToday', 'Откуда берутся курсы валют на KursToday и как часто они обновляются.', [
      ['', 'KursToday сравнивает курсы покупки и продажи валют в банках Узбекистана и показывает, где обменять выгоднее. Сайт бесплатный и не связан ни с одним банком.'],
      ['Откуда курсы', 'Каждые 30 минут сайт проверяет официальные сайты банков. Если сайт банка недоступен, курс берётся из открытых источников, и сайт показывает время проверки. Официальный курс — с сайта Центрального банка Республики Узбекистан (cbu.uz).'],
      ['Насколько точно', 'Банки могут менять курс в течение дня, а курс в приложении и в кассе иногда отличается. Перед обменом уточните курс в отделении или приложении банка.'],
      ['Связь', $tg !== '' ? 'Вопросы и предложения — в нашем Telegram-канале: ' . $tg : 'Канал в Telegram скоро появится.'],
    ]],
    'uz' => ['KursToday loyihasi haqida', 'KursToday’dagi valyuta kurslari qayerdan olinadi va qanchalik tez-tez yangilanadi.', [
      ['', 'KursToday O‘zbekiston banklaridagi valyuta sotib olish va sotish kurslarini solishtiradi hamda qayerda almashtirish foydaliroq ekanini ko‘rsatadi. Sayt bepul va hech bir bankka bog‘liq emas.'],
      ['Kurslar qayerdan olinadi', 'Har 30 daqiqada sayt banklarning rasmiy saytlarini tekshiradi. Bank sayti ishlamasa, kurs ochiq manbalardan olinadi va tekshirilgan vaqt ko‘rsatiladi. Rasmiy kurs — O‘zbekiston Respublikasi Markaziy banki saytidan (cbu.uz).'],
      ['Qanchalik aniq', 'Banklar kursni kun davomida o‘zgartirishi mumkin, ilova va kassadagi kurslar ba’zan farq qiladi. Almashtirishdan oldin kursni bank filiali yoki ilovasida aniqlang.'],
      ['Aloqa', $tg !== '' ? 'Savol va takliflar — Telegram kanalimizda: ' . $tg : 'Telegram kanal tez orada ochiladi.'],
    ]],
  ],
  'privacy' => [
    'ru' => ['Конфиденциальность', 'Какие данные собирает KursToday и как они хранятся.', [
      ['', 'Сайт не использует cookies для отслеживания и не требует регистрации.'],
      ['Что сохраняется', 'Для статистики сайт записывает IP-адрес, страну (определяется по IP на нашем сервере), браузер и тип устройства, страницу, с которой вы пришли, и действия на сайте (например, какой банк открыли). В браузере хранится только счётчик ваших визитов.'],
      ['Сколько хранится', 'Подробный журнал с IP-адресами хранится 30 дней и затем удаляется. Общие счётчики без IP — до 400 дней.'],
      ['Кому передаётся', 'Никому. Данные не продаются и не передаются третьим лицам; страна по IP определяется локальной базой DB-IP без отправки адресов.'],
      ['Геолокация', 'Кнопка «Рядом со мной» запрашивает ваше местоположение только по нажатию; координаты используются в браузере для поиска ближайших отделений и на сервер не отправляются.'],
    ]],
    'uz' => ['Maxfiylik', 'KursToday qanday ma’lumotlarni yig‘adi va ular qanday saqlanadi.', [
      ['', 'Sayt kuzatuv uchun cookie fayllaridan foydalanmaydi va ro‘yxatdan o‘tishni talab qilmaydi.'],
      ['Nima saqlanadi', 'Statistika uchun sayt IP-manzil, mamlakat (serverimizda IP bo‘yicha aniqlanadi), brauzer va qurilma turi, qaysi sahifadan kelganingiz va saytdagi harakatlarni (masalan, qaysi bank ochilgani) yozib boradi. Brauzerda faqat tashriflar hisoblagichi saqlanadi.'],
      ['Qancha saqlanadi', 'IP-manzillar bilan batafsil jurnal 30 kun saqlanadi, so‘ng o‘chiriladi. IP-siz umumiy hisoblagichlar — 400 kungacha.'],
      ['Kimga beriladi', 'Hech kimga. Ma’lumotlar sotilmaydi va uchinchi shaxslarga berilmaydi; mamlakat IP bo‘yicha mahalliy DB-IP bazasi orqali, manzillarni yubormasdan aniqlanadi.'],
      ['Geolokatsiya', '«Yaqin atrofda» tugmasi joylashuvingizni faqat bosilganda so‘raydi; koordinatalar brauzerda eng yaqin filiallarni topish uchun ishlatiladi va serverga yuborilmaydi.'],
    ]],
  ],
];
[$title, $desc, $sections] = $C[$page][$ru ? 'ru' : 'uz'];
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
?><!DOCTYPE html>
<html lang="<?= $ru ? 'ru' : 'uz' ?>"<?= !$ru ? ' translate="no"' : '' ?>>
<head>
<meta charset="utf-8"><?= !$ru ? '<meta name="google" content="notranslate">' : '' ?>
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($title) ?> | KursToday</title>
<meta name="description" content="<?= $e($desc) ?>">
<link rel="canonical" href="<?= $site . $url($ru) ?>">
<link rel="alternate" hreflang="uz" href="<?= $site . $url(false) ?>">
<link rel="alternate" hreflang="ru" href="<?= $site . $url(true) ?>">
<link rel="alternate" hreflang="x-default" href="<?= $site . $url(false) ?>">
<link rel="icon" type="image/svg+xml" href="/logo/favicon.svg">
<link rel="stylesheet" href="<?= $asset('style.css') ?>">
<script type="application/ld+json"><?= json_encode(['@context' => 'https://schema.org', '@graph' => [
  ['@type' => $page === 'about' ? 'AboutPage' : 'WebPage', '@id' => $site . $url($ru), 'url' => $site . $url($ru), 'name' => $title, 'description' => $desc, 'inLanguage' => $ru ? 'ru' : 'uz',
   'isPartOf' => ['@type' => 'WebSite', 'url' => $site . '/', 'name' => 'KursToday']],
  ['@type' => 'BreadcrumbList', 'itemListElement' => [
    ['@type' => 'ListItem', 'position' => 1, 'name' => $ru ? 'Курсы валют' : 'Valyuta kurslari', 'item' => $site . ($ru ? '/ru/' : '/')],
    ['@type' => 'ListItem', 'position' => 2, 'name' => $title, 'item' => $site . $url($ru)]]],
]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
</head>
<?php
$I = [ // icons per section: inline SVG paths (24x24, stroke)
  'about' => ['M3 12h4l3-8 4 16 3-8h4', 'M9 12l2 2 4-4M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0z', 'M21 5 3 11l6 2 2 6 3-4 5 4 2-14z'],
  'privacy' => ['M4 5h16v14H4zM8 9h8M8 13h8M8 17h5', 'M12 7v5l3 2M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0z', 'M12 3l8 4v5c0 5-3.5 8-8 9-4.5-1-8-4-8-9V7l8-4zM9 12l2 2 4-4', 'M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11zM12 12.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5z'],
];
$stats = $page === 'about'
  ? [[$nBanks, $ru ? 'банков в сравнении' : 'ta bank solishtiriladi'], ['30', $ru ? 'минут — частота обновления' : 'daqiqada yangilanadi'], [$nCcy, $ru ? 'валют: USD, EUR, RUB, GBP, KZT' : 'valyuta: USD, EUR, RUB, GBP, KZT'], ['0', $ru ? 'сум — сайт бесплатный' : 'so‘m — sayt bepul']]
  : [['0', $ru ? 'рекламных cookies и регистрации' : 'reklama cookie va ro‘yxatdan o‘tish'], ['30', $ru ? 'дней хранится журнал с IP' : 'kun IP jurnali saqlanadi'], ['0', $ru ? 'третьих лиц получают данные' : 'uchinchi shaxs ma’lumot oladi'], ['100%', $ru ? 'обработка на нашем сервере' : 'serverimizda qayta ishlanadi']];
$lead = $sections[0][0] === '' ? array_shift($sections)[1] : '';
$link = fn(string $t) => preg_replace('~(https?://[^\s<]+)~', '<a href="$1" target="_blank" rel="noopener">$1</a>', $e($t));
$home = $ru ? '/ru/' : '/';
$other = $page === 'about' ? 'privacy' : 'about';
$otherName = $C[$other][$ru ? 'ru' : 'uz'][0];
?>
<body class="info">
<header class="top"><div class="wrap top__in">
  <a class="kt-logo" href="<?= $home ?>" aria-label="KursToday"><?= kt_logo() ?></a>
  <?php if ($tg !== ''): ?>
  <a class="tg" aria-label="Telegram" href="<?= $e($tg) ?>" target="_blank" rel="noopener" data-track="telegram_header">
    <span class="tg__ic" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M21.5 4.3 2.9 11.5c-1.3.5-1.2 1.2-.2 1.5l4.8 1.5 1.8 5.6c.2.6.4.8.9.8.4 0 .6-.2.9-.5l2.4-2.3 4.9 3.6c.9.5 1.5.2 1.8-.8l3.2-15c.3-1.3-.5-1.9-1.4-1.6Zm-3.4 3.2-8.7 7.9-.3 3.4-1.5-4.8 10-6.3c.5-.3.9-.1.5.2Z" fill="currentColor"/></svg></span>
    <span class="tg__t"><?= $ru ? 'Следите за курсами в Telegram' : 'Kurslarni Telegramda kuzating' ?></span><span class="tg__s">Telegram</span></a>
  <?php endif; ?>
  <nav class="lang" aria-label="Language"<?= $tg === '' ? ' style="margin-left:auto"' : '' ?>>
    <a href="<?= $url(false) ?>" <?= !$ru ? 'aria-current="page"' : '' ?> hreflang="uz">O‘z</a>
    <a href="<?= $url(true) ?>" <?= $ru ? 'aria-current="page"' : '' ?> hreflang="ru">Рус</a>
  </nav>
</div></header>

<main class="info__main">
  <section class="ih">
    <span class="ih__glow" aria-hidden="true"></span>
    <div class="wrap ih__in">
      <nav class="ih__crumbs" aria-label="<?= $ru ? 'Навигация' : 'Navigatsiya' ?>"><a href="<?= $home ?>"><?= $ru ? 'Курсы валют' : 'Valyuta kurslari' ?></a><span aria-hidden="true">/</span><span><?= $e($title) ?></span></nav>
      <h1><?= $e($title) ?></h1>
      <?php if ($lead !== ''): ?><p class="ih__lead"><?= $link($lead) ?></p><?php endif; ?>
      <div class="ih__cta">
        <a class="ib ib--main" href="<?= $home ?>"><?= $ru ? 'Смотреть курсы' : 'Kurslarni ko‘rish' ?> <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
        <?php if ($tg !== ''): ?><a class="ib" href="<?= $e($tg) ?>" target="_blank" rel="noopener">Telegram</a><?php endif; ?>
      </div>
    </div>
  </section>

  <div class="wrap">
    <ul class="ist">
      <?php foreach ($stats as [$v, $l]): ?><li><b><?= $e((string) $v) ?></b><span><?= $e($l) ?></span></li><?php endforeach; ?>
    </ul>

    <div class="icards">
      <?php foreach ($sections as $i => [$h, $p]): ?>
      <article class="icard">
        <span class="icard__ic" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="<?= $I[$page][$i] ?? $I[$page][0] ?>"/></svg></span>
        <span class="icard__n" aria-hidden="true"><?= sprintf('%02d', $i + 1) ?></span>
        <h2><?= $e($h) ?></h2>
        <p><?= $link($p) ?></p>
      </article>
      <?php endforeach; ?>
    </div>

    <aside class="iband">
      <div>
        <b><?= $ru ? 'Где сегодня выгоднее обменять валюту?' : 'Bugun valyutani qayerda almashtirish foydali?' ?></b>
        <span><?= $ru ? "Сравните курсы $nBanks банков за пару секунд." : "$nBanks ta bank kursini bir necha soniyada solishtiring." ?></span>
      </div>
      <a class="ib ib--light" href="<?= $home ?>"><?= $ru ? 'К курсам валют' : 'Valyuta kurslariga' ?> <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
    </aside>
  </div>
</main>

<footer class="ifoot"><div class="wrap ifoot__in">
  <a class="kt-logo kt-logo--dark" href="<?= $home ?>" aria-label="KursToday"><?= kt_logo() ?></a>
  <nav>
    <?php foreach ($config['currencies'] as $c): ?><a href="<?= $home . strtolower($c) ?>/"><?= $c ?></a><?php endforeach; ?>
    <a href="<?= ($ru ? '/ru/' : '/') . $other ?>/"><?= $e($otherName) ?></a>
    <a href="<?= $home ?>arxiv/"><?= $ru ? 'Архив' : 'Arxiv' ?></a>
    <a href="<?= $home ?>informer/"><?= $ru ? 'Информер для сайта' : 'Sayt uchun informer' ?></a>
  </nav>
  <p>© <?= date('Y') ?> kurstoday.uz</p>
</div></footer>
<?= Support::tag($config, $ru) ?></body>
</html>

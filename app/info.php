<?php
/**
 * Info pages: /about/, /privacy/ (and /ru/...). Stubs set $INFO_PAGE and $PAGE_LANG.
 */
declare(strict_types=1);

require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Site.php';
require_once __DIR__ . '/logo.php';
$config = require __DIR__ . '/config.php';
$store = new Store($config['storage']);
$S = Site::settings($config, $store);
$ru = ($PAGE_LANG ?? '') === 'ru';
$page = $INFO_PAGE ?? 'about';
$tg = (string) ($S['telegram_url'] ?? '');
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
<html lang="<?= $ru ? 'ru' : 'uz' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($title) ?> | KursToday</title>
<meta name="description" content="<?= $e($desc) ?>">
<link rel="canonical" href="<?= $site . $url($ru) ?>">
<link rel="alternate" hreflang="uz" href="<?= $site . $url(false) ?>">
<link rel="alternate" hreflang="ru" href="<?= $site . $url(true) ?>">
<link rel="alternate" hreflang="x-default" href="<?= $site . $url(false) ?>">
<link rel="icon" type="image/svg+xml" href="/logo/favicon.svg">
<link rel="stylesheet" href="<?= $asset('style.css') ?>">
</head>
<body class="info">
<header class="top"><div class="wrap top__in">
  <a class="kt-logo" href="<?= $ru ? '/ru/' : '/' ?>" aria-label="KursToday"><?= kt_logo() ?></a>
  <nav class="lang" aria-label="Language" style="margin-left:auto">
    <a href="<?= $url(false) ?>" <?= !$ru ? 'aria-current="page"' : '' ?> hreflang="uz">O‘z</a>
    <a href="<?= $url(true) ?>" <?= $ru ? 'aria-current="page"' : '' ?> hreflang="ru">Рус</a>
  </nav>
</div></header>
<main class="wrap info__main">
  <p class="info__back"><a href="<?= $ru ? '/ru/' : '/' ?>">← <?= $ru ? 'Курсы валют' : 'Valyuta kurslari' ?></a></p>
  <h1><?= $e($title) ?></h1>
  <?php foreach ($sections as [$h, $p]): ?>
    <?php if ($h !== ''): ?><h2><?= $e($h) ?></h2><?php endif; ?>
    <p><?= $e($p) ?></p>
  <?php endforeach; ?>
</main>
</body>
</html>

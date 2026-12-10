<?php
/**
 * KursToday admin panel: /admin/
 * Pages: dashboard (visits, clicks, feedback), manual rates, page blocks, settings, system status.
 */
declare(strict_types=1);

date_default_timezone_set('Asia/Tashkent');
require __DIR__ . '/../app/Store.php';
require __DIR__ . '/../app/Site.php';
require __DIR__ . '/../app/Stats.php';
require __DIR__ . '/../app/Auth.php';
require __DIR__ . '/../app/Support.php';
$config = require __DIR__ . '/../app/config.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; script-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'none'; form-action 'self'");

$storage = $config['storage'];
$store = new Store($storage);
$auth = new Auth($storage);
$auth->start();

const PAGES = [
    'dash'     => 'Обзор',
    'visits'   => 'Посетители',
    'rates'    => 'Курсы вручную',
    'blocks'   => 'Блоки сайта',
    'support'  => 'Чат поддержки',
    'settings' => 'Настройки',
    'system'   => 'Система',
];
const BLOCK_NAMES = [
    'banks'  => ['Банки по выгодности', 'Таблица всех банков, фильтры, детали банка.'],
    'map'    => ['Отделения на карте', 'Карта отделений и ближайшие отделения.'],
    'cbu'    => ['Курс Центрального банка', 'Карточки валют ЦБ и график за 30 дней.'],
    'spread' => ['Аналитика рынка', 'Сводка, разброс, тренды, рейтинг банков.'],
    'faq'    => ['Частые вопросы', 'Вопросы и ответы с сегодняшними курсами (важно для поиска).'],
];

function h(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function n(float|int|null $v, int $dec = 0): string { return $v === null ? '—' : number_format((float) $v, $dec, ',', "\u{00A0}"); }
function rate(float|int|null $v): string { return $v === null ? '—' : n($v, fmod((float) $v, 1.0) ? 2 : 0); }
function at(?string $iso, string $fmt = 'd.m H:i'): string { return $iso ? (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone('Asia/Tashkent'))->format($fmt) : '—'; }
function go(string $page, string $query = ''): never { header('Location: /admin/?p=' . $page . $query, true, 303); exit; }
function flash(string $msg, string $kind = 'ok'): void { $_SESSION['flash'] = [$kind, $msg]; }
function logAction(Store $store, string $text): void
{
    $log = $store->load('admin_log') ?? [];
    array_unshift($log, [date(DATE_ATOM), $text]);
    $store->save(array_slice($log, 0, 200), 'admin_log');
}

// ---------- sign-in ----------
$action = $_POST['action'] ?? '';
$error = '';
if ($action === 'login') {
    $r = $auth->login((string) ($_POST['password'] ?? ''), (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($r === true) {
        logAction($store, 'Вход в панель');
        go('dash');
    }
    $error = $r;
}
if (!$auth->loggedIn()) {
    loginPage($auth->hasPassword(), $error);
    exit;
}
if ($action !== '' && !$auth->checkCsrf($_POST['csrf'] ?? null)) {
    flash('Сессия устарела, повторите действие.', 'err');
    go($_GET['p'] ?? 'dash');
}
if ($action === 'logout') {
    $auth->logout();
    header('Location: /admin/', true, 303);
    exit;
}

$raw = $store->load() ?? [];
$names = [];
foreach ($raw['banks'] ?? [] as $banks) {
    foreach ($banks as $slug => $b) {
        $names[$slug] ??= (string) $b['name'];
    }
}
asort($names);
$settings = Site::settings($config, $store);
$ov = $store->load('overrides') ?? ['rates' => [], 'hidden' => []];

// ---------- saving ----------
if ($action === 'save_rates') {
    $ccy = (string) ($_POST['ccy'] ?? '');
    $cbuRate = isset($raw['cbu'][$ccy]) ? $raw['cbu'][$ccy]['rate'] / max(1, $raw['cbu'][$ccy]['nominal']) : null;
    $errors = [];
    $changed = 0;
    foreach ($raw['banks'][$ccy] ?? [] as $slug => $b) {
        $in = $_POST['r'][$slug] ?? [];
        $buy = trim(str_replace([' ', "\u{00A0}", ','], ['', '', '.'], (string) ($in['buy'] ?? '')));
        $sell = trim(str_replace([' ', "\u{00A0}", ','], ['', '', '.'], (string) ($in['sell'] ?? '')));
        $had = isset($ov['rates'][$ccy][$slug]);
        if (!empty($in['clear']) || ($buy === '' && $sell === '')) {
            if ($had) {
                unset($ov['rates'][$ccy][$slug]);
                $changed++;
            }
            continue;
        }
        $vals = [];
        foreach (['buy' => $buy, 'sell' => $sell] as $k => $v) {
            if ($v === '') {
                continue;
            }
            if (!is_numeric($v) || (float) $v <= 0 || ($cbuRate && ((float) $v < $cbuRate * 0.7 || (float) $v > $cbuRate * 1.3))) {
                $errors[] = $b['name'] . ': курс ' . h($v) . ' не похож на реальный (ЦБ ' . n($cbuRate, 2) . ').';
                continue 2;
            }
            $vals[$k] = (float) $v;
        }
        if (isset($vals['buy'], $vals['sell']) && $vals['buy'] > $vals['sell']) {
            $errors[] = $b['name'] . ': покупка больше продажи.';
            continue;
        }
        $old = $ov['rates'][$ccy][$slug] ?? [];
        $term = (string) ($in['term'] ?? 'change');
        $entry = $vals + ['at' => time(), 'by' => 'admin'];
        if ($term === 'keep' && $old) {
            $entry += array_intersect_key($old, ['until' => 1, 'base' => 1]);
        } elseif ($term === 'change') {
            $entry['base'] = [$b['buy'] ?? null, $b['sell'] ?? null];
        } else {
            $entry['until'] = (int) $term > 0 ? time() + (int) $term : 0;
        }
        if (array_intersect_key($old, $vals) != $vals || $term !== 'keep') {
            $changed++;
        }
        $ov['rates'][$ccy][$slug] = $entry;
    }
    $hidden = array_values(array_intersect(array_keys($names), (array) ($_POST['hidden'] ?? [])));
    if ($hidden != array_values($ov['hidden'] ?? [])) {
        $changed++;
    }
    $ov['hidden'] = $hidden;
    $store->save($ov, 'overrides');
    if ($changed) {
        logAction($store, "Курсы вручную ($ccy): изменено $changed");
    }
    flash($errors ? 'Сохранено, кроме: ' . implode(' ', $errors) : 'Курсы сохранены. Уже на сайте.', $errors ? 'err' : 'ok');
    go('rates', '&ccy=' . urlencode($ccy));
}
if ($action === 'save_blocks') {
    $order = array_values(array_intersect((array) ($_POST['order'] ?? []), Site::BLOCKS));
    $on = (array) ($_POST['on'] ?? []);
    $saved = $store->load('settings') ?? [];
    $saved['blocks'] = Site::normaliseBlocks(array_map(fn($id) => ['id' => $id, 'on' => isset($on[$id])], $order));
    $saved['marquee'] = isset($_POST['marquee']);
    $store->save($saved, 'settings');
    logAction($store, 'Блоки: ' . implode(' → ', array_map(fn($b) => BLOCK_NAMES[$b['id']][0] . ($b['on'] ? '' : ' (скрыт)'), $saved['blocks'])));
    flash('Порядок и видимость блоков сохранены.');
    go('blocks');
}
if ($action === 'save_settings') {
    $saved = $store->load('settings') ?? [];
    $tg = trim((string) ($_POST['telegram_url'] ?? ''));
    if ($tg !== '' && !preg_match('~^https://(t\.me|telegram\.me)/[A-Za-z0-9_+/-]{3,64}$~', $tg)) {
        flash('Ссылка на Telegram должна быть вида https://t.me/имя_канала', 'err');
        go('settings');
    }
    $saved['telegram_url'] = $tg;
    $saved['notice_on'] = isset($_POST['notice_on']);
    foreach (['uz', 'ru'] as $l) {
        $saved['notice_' . $l] = mb_substr(trim((string) ($_POST['notice_' . $l] ?? '')), 0, 220);
    }
    $store->save($saved, 'settings');
    logAction($store, 'Настройки сохранены');
    flash('Настройки сохранены.');
    go('settings');
}

if (in_array($action, ['support_save', 'support_connect', 'support_test'], true)) {
    $sup = new Support($store, $storage);
    $ss = $sup->settings();
    try {
        if ($action === 'support_save') {
            $tok = trim((string) ($_POST['token'] ?? ''));
            if ($tok !== '') {
                if (!preg_match('~^\d{5,15}:[A-Za-z0-9_-]{30,60}$~', $tok)) {
                    throw new RuntimeException('Токен не похож на токен от @BotFather (вида 123456:ABC...).');
                }
                $me = $sup->api('getMe', [], $tok);
                $ss = ['token' => $tok, 'bot' => (string) ($me['username'] ?? ''), 'secret' => '', 'chat_id' => 0, 'chat_title' => '', 'forum' => false, 'bind_code' => ''] + $ss;
                $action = 'support_connect';
            }
            $ss['on'] = isset($_POST['on']);
            $sup->saveSettings($ss);
            logAction($store, 'Чат поддержки: настройки' . ($tok !== '' ? ', новый бот @' . $ss['bot'] : '') . ($ss['on'] ? ', включён' : ', выключен'));
        }
        if ($action === 'support_connect') {
            $ss['secret'] = bin2hex(random_bytes(24));
            $sup->api('setWebhook', ['url' => rtrim($config['site_url'], '/') . '/api/tg.php', 'secret_token' => $ss['secret'], 'allowed_updates' => ['message'], 'drop_pending_updates' => true]);
            if (!$ss['chat_id'] || isset($_POST['rebind'])) {
                $ss['bind_code'] = strtoupper(bin2hex(random_bytes(4)));
            }
            $sup->saveSettings($ss);
            flash('Бот подключён к сайту.' . ($ss['bind_code'] ? ' Теперь подключите группу (шаги ниже).' : ''));
        } elseif ($action === 'support_test') {
            $sup->api('sendMessage', ['chat_id' => $ss['chat_id'], 'text' => 'Проверка: чат поддержки kurstoday.uz работает.']);
            flash('Тестовое сообщение отправлено в группу.');
        } else {
            flash('Сохранено.');
        }
    } catch (Throwable $e) {
        flash($e->getMessage(), 'err');
    }
    go('support');
}

$page = array_key_exists($_GET['p'] ?? '', PAGES) ? $_GET['p'] : 'dash';
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$csrf = $auth->csrf();

ob_start();
match ($page) {
    'dash'     => pageDash(new Stats($storage . '/stats'), $names),
    'visits'   => pageVisits(new Stats($storage . '/stats'), $names, is_file($storage . '/geo/v4.bin')),
    'rates'    => pageRates($raw, $ov, $names, $csrf),
    'blocks'   => pageBlocks($settings, $csrf),
    'support'  => pageSupport(new Support($store, $storage), $csrf),
    'settings' => pageSettings($settings, $csrf),
    'system'   => pageSystem($raw, $store, $names, $storage),
};
layout($page, (string) ob_get_clean(), $flash, $csrf);

// =====================================================================

function layout(string $page, string $body, ?array $flash, string $csrf): void
{ ?><!DOCTYPE html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= h(PAGES[$page]) ?> · KursToday Admin</title>
<link rel="icon" type="image/svg+xml" href="/logo/favicon.svg">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap">
<?php css(); ?>
</head><body>
<aside class="side">
  <a class="brand" href="/admin/"><img src="/logo/favicon.svg" alt="" width="30" height="30"><span>KursToday<small>admin</small></span></a>
  <nav>
    <?php foreach (PAGES as $id => $label): ?>
    <a href="/admin/?p=<?= $id ?>"<?= $id === $page ? ' aria-current="page"' : '' ?>><?= icon($id) ?><span><?= h($label) ?></span></a>
    <?php endforeach; ?>
  </nav>
  <div class="side__foot">
    <a href="/" target="_blank" rel="noopener"><?= icon('site') ?><span>Открыть сайт</span></a>
    <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><button name="action" value="logout"><?= icon('out') ?><span>Выйти</span></button></form>
  </div>
</aside>
<main class="main">
  <?php if ($flash): ?><div class="flash flash--<?= h($flash[0]) ?>"><?= h($flash[1]) ?></div><?php endif; ?>
  <?= $body ?>
</main>
</body></html>
<?php }

function loginPage(bool $hasPassword, string $error): void
{ ?><!DOCTYPE html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow"><title>Вход · KursToday Admin</title>
<link rel="icon" type="image/svg+xml" href="/logo/favicon.svg">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap">
<?php css(); ?></head>
<body class="login">
  <form class="login__box" method="post" autocomplete="off">
    <img src="/logo/favicon.svg" alt="" width="44" height="44">
    <h1>KursToday Admin</h1>
    <?php if (!$hasPassword): ?>
      <p class="muted">Пароль ещё не задан. Задайте его на сервере из папки сайта:</p>
      <code>php8.3 cron/admin-password.php</code>
    <?php else: ?>
      <?php if ($error): ?><p class="flash flash--err"><?= h($error) ?></p><?php endif; ?>
      <label>Пароль<input type="password" name="password" required autofocus autocomplete="current-password"></label>
      <button class="btn" name="action" value="login">Войти</button>
    <?php endif; ?>
  </form>
</body></html>
<?php }

function icon(string $id): string
{
    $p = [
        'dash'     => '<path d="M4 13h6V4H4zM14 20h6v-9h-6zM14 4v4h6V4zM4 20h6v-4H4z"/>',
        'visits'   => '<circle cx="9" cy="8" r="3.5"/><path d="M3 20c0-3.3 2.7-6 6-6s6 2.7 6 6M16 4.5a3.5 3.5 0 0 1 0 7M21 20c0-2.6-1.6-4.8-4-5.6"/>',
        'rates'    => '<path d="M5 9h12l-3-3M19 15H7l3 3"/>',
        'blocks'   => '<path d="M4 5h16M4 12h16M4 19h10"/>',
        'support'  => '<path d="M4 5h16v11H9l-5 4z"/><path d="M8 9h8M8 12h5"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M4.2 4.2l2.1 2.1M17.7 17.7l2.1 2.1M2 12h3M19 12h3M4.2 19.8l2.1-2.1M17.7 6.3l2.1-2.1"/>',
        'system'   => '<path d="M4 6h16v9H4zM9 19h6M12 15v4"/>',
        'site'     => '<path d="M14 4h6v6M20 4l-9 9M18 14v6H4V6h6"/>',
        'out'      => '<path d="M15 4h4v16h-4M10 8l-4 4 4 4M6 12h10"/>',
    ][$id] ?? '';
    return '<svg viewBox="0 0 24 24" aria-hidden="true">' . $p . '</svg>';
}

/** Readable name of a tracked click. */
function evLabel(string $e, array $names): string
{
    [$k, $v] = array_pad(explode(':', $e, 2), 2, '');
    return match ($k) {
        'telegram_header' => 'Telegram в шапке',
        'route'           => 'Маршрут в Яндекс Картах',
        'bank_open'       => 'Открыли банк: ' . ($names[$v] ?? $v),
        'feedback'        => 'Отзыв «понятно ли»: ' . ($v === 'yes' ? 'да' : 'нет'),
        'mode'            => 'Режим: ' . ($v === 'sell' ? 'продать' : 'купить'),
        'currency'        => 'Валюта: ' . $v,
        'unit'            => 'Сумма в: ' . ($v === 'uzs' ? 'сумах' : 'валюте'),
        'quick_amount'    => 'Быстрая сумма',
        'analytics_tab'   => 'Аналитика, вкладка: ' . (['sum' => 'Сводка', 'spread' => 'Разброс', 'trend' => 'Тренды ЦБ', 'rank' => 'Рейтинг', 'gap' => 'Разница'][$v] ?? $v),
        'cbu_card'        => 'Курс ЦБ, карточка: ' . $v,
        'nav'             => 'Меню: ' . (BLOCK_NAMES[$v][0] ?? $v),
        'lang'            => 'Язык: ' . ($v === 'ru' ? 'русский' : 'узбекский'),
        'share_link'      => 'Скопировали ссылку',
        'show_all_banks'  => 'Показать все банки',
        'map_locate'      => 'Карта: «рядом со мной»',
        'sort'            => 'Сортировка: ' . $v,
        'cbu_all'         => 'Все валюты ЦБ',
        default           => $e,
    };
}

function delta(float $now, float $prev): string
{
    if ($prev <= 0) {
        return $now > 0 ? '<span class="d d--up">новое</span>' : '';
    }
    $p = ($now - $prev) / $prev * 100;
    $cls = abs($p) < 0.5 ? 'd' : ($p > 0 ? 'd d--up' : 'd d--down');
    return '<span class="' . $cls . '">' . ($p > 0 ? '+' : '') . n($p, 0) . '%</span>';
}

/** Horizontal bar list. */
function bars(array $rows, string $empty = 'Пока нет данных'): string
{
    if (!$rows) {
        return '<p class="empty">' . h($empty) . '</p>';
    }
    $max = max($rows) ?: 1;
    $out = '<ol class="bars">';
    foreach ($rows as $label => $v) {
        $out .= '<li><span class="bars__l">' . h((string) $label) . '</span><b>' . n($v) . '</b><i style="--w:' . round($v / $max * 100, 1) . '%"></i></li>';
    }
    return $out . '</ol>';
}

function pageDash(Stats $stats, array $names): void
{
    $r = in_array((int) ($_GET['r'] ?? 7), [1, 7, 30, 90], true) ? (int) ($_GET['r'] ?? 7) : 7;
    $all = $stats->range($r * 2);
    $days = array_slice($all, $r, null, true);
    $prev = array_slice($all, 0, $r, true);
    $sum = fn(array $ds, string $k) => array_sum(array_map(fn($d) => $d[$k] ?? 0, $ds));
    $ev = Stats::sum($days, 'ev');
    $evPrev = Stats::sum($prev, 'ev');
    $pick = function (array $ev, string $prefix) {
        $o = [];
        foreach ($ev as $k => $v) {
            if (str_starts_with($k, $prefix . ':')) {
                $o[substr($k, strlen($prefix) + 1)] = $v;
            }
        }
        return $o;
    };
    $clicks = array_sum($ev);
    $pv = $sum($days, 'pv');
    $uv = $sum($days, 'uv');
    $banksOpened = [];
    foreach ($pick($ev, 'bank_open') as $slug => $v) {
        $banksOpened[$names[$slug] ?? $slug] = $v;
    }
    $labelled = [];
    foreach (array_slice($ev, 0, 14, true) as $k => $v) {
        $labelled[evLabel($k, $names)] = $v;
    }
    ?>
    <header class="head">
      <div><h1>Обзор</h1><p class="muted">Посещения и действия посетителей. Без cookies и IP: посетитель считается один раз за день.</p></div>
      <nav class="seg"><?php foreach ([1 => 'Сегодня', 7 => '7 дней', 30 => '30 дней', 90 => '90 дней'] as $k => $l): ?><a href="?p=dash&r=<?= $k ?>"<?= $k === $r ? ' aria-current="page"' : '' ?>><?= $l ?></a><?php endforeach; ?></nav>
    </header>

    <section class="kpis">
      <div class="kpi"><span>Просмотры</span><b><?= n($pv) ?></b><?= delta($pv, $sum($prev, 'pv')) ?></div>
      <div class="kpi"><span>Посетители</span><b><?= n($uv) ?></b><?= delta($uv, $sum($prev, 'uv')) ?></div>
      <div class="kpi"><span>Действия (клики)</span><b><?= n($clicks) ?></b><?= delta($clicks, array_sum($evPrev)) ?></div>
      <div class="kpi"><span>Действий на посетителя</span><b><?= $uv ? n($clicks / $uv, 1) : '—' ?></b></div>
    </section>

    <section class="card">
      <div class="card__h"><h2><?= $r === 1 ? 'Сегодня по часам' : 'Просмотры и посетители по дням' ?></h2>
        <span class="legend"><i class="lg lg--a"></i>просмотры<?= $r > 1 ? ' <i class="lg lg--b"></i>посетители' : '' ?></span></div>
      <?= $r === 1 ? hoursChart(end($days) ?: []) : dayChart($days) ?>
    </section>

    <div class="grid">
      <section class="card"><div class="card__h"><h2>Что нажимают</h2></div><?= bars($labelled) ?></section>
      <section class="card"><div class="card__h"><h2>Какие банки открывают</h2></div><?= bars(array_slice($banksOpened, 0, 12, true)) ?></section>
      <section class="card"><div class="card__h"><h2>Валюты</h2></div><?= bars($pick($ev, 'currency')) ?>
        <?php $m = $pick($ev, 'mode'); if ($m): ?><p class="split">Купить <b><?= n($m['buy'] ?? 0) ?></b> · Продать <b><?= n($m['sell'] ?? 0) ?></b></p><?php endif; ?></section>
      <section class="card"><div class="card__h"><h2>Страницы</h2></div><?= bars(Stats::sum($days, 'pages', 10)) ?></section>
      <section class="card"><div class="card__h"><h2>Откуда приходят</h2><a class="more-l" href="?p=visits">подробно →</a></div><?= bars(Stats::sum($days, 'ref', 10), 'Прямые заходы и поиск без источника') ?></section>
      <section class="card"><div class="card__h"><h2>Страны</h2><a class="more-l" href="?p=visits">подробно →</a></div>
        <?php $cs = []; foreach (Stats::sum($days, 'cc', 10) as $c => $v) { $cs[countryName($c)] = $v; } ?><?= bars($cs, 'Страны появятся после первого обновления базы IP') ?></section>
      <section class="card"><div class="card__h"><h2>Язык и устройства</h2></div>
        <?php $lg = Stats::sum($days, 'lang'); $dv = Stats::sum($days, 'dev'); ?>
        <?= bars(['Узбекский' => $lg['uz'] ?? 0, 'Русский' => $lg['ru'] ?? 0, 'Телефон' => $dv['mobile'] ?? 0, 'Компьютер' => $dv['desktop'] ?? 0]) ?></section>
    </div>
    <?php
}

function countryName(string $cc): string
{
    if ($cc === '' || $cc === '??') {
        return 'Не определена';
    }
    $name = class_exists('Locale') ? (string) Locale::getDisplayRegion('-' . $cc, 'ru') : '';
    return ($name !== '' && $name !== $cc ? $name : $cc);
}

/** Where a visit came from: campaign tag first, then the referring site. */
function sourceOf(array $s): string
{
    parse_str($s['utm'], $u);
    if (!empty($u['utm_source'])) {
        return 'Метка: ' . $u['utm_source'];
    }
    $host = $s['ref'] !== '' ? (string) parse_url($s['ref'], PHP_URL_HOST) : '';
    $host = preg_replace('~^(www\.|m\.|l\.|lm\.)~', '', strtolower($host));
    return match (true) {
        $host === '' => 'Прямой заход',
        $host === 'kurstoday.uz' => 'Внутренний переход',
        (bool) preg_match('~(^|\.)google\.~', $host) => 'Google (поиск)',
        (bool) preg_match('~(^|\.)(yandex|ya)\.~', $host) => 'Яндекс (поиск)',
        (bool) preg_match('~(^|\.)bing\.~', $host) => 'Bing (поиск)',
        (bool) preg_match('~^(t\.me|telegram\.(me|org)|web\.telegram\.org)$~', $host) => 'Telegram',
        str_contains($host, 'instagram') => 'Instagram',
        str_contains($host, 'facebook') => 'Facebook',
        default => $host,
    };
}

function dur(int $sec): string
{
    return $sec < 60 ? $sec . ' сек' : intdiv($sec, 60) . ' мин ' . ($sec % 60 ? ($sec % 60) . ' сек' : '');
}

function pageVisits(Stats $stats, array $names, bool $geoReady): void
{
    $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['d'] ?? '') ? $_GET['d'] : date('Y-m-d');
    $all = $stats->sessions($day);
    $fCc = (string) ($_GET['cc'] ?? '');
    $fSrc = (string) ($_GET['src'] ?? '');
    $fIp = trim((string) ($_GET['ip'] ?? ''));
    $countries = $sources = $entries = [];
    foreach ($all as $s) {
        $countries[$s['cc'] ?: '??'] = ($countries[$s['cc'] ?: '??'] ?? 0) + 1;
        $src = sourceOf($s);
        $sources[$src] = ($sources[$src] ?? 0) + 1;
        $entry = $s['steps'][0]['pv'] ?? '';
        if ($entry !== '') {
            $entries[$entry] = ($entries[$entry] ?? 0) + 1;
        }
    }
    arsort($countries); arsort($sources); arsort($entries);
    $list = array_values(array_filter($all, fn($s) => ($fCc === '' || ($s['cc'] ?: '??') === $fCc)
        && ($fSrc === '' || sourceOf($s) === $fSrc) && ($fIp === '' || str_contains($s['ip'], $fIp))));
    $page = max(1, (int) ($_GET['pg'] ?? 1));
    $per = 50;
    $pages = max(1, (int) ceil(count($list) / $per));
    $shown = array_slice($list, ($page - 1) * $per, $per);
    $ips = count(array_unique(array_column($all, 'ip')));
    $returning = count(array_filter($all, fn($s) => $s['n'] > 1));
    $actions = array_sum(array_map(fn($s) => count(array_filter($s['steps'], fn($x) => isset($x['ev']))), $all));
    $q = fn(array $over) => '?' . http_build_query(array_filter(array_merge(['p' => 'visits', 'd' => $day, 'cc' => $fCc, 'src' => $fSrc, 'ip' => $fIp], $over), fn($v) => $v !== '' && $v !== null));
    $prev = date('Y-m-d', strtotime($day . ' -1 day'));
    $next = date('Y-m-d', strtotime($day . ' +1 day'));
    ?>
    <header class="head">
      <div><h1>Посетители</h1><p class="muted">Каждый визит: IP, страна, откуда пришёл, устройство и что делал на сайте. Хранится <?= Stats::LOG_DAYS ?> дней.</p></div>
      <form class="dnav" method="get"><input type="hidden" name="p" value="visits">
        <a class="ib" href="<?= h($q(['d' => $prev, 'pg' => null])) ?>" aria-label="Предыдущий день">‹</a>
        <input class="in" type="date" name="d" value="<?= h($day) ?>" max="<?= date('Y-m-d') ?>" onchange="this.form.submit()">
        <?php if ($day < date('Y-m-d')): ?><a class="ib" href="<?= h($q(['d' => $next, 'pg' => null])) ?>" aria-label="Следующий день">›</a><?php endif; ?>
      </form>
    </header>
    <?php if (!$geoReady): ?><p class="note">База стран по IP загрузится на сервере при ближайшем обновлении курсов (в :00 или :30), после этого появятся страны новых визитов.</p><?php endif; ?>
    <section class="kpis">
      <div class="kpi"><span>Визиты</span><b><?= n(count($all)) ?></b><em><?= date('d.m.Y', strtotime($day)) ?></em></div>
      <div class="kpi"><span>Уникальные IP</span><b><?= n($ips) ?></b></div>
      <div class="kpi"><span>Повторные визиты</span><b><?= n($returning) ?></b><em><?= count($all) ? n($returning / count($all) * 100) . '% от всех' : '' ?></em></div>
      <div class="kpi"><span>Действий за визит</span><b><?= count($all) ? n($actions / count($all), 1) : '—' ?></b></div>
      <div class="kpi"><span>Стран</span><b><?= n(count(array_diff(array_keys($countries), ['??']))) ?></b></div>
    </section>
    <div class="grid">
      <section class="card"><div class="card__h"><h2>Страны</h2></div><?php $c2 = []; foreach (array_slice($countries, 0, 8, true) as $c => $v) { $c2[countryName($c)] = $v; } echo bars($c2); ?></section>
      <section class="card"><div class="card__h"><h2>Источники</h2></div><?= bars(array_slice($sources, 0, 8, true)) ?></section>
      <section class="card"><div class="card__h"><h2>Страницы входа</h2></div><?= bars(array_slice($entries, 0, 8, true)) ?></section>
    </div>
    <form class="filters" method="get">
      <input type="hidden" name="p" value="visits"><input type="hidden" name="d" value="<?= h($day) ?>">
      <select class="in" name="cc"><option value="">Все страны</option><?php foreach ($countries as $c => $v): ?><option value="<?= h($c) ?>"<?= $c === $fCc ? ' selected' : '' ?>><?= h(countryName($c)) ?> (<?= $v ?>)</option><?php endforeach; ?></select>
      <select class="in" name="src"><option value="">Все источники</option><?php foreach ($sources as $c => $v): ?><option value="<?= h($c) ?>"<?= $c === $fSrc ? ' selected' : '' ?>><?= h($c) ?> (<?= $v ?>)</option><?php endforeach; ?></select>
      <input class="in" name="ip" value="<?= h($fIp) ?>" placeholder="IP-адрес">
      <button class="btn btn--sm">Показать</button>
      <?php if ($fCc . $fSrc . $fIp !== ''): ?><a href="?p=visits&d=<?= h($day) ?>">сбросить</a><?php endif; ?>
      <span class="muted"><?= n(count($list)) ?> из <?= n(count($all)) ?></span>
    </form>
    <section class="card card--flush">
      <?php if (!$shown): ?><p class="empty pad">За этот день визитов нет.</p><?php endif; ?>
      <div class="visits">
      <?php foreach ($shown as $s): $pv = count(array_filter($s['steps'], fn($x) => isset($x['pv']))); $ev = count($s['steps']) - $pv; ?>
        <details class="visit">
          <summary>
            <span class="v-time"><b><?= date('H:i', $s['start']) ?></b><small><?= $s['end'] > $s['start'] ? dur($s['end'] - $s['start']) : 'одна страница' ?></small></span>
            <span class="v-who"><b><?= h($s['ip'] ?: '—') ?></b><small><span class="cc"><?= h($s['cc'] ?: '··') ?></span><?= h(countryName($s['cc'])) ?></small></span>
            <span class="v-src"><b><?= h(sourceOf($s)) ?></b><small title="<?= h($s['ref']) ?>"><?= h($s['ref'] !== '' ? mb_strimwidth($s['ref'], 0, 60, '…') : ($s['utm'] !== '' ? $s['utm'] : 'без источника')) ?></small></span>
            <span class="v-dev"><b><?= h($s['ua'] ?: '—') ?></b><small><?= h($s['sc']) ?><?= $s['lang'] ? ' · ' . ($s['lang'] === 'ru' ? 'рус' : 'узб') : '' ?></small></span>
            <span class="v-n"><span class="tag <?= $s['n'] > 1 ? 'tag--site' : '' ?>"><?= $s['n'] > 1 ? $s['n'] . '-й визит' : 'новый' ?></span><small><?= $pv ?> стр. · <?= $ev ?> действ.</small></span>
          </summary>
          <div class="v-body">
            <p><b>Устройство:</b> <?= h($s['ua'] ?: '—') ?><?= $s['sc'] ? ', экран ' . h($s['sc']) : '' ?></p>
            <?php if ($s['utm'] !== ''): ?><p><b>Метки:</b> <?= h(urldecode($s['utm'])) ?></p><?php endif; ?>
            <?php if ($s['ref'] !== ''): ?><p><b>Пришёл с:</b> <span class="url"><?= h($s['ref']) ?></span></p><?php endif; ?>
            <ol class="tl">
              <?php foreach ($s['steps'] as $st): ?>
              <li class="<?= isset($st['pv']) ? 'is-pv' : '' ?>"><time><?= date('H:i:s', $st['t']) ?></time><?= isset($st['pv']) ? 'Открыл страницу <b>' . h($st['pv']) . '</b>' : h(evLabel($st['ev'], $names)) ?></li>
              <?php endforeach; ?>
            </ol>
          </div>
        </details>
      <?php endforeach; ?>
      </div>
      <?php if ($pages > 1): ?><nav class="pager"><?php for ($i = 1; $i <= $pages; $i++): ?><a href="<?= h($q(['pg' => $i])) ?>"<?= $i === $page ? ' aria-current="page"' : '' ?>><?= $i ?></a><?php endfor; ?></nav><?php endif; ?>
    </section>
    <p class="muted small">Страна по IP: <a href="https://db-ip.com" target="_blank" rel="noopener">IP Geolocation by DB-IP</a>.</p>
    <?php
}

function dayChart(array $days): string
{
    $w = 900; $hgt = 220; $pad = 26;
    $max = max(1, ...array_map(fn($d) => $d['pv'] ?? 0, array_values($days)));
    $n = count($days);
    $bw = ($w - $pad) / $n;
    $svg = '<svg class="chart" viewBox="0 0 ' . $w . ' ' . ($hgt + 24) . '" preserveAspectRatio="none" role="img">';
    for ($g = 0; $g <= 4; $g++) {
        $y = $hgt - $g * ($hgt - 10) / 4;
        $svg .= '<line x1="' . $pad . '" x2="' . $w . '" y1="' . $y . '" y2="' . $y . '" class="grid"/><text x="0" y="' . ($y + 4) . '" class="ax">' . n($max * $g / 4) . '</text>';
    }
    $i = 0;
    foreach ($days as $day => $d) {
        $x = $pad + $i * $bw;
        $hp = ($d['pv'] ?? 0) / $max * ($hgt - 10);
        $hu = ($d['uv'] ?? 0) / $max * ($hgt - 10);
        $tip = date('d.m', strtotime($day)) . ': ' . ($d['pv'] ?? 0) . ' просм., ' . ($d['uv'] ?? 0) . ' посет.';
        $svg .= '<g><title>' . h($tip) . '</title><rect class="b-a" x="' . round($x + $bw * .12, 1) . '" y="' . round($hgt - $hp, 1) . '" width="' . round($bw * .76, 1) . '" height="' . round($hp, 1) . '" rx="3" style="--i:' . $i . '"/>'
            . '<rect class="b-b" x="' . round($x + $bw * .3, 1) . '" y="' . round($hgt - $hu, 1) . '" width="' . round($bw * .4, 1) . '" height="' . round($hu, 1) . '" rx="2" style="--i:' . $i . '"/></g>';
        if ($n <= 10 || $i % (int) ceil($n / 10) === 0 || $i === $n - 1) {
            $svg .= '<text class="ax" text-anchor="middle" x="' . round($x + $bw / 2, 1) . '" y="' . ($hgt + 18) . '">' . date('d.m', strtotime($day)) . '</text>';
        }
        $i++;
    }
    return $svg . '</svg>';
}

function hoursChart(array $d): string
{
    $hours = [];
    for ($i = 0; $i < 24; $i++) {
        $hours[$i] = $d['hours'][(string) $i] ?? 0;
    }
    $w = 900; $hgt = 200; $max = max(1, ...$hours); $bw = $w / 24;
    $svg = '<svg class="chart" viewBox="0 0 ' . $w . ' ' . ($hgt + 24) . '" preserveAspectRatio="none" role="img">';
    foreach ($hours as $i => $v) {
        $hh = $v / $max * ($hgt - 10);
        $svg .= '<g><title>' . $i . ':00 — ' . $v . ' просм.</title><rect class="b-a" x="' . round($i * $bw + $bw * .15, 1) . '" y="' . round($hgt - $hh, 1) . '" width="' . round($bw * .7, 1) . '" height="' . round($hh, 1) . '" rx="3" style="--i:' . $i . '"/></g>';
        if ($i % 3 === 0) {
            $svg .= '<text class="ax" text-anchor="middle" x="' . round($i * $bw + $bw / 2, 1) . '" y="' . ($hgt + 18) . '">' . $i . ':00</text>';
        }
    }
    return $svg . '</svg>';
}

function pageRates(array $raw, array $ov, array $names, string $csrf): void
{
    $ccys = array_keys($raw['banks'] ?? []);
    $ccy = in_array($_GET['ccy'] ?? '', $ccys, true) ? $_GET['ccy'] : ($ccys[0] ?? 'USD');
    $cbu = $raw['cbu'][$ccy] ?? null;
    $banks = $raw['banks'][$ccy] ?? [];
    uasort($banks, fn($a, $b) => strcmp($a['name'], $b['name']));
    $active = 0;
    foreach ($ov['rates'] ?? [] as $list) {
        $active += count($list);
    }
    $terms = ['change' => 'до смены курса', '3600' => '1 час', '10800' => '3 часа', '21600' => '6 часов', '43200' => '12 часов', '86400' => '1 день', '259200' => '3 дня', '0' => 'бессрочно'];
    ?>
    <header class="head">
      <div><h1>Курсы вручную</h1><p class="muted">Ручной курс заменяет курс с сайта банка или агрегатора. Пустые поля: курс берётся автоматически. Скрытый банк пропадает со всех страниц.</p></div>
      <nav class="seg"><?php foreach ($ccys as $c): ?><a href="?p=rates&ccy=<?= h($c) ?>"<?= $c === $ccy ? ' aria-current="page"' : '' ?>><?= h($c) ?><?php if (!empty($ov['rates'][$c])): ?> <sup><?= count($ov['rates'][$c]) ?></sup><?php endif; ?></a><?php endforeach; ?></nav>
    </header>
    <p class="note">Курс ЦБ: <b><?= $cbu ? n($cbu['rate'] / max(1, $cbu['nominal']), 2) : '—' ?></b> сум за 1 <?= h($ccy) ?> · последняя проверка <?= h(at($raw['checked'] ?? null)) ?> · активных ручных курсов: <b><?= $active ?></b></p>
    <form method="post" class="card card--flush">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="ccy" value="<?= h($ccy) ?>">
      <div class="tbl-wrap"><table class="tbl">
        <thead><tr><th>Банк</th><th>Источник</th><th class="num">Покупка</th><th class="num">Продажа</th><th>Ручная покупка</th><th>Ручная продажа</th><th>Срок</th><th title="Убрать ручной курс">Снять</th><th title="Скрыть банк на сайте">Скрыть</th></tr></thead>
        <tbody>
        <?php foreach ($banks as $slug => $b): $o = $ov['rates'][$ccy][$slug] ?? null; $hid = in_array($slug, $ov['hidden'] ?? [], true);
            $expired = $o && Site::expired($o, $b, time()); ?>
          <tr class="<?= $o ? ($expired ? 'is-exp' : 'is-ov') : '' ?><?= $hid ? ' is-hid' : '' ?>">
            <th><?= h($b['name']) ?><?php if ($o): ?><small><?= $expired ? 'ручной курс истёк' : 'ручной с ' . date('d.m H:i', (int) $o['at']) . (($o['until'] ?? 0) ? ' до ' . date('d.m H:i', (int) $o['until']) : (isset($o['base']) ? ' до смены у источника' : ', бессрочно')) ?></small><?php endif; ?></th>
            <td><span class="tag <?= ($b['src'] ?? '') === 'site' ? 'tag--site' : '' ?>"><?= ($b['src'] ?? '') === 'site' ? 'сайт банка' : 'bank.uz' ?></span></td>
            <td class="num"><?= rate($b['buy'] ?? null) ?></td>
            <td class="num"><?= rate($b['sell'] ?? null) ?></td>
            <td><input class="in" name="r[<?= h($slug) ?>][buy]" inputmode="decimal" value="<?= isset($o['buy']) ? h((string) $o['buy']) : '' ?>" placeholder="авто"></td>
            <td><input class="in" name="r[<?= h($slug) ?>][sell]" inputmode="decimal" value="<?= isset($o['sell']) ? h((string) $o['sell']) : '' ?>" placeholder="авто"></td>
            <td><select class="in" name="r[<?= h($slug) ?>][term]">
              <?php if ($o): ?><option value="keep" selected>не менять</option><?php endif; ?>
              <?php foreach ($terms as $k => $l): ?><option value="<?= $k ?>"><?= h($l) ?></option><?php endforeach; ?>
            </select></td>
            <td class="c"><?php if ($o): ?><input type="checkbox" name="r[<?= h($slug) ?>][clear]" value="1"><?php endif; ?></td>
            <td class="c"><input type="checkbox" name="hidden[]" value="<?= h($slug) ?>"<?= $hid ? ' checked' : '' ?>></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php foreach (array_diff($ov['hidden'] ?? [], array_keys($banks)) as $slug): ?><input type="hidden" name="hidden[]" value="<?= h($slug) ?>"><?php endforeach; ?>
      <div class="bar"><button class="btn" name="action" value="save_rates">Сохранить <?= h($ccy) ?></button><span class="muted">Курс проверяется: не дальше 30% от курса ЦБ, покупка не выше продажи.</span></div>
    </form>
    <?php
}

function pageBlocks(array $s, string $csrf): void
{ ?>
    <header class="head"><div><h1>Блоки сайта</h1><p class="muted">Порядок разделов на главной и страницах валют, и что показывать. Меню в шапке и подвале следует этому порядку. Подбор курса всегда первый.</p></div></header>
    <form method="post" class="card">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <ol class="blocks" id="blocks">
        <li class="is-fixed"><span class="grip">1</span><div><b>Подбор лучшего курса</b><small>Первый экран: купить/продать, сумма, лучший банк.</small></div><span class="tag">всегда</span></li>
        <?php foreach ($s['blocks'] as $b): ?>
        <li><span class="grip"></span><div><b><?= h(BLOCK_NAMES[$b['id']][0]) ?></b><small><?= h(BLOCK_NAMES[$b['id']][1]) ?></small></div>
          <input type="hidden" name="order[]" value="<?= h($b['id']) ?>">
          <span class="mv"><button type="button" data-mv="-1" aria-label="Выше">↑</button><button type="button" data-mv="1" aria-label="Ниже">↓</button></span>
          <label class="sw"><input type="checkbox" name="on[<?= h($b['id']) ?>]" value="1"<?= $b['on'] ? ' checked' : '' ?>><i></i></label></li>
        <?php endforeach; ?>
      </ol>
      <h2 class="sub">Элементы</h2>
      <ul class="blocks blocks--plain">
        <li><div><b>Бегущая строка курсов ЦБ</b><small>Под шапкой сайта.</small></div><label class="sw"><input type="checkbox" name="marquee" value="1"<?= $s['marquee'] ? ' checked' : '' ?>><i></i></label></li>
      </ul>
      <div class="bar"><button class="btn" name="action" value="save_blocks">Сохранить</button><span class="muted">Изменения появляются на сайте сразу.</span></div>
    </form>
    <script>
    (function () {
      var list = document.getElementById('blocks');
      function num() { list.querySelectorAll('li').forEach(function (li, i) { li.querySelector('.grip').textContent = i + 1; }); }
      list.addEventListener('click', function (e) {
        var b = e.target.closest('[data-mv]'); if (!b) return;
        var li = b.closest('li'), d = +b.dataset.mv;
        var to = d < 0 ? li.previousElementSibling : li.nextElementSibling;
        if (!to || to.classList.contains('is-fixed')) return;
        d < 0 ? list.insertBefore(li, to) : list.insertBefore(to, li);
        li.classList.remove('moved'); void li.offsetWidth; li.classList.add('moved'); num();
      });
      num();
    })();
    </script>
<?php }

function pageSupport(Support $sup, string $csrf): void
{
    $s = $sup->settings();
    $convs = $sup->recent(25);
    $hook = null;
    if ($s['token'] !== '') {
        try { $hook = $sup->api('getWebhookInfo'); } catch (Throwable $e) { $hook = ['last_error_message' => $e->getMessage()]; }
    }
    $hookOk = $hook && !empty($hook['url']) && empty($hook['last_error_message']);
    ?>
    <header class="head"><div><h1>Чат поддержки</h1><p class="muted">Окно чата в правом нижнем углу сайта. Каждое обращение приходит в вашу Telegram-группу отдельной темой; отвечаете в теме, ответ появляется у посетителя.</p></div></header>
    <section class="kpis">
      <div class="kpi <?= $s['bot'] ? 'kpi--good' : '' ?>"><span>Бот</span><b><?= $s['bot'] ? '@' . h($s['bot']) : '—' ?></b><em><?= $s['token'] ? ($hookOk ? 'связь с сайтом в норме' : 'вебхук: ' . h(mb_strimwidth((string) ($hook['last_error_message'] ?? 'не подключён'), 0, 60, '…'))) : 'токен не задан' ?></em></div>
      <div class="kpi <?= $s['chat_id'] ? 'kpi--good' : '' ?>"><span>Группа</span><b><?= $s['chat_id'] ? h($s['chat_title'] ?: 'подключена') : '—' ?></b><em><?= $s['chat_id'] ? ($s['forum'] ? 'темы включены: обращение = тема' : 'темы выключены: отвечайте reply') : 'не подключена' ?></em></div>
      <div class="kpi <?= $sup->enabled() ? 'kpi--good' : 'kpi--bad' ?>"><span>Чат на сайте</span><b><?= $sup->enabled() ? 'Показан' : 'Скрыт' ?></b><em><?= $s['on'] ? ($s['chat_id'] ? 'включён' : 'включится после подключения группы') : 'выключен в настройках' ?></em></div>
    </section>
    <form method="post" class="card form" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <label>Токен бота<small>Создайте бота в Telegram у @BotFather (/newbot) и вставьте токен. <?= $s['token'] ? 'Сейчас сохранён токен бота @' . h($s['bot']) . '; оставьте поле пустым, чтобы не менять.' : '' ?></small>
        <input class="in" type="password" name="token" placeholder="<?= $s['token'] ? '•••••••• (сохранён)' : '123456789:AA...' ?>" autocomplete="new-password"></label>
      <label class="row-sw"><span class="sw"><input type="checkbox" name="on" value="1"<?= $s['on'] ? ' checked' : '' ?>><i></i></span> Показывать чат на сайте</label>
      <div class="bar"><button class="btn" name="action" value="support_save">Сохранить</button>
        <?php if ($s['token']): ?><button class="btn btn--line" name="action" value="support_connect">Переподключить вебхук</button><?php endif; ?>
        <?php if ($s['chat_id']): ?><button class="btn btn--line" name="action" value="support_test">Тест в группу</button><button class="btn btn--line" name="action" value="support_connect" onclick="this.form.insertAdjacentHTML('beforeend','<input type=hidden name=rebind value=1>')">Сменить группу</button><?php endif; ?></div>
    </form>
    <?php if ($s['token'] && $s['bind_code']): ?>
    <section class="card form">
      <h2>Подключить группу</h2>
      <ol class="steps">
        <li>Создайте группу в Telegram (например «KursToday поддержка»).</li>
        <li>В настройках группы включите <b>«Темы»</b> (Topics): тогда каждое обращение будет отдельной комнатой.</li>
        <li>Добавьте в группу бота @<?= h($s['bot']) ?> и сделайте его <b>администратором</b> с правом «Управление темами».</li>
        <li>Отправьте в группу сообщение: <code>/bind <?= h($s['bind_code']) ?></code></li>
        <li>Обновите эту страницу: группа появится сверху.</li>
      </ol>
    </section>
    <?php endif; ?>
    <section class="card card--flush"><div class="card__h"><h2>Последние обращения</h2></div>
      <?php if ($convs): ?><div class="tbl-wrap"><table class="tbl tbl--sm"><thead><tr><th>#</th><th>Имя / контакт</th><th>Последнее сообщение</th><th>Сообщений</th><th>Статус</th></tr></thead><tbody>
      <?php foreach ($convs as $c): $last = end($c['msgs']) ?: ['t' => $c['created'], 'x' => '']; ?>
        <tr><th>#<?= (int) $c['id'] ?></th><td><?= h($c['name'] ?: 'Гость') ?><?= $c['contact'] ? '<br><small class="muted">' . h($c['contact']) . '</small>' : '' ?></td>
          <td><small class="muted"><?= h(date('d.m H:i', (int) $last['t'])) ?> · <?= $last['f'] === 'o' ? 'оператор' : ($last['f'] === 's' ? 'система' : 'посетитель') ?></small><br><?= h(mb_strimwidth($last['f'] === 's' ? 'Обращение закрыто' : (string) $last['x'], 0, 90, '…')) ?></td>
          <td><?= count($c['msgs']) ?></td>
          <td><?= !empty($c['err']) ? '<span class="tag tag--bad" title="' . h($c['err']) . '">ошибка отправки</span>' : ($c['closed'] ? 'закрыто' : ($last['f'] === 'u' ? '<span class="tag tag--bad">ждёт ответа</span>' : '<span class="tag tag--site">отвечено</span>')) ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
      <?php else: ?><p class="empty">Обращений пока нет</p><?php endif; ?>
    </section>
<?php }

function pageSettings(array $s, string $csrf): void
{ ?>
    <header class="head"><div><h1>Настройки</h1><p class="muted">Ссылки и объявления на сайте.</p></div></header>
    <form method="post" class="card form">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <label>Telegram-канал<small>Кнопка «Следите за курсами в Telegram» в шапке. Пусто: кнопка видна, но никуда не ведёт.</small>
        <input class="in" type="url" name="telegram_url" value="<?= h($s['telegram_url']) ?>" placeholder="https://t.me/kurstoday"></label>
      <h2 class="sub">Объявление над сайтом</h2>
      <label class="row-sw"><span class="sw"><input type="checkbox" name="notice_on" value="1"<?= $s['notice_on'] ? ' checked' : '' ?>><i></i></span> Показывать полосу с объявлением под шапкой</label>
      <label>Текст на узбекском<input class="in" name="notice_uz" maxlength="220" value="<?= h($s['notice_uz']) ?>"></label>
      <label>Текст на русском<input class="in" name="notice_ru" maxlength="220" value="<?= h($s['notice_ru']) ?>"></label>
      <div class="bar"><button class="btn" name="action" value="save_settings">Сохранить</button><span class="muted">Изменения появляются на сайте сразу.</span></div>
    </form>
<?php }

function pageSystem(array $raw, Store $store, array $names, string $storage): void
{
    $sites = $raw['sites'] ?? [];
    $ok = count(array_filter($sites, fn($s) => $s['ok'] ?? false));
    $age = isset($raw['checked']) ? time() - strtotime($raw['checked']) : null;
    $branches = $store->load('branches') ?? [];
    $log = is_file($storage . '/cron.log') ? array_slice(file($storage . '/cron.log', FILE_IGNORE_NEW_LINES) ?: [], -30) : [];
    $adminLog = array_slice($store->load('admin_log') ?? [], 0, 25);
    ?>
    <header class="head"><div><h1>Система</h1><p class="muted">Обновление курсов (каждые 30 минут), источники и журнал.</p></div></header>
    <section class="kpis">
      <div class="kpi <?= $age !== null && $age > 3600 ? 'kpi--bad' : 'kpi--good' ?>"><span>Последняя проверка</span><b><?= h(at($raw['checked'] ?? null, 'H:i')) ?></b><em><?= h(at($raw['checked'] ?? null, 'd.m.Y')) ?><?= $age !== null && $age > 3600 ? ' · обновление задерживается' : ' · в норме' ?></em></div>
      <div class="kpi"><span>Курсы ЦБ обновлены</span><b><?= h(at($raw['cbu_updated'] ?? null, 'H:i')) ?></b><em><?= h(at($raw['cbu_updated'] ?? null, 'd.m.Y')) ?></em></div>
      <div class="kpi"><span>Сайты банков отвечают</span><b><?= $ok ?>/<?= count($sites) ?></b><em>остальные берутся из агрегатора</em></div>
      <div class="kpi"><span>Отделений на карте</span><b><?= n(count($branches['items'] ?? [])) ?></b><em>обновлено <?= h(at($branches['updated'] ?? null, 'd.m')) ?></em></div>
    </section>
    <?php if (!empty($raw['errors'])): ?><div class="flash flash--err">Ошибки последнего обновления: <?= h(implode('; ', (array) $raw['errors'])) ?></div><?php endif; ?>
    <div class="grid">
      <section class="card card--flush"><div class="card__h"><h2>Источники по банкам</h2></div>
        <div class="tbl-wrap"><table class="tbl tbl--sm"><thead><tr><th>Банк</th><th>Сайт банка</th><th>Последний успех</th></tr></thead><tbody>
        <?php foreach ($sites as $slug => $s): ?>
          <tr><th><?= h($names[$slug] ?? $slug) ?></th>
            <td><?= ($s['ok'] ?? false) ? '<span class="tag tag--site">работает</span>' : '<span class="tag tag--bad" title="' . h((string) ($s['error'] ?? '')) . '">' . h(mb_strimwidth((string) ($s['error'] ?? 'ошибка'), 0, 34, '…')) . '</span>' ?></td>
            <td><?= h(at($s['last_ok'] ?? null)) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div></section>
      <section class="card"><div class="card__h"><h2>Журнал действий в панели</h2></div>
        <?php if ($adminLog): ?><ul class="log"><?php foreach ($adminLog as [$t, $txt]): ?><li><time><?= h(at($t)) ?></time><?= h($txt) ?></li><?php endforeach; ?></ul>
        <?php else: ?><p class="empty">Пока пусто</p><?php endif; ?>
        <div class="card__h"><h2>Последние строки cron.log</h2></div>
        <pre class="pre"><?= h(implode("\n", $log)) ?: 'Лог пуст' ?></pre></section>
    </div>
    <?php
}

function css(): void
{ ?><style>
:root { --ink:#0e1a33; --muted:#66728a; --line:#e3e9f4; --bg:#f4f7fc; --blue:#1652f0; --green:#12a150; --red:#d93a3a; }
* { box-sizing: border-box; }
body { margin: 0; font: 500 14px/1.5 Manrope, system-ui, sans-serif; color: var(--ink); background: var(--bg); display: grid; grid-template-columns: 236px minmax(0, 1fr); min-height: 100vh; }
a { color: inherit; }
h1 { font-size: 26px; margin: 0 0 4px; letter-spacing: -.02em; }
h2 { font-size: 15px; margin: 0; }
.muted { color: var(--muted); margin: 0; }
.side { background: var(--ink); color: #c9d3e8; padding: 22px 14px; display: flex; flex-direction: column; gap: 22px; position: sticky; top: 0; height: 100vh; }
.brand { display: flex; align-items: center; gap: 10px; text-decoration: none; color: #fff; font-weight: 800; font-size: 17px; padding: 0 8px; }
.brand small { display: block; font-size: 10px; letter-spacing: .14em; text-transform: uppercase; color: #7f8db0; font-weight: 700; }
.side nav, .side__foot { display: flex; flex-direction: column; gap: 2px; }
.side__foot { margin-top: auto; }
.side a, .side button { display: flex; align-items: center; gap: 11px; padding: 10px 12px; border-radius: 10px; text-decoration: none; font: inherit; font-weight: 600; color: inherit; background: none; border: 0; width: 100%; cursor: pointer; transition: background .2s, color .2s; }
.side a:hover, .side button:hover { background: rgba(255,255,255,.06); color: #fff; }
.side a[aria-current] { background: var(--blue); color: #fff; box-shadow: 0 6px 18px rgba(22,82,240,.35); }
.side svg { width: 19px; height: 19px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; flex: none; }
.main { padding: 30px 34px 60px; max-width: 1280px; width: 100%; animation: in .45s ease both; }
@keyframes in { from { opacity: 0; transform: translateY(8px); } }
.head { display: flex; justify-content: space-between; align-items: flex-end; gap: 20px; flex-wrap: wrap; margin-bottom: 22px; }
.head .muted { max-width: 640px; }
.seg { display: inline-flex; background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 3px; flex-wrap: wrap; }
.seg a { padding: 7px 14px; border-radius: 9px; text-decoration: none; font-weight: 700; color: var(--muted); }
.seg a[aria-current] { background: var(--ink); color: #fff; }
.seg sup { color: var(--blue); }
.seg a[aria-current] sup { color: #9db7ff; }
.kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 14px; margin-bottom: 18px; }
.kpi { background: #fff; border: 1px solid var(--line); border-radius: 16px; padding: 16px 18px; position: relative; overflow: hidden; display: flex; flex-direction: column; gap: 2px; }
.kpi::before { content: ""; position: absolute; inset: 0 0 auto; height: 3px; background: var(--blue); transform-origin: left; animation: grow .8s .15s cubic-bezier(.2,.8,.2,1) both; }
@keyframes grow { from { transform: scaleX(0); } }
.kpi span { font-size: 12px; font-weight: 700; color: var(--muted); text-transform: uppercase; letter-spacing: .06em; }
.kpi b { font-size: 30px; letter-spacing: -.02em; line-height: 1.15; font-variant-numeric: tabular-nums; }
.kpi b small { font-size: 14px; color: var(--muted); }
.kpi em { font-style: normal; color: var(--muted); font-size: 12.5px; }
.kpi--good::before { background: var(--green); } .kpi--bad::before { background: var(--red); }
.kpi span.d { text-transform: none; letter-spacing: 0; }
.d { font-size: 12.5px; font-weight: 700; color: var(--muted); } .d--up { color: var(--green); } .d--down { color: var(--red); }
.ratio { height: 6px; border-radius: 6px; background: #fde4e4; overflow: hidden; margin: 6px 0 2px; }
.ratio i { display: block; height: 100%; background: var(--green); border-radius: 6px; animation: grow .9s .2s both; transform-origin: left; }
.card { background: #fff; border: 1px solid var(--line); border-radius: 16px; padding: 18px 20px; margin-bottom: 16px; min-width: 0; }
.card--flush { padding: 0; overflow: hidden; }
.card--flush .card__h { padding: 16px 20px 0; }
.card__h { display: flex; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 12px; }
.card__h + .card__h, .log + .card__h, .empty + .card__h { margin-top: 18px; }
.grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); gap: 0 16px; }
.legend { font-size: 12px; color: var(--muted); display: inline-flex; align-items: center; gap: 6px; }
.lg { width: 10px; height: 10px; border-radius: 3px; display: inline-block; } .lg--a { background: #b8ccff; } .lg--b { background: var(--blue); margin-left: 8px; }
.chart { width: 100%; height: 240px; display: block; }
.chart .grid { stroke: #edf1f8; } .chart .ax { font-size: 11px; fill: #8a95ab; }
.chart .b-a { fill: #b8ccff; } .chart .b-b { fill: var(--blue); }
.chart rect { transform-box: fill-box; transform-origin: bottom; animation: rise .7s calc(var(--i) * 22ms) cubic-bezier(.2,.8,.2,1) both; }
.chart g:hover .b-a { fill: #8eaeff; }
@keyframes rise { from { transform: scaleY(0); } }
.bars { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 9px; }
.bars li { display: grid; grid-template-columns: 1fr auto; gap: 4px 10px; font-size: 13.5px; }
.bars__l { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.bars b { font-variant-numeric: tabular-nums; }
.bars i { grid-column: 1 / -1; height: 5px; border-radius: 5px; background: linear-gradient(90deg, var(--blue) var(--w), #edf1f8 var(--w)); animation: in .6s both; }
.split { margin: 14px 0 0; color: var(--muted); }
.split b { color: var(--ink); }
.empty { color: var(--muted); margin: 0; }
.note { background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 10px 14px; margin: 0 0 14px; }
.tbl-wrap { overflow-x: auto; }
.tbl { width: 100%; border-collapse: collapse; font-size: 13.5px; }
.tbl th, .tbl td { padding: 9px 12px; border-bottom: 1px solid #eef2f8; text-align: left; white-space: nowrap; vertical-align: middle; }
.tbl thead th { font-size: 11.5px; text-transform: uppercase; letter-spacing: .06em; color: var(--muted); background: #f8faff; font-weight: 700; }
.tbl tbody th small { display: block; font-weight: 600; font-size: 11.5px; color: var(--blue); }
.tbl .num { text-align: right; font-variant-numeric: tabular-nums; } .tbl .c { text-align: center; }
.tbl tr.is-ov { background: #f3f7ff; } .tbl tr.is-exp th small { color: #b26b00; } .tbl tr.is-hid { opacity: .5; }
.tbl--sm td, .tbl--sm th { padding: 7px 12px; }
.in { font: inherit; padding: 7px 10px; border: 1px solid #d5deee; border-radius: 9px; background: #fff; color: var(--ink); width: 110px; transition: border-color .2s, box-shadow .2s; }
select.in { width: auto; }
.in:focus { outline: 0; border-color: var(--blue); box-shadow: 0 0 0 3px rgba(22,82,240,.14); }
input[type=checkbox] { width: 17px; height: 17px; accent-color: var(--blue); }
.tag { display: inline-block; font-size: 11.5px; font-weight: 700; padding: 2px 8px; border-radius: 20px; background: #eef1f6; color: var(--muted); }
.tag--site { background: #e6f6ed; color: #127a45; } .tag--bad { background: #fdecec; color: #b42323; }
.bar { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; padding: 16px 20px; border-top: 1px solid var(--line); margin: 16px -20px -18px; }
.card--flush .bar { margin: 0; }
.btn { font: inherit; font-weight: 800; background: var(--blue); color: #fff; border: 0; border-radius: 11px; padding: 11px 22px; cursor: pointer; box-shadow: 0 8px 20px rgba(22,82,240,.25); transition: transform .15s, box-shadow .2s; }
.btn:hover { transform: translateY(-1px); box-shadow: 0 10px 24px rgba(22,82,240,.33); }
.flash { padding: 12px 16px; border-radius: 12px; margin-bottom: 16px; font-weight: 600; animation: in .4s both; }
.flash--ok { background: #e6f6ed; color: #0f6b3b; border: 1px solid #bfe8d0; }
.flash--err { background: #fdecec; color: #9b1c1c; border: 1px solid #f5c2c2; }
.blocks { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 8px; }
.blocks li { display: flex; align-items: center; gap: 14px; padding: 12px 14px; border: 1px solid var(--line); border-radius: 12px; background: #fff; }
.blocks li > div { flex: 1; } .blocks small { display: block; color: var(--muted); font-weight: 500; }
.blocks .is-fixed { background: #f8faff; }
.blocks li.moved { animation: pop .45s ease; }
@keyframes pop { 0% { background: #e8efff; transform: scale(1.01); } 100% { background: #fff; transform: none; } }
.grip { width: 28px; height: 28px; border-radius: 8px; background: var(--ink); color: #fff; display: grid; place-items: center; font-weight: 800; font-size: 13px; flex: none; }
.mv { display: inline-flex; gap: 4px; }
.mv button { font: inherit; font-weight: 800; width: 32px; height: 32px; border-radius: 9px; border: 1px solid #d5deee; background: #fff; cursor: pointer; }
.mv button:hover { border-color: var(--blue); color: var(--blue); }
.sw { position: relative; display: inline-block; width: 42px; height: 24px; flex: none; }
.sw input { position: absolute; opacity: 0; inset: 0; margin: 0; cursor: pointer; width: 100%; height: 100%; z-index: 1; }
.sw i { position: absolute; inset: 0; border-radius: 24px; background: #cfd8e8; transition: background .2s; }
.sw i::after { content: ""; position: absolute; top: 3px; left: 3px; width: 18px; height: 18px; border-radius: 50%; background: #fff; box-shadow: 0 1px 3px rgba(0,0,0,.2); transition: transform .2s; }
.sw input:checked + i { background: var(--green); } .sw input:checked + i::after { transform: translateX(18px); }
.sw input:focus-visible + i { box-shadow: 0 0 0 3px rgba(22,82,240,.25); }
.sub { margin: 22px 0 10px; font-size: 14px; text-transform: uppercase; letter-spacing: .06em; color: var(--muted); }
.form { display: flex; flex-direction: column; gap: 16px; max-width: 760px; }
.form label { display: flex; flex-direction: column; gap: 6px; font-weight: 700; }
.form label small { color: var(--muted); font-weight: 500; }
.form .in { width: 100%; padding: 10px 12px; }
.form .row-sw { flex-direction: row; align-items: center; gap: 12px; }
.form .sub { margin: 8px 0 -6px; }
.log { list-style: none; margin: 0; padding: 0; font-size: 13px; }
.log li { padding: 6px 0; border-bottom: 1px solid #eef2f8; } .log time { color: var(--muted); margin-right: 10px; font-variant-numeric: tabular-nums; }
.pre { background: #0e1a33; color: #c9d3e8; border-radius: 12px; padding: 14px; font: 12px/1.55 ui-monospace, Menlo, monospace; overflow: auto; max-height: 340px; margin: 0; white-space: pre-wrap; }
.login { display: grid; place-items: center; grid-template-columns: 1fr; background: radial-gradient(1000px 500px at 20% 0%, #1b3a8f 0%, #0e1a33 60%); }
.login__box { background: #fff; border-radius: 20px; padding: 34px; width: min(380px, 92vw); display: flex; flex-direction: column; gap: 14px; box-shadow: 0 30px 80px rgba(0,0,0,.35); animation: in .5s both; }
.login__box h1 { font-size: 22px; }
.login__box label { display: flex; flex-direction: column; gap: 6px; font-weight: 700; }
.login__box input { font: inherit; padding: 11px 12px; border: 1px solid #d5deee; border-radius: 10px; }
.login__box input:focus { outline: 0; border-color: var(--blue); box-shadow: 0 0 0 3px rgba(22,82,240,.14); }
.login__box code { background: #f4f7fc; border-radius: 8px; padding: 10px; font-size: 13px; }

.more-l { font-size: 12.5px; font-weight: 700; color: var(--blue); text-decoration: none; }
.dnav { display: flex; align-items: center; gap: 6px; }
.dnav .in { width: 160px; }
.ib { width: 36px; height: 36px; display: grid; place-items: center; border: 1px solid var(--line); border-radius: 10px; background: #fff; text-decoration: none; font-size: 20px; font-weight: 700; }
.ib:hover { border-color: var(--blue); color: var(--blue); }
.filters { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 0 0 12px; }
.filters .in { width: auto; min-width: 150px; }
.filters a { color: var(--blue); font-weight: 700; }
.btn--sm { padding: 8px 16px; box-shadow: none; }
.btn--line { background: #fff; color: var(--blue); border: 1px solid var(--line); box-shadow: none; }
.btn--line:hover { box-shadow: none; background: #eef3ff; }
.steps { margin: 8px 0 0; padding-left: 20px; line-height: 1.9; }
.steps code { background: #eef3ff; color: var(--blue); padding: 3px 8px; border-radius: 6px; font-weight: 800; user-select: all; }
.pad { padding: 18px 20px; }
.small { font-size: 12px; margin-top: 10px; }
.visit { border-bottom: 1px solid #eef2f8; }
.visit summary { list-style: none; cursor: pointer; display: grid; grid-template-columns: 90px 170px minmax(0, 1.3fr) minmax(0, 1.2fr) 130px 14px; gap: 14px; align-items: center; padding: 12px 20px; transition: background .15s; }
.visit summary::-webkit-details-marker { display: none; }
.visit summary::after { content: ""; width: 8px; height: 8px; border-right: 2px solid #9aa6bd; border-bottom: 2px solid #9aa6bd; transform: rotate(45deg); transition: transform .2s; justify-self: end; }
.visit[open] summary::after { transform: rotate(-135deg); }
.visit summary:hover { background: #f8faff; }
.visit[open] summary { background: #f3f7ff; }
.visit summary > span { display: flex; flex-direction: column; min-width: 0; }
.visit summary b { font-weight: 700; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-variant-numeric: tabular-nums; }
.visit summary small { color: var(--muted); font-size: 12px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.v-n { align-items: flex-start; gap: 3px; }
.cc { display: inline-block; font-size: 10px; font-weight: 800; background: var(--ink); color: #fff; border-radius: 4px; padding: 0 4px; margin-right: 5px; letter-spacing: .04em; }
.v-body { padding: 4px 20px 18px 124px; animation: in .3s both; }
.v-body p { margin: 6px 0; font-size: 13px; }
.url { word-break: break-all; color: var(--blue); }
.tl { list-style: none; margin: 10px 0 0; padding: 0 0 0 14px; border-left: 2px solid #e3e9f4; }
.tl li { position: relative; padding: 4px 0 4px 10px; font-size: 13px; }
.tl li::before { content: ""; position: absolute; left: -20px; top: 10px; width: 8px; height: 8px; border-radius: 50%; background: #b8ccff; }
.tl li.is-pv::before { background: var(--blue); }
.tl time { color: var(--muted); font-variant-numeric: tabular-nums; margin-right: 10px; }
.pager { display: flex; gap: 4px; flex-wrap: wrap; padding: 14px 20px; }
.pager a { min-width: 34px; height: 34px; display: grid; place-items: center; border-radius: 9px; border: 1px solid var(--line); text-decoration: none; font-weight: 700; }
.pager a[aria-current] { background: var(--ink); color: #fff; border-color: var(--ink); }
@media (max-width: 1100px) { .visit summary { grid-template-columns: 70px minmax(0, 1fr) minmax(0, 1fr) 14px; } .v-dev, .v-n { display: none !important; } .v-body { padding-left: 20px; } }
@media (max-width: 860px) {
  body { grid-template-columns: 1fr; }
  .side { position: sticky; z-index: 5; height: auto; flex-direction: row; align-items: center; padding: 10px; gap: 8px; overflow-x: auto; }
  .brand span, .side a span, .side button span { display: none; }
  .side nav, .side__foot { flex-direction: row; margin: 0; }
  .side__foot { margin-left: auto; }
  .main { padding: 20px 14px 50px; }
  .grid { grid-template-columns: 1fr; }
  .kpi b { font-size: 24px; }
  .kpis { grid-template-columns: 1fr 1fr; gap: 10px; }
  .kpi--fb { grid-column: 1 / -1; }
}
</style>
<?php }

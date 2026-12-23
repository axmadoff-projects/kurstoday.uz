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
require __DIR__ . '/../app/Channel.php';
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
    'channel'  => 'Telegram-канал',
    'settings' => 'Настройки',
    'system'   => 'Система',
    'logs'     => 'Логи',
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

if (($_GET['p'] ?? '') === 'channel' && isset($_GET['img'])) {
    $chn = Channel::fromConfig($config);
    $img = is_string($_GET['img']) ? $_GET['img'] : '';
    $kind = array_key_exists($img, Channel::KINDS) ? $img : 'top';
    $ccy = in_array($_GET['ccy'] ?? '', Channel::CCYS, true) ? $_GET['ccy'] : 'USD';
    $lang = ($_GET['lang'] ?? '') === 'uz' ? 'uz' : 'ru';
    try {
        $png = $chn->image($kind, $ccy, $lang);
        header('Content-Type: image/png');
        header('Cache-Control: no-store');
        echo $png;
    } catch (Throwable $e) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo $e->getMessage();
    }
    exit;
}
if (in_array($action, ['channel_save', 'channel_send'], true)) {
    $chn = Channel::fromConfig($config);
    $cs = $chn->settings();
    try {
        if ($action === 'channel_save') {
            foreach (['uz', 'ru'] as $l) {
                $chat = trim((string) ($_POST['chat_' . $l] ?? ''));
                $chat = preg_replace('~^(https?://)?t\.me/~', '@', $chat);
                if ($chat !== '' && $chat[0] !== '@' && !preg_match('~^-100\d{6,15}$~', $chat)) {
                    $chat = '@' . $chat;
                }
                if ($chat !== '' && !preg_match('~^(@[A-Za-z0-9_]{5,32}|-100\d{6,15})$~', $chat)) {
                    throw new RuntimeException('Канал укажите как @имя_канала (или ссылку t.me/имя_канала).');
                }
                $cs['chats'][$l] = $chat;
            }
            $cs['on'] = isset($_POST['on']);
            $cs['alert_on'] = isset($_POST['alert_on']);
            $cs['alert_min'] = max(2, min(30, (int) ($_POST['alert_min'] ?? 5)));
            $cs['next_on'] = isset($_POST['next_on']);
            $cs['fc_on'] = isset($_POST['fc_on']);
            $fa = (string) ($_POST['fc_after'] ?? '13:00');
            $cs['fc_after'] = preg_match('/^(0\d|1\d|2[0-3]):[0-5]\d$/', $fa) ? $fa : '13:00';
            $sched = [];
            foreach ((array) ($_POST['s_time'] ?? []) as $i => $tm) {
                $kind = (string) ($_POST['s_kind'][$i] ?? '');
                if (!preg_match('~^([01]\d|2[0-3]):(00|30)$~', (string) $tm) || !array_key_exists($kind, Channel::KINDS)) {
                    continue;
                }
                $ccy = in_array($_POST['s_ccy'][$i] ?? '', Channel::CCYS, true) ? $_POST['s_ccy'][$i] : 'USD';
                $sched[$tm . $kind . $ccy] = ['time' => $tm, 'kind' => $kind, 'ccy' => $ccy];
            }
            ksort($sched);
            $cs['schedule'] = array_values($sched);
            $chn->save($cs);
            logAction($store, 'Telegram-канал: настройки (' . ($cs['on'] ? 'автопостинг включён, ' : 'автопостинг выключен, ') . count($cs['schedule']) . ' постов в день, уведомления ' . ($cs['alert_on'] ? 'от ' . $cs['alert_min'] . ' банков' : 'выключены') . ')');
            flash('Сохранено.' . ($cs['on'] && $cs['schedule'] ? ' Посты будут выходить по расписанию.' : ''));
        } else {
            $kind = array_key_exists($_POST['kind'] ?? '', Channel::KINDS) ? $_POST['kind'] : 'top';
            $ccy = in_array($_POST['ccy'] ?? '', Channel::CCYS, true) ? $_POST['ccy'] : 'USD';
            $lang = ($_POST['lang'] ?? '') === 'uz' ? 'uz' : 'ru';
            if (($_POST['to'] ?? '') === 'all') {
                $done = $chn->sendAll($kind, $ccy);
                $where = implode(', ', array_map(fn($l) => $cs['chats'][$l], array_keys($done)));
            } else {
                $chn->send($kind, $ccy, $lang);
                $where = $cs['chats'][$lang];
            }
            logAction($store, 'Telegram-канал: опубликован пост «' . Channel::KINDS[$kind] . '» ' . $ccy . ' → ' . $where);
            flash('Пост опубликован: ' . $where . '.');
        }
    } catch (Throwable $e) {
        flash($e->getMessage() . Channel::channelHint($e->getMessage()), 'err');
    }
    go('channel', '&lang=' . urlencode((string) ($_POST['lang'] ?? 'uz')) . '&ccy=' . urlencode((string) ($_POST['ccy'] ?? 'USD')));
}
if (in_array($action, ['support_save', 'support_connect', 'support_test', 'support_reset', 'support_clear'], true)) {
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
            flash($sup->testMessage());
        } elseif ($action === 'support_reset') {
            $sup->disconnect();
            logAction($store, 'Чат поддержки: подключение сброшено');
            flash('Подключение сброшено. Вставьте токен заново и подключите группу.');
        } elseif ($action === 'support_clear') {
            $n = $sup->clearHistory();
            logAction($store, 'Чат поддержки: удалена история обращений (' . $n . ')');
            flash('История обращений удалена: ' . $n . '.');
        } else {
            flash('Сохранено.');
        }
    } catch (Throwable $e) {
        flash($e->getMessage() . Support::hint($e->getMessage()), 'err');
    }
    go('support', $action === 'support_save' || $action === 'support_connect' ? '&check=1' : '');
}

$page = array_key_exists($_GET['p'] ?? '', PAGES) ? $_GET['p'] : 'dash';
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$csrf = $auth->csrf();

ob_start();
match ($page) {
    'dash'     => pageDash(new Stats($storage . '/stats'), $names, $raw, new Support($store, $storage)),
    'visits'   => pageVisits(new Stats($storage . '/stats'), $names, is_file($storage . '/geo/v4.bin')),
    'rates'    => pageRates($raw, $ov, $names, $csrf),
    'blocks'   => pageBlocks($settings, $csrf),
    'support'  => pageSupport(new Support($store, $storage), $csrf),
    'channel'  => pageChannel(Channel::fromConfig($config), new Support($store, $storage), $csrf, $store),
    'settings' => pageSettings($settings, $csrf),
    'system'   => pageSystem($raw, $store, $names, $storage),
    'logs'     => pageLogs(new Support($store, $storage), $store, $storage),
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
        'channel'  => '<path d="M21 4L3 11l6 2.5L17 8l-6 7 7 5z"/>',
        'support'  => '<path d="M4 5h16v11H9l-5 4z"/><path d="M8 9h8M8 12h5"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M4.2 4.2l2.1 2.1M17.7 17.7l2.1 2.1M2 12h3M19 12h3M4.2 19.8l2.1-2.1M17.7 6.3l2.1-2.1"/>',
        'logs'     => '<path d="M6 3h9l4 4v14H6zM14 3v5h5M9 12h7M9 16h7"/>',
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
        'telegram_banks' => 'Telegram: блок под банками',
        'telegram_bank' => 'Telegram: страницы банков',
        'telegram_converter' => 'Telegram: конвертер',
        'telegram_footer' => 'Telegram в подвале',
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

function pageDash(Stats $stats, array $names, array $raw, Support $sup): void
{
    $r = in_array((int) ($_GET['r'] ?? 7), [1, 7, 30, 90], true) ? (int) ($_GET['r'] ?? 7) : 7;
    $all = $stats->range($r * 2);
    $days = array_slice($all, $r, null, true);
    $prev = array_slice($all, 0, $r, true);
    $sum = fn(array $ds, string $k) => array_sum(array_map(fn($d) => $d[$k] ?? 0, $ds));
    $ev = Stats::sum($days, 'ev');
    $pick = function (array $ev, string $prefix) {
        $o = [];
        foreach ($ev as $k => $v) {
            if (str_starts_with($k, $prefix . ':')) {
                $o[substr($k, strlen($prefix) + 1)] = $v;
            }
        }
        arsort($o);
        return $o;
    };
    $pv = $sum($days, 'pv');
    $uv = $sum($days, 'uv');

    // Sessions from the detailed log (kept 30 days): time on site, bounces, returning visitors, sources, entry pages.
    $sessStats = function (array $dayKeys) use ($stats): array {
        $o = ['n' => 0, 'time' => 0, 'timed' => 0, 'bounce' => 0, 'ret' => 0, 'pages' => 0, 'src' => [], 'grp' => [], 'entry' => [], 'entryBounce' => [], 'br' => [], 'live' => 0];
        $now = time();
        foreach ($dayKeys as $day) {
            foreach ($stats->sessions($day) as $s) {
                $pvs = count(array_filter($s['steps'], fn($x) => isset($x['pv'])));
                if (!$pvs) {
                    continue;
                }
                $evs = count($s['steps']) - $pvs;
                $o['n']++;
                $o['pages'] += $pvs;
                $len = $s['end'] - $s['start'];
                if ($len > 0) { $o['time'] += min($len, 1800); $o['timed']++; }
                $bounced = $pvs === 1 && $evs === 0;
                $o['bounce'] += $bounced ? 1 : 0;
                $o['ret'] += $s['n'] > 1 ? 1 : 0;
                $src = sourceOf($s);
                $o['src'][$src] = ($o['src'][$src] ?? 0) + 1;
                $g = sourceGroup($src);
                $o['grp'][$g] = ($o['grp'][$g] ?? 0) + 1;
                $e = $s['steps'][0]['pv'] ?? '/';
                $o['entry'][$e] = ($o['entry'][$e] ?? 0) + 1;
                $o['entryBounce'][$e] = ($o['entryBounce'][$e] ?? 0) + ($bounced ? 1 : 0);
                $b = trim(explode('·', $s['ua'] ?: 'Браузер')[0]);
                $b = preg_replace('~\s+\d+$~', '', $b);
                $o['br'][$b] = ($o['br'][$b] ?? 0) + 1;
                if ($s['end'] >= $now - 300) { $o['live']++; }
            }
        }
        foreach (['src', 'grp', 'entry', 'br'] as $k) { arsort($o[$k]); }
        return $o;
    };
    $logDays = min($r, Stats::LOG_DAYS);
    $S = $sessStats(array_slice(array_keys($days), -$logDays));
    $P = $r * 2 <= Stats::LOG_DAYS ? $sessStats(array_keys($prev)) : null;
    $live = $r === 1 ? $S['live'] : $sessStats([date('Y-m-d')])['live'];
    $avg = fn($o) => $o && $o['timed'] ? $o['time'] / $o['timed'] : 0;
    $pct = fn($o, $k) => $o && $o['n'] ? $o[$k] / $o['n'] * 100 : 0;

    $lg = Stats::sum($days, 'lang'); $dv = Stats::sum($days, 'dev');
    $mode = $pick($ev, 'mode');
    $ccy = $pick($ev, 'currency');
    $banks = [];
    foreach (array_slice($pick($ev, 'bank_open'), 0, 8, true) as $slug => $v) { $banks[$names[$slug] ?? $slug] = $v; }
    $actions = ['Маршрут в Яндекс Картах' => $ev['route'] ?? 0, 'Telegram в шапке' => $ev['telegram_header'] ?? 0, 'Telegram: блок под банками' => $ev['telegram_banks'] ?? 0, 'Telegram в подвале' => $ev['telegram_footer'] ?? 0, 'Скопировали ссылку' => $ev['share_link'] ?? 0,
        'Показать все банки' => $ev['show_all_banks'] ?? 0, 'Карта «рядом со мной»' => $ev['map_locate'] ?? 0];
    arsort($actions);
    $actions = array_filter($actions);
    $hoursAll = [];
    foreach ($days as $d) { foreach ($d['hours'] ?? [] as $h => $v) { $hoursAll[(int) $h] = ($hoursAll[(int) $h] ?? 0) + $v; } }
    $peak = $hoursAll ? array_search(max($hoursAll), $hoursAll, true) : null;
    $bestDay = null;
    foreach ($days as $day => $d) { if (($d['uv'] ?? 0) > 0 && (!$bestDay || $d['uv'] > $days[$bestDay]['uv'])) { $bestDay = $day; } }

    // Site health strip.
    $age = isset($raw['checked']) ? time() - strtotime($raw['checked']) : null;
    $sites = $raw['sites'] ?? [];
    $sitesOk = count(array_filter($sites, fn($s) => $s['ok'] ?? false));
    $waiting = 0;
    foreach ($sup->recent(50) as $c) { $last = end($c['msgs']); if ($last && $last['f'] === 'u' && !$c['closed']) { $waiting++; } }
    $usd = $raw['cbu']['USD']['rate'] ?? null;
    $periodName = [1 => 'сегодня', 7 => 'за 7 дней', 30 => 'за 30 дней', 90 => 'за 90 дней'][$r];
    $prevName = [1 => 'чем вчера', 7 => 'чем неделей раньше', 30 => 'чем месяцем раньше', 90 => 'чем 90 днями раньше'][$r];
    ?>
    <header class="head">
      <div><h1>Обзор</h1><p class="muted">Кто приходит, откуда и что ищет. Изменения в % — по сравнению с предыдущим периодом.</p></div>
      <div class="head__r">
        <span class="live"><i></i><?= n($live) ?> на сайте сейчас</span>
        <nav class="seg"><?php foreach ([1 => 'Сегодня', 7 => '7 дней', 30 => '30 дней', 90 => '90 дней'] as $k => $l): ?><a href="?p=dash&r=<?= $k ?>"<?= $k === $r ? ' aria-current="page"' : '' ?>><?= $l ?></a><?php endforeach; ?></nav>
      </div>
    </header>

    <section class="health">
      <a href="?p=system" class="hl <?= $age !== null && $age > 3600 ? 'hl--bad' : 'hl--ok' ?>"><i></i><span>Курсы обновлены</span><b><?= h(at($raw['checked'] ?? null, 'H:i')) ?></b></a>
      <a href="?p=system" class="hl <?= $sites && $sitesOk < count($sites) * .6 ? 'hl--warn' : 'hl--ok' ?>"><i></i><span>Сайты банков</span><b><?= $sitesOk ?>/<?= count($sites) ?></b></a>
      <?php if ($usd): ?><a href="/ru/usd/" target="_blank" class="hl"><i></i><span>USD по ЦБ</span><b><?= n((float) $usd, 2) ?></b></a><?php endif; ?>
      <a href="?p=support" class="hl <?= $waiting ? 'hl--bad' : ($sup->enabled() ? 'hl--ok' : '') ?>"><i></i><span>Чат</span><b><?= $sup->enabled() ? ($waiting ? $waiting . ' ждут ответа' : 'без очереди') : 'не подключён' ?></b></a>
      <?php $ch = (new Store($GLOBALS['storage']))->load('channel') ?? []; $chOn = !empty($ch['on']) && !empty($ch['schedule']); ?>
      <a href="?p=channel" class="hl <?= $chOn ? 'hl--ok' : '' ?>"><i></i><span>Канал</span><b><?= $chOn ? count($ch['schedule']) . ' постов в день' : 'выключен' ?></b></a>
    </section>

    <section class="kpis kpis--5">
      <div class="kpi"><span>Посетители</span><b><?= n($uv) ?></b><?= delta($uv, $sum($prev, 'uv')) ?><?= spark($days, 'uv') ?></div>
      <div class="kpi"><span>Просмотры</span><b><?= n($pv) ?></b><?= delta($pv, $sum($prev, 'pv')) ?><?= spark($days, 'pv') ?></div>
      <div class="kpi"><span>Время на сайте</span><b><?= $S['timed'] ? h(durShort((int) $avg($S))) : '—' ?></b><?= $P ? delta($avg($S), $avg($P)) : '' ?><em>в среднем за визит</em></div>
      <div class="kpi"><span>Отказы</span><b><?= $S['n'] ? n($pct($S, 'bounce')) . '<small>%</small>' : '—' ?></b><?= $P && $P['n'] ? deltaPts($pct($S, 'bounce'), $pct($P, 'bounce'), true) : '' ?><em>ушли сразу, ничего не нажав</em></div>
      <div class="kpi"><span>Возвращаются</span><b><?= $S['n'] ? n($pct($S, 'ret')) . '<small>%</small>' : '—' ?></b><?= $P && $P['n'] ? deltaPts($pct($S, 'ret'), $pct($P, 'ret')) : '' ?><em>визитов от постоянных</em></div>
    </section>

    <section class="card">
      <div class="card__h"><h2><?= $r === 1 ? 'Сегодня по часам' : 'Посетители и просмотры' ?></h2>
        <span class="legend"><i class="lg lg--b"></i>посетители <i class="lg lg--a"></i>просмотры</span></div>
      <?= $r === 1 ? hoursChart(end($days) ?: []) : areaChart($days) ?>
      <p class="facts">
        <?php if ($peak !== null): ?><span>Час пик: <b><?= $peak ?>:00–<?= $peak + 1 ?>:00</b></span><?php endif; ?>
        <?php if ($bestDay && $r > 1): ?><span>Лучший день: <b><?= h(date('d.m', strtotime($bestDay))) ?></b> · <?= n($days[$bestDay]['uv']) ?> посет.</span><?php endif; ?>
        <?php if ($S['n']): ?><span>Страниц за визит: <b><?= n($S['pages'] / $S['n'], 1) ?></b></span><?php endif; ?>
        <?php if ($r === 90): ?><span class="muted">Время, отказы и источники — за последние 30 дней</span><?php endif; ?>
      </p>
    </section>

    <div class="grid grid--2">
      <section class="card"><div class="card__h"><h2>Откуда приходят</h2><a class="more-l" href="?p=visits">все визиты →</a></div>
        <?php if ($S['grp']): ?>
        <div class="srcs"><?= donut($S['grp'], ['Поиск' => '#1652f0', 'Прямые заходы' => '#0e1a33', 'Соцсети и мессенджеры' => '#12a150', 'Другие сайты' => '#f5a524', 'Внутренние' => '#b8ccff']) ?>
          <?= bars(array_slice($S['src'], 0, 7, true)) ?></div>
        <?php else: ?><p class="empty">Пока нет визитов <?= h($periodName) ?></p><?php endif; ?>
      </section>
      <section class="card"><div class="card__h"><h2>Аудитория</h2></div>
        <?= splitBar('Устройство', ['Телефон' => $dv['mobile'] ?? 0, 'Компьютер' => $dv['desktop'] ?? 0]) ?>
        <?= splitBar('Язык сайта', ['O‘zbekcha' => $lg['uz'] ?? 0, 'Русский' => $lg['ru'] ?? 0]) ?>
        <?= splitBar('Визиты', ['Новые' => $S['n'] - $S['ret'], 'Постоянные' => $S['ret']]) ?>
        <?php if ($S['br']): ?><p class="chips"><?php foreach (array_slice($S['br'], 0, 5, true) as $b => $v): ?><span><?= h($b) ?> <b><?= n($v / max(1, $S['n']) * 100) ?>%</b></span><?php endforeach; ?></p><?php endif; ?>
        <?php $cs = Stats::sum($days, 'cc', 5); unset($cs['??']); if ($cs): ?><p class="chips"><?php foreach ($cs as $c => $v): ?><span><?= h(countryName((string) $c)) ?> <b><?= n($v / max(1, $pv) * 100) ?>%</b></span><?php endforeach; ?></p><?php endif; ?>
      </section>
    </div>

    <div class="grid grid--2">
      <section class="card card--flush"><div class="card__h"><h2>Страницы входа</h2><span class="muted sm">с какой страницы начинают и уходят ли сразу</span></div>
        <?php if ($S['entry']): ?><div class="tbl-wrap"><table class="tbl tbl--sm"><thead><tr><th>Страница</th><th class="num">Визиты</th><th class="num">Отказы</th></tr></thead><tbody>
        <?php foreach (array_slice($S['entry'], 0, 8, true) as $p => $v): $b = $S['entryBounce'][$p] / $v * 100; ?>
          <tr><td><a href="<?= h((string) $p) ?>" target="_blank"><?= h(pageName((string) $p, $names)) ?></a></td><td class="num"><?= n($v) ?></td><td class="num"><span class="pill <?= $b >= 70 ? 'pill--bad' : ($b <= 40 ? 'pill--ok' : '') ?>"><?= n($b) ?>%</span></td></tr>
        <?php endforeach; ?></tbody></table></div>
        <?php else: ?><p class="empty pad">Пока нет данных</p><?php endif; ?>
      </section>
      <section class="card"><div class="card__h"><h2>Что ищут на сайте</h2></div>
        <?php if ($mode): $mb = $mode['buy'] ?? 0; $ms = $mode['sell'] ?? 0; ?><?= splitBar('Хотят', ['Купить валюту' => $mb, 'Продать валюту' => $ms]) ?><?php endif; ?>
        <?php if ($ccy): ?><h3 class="h3">Валюты</h3><?= bars(array_slice($ccy, 0, 5, true)) ?><?php endif; ?>
        <?php if ($banks): ?><h3 class="h3">Банки, которые открывают</h3><?= bars($banks) ?><?php endif; ?>
        <?php if ($actions): ?><h3 class="h3">Полезные действия</h3><?= bars($actions) ?><?php endif; ?>
        <?php if (!$mode && !$ccy && !$banks && !$actions): ?><p class="empty">Пока нет действий <?= h($periodName) ?></p><?php endif; ?>
      </section>
    </div>

    <?php if ($r >= 7): ?>
    <section class="card"><div class="card__h"><h2>Когда заходят</h2><span class="muted sm">просмотры по дням недели и часам, <?= h($periodName) ?></span></div><?= heatmap($days) ?></section>
    <?php endif;
}

/** Search / direct / social / other sites, from sourceOf(). */
function sourceGroup(string $src): string
{
    return match (true) {
        str_contains($src, '(поиск)') => 'Поиск',
        $src === 'Прямой заход' => 'Прямые заходы',
        $src === 'Внутренний переход' => 'Внутренние',
        in_array($src, ['Telegram', 'Instagram', 'Facebook'], true) || str_starts_with($src, 'Метка:') => 'Соцсети и мессенджеры',
        default => 'Другие сайты',
    };
}

function pageName(string $p, array $names = []): string
{
    $ru = str_starts_with($p, '/ru/');
    $q = $ru ? substr($p, 3) : $p;
    $base = match (true) {
        $q === '/' => 'Главная',
        (bool) preg_match('~^/(usd|eur|rub|gbp|kzt)/$~', $q, $m) => 'Курс ' . strtoupper($m[1]),
        $q === '/bank/' => 'Все банки',
        (bool) preg_match('~^/bank/([a-z0-9-]+)/$~', $q, $m) => 'Банк: ' . ($names[$m[1]] ?? $m[1]),
        $q === '/konverter/' => 'Конвертер',
        (bool) preg_match('~^/konverter/(\d+)-(\w+)/$~', $q, $m) => 'Конвертер ' . $m[1] . ' ' . strtoupper($m[2]),
        $q === '/about/' => 'О сайте',
        $q === '/privacy/' => 'Конфиденциальность',
        default => $p,
    };
    return $base . ($ru ? ' · RU' : '');
}

function durShort(int $s): string { return $s < 60 ? $s . ' с' : intdiv($s, 60) . ' мин ' . str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT) . ' с'; }

/** Change in percentage points; $lowerIsBetter flips the colour. */
function deltaPts(float $now, float $prev, bool $lowerIsBetter = false): string
{
    $d = $now - $prev;
    if (abs($d) < 0.5) { return '<span class="d">без изменений</span>'; }
    $good = $lowerIsBetter ? $d < 0 : $d > 0;
    return '<span class="d ' . ($good ? 'd--up' : 'd--down') . '">' . ($d > 0 ? '+' : '−') . n(abs($d)) . ' п.п.</span>';
}

function spark(array $days, string $k): string
{
    $v = array_values(array_map(fn($d) => (float) ($d[$k] ?? 0), $days));
    if (count($v) < 2) { return ''; }
    $max = max(1, ...$v); $n = count($v) - 1; $pts = [];
    foreach ($v as $i => $x) { $pts[] = round($i / $n * 100, 1) . ',' . round(28 - $x / $max * 26, 1); }
    return '<svg class="spark" viewBox="0 0 100 30" preserveAspectRatio="none" aria-hidden="true"><polyline points="' . implode(' ', $pts) . '"/></svg>';
}

function areaChart(array $days): string
{
    $w = 900; $hgt = 220; $pad = 34;
    $pv = array_values(array_map(fn($d) => (int) ($d['pv'] ?? 0), $days));
    $uv = array_values(array_map(fn($d) => (int) ($d['uv'] ?? 0), $days));
    $keys = array_keys($days);
    $n = count($pv); $max = max(1, ...$pv);
    $x = fn($i) => round($pad + ($n > 1 ? $i / ($n - 1) : .5) * ($w - $pad - 8), 1);
    $y = fn($v) => round($hgt - $v / $max * ($hgt - 14), 1);
    $line = fn($a) => implode(' ', array_map(fn($i) => $x($i) . ',' . $y($a[$i]), array_keys($a)));
    $svg = '<svg class="chart chart--area" viewBox="0 0 ' . $w . ' ' . ($hgt + 24) . '" preserveAspectRatio="none" role="img"><defs>'
        . '<linearGradient id="ga" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#1652f0" stop-opacity=".28"/><stop offset="1" stop-color="#1652f0" stop-opacity="0"/></linearGradient></defs>';
    for ($g = 0; $g <= 4; $g++) {
        $yy = $hgt - $g * ($hgt - 14) / 4;
        $svg .= '<line x1="' . $pad . '" x2="' . $w . '" y1="' . $yy . '" y2="' . $yy . '" class="grid"/><text x="0" y="' . ($yy + 4) . '" class="ax">' . n($max * $g / 4) . '</text>';
    }
    $svg .= '<polygon class="ar" points="' . $x(0) . ',' . $hgt . ' ' . $line($uv) . ' ' . $x($n - 1) . ',' . $hgt . '" fill="url(#ga)"/>'
        . '<polyline class="ln ln--pv" points="' . $line($pv) . '"/><polyline class="ln ln--uv" points="' . $line($uv) . '"/>';
    foreach ($keys as $i => $day) {
        $tip = date('d.m', strtotime($day)) . ': ' . $uv[$i] . ' посет., ' . $pv[$i] . ' просм.';
        $bw = ($w - $pad) / max(1, $n);
        $svg .= '<g class="hv"><title>' . h($tip) . '</title><rect x="' . round($x($i) - $bw / 2, 1) . '" y="0" width="' . round($bw, 1) . '" height="' . $hgt . '"/><circle cx="' . $x($i) . '" cy="' . $y($uv[$i]) . '" r="4"/></g>';
        if ($n <= 10 || $i % (int) ceil($n / 10) === 0 || $i === $n - 1) {
            $svg .= '<text class="ax" text-anchor="' . ($i === $n - 1 ? 'end' : ($i === 0 ? 'start' : 'middle')) . '" x="' . $x($i) . '" y="' . ($hgt + 18) . '">' . date('d.m', strtotime($day)) . '</text>';
        }
    }
    return $svg . '</svg>';
}

/** @param array<string,int> $parts  @param array<string,string> $colors */
function donut(array $parts, array $colors): string
{
    $total = array_sum($parts) ?: 1;
    $r = 42; $c = 2 * M_PI * $r; $off = 0; $svg = '';
    $leg = '';
    foreach ($parts as $k => $v) {
        $len = $v / $total * $c;
        $col = $colors[$k] ?? '#cbd5e1';
        $svg .= '<circle r="' . $r . '" cx="55" cy="55" fill="none" stroke="' . $col . '" stroke-width="16" stroke-dasharray="' . round($len, 2) . ' ' . round($c - $len, 2) . '" stroke-dashoffset="' . round(-$off, 2) . '"/>';
        $off += $len;
        $leg .= '<li><i style="background:' . $col . '"></i>' . h($k) . '<b>' . n($v / $total * 100) . '%</b></li>';
    }
    $top = array_key_first($parts);
    return '<div class="donut"><svg viewBox="0 0 110 110" aria-hidden="true"><g transform="rotate(-90 55 55)">' . $svg . '</g>'
        . '<text x="55" y="52" text-anchor="middle" class="dn-v">' . n(array_sum($parts)) . '</text><text x="55" y="68" text-anchor="middle" class="dn-l">визитов</text></svg><ul>' . $leg . '</ul></div>';
}

function splitBar(string $title, array $parts): string
{
    $total = array_sum($parts);
    if (!$total) { return ''; }
    $cols = ['#1652f0', '#12a150'];
    $out = '<div class="sb"><div class="sb__t"><span>' . h($title) . '</span></div><div class="sb__bar">';
    $i = 0; $lab = '';
    foreach ($parts as $k => $v) {
        $p = $v / $total * 100;
        $out .= '<i style="width:' . round($p, 2) . '%;background:' . $cols[$i % 2] . '"></i>';
        $lab .= '<span><em style="background:' . $cols[$i % 2] . '"></em>' . h($k) . ' <b>' . n($p) . '%</b> <small>' . n($v) . '</small></span>';
        $i++;
    }
    return $out . '</div><div class="sb__l">' . $lab . '</div></div>';
}

/** Views by weekday x hour, summed over the period. */
function heatmap(array $days): string
{
    $g = array_fill(1, 7, array_fill(0, 24, 0));
    foreach ($days as $day => $d) {
        $wd = (int) date('N', strtotime($day));
        foreach ($d['hours'] ?? [] as $hr => $v) { $g[$wd][(int) $hr] += $v; }
    }
    $max = max(1, ...array_map(fn($row) => max($row), $g));
    $wn = [1 => 'Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'];
    $out = '<div class="heat"><span></span>';
    for ($hr = 0; $hr < 24; $hr++) { $out .= '<span class="heat__h">' . ($hr % 3 === 0 ? $hr : '') . '</span>'; }
    foreach ($g as $wd => $row) {
        $out .= '<span class="heat__d">' . $wn[$wd] . '</span>';
        foreach ($row as $hr => $v) {
            $a = $v ? .12 + .88 * $v / $max : 0;
            $out .= '<i title="' . $wn[$wd] . ' ' . $hr . ':00 — ' . $v . ' просм." style="--a:' . round($a, 2) . '"></i>';
        }
    }
    return $out . '</div>';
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

function pageChannel(Channel $chn, Support $sup, string $csrf, Store $store): void
{
    $s = $chn->settings();
    $lang = in_array($_GET['lang'] ?? '', ['ru', 'uz'], true) ? $_GET['lang'] : ($s['chats']['uz'] !== '' || $s['chats']['ru'] === '' ? 'uz' : 'ru');
    $chats = array_filter($s['chats']);
    $ccy = in_array($_GET['ccy'] ?? '', Channel::CCYS, true) ? $_GET['ccy'] : 'USD';
    $bot = $sup->settings();
    $gd = Channel::gdReady();
    $sched = $s['schedule'] ?: [['time' => '09:00', 'kind' => 'series', 'ccy' => 'USD'], ['time' => '13:00', 'kind' => 'top', 'ccy' => 'USD'], ['time' => '18:00', 'kind' => 'top', 'ccy' => 'USD']];
    $slots = [];
    for ($h = 6; $h <= 23; $h++) { foreach (['00', '30'] as $m) { $slots[] = sprintf('%02d:%s', $h, $m); } }
    $posts = array_values(array_filter($sup->logLines(300), fn($r) => str_starts_with($r['x'], 'Канал:')));
    $q = fn($k) => '?p=channel&img=' . $k . '&ccy=' . $ccy . '&lang=' . $lang . '&t=' . time();
    ?>
    <header class="head"><div><h1>Telegram-канал</h1><p class="muted">Посты с курсами публикуются в канал автоматически по расписанию (сразу после обновления курсов) или вручную кнопкой. Публикует тот же бот, что и чат поддержки.</p></div></header>
    <section class="kpis">
      <div class="kpi kpi--sm <?= $bot['token'] ? 'kpi--good' : 'kpi--bad' ?>"><span>Бот</span><b><?= $bot['bot'] ? '@' . h($bot['bot']) : '—' ?></b><em><?= $bot['token'] ? 'должен быть админом канала' : 'подключите в «Чат поддержки»' ?></em></div>
      <div class="kpi kpi--sm <?= $s['chats']['uz'] ? 'kpi--good' : 'kpi--bad' ?>"><span>Канал UZ</span><b><?= $s['chats']['uz'] ? h($s['chats']['uz']) : '—' ?></b><em><?= $s['chats']['uz'] ? 'посты на узбекском' : 'не указан' ?></em></div>
      <div class="kpi kpi--sm <?= $s['chats']['ru'] ? 'kpi--good' : 'kpi--bad' ?>"><span>Канал RU</span><b><?= $s['chats']['ru'] ? h($s['chats']['ru']) : '—' ?></b><em><?= $s['chats']['ru'] ? 'посты на русском' : 'не указан' ?></em></div>
      <div class="kpi kpi--sm <?= $s['on'] && $s['schedule'] ? 'kpi--good' : '' ?>"><span>Автопостинг</span><b><?= $s['on'] && $s['schedule'] ? count($s['schedule']) . ' в день' : 'Выключен' ?></b><em><?= $s['on'] && $s['schedule'] ? h(implode(', ', array_column($s['schedule'], 'time'))) : 'включите ниже' ?></em></div>
      <div class="kpi kpi--sm <?= $gd ? 'kpi--good' : 'kpi--bad' ?>"><span>Картинки</span><b><?= $gd ? 'Работают' : 'Нет GD' ?></b><em><?= $gd ? 'PHP GD установлен' : 'установите php8.3-gd; пока только текст' ?></em></div>
    </section>

    <form method="post">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <div class="grid grid--2 grid--eq">
      <section class="card form">
      <h2>Каналы и расписание</h2>
      <p class="muted">У каждого языка свой канал: подписчик выбирает язык, подписываясь на нужный канал. Пустое поле: в этот язык не публикуем. Бот @<?= h($bot['bot'] ?: '...') ?> должен быть администратором каждого канала с правом «Публикация сообщений».</p>
      <label>Канал на узбекском<input class="in" name="chat_uz" value="<?= h($s['chats']['uz']) ?>" placeholder="@kurstoday_uz"></label>
      <label>Канал на русском<input class="in" name="chat_ru" value="<?= h($s['chats']['ru']) ?>" placeholder="@kurstoday_ru"></label>
      <div><b>Расписание</b> <small class="muted">время Ташкента; посты выходят сразу после обновления курсов в :00 и :30</small>
        <div class="sched" id="sched">
        <?php foreach (array_merge($sched, [['time' => '', 'kind' => 'top', 'ccy' => 'USD']]) as $it): ?>
          <div class="sched__row">
            <select class="in" name="s_time[]"><option value="">— убрать —</option><?php foreach ($slots as $sl): ?><option<?= $sl === $it['time'] ? ' selected' : '' ?>><?= $sl ?></option><?php endforeach; ?></select>
            <select class="in" name="s_kind[]"><?php foreach (Channel::KINDS as $k => $n): ?><option value="<?= $k ?>"<?= $k === $it['kind'] ? ' selected' : '' ?>><?= h($n) ?></option><?php endforeach; ?></select>
            <select class="in" name="s_ccy[]"><?php foreach (Channel::CCYS as $c): ?><option<?= $c === ($it['ccy'] ?? 'USD') ? ' selected' : '' ?>><?= $c ?></option><?php endforeach; ?></select>
          </div>
        <?php endforeach; ?>
        </div>
        <button type="button" class="btn btn--line btn--sm" onclick="var r=document.querySelector('#sched .sched__row:last-child');var c=r.cloneNode(true);c.querySelector('select').value='';r.after(c)">+ Добавить время</button>
      </div>
      <label class="row-sw"><span class="sw"><input type="checkbox" name="on" value="1"<?= $s['on'] ? ' checked' : '' ?>><i></i></span> Публиковать по расписанию автоматически</label>
      </section>
      <div class="stack">
      <section class="card form">
      <?php $ap = $chn->alertPreview(array_key_first(array_filter($s['chats'])) ?: 'ru'); ?>
      <h2>Уведомления об изменении курса</h2>
        <p class="muted">С <?= Channel::alertStart($s) ?> (после утренней серии и не раньше чем через 5 минут после поста с прогнозом) до 18:00: если курс доллара с последнего поста поменялся хотя бы в N банках, уходит текстовый пост «было → стало». В субботу и воскресенье только один короткий пост (топ-5 по доллару) в первое время расписания; уведомлений, прогноза и поста «курс ЦБ на завтра» нет. Сейчас изменился в <?= (int) $ap['count'] ?> банк(ах).</p>
        <label class="row-sw"><span class="sw"><input type="checkbox" name="alert_on" value="1"<?= !empty($s['alert_on']) ? ' checked' : '' ?>><i></i></span> Публиковать автоматически</label>
        <label>Минимум банков с изменением<input class="in" type="number" name="alert_min" min="2" max="30" value="<?= (int) $s['alert_min'] ?>" style="max-width:120px"></label>
        <details class="more"><summary>Как выглядит пост<?= $ap['sample'] ? ' (пример)' : '' ?></summary><div class="post__txt"><?= strip_tags($ap['text'], '<b><i><a>') ?></div></details>
      </section>
      <section class="card form">
      <?php $nx = $chn->nextCaption(array_key_first(array_filter($s['chats'])) ?: 'ru'); ?>
      <h2>Курс ЦБ на завтра</h2>
        <p class="muted">Проверка каждые 5 минут с 09:00; пост выходит сразу после объявления ЦБ, один раз в день: картинка с курсами и короткая подпись. Если ЦБ изменит курс: пост «Обновление курса ЦБ на завтра» (до 3 в день). <?= $s['next_sent'] ? 'Последний пост: курс на ' . h($s['next_sent']) . '.' : '' ?></p>
        <label class="row-sw"><span class="sw"><input type="checkbox" name="next_on" value="1"<?= !empty($s['next_on']) ? ' checked' : '' ?>><i></i></span> Публиковать автоматически</label>
        <?php if ($nx !== ''): ?><details class="more"><summary>Как выглядит пост (курс на завтра уже объявлен)</summary><div class="post__txt"><?= strip_tags($nx, '<b><i><a>') ?></div></details>
        <?php else: ?><p class="muted">Курс на завтра пока не объявлен, превью появится после объявления.</p><?php endif; ?>
      </section>
      <section class="card form">
      <?php $fst = $store->load('forecast') ?? []; $fx = $chn->forecastText(array_key_first(array_filter($s['chats'])) ?: 'ru', $fst); ?>
      <h2>Прогноз курса ЦБ на завтра</h2>
        <p class="muted">Свой прогноз в рабочие дни: модель по динамике курса ЦБ и банков, затем аукцион открытия на бирже УзРВБ, затем итог торгов (от него ЦБ считает официальный курс). Первый пост уходит сразу, как только есть прогноз по бирже (обычно около 10:00); если данных биржи нет, по модели в указанное время. Уведомления об изменении курса ждут этот пост. Днём (с 12:00) прогноз пересчитывается по движению курсов банков; если он сдвинулся на 10+ сумов, уходит одно «Уточнение прогноза» в день.
        <?php if (!empty($fst['pred'])): ?> Сегодня: <b><?= h((string) $fst['pred']) ?></b> (<?= ['wavg' => 'итог торгов', 'open' => 'аукцион открытия' . (!empty($fst['bias']) ? ', поправка ' . h((string) $fst['bias']) : ''), 'model' => 'модель'][$fst['src'] ?? ''] ?? '' ?>).<?php endif; ?>
        <?= $s['fc_sent'] ? ' Последний пост: ' . h($s['fc_sent']) . '.' : '' ?></p>
        <label class="row-sw"><span class="sw"><input type="checkbox" name="fc_on" value="1"<?= !empty($s['fc_on']) ? ' checked' : '' ?>><i></i></span> Публиковать автоматически</label>
        <label>Если данных биржи нет, публиковать в<input class="in" type="time" name="fc_after" value="<?= h($s['fc_after'] ?: '13:00') ?>" style="max-width:140px"></label>
        <?php if ($fx !== ''): ?><details class="more"><summary>Как выглядит пост</summary><div class="post__txt"><?= strip_tags($fx, '<b><i><a>') ?></div></details>
        <?php else: ?><p class="muted">Прогноза на сегодня пока нет: биржа торгует по рабочим дням, данные появляются после 10:00.</p><?php endif; ?>
      </section>
      </div>
      </div>
      <div class="card savebar"><button class="btn" name="action" value="channel_save">Сохранить</button><span class="muted">Посты уходят во все указанные каналы, каждому на своём языке.</span></div>
    </form>
    <details class="card fold"<?= isset($_GET['ccy']) || isset($_GET['lang']) ? ' open' : '' ?>>
      <summary class="card__h"><h2>Превью постов и ручная публикация</h2><span class="muted">5 вариантов</span></summary>
      <div class="fold__bar"><nav class="seg"><?php foreach (Channel::CCYS as $c): ?><a href="?p=channel&ccy=<?= $c ?>&lang=<?= $lang ?>"<?= $c === $ccy ? ' aria-current="page"' : '' ?>><?= $c ?></a><?php endforeach; ?><?php foreach (['ru' => 'RU', 'uz' => 'UZ'] as $l => $lb): ?><a href="?p=channel&ccy=<?= $ccy ?>&lang=<?= $l ?>"<?= $l === $lang ? ' aria-current="page"' : '' ?>><?= $lb ?></a><?php endforeach; ?></nav></div>
      <div class="posts">
      <?php foreach (Channel::KINDS as $k => $name): ?>
        <form method="post" class="post">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="kind" value="<?= $k ?>"><input type="hidden" name="ccy" value="<?= $ccy ?>"><input type="hidden" name="lang" value="<?= $lang ?>">
          <b><?= h($name) ?></b>
          <?php if ($k === 'series'): ?><div class="post__txt">Публикует подряд, с паузой 2 секунды:
<?php foreach (Channel::SERIES as $i => $c): ?><?= ($i + 1) . '. Таблица всех банков: ' . $c . "\n" ?><?php endforeach; ?><?= count(Channel::SERIES) + 1 ?>. Карточка топ-5: USD

Валюта, по которой сегодня нет курсов банков, пропускается. Превью таблиц: выберите валюту вверху.</div>
          <?php elseif ($k === 'text' || !$gd): ?><div class="post__txt"><?= strip_tags($chn->text($ccy, $lang), '<b><i><pre><a>') ?></div>
          <?php else: ?><a href="<?= h($q($k)) ?>" target="_blank"><img src="<?= h($q($k)) ?>" alt="" loading="lazy"></a>
            <details><summary>Подпись к картинке</summary><div class="post__txt"><?= strip_tags($chn->caption($k, $ccy, $lang), '<b><i><a>') ?></div></details><?php endif; ?>
          <?php $here = $s['chats'][$lang]; ?>
          <div class="post__btns">
            <button class="btn btn--sm" name="action" value="channel_send" onclick="return confirm('Опубликовать этот пост в <?= h($here ?: '(канал не указан)') ?> сейчас?')"<?= $here && $bot['token'] ? '' : ' disabled' ?>>В <?= strtoupper($lang) ?>-канал</button>
            <?php if (count($chats) > 1): ?><button class="btn btn--line btn--sm" name="action" value="channel_send" onclick="this.form.insertAdjacentHTML('beforeend','<input type=hidden name=to value=all>');return confirm('Опубликовать в оба канала, каждому на своём языке?')"<?= $bot['token'] ? '' : ' disabled' ?>>В оба канала</button><?php endif; ?>
          </div>
        </form>
      <?php endforeach; ?>
      </div>
    </details>


    <?php if ($posts): ?><section class="card"><div class="card__h"><h2>Публикации и ошибки</h2><a class="more-l" href="?p=logs&src=chat">все логи →</a></div><?= logList(array_slice($posts, 0, 15)) ?></section><?php endif; ?>
<?php }

function pageSupport(Support $sup, string $csrf): void
{
    $s = $sup->settings();
    $convs = $sup->recent(25);
    $hook = null;
    if ($s['token'] !== '') {
        try { $hook = $sup->api('getWebhookInfo'); } catch (Throwable $e) { $hook = ['last_error_message' => $e->getMessage()]; }
    }
    $hookOk = $hook && !empty($hook['url']) && (empty($hook['last_error_message']) || time() - (int) ($hook['last_error_date'] ?? 0) > 3600);
    ?>
    <header class="head"><div><h1>Чат поддержки</h1><p class="muted">Окно чата в правом нижнем углу сайта. Каждое обращение приходит в вашу Telegram-группу отдельной темой; отвечаете в теме, ответ появляется у посетителя.</p></div></header>
    <section class="kpis">
      <div class="kpi <?= $s['bot'] ? 'kpi--good' : '' ?>"><span>Бот</span><b><?= $s['bot'] ? '@' . h($s['bot']) : '—' ?></b><em><?= $s['token'] ? ($hookOk ? 'связь с сайтом в норме' : 'вебхук: ' . h(mb_strimwidth((string) ($hook['last_error_message'] ?? 'не подключён'), 0, 60, '…'))) : 'токен не задан' ?></em></div>
      <div class="kpi <?= $s['chat_id'] ? 'kpi--good' : '' ?>"><span>Группа</span><b><?= $s['chat_id'] ? h($s['chat_title'] ?: 'подключена') : '—' ?></b><em><?= $s['chat_id'] ? ($s['forum'] ? 'темы включены: обращение = тема' : 'темы выключены: отвечайте reply') : 'не подключена' ?></em></div>
      <div class="kpi <?= $sup->enabled() ? 'kpi--good' : 'kpi--bad' ?>"><span>Чат на сайте</span><b><?= $sup->enabled() ? 'Показан' : 'Скрыт' ?></b><em><?= $s['on'] ? ($s['chat_id'] ? 'включён' : 'включится после подключения группы') : 'выключен в настройках' ?></em></div>
    </section>
    <div class="grid grid--2 grid--eq">
    <?php if ($s['token']): $diag = isset($_GET['check']) ? $sup->diagnose($GLOBALS['config']['site_url']) : null; ?>
    <section class="card">
      <div class="card__h"><h2>Проверка подключения</h2><a class="btn btn--sm" href="?p=support&check=1">Проверить сейчас</a></div>
      <?php if ($diag): ?><ul class="diag"><?php foreach ($diag as [$ok, $name, $txt]): ?><li class="<?= $ok ? 'is-ok' : 'is-bad' ?>"><i><?= $ok ? '✓' : '!' ?></i><b><?= h($name) ?></b><span><?= h($txt) ?></span></li><?php endforeach; ?></ul>
      <?php if (!in_array(false, array_column($diag, 0), true)): ?><p class="muted">Всё в порядке. Нажмите «Тест в группу», чтобы увидеть сообщение в Telegram.</p><?php endif; ?>
      <?php else: ?><p class="muted">Проверяет по шагам: токен, связь Telegram → сайт, группу, «Темы» и права бота, и подсказывает, что исправить.</p><?php endif; ?>
    </section>
    <?php endif; ?>
    <form method="post" class="card form" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <h2>Бот и показ на сайте</h2>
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
    </div>
    <section class="card card--flush"><div class="card__h"><h2>Последние обращения</h2></div>
      <?php if ($convs): ?><div class="tbl-wrap"><table class="tbl tbl--sm"><thead><tr><th>#</th><th>Имя / контакт</th><th>Последнее сообщение</th><th>Сообщений</th><th>Статус</th></tr></thead><tbody>
      <?php foreach ($convs as $c): $last = end($c['msgs']) ?: ['t' => $c['created'], 'x' => '']; ?>
        <tr><th>#<?= (int) $c['id'] ?></th><td><?= h($c['name'] ?: 'Гость') ?><?= $c['contact'] ? '<br><small class="muted">' . h($c['contact']) . '</small>' : '' ?></td>
          <td><small class="muted"><?= h(date('d.m H:i', (int) $last['t'])) ?> · <?= $last['f'] === 'o' ? 'оператор' : ($last['f'] === 's' ? 'система' : 'посетитель') ?></small><br><?= h(mb_strimwidth($last['f'] === 's' ? 'Обращение закрыто' : (string) $last['x'], 0, 90, '…')) ?></td>
          <td><?= count($c['msgs']) ?></td>
          <td><?= !empty($c['err']) ? '<span class="tag tag--bad">не доставлено</span><br><small class="muted">' . h($c['err']) . '</small>' : ($c['closed'] ? 'закрыто' : ($last['f'] === 'u' ? '<span class="tag tag--bad">ждёт ответа</span>' : '<span class="tag tag--site">отвечено</span>')) ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
      <?php else: ?><p class="empty pad">Обращений пока нет</p><?php endif; ?>
    </section>
    <?php $log = array_slice($sup->logLines(15), 0, 15); if ($log): ?>
    <section class="card"><div class="card__h"><h2>События чата</h2><a class="more-l" href="?p=logs&src=chat">все логи →</a></div><?= logList($log) ?></section>
    <?php endif; ?>
    <?php if ($s['token'] || $convs): ?>
    <details class="card fold danger">
      <summary class="card__h"><h2>Сброс</h2><span class="muted">удалить историю или подключение</span></summary>
    <form method="post" class="form">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <p class="muted">Если что-то пошло не так, начните заново. История обращений и подключение сбрасываются отдельно.</p>
      <div class="bar">
        <?php if ($convs): ?><button class="btn btn--danger" name="action" value="support_clear" onclick="return confirm('Удалить все обращения (<?= count($convs) ?>+) с сайта? Темы в Telegram останутся.')">Удалить историю обращений</button><?php endif; ?>
        <?php if ($s['token']): ?><button class="btn btn--line" name="action" value="support_reset" onclick="return confirm('Сбросить токен бота и группу? Чат пропадёт с сайта, пока вы не подключите его заново.')">Сбросить подключение</button><?php endif; ?>
      </div>
    </form>
    </details>
    <?php endif; ?>
<?php }

function logList(array $rows): string
{
    $out = '<ul class="logx">';
    foreach ($rows as $r) {
        $lv = $r['l'] ?? 'info';
        $out .= '<li class="logx--' . h($lv) . '"><time>' . h(date('d.m H:i:s', (int) $r['t'])) . '</time><em>' . ['error' => 'ошибка', 'warn' => 'внимание', 'info' => 'инфо'][$lv] . '</em><span>' . h($r['x']) . '</span></li>';
    }
    return $out . '</ul>';
}

function pageLogs(Support $sup, Store $store, string $storage): void
{
    $src = in_array($_GET['src'] ?? '', ['chat', 'admin', 'cron', 'errors'], true) ? $_GET['src'] : 'errors';
    $rows = [];
    $chat = $sup->logLines(500);
    $admin = array_map(fn($a) => ['t' => strtotime($a[0]), 'l' => 'info', 'x' => $a[1]], $store->load('admin_log') ?? []);
    $cron = [];
    foreach (array_slice(is_file($storage . '/cron.log') ? (file($storage . '/cron.log', FILE_IGNORE_NEW_LINES) ?: []) : [], -400) as $line) {
        if (trim($line) === '') { continue; }
        $t = preg_match('~(\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?)~', $line, $m) ? (strtotime($m[1]) ?: 0) : 0;
        $cron[] = ['t' => $t, 'l' => preg_match('~error|fail|ошиб|exception~i', $line) ? 'error' : (preg_match('~warn|timeout|403|500~i', $line) ? 'warn' : 'info'), 'x' => $line];
    }
    $cron = array_reverse($cron);
    $sources = ['errors' => 'Только ошибки', 'chat' => 'Чат и Telegram', 'admin' => 'Действия в панели', 'cron' => 'Обновление курсов'];
    $rows = match ($src) {
        'chat' => $chat,
        'admin' => $admin,
        'cron' => $cron,
        'errors' => array_values(array_filter(array_merge(array_map(fn($r) => $r + ['s' => 'Чат'], $chat), array_map(fn($r) => $r + ['s' => 'Курсы'], $cron)), fn($r) => ($r['l'] ?? '') !== 'info')),
    };
    if ($src === 'errors') { usort($rows, fn($a, $b) => $b['t'] <=> $a['t']); $rows = array_map(fn($r) => ['x' => $r['s'] . ': ' . $r['x']] + $r, $rows); }
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') { $rows = array_values(array_filter($rows, fn($r) => mb_stripos($r['x'], $q) !== false)); }
    $counts = ['errors' => count(array_filter($chat, fn($r) => $r['l'] !== 'info')) + count(array_filter($cron, fn($r) => $r['l'] !== 'info')), 'chat' => count($chat), 'admin' => count($admin), 'cron' => count($cron)];
    ?>
    <header class="head"><div><h1>Логи</h1><p class="muted">Что происходило на сайте: ошибки, события чата, действия в панели и обновления курсов. Новые сверху.</p></div>
      <nav class="seg"><?php foreach ($sources as $k => $l): ?><a href="?p=logs&src=<?= $k ?>"<?= $k === $src ? ' aria-current="page"' : '' ?>><?= h($l) ?> <sup><?= $counts[$k] ?></sup></a><?php endforeach; ?></nav></header>
    <section class="card">
      <form class="logs-f" method="get"><input type="hidden" name="p" value="logs"><input type="hidden" name="src" value="<?= h($src) ?>"><input class="in" name="q" value="<?= h($q) ?>" placeholder="Поиск по логам"><button class="btn btn--sm">Найти</button></form>
      <?= $rows ? logList(array_slice($rows, 0, 300)) : '<p class="empty">' . ($src === 'errors' ? 'Ошибок нет' : 'Пока пусто') . '</p>' ?>
    </section>
<?php }

function pageSettings(array $s, string $csrf): void
{ ?>
    <header class="head"><div><h1>Настройки</h1><p class="muted">Ссылки и объявления на сайте.</p></div></header>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <div class="grid grid--2 grid--eq">
        <section class="card form">
          <h2>Telegram-канал</h2>
          <label>Ссылка на канал<small>Кнопка «Следите за курсами в Telegram» в шапке. Пусто: кнопка видна, но никуда не ведёт.</small>
            <input class="in" type="url" name="telegram_url" value="<?= h($s['telegram_url']) ?>" placeholder="https://t.me/kurstoday"></label>
        </section>
        <section class="card form">
          <h2>Объявление над сайтом</h2>
          <label class="row-sw"><span class="sw"><input type="checkbox" name="notice_on" value="1"<?= $s['notice_on'] ? ' checked' : '' ?>><i></i></span> Показывать полосу с объявлением под шапкой</label>
          <label>Текст на узбекском<input class="in" name="notice_uz" maxlength="220" value="<?= h($s['notice_uz']) ?>"></label>
          <label>Текст на русском<input class="in" name="notice_ru" maxlength="220" value="<?= h($s['notice_ru']) ?>"></label>
        </section>
      </div>
      <div class="card savebar"><button class="btn" name="action" value="save_settings">Сохранить</button><span class="muted">Изменения появляются на сайте сразу.</span></div>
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
.main { padding: 30px 34px 60px; max-width: 1280px; width: 100%; margin: 0 auto; animation: in .45s ease both; }
.grid--eq { align-items: stretch; } .grid--eq > .card, .grid--eq > .stack { margin-bottom: 16px; } .grid--eq > .card { max-width: none; }
.stack { display: flex; flex-direction: column; gap: 16px; } .stack > .card { margin: 0; flex: 1; max-width: none; }
.savebar { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; padding: 14px 20px; }
details.fold > summary { list-style: none; cursor: pointer; margin: 0; user-select: none; }
details.fold > summary::-webkit-details-marker { display: none; }
details.fold > summary h2::before { content: ""; display: inline-block; width: 7px; height: 7px; margin: 0 12px 2px 2px; border-right: 2px solid currentColor; border-bottom: 2px solid currentColor; transform: rotate(-45deg); transition: transform .2s; }
details.fold[open] > summary h2::before { transform: rotate(45deg); }
details.fold[open] > summary { margin-bottom: 14px; }
.fold__bar { display: flex; justify-content: flex-end; margin-bottom: 12px; }
details.more > summary { cursor: pointer; font-size: 13px; color: var(--blue); font-weight: 700; }
details.more[open] > summary { margin-bottom: 8px; }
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
a.btn { text-decoration: none; display: inline-block; }
.btn--danger { background: var(--red); box-shadow: none; }
.btn[disabled] { opacity: .45; cursor: not-allowed; }
.posts { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px; }
.post { display: flex; flex-direction: column; gap: 10px; padding: 14px; border: 1px solid var(--line); border-radius: 14px; background: #fafcff; }
.post img { width: 100%; border-radius: 10px; display: block; box-shadow: 0 6px 18px -10px rgba(14,26,51,.4); }
.post__txt { white-space: pre-wrap; font-size: 12.5px; line-height: 1.5; background: #fff; border: 1px solid var(--line); border-radius: 10px; padding: 10px; max-height: 340px; overflow: auto; }
.post__txt pre { font-size: 11px; margin: 4px 0; white-space: pre; }
.post details summary { cursor: pointer; font-size: 12.5px; color: var(--blue); font-weight: 700; }
.kpi--sm b { font-size: 21px; overflow-wrap: anywhere; line-height: 1.5; }
.post__btns { margin-top: auto; display: flex; gap: 8px; flex-wrap: wrap; } .post__btns .btn { flex: 1; }
.sched { display: flex; flex-direction: column; gap: 8px; margin: 10px 0; }
.sched__row { display: grid; grid-template-columns: 140px minmax(0, 1fr) 100px; gap: 8px; }
@media (max-width: 600px) { .sched__row { grid-template-columns: 1fr 1fr; padding-bottom: 8px; border-bottom: 1px dashed var(--line); } .sched__row select:nth-child(2) { grid-column: 1 / -1; grid-row: 2; } }
.grid--eq > :only-child { grid-column: 1 / -1; }
@media (max-width: 860px) { .kpis > :last-child:nth-child(odd) { grid-column: 1 / -1; } }
.btn--danger:hover { box-shadow: 0 8px 20px rgba(217,58,58,.3); }
.danger { border-color: #f3d4d4; }
.diag { list-style: none; margin: 0 0 8px; padding: 0; display: flex; flex-direction: column; gap: 8px; }
.diag li { display: grid; grid-template-columns: 26px 210px minmax(0, 1fr); gap: 10px; align-items: center; padding: 10px 12px; border-radius: 10px; background: #f6fbf8; font-size: 13.5px; }
.diag li.is-bad { background: #fff4f4; }
.diag i { width: 24px; height: 24px; border-radius: 50%; display: grid; place-items: center; font-style: normal; font-weight: 800; color: #fff; background: var(--green); }
.diag li.is-bad i { background: var(--red); }
.diag span { color: var(--muted); } .diag li.is-bad span { color: #8f1d1d; }
.logx { list-style: none; margin: 0; padding: 0; font-size: 13px; }
.logx li { display: grid; grid-template-columns: 118px 74px minmax(0, 1fr); gap: 10px; padding: 8px 4px; border-bottom: 1px solid #eef2f8; align-items: baseline; }
.logx time { color: var(--muted); font-variant-numeric: tabular-nums; }
.logx em { font-style: normal; font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; padding: 2px 6px; border-radius: 6px; background: #eef3ff; color: var(--blue); text-align: center; }
.logx--error em { background: #fdecec; color: #b42323; } .logx--warn em { background: #fff4e0; color: #9a5b00; }
.logx span { overflow-wrap: anywhere; }
.logs-f { display: flex; gap: 8px; margin-bottom: 12px; } .logs-f .in { max-width: 340px; }
@media (max-width: 860px) { .diag li { grid-template-columns: 26px 1fr; } .diag span { grid-column: 2; } .logx li { grid-template-columns: 1fr auto; } .logx span { grid-column: 1 / -1; } }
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

/* dashboard v2 */
.head__r { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
.live { display: inline-flex; align-items: center; gap: 8px; padding: 8px 14px; border-radius: 999px; background: #fff; border: 1px solid var(--line); font-weight: 700; font-size: 13px; }
.live i { width: 8px; height: 8px; border-radius: 50%; background: var(--green); box-shadow: 0 0 0 0 rgba(18,161,80,.5); animation: livep 2s infinite; }
@keyframes livep { 70% { box-shadow: 0 0 0 8px rgba(18,161,80,0); } 100% { box-shadow: 0 0 0 0 rgba(18,161,80,0); } }
.health { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 14px; margin-bottom: 14px; }
.hl b { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
@media (max-width: 1200px) { .health { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
@media (max-width: 860px) { .health { grid-template-columns: 1fr 1fr; } }
@media (max-width: 600px) { .health { grid-template-columns: 1fr; gap: 8px; } }
.hl { display: flex; align-items: center; gap: 10px; padding: 11px 14px; border-radius: 12px; background: #fff; border: 1px solid var(--line); text-decoration: none; font-size: 13px; transition: border-color .15s; }
.hl:hover { border-color: #c9d6f2; }
.hl i { width: 8px; height: 8px; border-radius: 50%; background: #b8c3d8; flex: none; }
.hl span { color: var(--muted); font-weight: 600; }
.hl b { margin-left: auto; font-variant-numeric: tabular-nums; }
.hl--ok i { background: var(--green); } .hl--warn i { background: #f5a524; } .hl--bad i { background: var(--red); } .hl--bad b { color: var(--red); }
.kpis--5 { grid-template-columns: repeat(5, minmax(0, 1fr)); }
.kpis--5 .kpi { padding-bottom: 14px; }
.spark { width: 100%; height: 30px; margin-top: 8px; }
.spark polyline { fill: none; stroke: var(--blue); stroke-width: 2; vector-effect: non-scaling-stroke; stroke-linejoin: round; }
.chart--area .ln { fill: none; stroke-width: 2.5; vector-effect: non-scaling-stroke; stroke-linejoin: round; stroke-linecap: round; }
.chart--area .ln--uv { stroke: var(--blue); } .chart--area .ln--pv { stroke: #b8ccff; stroke-dasharray: 5 4; }
.chart--area .hv rect { fill: transparent; } .chart--area .hv circle { fill: #fff; stroke: var(--blue); stroke-width: 2; opacity: 0; vector-effect: non-scaling-stroke; }
.chart--area .hv:hover circle { opacity: 1; } .chart--area .hv:hover rect { fill: rgba(22,82,240,.05); }
.facts { display: flex; flex-wrap: wrap; gap: 8px 22px; margin: 10px 0 0; font-size: 13px; color: var(--muted); }
.facts b { color: var(--ink); }
.grid--2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
.srcs { display: grid; grid-template-columns: 220px minmax(0, 1fr); gap: 22px; align-items: start; }
.donut svg { width: 150px; height: 150px; display: block; margin: 0 auto 10px; }
.donut circle { transition: stroke-width .2s; }
.dn-v { font-size: 20px; font-weight: 800; fill: var(--ink); } .dn-l { font-size: 9px; fill: var(--muted); font-weight: 700; }
.donut ul { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 5px; font-size: 12.5px; }
.donut li { display: flex; align-items: center; gap: 7px; } .donut li i { width: 9px; height: 9px; border-radius: 3px; flex: none; } .donut li b { margin-left: auto; }
.sb { margin-bottom: 16px; }
.sb__t { font-size: 12px; font-weight: 700; color: var(--muted); text-transform: uppercase; letter-spacing: .06em; margin-bottom: 6px; }
.sb__bar { display: flex; height: 10px; border-radius: 6px; overflow: hidden; background: #edf1f8; gap: 2px; }
.sb__bar i { display: block; height: 100%; animation: in .6s both; }
.sb__l { display: flex; justify-content: space-between; gap: 10px; margin-top: 6px; font-size: 13px; }
.sb__l span { display: inline-flex; align-items: center; gap: 6px; } .sb__l em { width: 8px; height: 8px; border-radius: 2px; }
.sb__l small { color: var(--muted); }
.chips { display: flex; flex-wrap: wrap; gap: 6px; margin: 4px 0 10px; }
.chips span { padding: 5px 10px; border-radius: 999px; background: #f3f6fc; font-size: 12.5px; }
.h3 { font-size: 12px; font-weight: 700; color: var(--muted); text-transform: uppercase; letter-spacing: .06em; margin: 18px 0 8px; }
.sm { font-size: 12.5px; }
.pad { padding: 0 20px 18px; }
.pill { display: inline-block; min-width: 46px; text-align: center; padding: 2px 8px; border-radius: 999px; background: #f3f6fc; font-weight: 700; font-size: 12.5px; }
.pill--bad { background: #fdecec; color: #b42323; } .pill--ok { background: #e6f6ed; color: #127a45; }
.tbl td a { color: var(--ink); text-decoration: none; font-weight: 600; } .tbl td a:hover { color: var(--blue); }
.heat { display: grid; grid-template-columns: 28px repeat(24, minmax(0, 1fr)); gap: 3px; font-size: 11px; color: var(--muted); }
.heat i { aspect-ratio: 1.6; border-radius: 4px; background: rgba(22,82,240,var(--a)); outline: 1px solid #f0f3f9; outline-offset: -1px; }
.heat i:hover { outline: 2px solid var(--ink); }
.heat__h { text-align: left; } .heat__d { font-weight: 700; align-self: center; }
@media (max-width: 1200px) { .kpis--5 { grid-template-columns: repeat(3, minmax(0, 1fr)); } .srcs { grid-template-columns: 1fr; } }
@media (max-width: 860px) { .grid--2, .kpis--5 { grid-template-columns: 1fr 1fr; } .grid--2 { grid-template-columns: 1fr; } }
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

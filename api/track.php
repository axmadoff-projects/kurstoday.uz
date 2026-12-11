<?php
declare(strict_types=1);

// Receives page views and clicks from assets/app.js (navigator.sendBeacon) and adds them to daily counters.
date_default_timezone_set('Asia/Tashkent');
require __DIR__ . '/../app/Stats.php';
require __DIR__ . '/../app/Geo.php';
$config = require __DIR__ . '/../app/config.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}
$ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300);
$raw = (string) file_get_contents('php://input', false, null, 0, 4096);
$in = json_decode($raw, true);
if (!is_array($in) || Stats::isBot($ua)) {
    http_response_code(204);
    exit;
}

$path = is_string($in['p'] ?? null) && preg_match('~^/[a-z0-9/-]{0,64}$~', $in['p']) ? $in['p'] : '/other';
$lang = ($in['l'] ?? '') === 'ru' ? 'ru' : 'uz';
$device = ($in['d'] ?? '') === 'm' ? 'mobile' : 'desktop';
$ref = '';
if (is_string($in['r'] ?? null) && preg_match('~^[a-z0-9.-]{3,60}$~', $in['r'])) {
    $own = parse_url($config['site_url'], PHP_URL_HOST);
    $ref = preg_replace('~^(www\.|m\.|l\.)~', '', $in['r']);
    if ($ref === $own) {
        $ref = '';
    }
}
$events = [];
foreach (array_slice(is_array($in['e'] ?? null) ? $in['e'] : [], 0, 40) as $e) {
    if (is_string($e) && preg_match('~^[a-z_]{1,20}(:[A-Za-z0-9_#.\-]{1,40})?$~', $e)) {
        $events[] = $e;
    }
}
if (!($in['v'] ?? false) && !$events) {
    http_response_code(204);
    exit;
}

$ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$view = (bool) ($in['v'] ?? false);
$stats = new Stats($config['storage'] . '/stats');
if (!$stats->allow($ip)) {
    http_response_code(429);
    exit;
}
$cc = (new Geo($config['storage'] . '/geo'))->country($ip);
$stats->record($ip, $ua, $view, $path, $lang, $device, $ref, $events, null, $cc);

// Detailed log for the admin "Visitors" page (kept 30 days).
$str = fn($k, $re, $max) => is_string($in[$k] ?? null) && preg_match($re, $in[$k]) ? mb_substr($in[$k], 0, $max) : '';
$row = ['k' => $view ? 'pv' : 'ev', 's' => $str('s', '~^[a-z0-9]{6,20}$~', 20), 'ip' => $ip, 'cc' => $cc];
if ($view) {
    // Full referrer URL and campaign tags (utm_*, click ids) from the landing address.
    $refUrl = $str('ru', '~^https?://[^\s<>"]+$~', 300);
    $utm = [];
    parse_str($str('u', '~^[^\s<>"]*$~', 400), $q);
    foreach ($q as $k => $v) {
        if (is_string($v) && preg_match('~^(utm_[a-z]+|gclid|yclid|fbclid|ref|from)$~', (string) $k)) {
            $utm[$k] = mb_substr($v, 0, 60);
        }
    }
    $row += ['p' => $path, 'lang' => $lang, 'ref' => $refUrl, 'utm' => $utm ? http_build_query($utm) : '',
        'ua' => Stats::agent($ua), 'sc' => $str('sc', '~^\d{2,5}x\d{2,5}$~', 11), 'n' => max(1, min(9999, (int) ($in['n'] ?? 1)))];
}
if ($events) {
    $row['e'] = $events;
}
$stats->log($row);
http_response_code(204);

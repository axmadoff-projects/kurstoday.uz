<?php
declare(strict_types=1);

// Receives page views and clicks from assets/app.js (navigator.sendBeacon) and adds them to daily counters.
date_default_timezone_set('Asia/Tashkent');
require __DIR__ . '/../app/Stats.php';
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

$path = is_string($in['p'] ?? null) && preg_match('~^/[a-z/]{0,16}$~', $in['p']) ? $in['p'] : '/other';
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

(new Stats($config['storage'] . '/stats'))->record(
    (string) ($_SERVER['REMOTE_ADDR'] ?? ''), $ua, (bool) ($in['v'] ?? false), $path, $lang, $device, $ref, $events
);
http_response_code(204);

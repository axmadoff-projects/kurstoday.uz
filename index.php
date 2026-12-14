<?php
declare(strict_types=1);

require __DIR__ . '/app/Store.php';
require __DIR__ . '/app/View.php';
require __DIR__ . '/app/Site.php';
$config = require __DIR__ . '/app/config.php';
$i18n   = require __DIR__ . '/app/i18n.php';

// Security headers for every public page (404 included). No full CSP: the page has inline data and the map needs workers.
header('Strict-Transport-Security: max-age=31536000');
header("Content-Security-Policy: frame-ancestors 'self'; base-uri 'self'; object-src 'none'; form-action 'self'");
header('X-Frame-Options: SAMEORIGIN');
header('Permissions-Policy: geolocation=(self), camera=(), microphone=(), payment=(), usb=()');

// Currency pages (/usd/, /ru/usd/) are small stubs that set $PAGE_LANG and $PAGE_CCY before including this file.
// Only real pages render; any other path is a 404 (nginx sends unknown paths here).
$reqPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($reqPath === '/sitemap.xml') {
    require __DIR__ . '/sitemap.php';
    exit;
}
if (preg_match('~^/(ru/)?bank(?:/([a-z0-9-]{1,64}))?(/?)$~', $reqPath, $bm)) {
    if ($bm[3] === '') { // canonical URLs end with a slash
        header('Location: ' . $reqPath . '/', true, 301);
        exit;
    }
    $ru = $bm[1] !== '';
    $BANK_SLUG = ($bm[2] ?? '') !== '' ? $bm[2] : null;
    require __DIR__ . '/app/bank.php';
    exit;
}
if (preg_match('~^/(ru/)?informer(/?)$~', $reqPath, $im)) {
    if ($im[2] === '') {
        header('Location: ' . $reqPath . '/', true, 301);
        exit;
    }
    $ru = $im[1] !== '';
    require __DIR__ . '/app/informer.php';
    exit;
}
if (preg_match('~^/(ru/)?arxiv(?:/(\d{4}-\d{2}-\d{2}))?(/?)$~', $reqPath, $am)) {
    if ($am[3] === '') {
        header('Location: ' . $reqPath . '/', true, 301);
        exit;
    }
    $ru = $am[1] !== '';
    $ARC_DATE = ($am[2] ?? '') !== '' ? $am[2] : null;
    require __DIR__ . '/app/archive.php';
    exit;
}
if (preg_match('~^/(ru/)?konverter(?:/(\d{1,5})-(usd|eur|rub))?(/?)$~', $reqPath, $cm)) {
    if ($cm[4] === '') {
        header('Location: ' . $reqPath . '/', true, 301);
        exit;
    }
    $ru = $cm[1] !== '';
    $CV_AMOUNT = ($cm[2] ?? '') !== '' ? (int) $cm[2] : null;
    $CV_CCY = $CV_AMOUNT !== null ? strtoupper($cm[3]) : null;
    require __DIR__ . '/app/convert.php';
    exit;
}
if ($reqPath === '/index.php') {
    header('Location: /', true, 301);
    exit;
}
$base = (($PAGE_LANG ?? '') === 'ru' ? '/ru/' : '/') . (isset($PAGE_CCY) ? strtolower($PAGE_CCY) . '/' : '');
$okPaths = [$base, $base . 'index.php', rtrim($base, '/') ?: '/'];
if (!isset($PAGE_LANG) && !isset($PAGE_CCY)) {
    $okPaths = array_merge($okPaths, ['/ru', '/ru/']); // /ru/ via nginx rewrite to /?lang=ru
}
if (!in_array($reqPath, $okPaths, true)) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex');
    $ru = str_starts_with($reqPath, '/ru/');
    require __DIR__ . '/app/404.php';
    exit;
}
$lang  = ($PAGE_LANG ?? $_GET['lang'] ?? '') === 'ru' ? 'ru' : 'uz';
$pageCcy = isset($PAGE_CCY) && in_array($PAGE_CCY, $config['currencies'], true) ? $PAGE_CCY : null;
$store = new Store($config['storage']);
$config['settings'] = Site::settings($config, $store);
$data = Site::applyOverrides($store->load() ?? [], $store->load('overrides'));
$data['forecast'] = $store->load('forecast') ?? []; // own forecast of tomorrow's CBU rate (cron/cbu-next.php)

$view = new View($lang, $i18n[$lang], $config, $data, $store->load('history') ?? [], $pageCcy);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache'); // always fresh: admin changes and new rates show at once
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

require __DIR__ . '/app/page.php';

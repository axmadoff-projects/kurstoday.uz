<?php
declare(strict_types=1);

require __DIR__ . '/app/Store.php';
require __DIR__ . '/app/View.php';
require __DIR__ . '/app/Site.php';
$config = require __DIR__ . '/app/config.php';
$i18n   = require __DIR__ . '/app/i18n.php';

// Currency pages (/usd/, /ru/usd/) are small stubs that set $PAGE_LANG and $PAGE_CCY before including this file.
$lang  = ($PAGE_LANG ?? $_GET['lang'] ?? '') === 'ru' ? 'ru' : 'uz';
$pageCcy = isset($PAGE_CCY) && in_array($PAGE_CCY, $config['currencies'], true) ? $PAGE_CCY : null;
$store = new Store($config['storage']);
$config['settings'] = Site::settings($config, $store);
$data = Site::applyOverrides($store->load() ?? [], $store->load('overrides'));

$view = new View($lang, $i18n[$lang], $config, $data, $store->load('history') ?? [], $pageCcy);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache'); // always fresh: admin changes and new rates show at once
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

require __DIR__ . '/app/page.php';

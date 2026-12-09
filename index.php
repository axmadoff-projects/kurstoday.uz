<?php
declare(strict_types=1);

require __DIR__ . '/app/Store.php';
require __DIR__ . '/app/View.php';
$config = require __DIR__ . '/app/config.php';
$i18n   = require __DIR__ . '/app/i18n.php';

$lang  = ($_GET['lang'] ?? '') === 'ru' ? 'ru' : 'uz';
$store = new Store($config['storage']);

$view = new View($lang, $i18n[$lang], $config, $store->load(), $store->load('history') ?? []);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: public, max-age=300');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

require __DIR__ . '/app/page.php';

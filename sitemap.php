<?php
/** Dynamic sitemap: lastmod from the last rates check. */
declare(strict_types=1);

require_once __DIR__ . '/app/Store.php';
$config = require __DIR__ . '/app/config.php';
$store = new Store($config['storage']);
$data = $store->load() ?? [];
$site = rtrim($config['site_url'], '/');
$checked = strtotime((string) ($data['checked'] ?? '')) ?: time();
$lastmod = date('c', $checked);
$pages = [['', '1.0', true]];
foreach (['usd', 'eur', 'rub', 'gbp', 'kzt'] as $c) $pages[] = [$c . '/', '0.8', true];
foreach (['about/', 'privacy/'] as $p) $pages[] = [$p, '0.3', false];

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: no-cache');
echo '<?xml version="1.0" encoding="UTF-8"?>', "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">', "\n";
foreach (['/', '/ru/'] as $pre) {
    foreach ($pages as [$path, $prio, $live]) {
        $uz = $site . '/' . $path; $ru = $site . '/ru/' . $path;
        $mod = $live ? $lastmod : date('c', filemtime(__DIR__ . '/app/info.php'));
        echo '  <url><loc>', $site . $pre . $path, '</loc><lastmod>', $mod, '</lastmod><priority>', $prio, '</priority>',
            '<xhtml:link rel="alternate" hreflang="uz" href="', $uz, '"/>',
            '<xhtml:link rel="alternate" hreflang="ru" href="', $ru, '"/>',
            '<xhtml:link rel="alternate" hreflang="x-default" href="', $uz, '"/></url>', "\n";
    }
}
echo "</urlset>\n";

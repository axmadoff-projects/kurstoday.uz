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
$pages[] = ['bank/', '0.7', true];
$pages[] = ['konverter/', '0.7', true];
$pages[] = ['informer/', '0.4', false];
foreach (['USD' => [1, 10, 50, 100, 200, 500, 1000], 'EUR' => [1, 10, 100, 500, 1000], 'RUB' => [100, 1000, 5000, 10000]] as $c => $list) // same as app/convert.php
    foreach ($list as $a) $pages[] = ['konverter/' . $a . '-' . strtolower($c) . '/', '0.6', true];
$slugs = [];
foreach ($data['banks'] ?? [] as $list) foreach ($list as $slug => $_) $slugs[$slug] = true;
ksort($slugs);
foreach (array_keys($slugs) as $slug) if (preg_match('~^[a-z0-9-]{1,64}$~', (string) $slug)) $pages[] = ['bank/' . $slug . '/', '0.6', true];
foreach (['about/', 'privacy/'] as $p) $pages[] = [$p, '0.3', false];
// CBU archive: the list and one page per CBU date (content of a past date does not change).
$arcDays = array_keys(($store->load('cbu_archive') ?? [])['days'] ?? []);
if ($arcDays) {
    $pages[] = ['arxiv/', '0.5', true];
    foreach ($arcDays as $d) if (preg_match('~^\d{4}-\d{2}-\d{2}$~', (string) $d)) $pages[] = ['arxiv/' . $d . '/', '0.4', $d];
}

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: no-cache');
echo '<?xml version="1.0" encoding="UTF-8"?>', "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">', "\n";
foreach (['/', '/ru/'] as $pre) {
    foreach ($pages as [$path, $prio, $live]) {
        $uz = $site . '/' . $path; $ru = $site . '/ru/' . $path;
        $mod = is_string($live) ? $live : ($live ? $lastmod : date('c', filemtime(__DIR__ . '/app/info.php')));
        echo '  <url><loc>', $site . $pre . $path, '</loc><lastmod>', $mod, '</lastmod><priority>', $prio, '</priority>',
            '<xhtml:link rel="alternate" hreflang="uz" href="', $uz, '"/>',
            '<xhtml:link rel="alternate" hreflang="ru" href="', $ru, '"/>',
            '<xhtml:link rel="alternate" hreflang="x-default" href="', $uz, '"/></url>', "\n";
    }
}
echo "</urlset>\n";

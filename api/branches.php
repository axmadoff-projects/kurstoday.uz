<?php
/**
 * GET /api/branches.php
 * Bank branches matched to bank.uz slugs: {"updated": ..., "items": [{slug, name, lat, lon, addr, hours}]}
 */
declare(strict_types=1);

require __DIR__ . '/../app/Store.php';
$config = require __DIR__ . '/../app/config.php';

if (!ini_get('zlib.output_compression')) {
    ob_start('ob_gzhandler'); // nginx does not gzip PHP JSON here: branches shrink ~170 KB -> ~30 KB
}
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=3600');
$data = (new Store($config['storage']))->load('branches') ?? ['updated' => null, 'items' => []];
echo json_encode($data, JSON_UNESCAPED_UNICODE);

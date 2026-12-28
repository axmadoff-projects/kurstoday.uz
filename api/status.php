<?php
/**
 * GET /api/status.php: when data was last refreshed and the last update errors (for monitoring).
 */
declare(strict_types=1);

require __DIR__ . '/../app/Store.php';
$config = require __DIR__ . '/../app/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');
$store = new Store($config['storage']);
$r = $store->load() ?? [];
$b = $store->load('branches') ?? [];
echo json_encode([
    'checked'        => $r['checked'] ?? null,
    'cbu_updated'    => $r['cbu_updated'] ?? null,
    'banks_updated'  => $r['banks_updated'] ?? null,
    'branches'       => count($b['items'] ?? []),
    'branches_updated' => $b['updated'] ?? null,
    'gd'             => function_exists('imagettftext'),
    // Counts only: error texts and per-bank sources are shown in the admin (Система), not to everyone.
    'errors'         => count($r['errors'] ?? []),
    'sites_ok'       => count(array_filter((array) ($r['sites'] ?? []), fn($s) => is_array($s) && ($s['ok'] ?? false))),
    'sites_total'    => count((array) ($r['sites'] ?? [])),
    'cbu_next'       => ($r['cbu_next']['USD']['date'] ?? null),
    'cbu_next_check' => $store->load('cbu_diag'),
    'cbu_backups'    => $r['cbu_mirrors'] ?? null, // filled only while cbu.uz does not answer
    // own forecast of tomorrow's CBU rate (numbers only)
    'forecast'       => (function () use ($store) {
        $f = $store->load('forecast') ?? [];
        return ['day' => $f['day'] ?? null, 'pred' => $f['pred'] ?? null, 'src' => $f['src'] ?? null, 'open' => $f['open'] ?? null, 'wavg' => $f['wavg'] ?? null,
            'bias' => $f['bias'] ?? null, 'days' => count($f['hist'] ?? []), 'diag' => $f['diag'] ?? []];
    })(),
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

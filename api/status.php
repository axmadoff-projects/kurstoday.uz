<?php
/**
 * GET /api/status.php: when data was last refreshed and the last update errors (for monitoring).
 */
declare(strict_types=1);

require __DIR__ . '/../app/Store.php';
$config = require __DIR__ . '/../app/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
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
    'errors'         => $r['errors'] ?? [],
    'last_errors'    => $r['last_errors'] ?? (object) [],
    // Per bank: did its own website give rates on the last run (else bank.uz is used).
    'sites'          => $r['sites'] ?? (object) [],
    'usd_sources'    => array_map(fn($b) => ($b['src'] ?? 'bank.uz') . ' ' . ($b['buy'] ?? '-') . '/' . ($b['sell'] ?? '-'), $r['banks']['USD'] ?? []),
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

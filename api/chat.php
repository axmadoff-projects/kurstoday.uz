<?php
declare(strict_types=1);

// Site support chat widget (assets/chat.js): GET polls new messages, POST sends a visitor message.
date_default_timezone_set('Asia/Tashkent');
require __DIR__ . '/../app/Support.php';
require __DIR__ . '/../app/Stats.php';
$config = require __DIR__ . '/../app/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');

$sup = Support::fromConfig($config);
$out = function (array $d, int $code = 200): never { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; };

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $in = json_decode((string) file_get_contents('php://input', false, null, 0, 8192), true);
    if (!is_array($in) || !Support::validToken($in['t'] ?? null) || !empty($in['hp']) || Stats::isBot((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))) {
        $out(['ok' => false, 'error' => 'bad'], 400);
    }
    $page = is_string($in['p'] ?? null) && preg_match('~^/[a-z0-9/_-]{0,100}$~', $in['p']) ? $in['p'] : '/';
    $r = $sup->visitorSays($in['t'], (string) ($in['x'] ?? ''), [
        'name' => $in['n'] ?? '', 'contact' => $in['c'] ?? '', 'page' => $page, 'lang' => $in['l'] ?? '', 'device' => $in['d'] ?? '',
    ], (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if (is_string($r)) {
        $out(['ok' => false, 'error' => $r], $r === 'slow' ? 429 : 400);
    }
    $out(['ok' => true, 'id' => $r['id'], 'n' => count($r['msgs']), 'sent' => !isset($r['err'])]);
}

$t = $_GET['t'] ?? null;
if (!Support::validToken($t)) {
    $out(['ok' => false, 'error' => 'bad'], 400);
}
$c = $sup->load($t);
$after = max(0, (int) ($_GET['after'] ?? 0));
$out($c ? ['ok' => true, 'id' => $c['id'], 'n' => count($c['msgs']), 'closed' => (bool) $c['closed'], 'msgs' => Support::publicMsgs($c, $after)] : ['ok' => true, 'n' => 0, 'msgs' => []]);

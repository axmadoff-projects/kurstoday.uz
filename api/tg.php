<?php
declare(strict_types=1);

// Telegram webhook for the support bot. Telegram sends the secret set in setWebhook in a header.
date_default_timezone_set('Asia/Tashkent');
require __DIR__ . '/../app/Support.php';
$config = require __DIR__ . '/../app/config.php';

header('Cache-Control: no-store');
$sup = Support::fromConfig($config);
$s = $sup->settings();
$given = (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $s['secret'] === '' || !hash_equals($s['secret'], $given)) {
    http_response_code(403);
    exit;
}
$u = json_decode((string) file_get_contents('php://input', false, null, 0, 262144), true);
if (is_array($u)) {
    try {
        $sup->handleUpdate($u);
    } catch (Throwable $e) {
        error_log('kt support: ' . $e->getMessage());
    }
}
echo 'ok';

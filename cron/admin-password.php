<?php
declare(strict_types=1);

// Sets the admin panel password. Run on the server from the site folder:
//   php8.3 cron/admin-password.php
// The password is typed twice (hidden) and only its hash is stored in storage/admin.json.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$config = require __DIR__ . '/../app/config.php';
$storage = $config['storage'];

function ask(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    $tty = function_exists('posix_isatty') ? posix_isatty(STDIN) : true;
    if ($tty) {
        shell_exec('stty -echo 2>/dev/null');
    }
    $line = fgets(STDIN);
    if ($tty) {
        shell_exec('stty echo 2>/dev/null');
        fwrite(STDOUT, PHP_EOL);
    }
    return rtrim((string) $line, "\r\n");
}

$pw = ask('New admin password (min 10 characters): ');
if (mb_strlen($pw) < 10) {
    fwrite(STDERR, "Too short, nothing changed.\n");
    exit(1);
}
if (ask('Repeat password: ') !== $pw) {
    fwrite(STDERR, "Passwords do not match, nothing changed.\n");
    exit(1);
}
if (!is_dir($storage)) {
    mkdir($storage, 0775, true);
}
$file = $storage . '/admin.json';
file_put_contents($file, json_encode(['hash' => password_hash($pw, PASSWORD_DEFAULT), 'set_at' => date(DATE_ATOM)]), LOCK_EX);
chmod($file, 0600);
// Run as root: hand the file to the site user that owns storage/, so PHP-FPM can read it.
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    chown($file, fileowner($storage));
    chgrp($file, filegroup($storage));
}
echo "Admin password saved. Sign in at {$config['site_url']}/admin/\n";

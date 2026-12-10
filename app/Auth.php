<?php
declare(strict_types=1);

/**
 * Admin sign-in: one password, hashed in storage/admin.json (set on the server with cron/admin-password.php).
 * Sessions live in storage/sessions (not web-readable). Five wrong passwords lock an address for 15 minutes.
 */
final class Auth
{
    private const IDLE = 8 * 3600;
    private const MAX_FAILS = 5;
    private const LOCK = 900;

    public function __construct(private string $storage)
    {
    }

    public function hasPassword(): bool
    {
        return $this->hash() !== '';
    }

    private function hash(): string
    {
        $f = $this->storage . '/admin.json';
        $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
        return is_array($d) ? (string) ($d['hash'] ?? '') : '';
    }

    public function start(): void
    {
        $dir = $this->storage . '/sessions';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            session_save_path($dir);
        }
        session_name('kt_admin');
        session_set_cookie_params([
            'lifetime' => 0, 'path' => '/admin/', 'httponly' => true, 'samesite' => 'Strict',
            'secure' => ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off',
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.gc_maxlifetime', (string) self::IDLE);
        session_start();
    }

    public function loggedIn(): bool
    {
        $ok = ($_SESSION['admin'] ?? false) === true && time() - (int) ($_SESSION['seen'] ?? 0) < self::IDLE;
        if ($ok) {
            $_SESSION['seen'] = time();
        }
        return $ok;
    }

    /** @return true|string true on success, otherwise an error message */
    public function login(string $password, string $ip): bool|string
    {
        $key = substr(hash('sha256', $ip), 0, 16);
        $fails = $this->fails();
        [$n, $since] = $fails[$key] ?? [0, 0];
        if ($n >= self::MAX_FAILS && time() - $since < self::LOCK) {
            return 'Слишком много попыток. Попробуйте через ' . ceil((self::LOCK - (time() - $since)) / 60) . ' мин.';
        }
        $hash = $this->hash();
        if ($hash === '' || !password_verify($password, $hash)) {
            $fails[$key] = [$n + 1, $n ? $since : time()]; // expired entries were already dropped by fails()
            $this->saveFails($fails);
            usleep(400000);
            return 'Неверный пароль.';
        }
        unset($fails[$key]);
        $this->saveFails($fails);
        session_regenerate_id(true);
        $_SESSION = ['admin' => true, 'seen' => time(), 'csrf' => bin2hex(random_bytes(16))];
        return true;
    }

    public function logout(): void
    {
        $_SESSION = [];
        session_destroy();
    }

    public function csrf(): string
    {
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
    }

    public function checkCsrf(?string $token): bool
    {
        return is_string($token) && hash_equals($this->csrf(), $token);
    }

    private function fails(): array
    {
        $f = $this->storage . '/admin_fails.json';
        $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
        return is_array($d) ? array_filter($d, fn($v) => time() - ($v[1] ?? 0) < self::LOCK) : [];
    }

    private function saveFails(array $d): void
    {
        @file_put_contents($this->storage . '/admin_fails.json', json_encode($d), LOCK_EX);
    }
}

<?php
declare(strict_types=1);

/**
 * Privacy-friendly visit counters: one JSON file per day in storage/stats/.
 * No IPs or cookies are stored: a visitor is a short HMAC of IP + browser with a salt that changes daily,
 * so the same person cannot be followed across days.
 */
final class Stats
{
    private const MAX_KEYS = 400;   // per counter map, so junk input cannot grow a file without limit
    public const KEEP_DAYS = 400;
    public const LOG_DAYS = 30;     // the detailed visitor log (with IPs) is kept this long

    public function __construct(private string $dir)
    {
    }

    public static function isBot(string $ua): bool
    {
        return $ua === '' || (bool) preg_match('/bot|crawl|spider|slurp|preview|headless|lighthouse|monitor|curl|wget|python|java\/|go-http|facebookexternalhit|telegrambot/i', $ua);
    }

    /** @param list<string> $events */
    public function record(string $ip, string $ua, bool $view, string $path, string $lang, string $device, string $ref, array $events, ?int $now = null, string $cc = ''): void
    {
        $now ??= time();
        $day = date('Y-m-d', $now);
        $visitor = substr(hash_hmac('sha256', $ip . '|' . $ua, $this->salt($day)), 0, 12);

        $this->update($day, function (array $d) use ($view, $path, $lang, $device, $ref, $events, $visitor, $now, $cc) {
            if ($view) {
                $d['pv'] = ($d['pv'] ?? 0) + 1;
                $this->inc($d, 'pages', $path);
                $this->inc($d, 'lang', $lang);
                $this->inc($d, 'dev', $device);
                $this->inc($d, 'hours', date('G', $now));
                if ($ref !== '') {
                    $this->inc($d, 'ref', $ref);
                }
                $this->inc($d, 'cc', $cc !== '' ? $cc : '??');
                if (!isset($d['uvh'][$visitor]) && count($d['uvh'] ?? []) < 50000) {
                    $d['uvh'][$visitor] = 1;
                    $d['uv'] = count($d['uvh']);
                }
            }
            foreach ($events as $e) {
                $this->inc($d, 'ev', $e);
            }
            return $d;
        });
    }

    private function inc(array &$d, string $map, string $key): void
    {
        if (!isset($d[$map][$key]) && count($d[$map] ?? []) >= self::MAX_KEYS) {
            return;
        }
        $d[$map][$key] = ($d[$map][$key] ?? 0) + 1;
    }

    private function salt(string $day): string
    {
        $file = $this->dir . '/salt.json';
        $s = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($s) || ($s['day'] ?? '') !== $day) {
            $s = ['day' => $day, 'salt' => bin2hex(random_bytes(16))];
            $this->ensureDir();
            file_put_contents($file, json_encode($s), LOCK_EX);
            $this->prune();
        }
        return (string) $s['salt'];
    }

    /** Read-modify-write one day file under an exclusive lock (requests arrive in parallel). */
    private function update(string $day, callable $fn): void
    {
        $this->ensureDir();
        $fh = fopen($this->dir . '/' . $day . '.json', 'c+');
        if (!$fh) {
            return;
        }
        try {
            flock($fh, LOCK_EX);
            $d = json_decode((string) stream_get_contents($fh), true);
            $d = $fn(is_array($d) ? $d : []);
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($d, JSON_UNESCAPED_UNICODE));
            fflush($fh);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    public function day(string $day): array
    {
        $file = $this->dir . '/' . $day . '.json';
        $d = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($d) ? $d : [];
    }

    /** Days from oldest to newest, newest = today. */
    public function range(int $days, ?int $now = null): array
    {
        $now ??= time();
        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = date('Y-m-d', $now - $i * 86400);
            $out[$day] = $this->day($day);
        }
        return $out;
    }

    /** Sum counter maps over several days, biggest first. */
    public static function sum(array $days, string $map, int $limit = 0): array
    {
        $out = [];
        foreach ($days as $d) {
            foreach ($d[$map] ?? [] as $k => $v) {
                $out[$k] = ($out[$k] ?? 0) + $v;
            }
        }
        arsort($out);
        return $limit ? array_slice($out, 0, $limit, true) : $out;
    }

    private function ensureDir(): void
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
    }

    private function prune(): void
    {
        $limit = date('Y-m-d', time() - self::KEEP_DAYS * 86400);
        foreach (glob($this->dir . '/????-??-??.json') ?: [] as $f) {
            if (basename($f, '.json') < $limit) {
                @unlink($f);
            }
        }
        $limit = date('Y-m-d', time() - self::LOG_DAYS * 86400);
        foreach (glob($this->dir . '/visits/????-??-??.jsonl') ?: [] as $f) {
            if (basename($f, '.jsonl') < $limit) {
                @unlink($f);
            }
        }
    }

    /** Most beacons one address may send in RL_WINDOW seconds; more are dropped (stops log flooding). */
    public const RL_MAX = 600; // high on purpose: mobile carriers put many people behind one address
    public const RL_WINDOW = 600;
    /** The detailed log of one day stops growing past this size. */
    public const LOG_MAX_BYTES = 64 * 1024 * 1024;

    /** True while this address is under the beacon limit; counts the call. */
    public function allow(string $ip, ?int $now = null): bool
    {
        $now ??= time();
        $this->ensureDir();
        $fh = @fopen($this->dir . '/ratelimit.json', 'c+');
        if (!$fh) {
            return true;
        }
        try {
            flock($fh, LOCK_EX);
            $d = json_decode((string) stream_get_contents($fh), true);
            $win = intdiv($now, self::RL_WINDOW);
            if (!is_array($d) || ($d['w'] ?? null) !== $win) {
                $d = ['w' => $win, 'c' => []];
            }
            $k = substr(hash('sha256', $ip), 0, 12);
            $n = ($d['c'][$k] ?? 0) + 1;
            if ($n > self::RL_MAX + 1) {
                return false; // already over: no need to write again
            }
            if (count($d['c']) < 100000) {
                $d['c'][$k] = $n;
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($d));
            fflush($fh);
            return $n <= self::RL_MAX;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /** Detailed log: one JSON line per page view or batch of clicks. */
    public function log(array $row, ?int $now = null): void
    {
        $now ??= time();
        $dir = $this->dir . '/visits';
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $file = $dir . '/' . date('Y-m-d', $now) . '.jsonl';
        if (is_file($file) && filesize($file) > self::LOG_MAX_BYTES) {
            return;
        }
        @file_put_contents($file, json_encode(['t' => $now] + $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * Sessions of one day, newest first. A session = one browser tab visit (id made in the page's sessionStorage).
     * @return list<array{sid:string, ip:string, cc:string, start:int, end:int, ua:string, ref:string, utm:string, sc:string, n:int, lang:string, steps:list<array>}>
     */
    public function sessions(string $day): array
    {
        $file = $this->dir . '/visits/' . $day . '.jsonl';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || !is_file($file)) {
            return [];
        }
        $out = [];
        $fh = fopen($file, 'rb');
        while (($line = fgets($fh)) !== false) {
            $r = json_decode($line, true);
            if (!is_array($r)) {
                continue;
            }
            $sid = (string) ($r['s'] ?? '') ?: 'ip:' . ($r['ip'] ?? '');
            $s = &$out[$sid];
            $s ??= ['sid' => $sid, 'ip' => '', 'cc' => '', 'start' => $r['t'], 'end' => $r['t'], 'ua' => '', 'ref' => '', 'utm' => '', 'sc' => '', 'n' => 0, 'lang' => '', 'steps' => []];
            $s['end'] = max($s['end'], $r['t']);
            foreach (['ip', 'cc', 'ua', 'sc', 'lang'] as $k) {
                if ($s[$k] === '' && !empty($r[$k])) {
                    $s[$k] = (string) $r[$k];
                }
            }
            if (($r['k'] ?? '') === 'pv') {
                if ($s['ref'] === '' && !empty($r['ref'])) {
                    $s['ref'] = (string) $r['ref'];
                }
                if ($s['utm'] === '' && !empty($r['utm'])) {
                    $s['utm'] = (string) $r['utm'];
                }
                $s['n'] = max($s['n'], (int) ($r['n'] ?? 0));
                $s['steps'][] = ['t' => $r['t'], 'pv' => (string) ($r['p'] ?? '/')];
            }
            foreach ((array) ($r['e'] ?? []) as $e) {
                $s['steps'][] = ['t' => $r['t'], 'ev' => (string) $e];
            }
            unset($s);
        }
        fclose($fh);
        usort($out, fn($a, $b) => $b['start'] <=> $a['start']);
        return $out;
    }

    /** "Chrome 131 · Windows · ПК" from a User-Agent. */
    public static function agent(string $ua): string
    {
        $b = 'Браузер';
        foreach (['YaBrowser' => 'Яндекс Браузер', 'Edg' => 'Edge', 'OPR' => 'Opera', 'SamsungBrowser' => 'Samsung', 'Firefox' => 'Firefox', 'CriOS' => 'Chrome', 'Chrome' => 'Chrome', 'Version' => 'Safari'] as $k => $name) {
            if (preg_match('~' . $k . '/(\d+)~', $ua, $m)) {
                $b = $name . ' ' . $m[1];
                break;
            }
        }
        if (str_contains($ua, 'Telegram')) {
            $b = 'Telegram (встроенный)';
        } elseif (preg_match('~Instagram|FBAN|FBAV~', $ua)) {
            $b = 'Instagram/Facebook (встроенный)';
        }
        $os = match (true) {
            (bool) preg_match('~iPhone|iPad|iPod~', $ua) => 'iOS',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS X') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'другая ОС',
        };
        $dev = preg_match('~iPad|Tablet~', $ua) ? 'планшет' : (preg_match('~Mobile|iPhone|Android~', $ua) ? 'телефон' : 'ПК');
        return "$b · $os · $dev";
    }
}

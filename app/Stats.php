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

    public function __construct(private string $dir)
    {
    }

    public static function isBot(string $ua): bool
    {
        return $ua === '' || (bool) preg_match('/bot|crawl|spider|slurp|preview|headless|lighthouse|monitor|curl|wget|python|java\/|go-http|facebookexternalhit|telegram/i', $ua);
    }

    /** @param list<string> $events */
    public function record(string $ip, string $ua, bool $view, string $path, string $lang, string $device, string $ref, array $events, ?int $now = null): void
    {
        $now ??= time();
        $day = date('Y-m-d', $now);
        $visitor = substr(hash_hmac('sha256', $ip . '|' . $ua, $this->salt($day)), 0, 12);

        $this->update($day, function (array $d) use ($view, $path, $lang, $device, $ref, $events, $visitor, $now) {
            if ($view) {
                $d['pv'] = ($d['pv'] ?? 0) + 1;
                $this->inc($d, 'pages', $path);
                $this->inc($d, 'lang', $lang);
                $this->inc($d, 'dev', $device);
                $this->inc($d, 'hours', date('G', $now));
                if ($ref !== '') {
                    $this->inc($d, 'ref', $ref);
                }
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
    }
}

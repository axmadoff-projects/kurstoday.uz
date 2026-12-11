<?php
declare(strict_types=1);

/**
 * IndexNow: tells Bing, Yandex and other IndexNow engines which pages changed, so they recrawl them soon.
 * The key is public by design: the engines check it at https://kurstoday.uz/{KEY}.txt (file in the site root).
 * Google does not use IndexNow; it reads the sitemap.
 */
final class IndexNow
{
    public const KEY = '1ef8552cf3512bfbab98b31f6bbbe7dd';
    public const ENDPOINT = 'https://api.indexnow.org/indexnow';

    /** Pages whose content changes every day, in both languages. */
    public static function dailyUrls(string $site, array $currencies, array $bankSlugs, ?string $latestArchive): array
    {
        $paths = ['', 'bank/', 'konverter/', 'arxiv/'];
        foreach ($currencies as $c) $paths[] = strtolower($c) . '/';
        foreach ($bankSlugs as $s) if (preg_match('~^[a-z0-9-]{1,64}$~', (string) $s)) $paths[] = 'bank/' . $s . '/';
        if ($latestArchive !== null) $paths[] = 'arxiv/' . $latestArchive . '/';
        $out = [];
        foreach (['/', '/ru/'] as $pre) foreach ($paths as $p) $out[] = rtrim($site, '/') . $pre . $p;
        return $out;
    }

    /** JSON body for one submission (at most 10 000 URLs). */
    public static function body(string $site, array $urls): string
    {
        $host = (string) parse_url($site, PHP_URL_HOST);
        return json_encode(['host' => $host, 'key' => self::KEY, 'keyLocation' => rtrim($site, '/') . '/' . self::KEY . '.txt',
            'urlList' => array_values(array_slice($urls, 0, 10000))], JSON_UNESCAPED_SLASHES);
    }

    public static function submit(string $site, array $urls, array $config): void
    {
        if (!$urls) return;
        $ch = curl_init(self::ENDPOINT);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => self::body($site, $urls), CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_USERAGENT => $config['user_agent'],
            CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8'],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($code !== 200 && $code !== 202) {
            throw new RuntimeException('IndexNow: HTTP ' . $code . ' ' . mb_substr(trim((string) $body), 0, 120));
        }
    }
}

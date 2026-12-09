<?php
declare(strict_types=1);

final class Http
{
    public static function post(string $url, array $fields, array $config, int $timeout = 150): string
    {
        // Overpass refuses browser-like agents (HTTP 406): introduce ourselves plainly.
        $config = ['http_timeout' => $timeout, 'user_agent' => 'KursToday/1.0 (+https://kurstoday.uz)'] + $config;
        return self::get($url, $config, http_build_query($fields));
    }

    public static function get(string $url, array $config, ?string $postBody = null): string
    {
        $ch = curl_init($url);
        if ($postBody !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $postBody);
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_TIMEOUT        => $config['http_timeout'],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT      => $config['user_agent'],
            CURLOPT_ENCODING       => '',
            CURLOPT_HTTPHEADER     => $postBody !== null ? ['Accept: application/json, */*'] : ['Accept-Language: ru,uz;q=0.9,en;q=0.5'],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($body === false || $code < 200 || $code >= 300) {
            $snippet = is_string($body) ? mb_substr(trim(strip_tags($body)), 0, 120) : '';
            throw new RuntimeException("GET $url failed: HTTP $code $err $snippet");
        }
        return (string) $body;
    }
}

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

    /**
     * GETs several URLs at once. @param array<string,string> $urls key => url
     * @return array<string, string|Throwable> key => body, or the error
     */
    public static function multiGet(array $urls, array $config, int $timeout = 25): array
    {
        $mh = curl_multi_init();
        $handles = [];
        foreach ($urls as $key => $url) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP, // sources and redirects: web only, never file:// etc.
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_MAXREDIRS      => 3,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_CONNECTTIMEOUT => 15,
                // Several .uz sites publish IPv6 addresses that do not answer: go straight to IPv4.
                CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
                CURLOPT_USERAGENT      => $config['user_agent'],
                CURLOPT_ENCODING       => '',
                CURLOPT_HTTPHEADER     => ['Accept: text/html,application/json;q=0.9,*/*;q=0.8', 'Accept-Language: ru,uz;q=0.9,en;q=0.5'],
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$key] = $ch;
        }
        $errors = [];
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
            // curl_error() is empty for multi handles: read each transfer's result here.
            while ($info = curl_multi_info_read($mh)) {
                if ($info['result'] !== CURLE_OK) {
                    $errors[spl_object_id($info['handle'])] = curl_strerror($info['result']);
                }
            }
        } while ($running && $status === CURLM_OK);

        $out = [];
        foreach ($handles as $key => $ch) {
            $body = curl_multi_getcontent($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = $errors[spl_object_id($ch)] ?? curl_error($ch);
            $out[$key] = (is_string($body) && $body !== '' && $code >= 200 && $code < 300)
                ? $body
                : new RuntimeException("HTTP $code $err " . (is_string($body) ? mb_substr(trim(strip_tags($body)), 0, 80) : ''));
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $out;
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
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP, // sources and redirects: web only, never file:// etc.
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_TIMEOUT        => $config['http_timeout'],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4, // .uz IPv6 addresses often do not answer (cbu.uz, 12-28)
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

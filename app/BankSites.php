<?php
declare(strict_types=1);

/**
 * Rates taken straight from the banks' own websites (cash / exchange office rates).
 * Each parser takes the raw response and returns [CCY => ['buy' => ?float, 'sell' => ?float]],
 * so it can be tested without network access. A quote that looks wrong is dropped,
 * and bank.uz stays as the fallback for it.
 */
final class BankSites
{
    /**
     * slug (as on bank.uz) => site settings.
     *  url    page or API to fetch
     *  parse  'text' (generic HTML text parser) or the name of a JSON parser below
     *  order  for 'text': order of the numbers after the currency label:
     *         bs = buy sell, cbs = CBU buy sell, csb = CBU sell buy
     *  labels for 'text': how currencies are labelled when not by code
     */
    public const SITES = [
        'kapitalbank'          => ['name' => 'Kapitalbank', 'url' => 'https://kapitalbank.uz/personal/exchange-rate', 'parse' => 'text', 'order' => 'bs'],
        'nbu'                  => ['name' => 'Национальный банк Узбекистана', 'url' => 'https://nbu.uz/ru/fizicheskim-litsam-kursy-valyut', 'parse' => 'text', 'order' => 'bs'],
        'xalq-bank'            => ['name' => 'Xalq Banki', 'url' => 'https://xb.uz/api/v1/external/client/exchange-rate/last-thirty-day?_f=json&_l=uz', 'parse' => 'xalq'],
        'asaka-bank'           => ['name' => 'Asakabank', 'url' => 'https://back.asakabank.uz/core/v1/currency-list/?page_size=50', 'parse' => 'asaka'],
        'ipoteka-bank'         => ['name' => 'Ipoteka bank', 'url' => 'https://www.ipotekabank.uz/ru/services/currency/', 'parse' => 'text', 'order' => 'bs'],
        'agrobank'             => ['name' => 'Agrobank', 'url' => 'https://agrobank.uz/api/v1/?action=pages&code=ru%2Fperson', 'parse' => 'agro'],
        'hamkorbank'           => ['name' => 'Hamkorbank', 'url' => 'https://api-dbo.hamkorbank.uz/webflow/v1/exchanges', 'parse' => 'hamkor'],
        'ipakyulibank'         => ['name' => 'Ipak Yuli Bank', 'url' => 'https://ipakyulibank.uz/physical/valyuta-ayirboshlash', 'parse' => 'text', 'order' => 'bs',
                                   'labels' => ['USD' => '\$', 'EUR' => '€', 'RUB' => '₽', 'GBP' => '£']],
        'invest-finance-bank'  => ['name' => 'Infinbank', 'url' => 'https://www.infinbank.com/ru/private/exchange-rates/', 'parse' => 'infin'],
        'anor-bank'            => ['name' => 'Anorbank', 'url' => 'https://anorbank.uz/about/exchange-rates/', 'parse' => 'text', 'order' => 'bs'],
        'apexbank'             => ['name' => 'APEXBANK', 'url' => 'https://www.apexbank.uz/about/exchange-rates/', 'parse' => 'text', 'order' => 'bs'],
        'hayot-bank'           => ['name' => 'Hayot Bank', 'url' => 'https://api.hayotbank.uz/api/curr-exchange-rate/get-all?size=2000&search=currExchangeRate.active=true', 'parse' => 'hayot'],
        'universalbank'        => ['name' => 'Universal bank', 'url' => 'https://universalbank.uz/api/currencies/daily?locale=ru', 'parse' => 'universal'],
        'orient-finans-bank'   => ['name' => 'Orient Finans Bank', 'url' => 'https://ofb.uz/kursy-valyut', 'parse' => 'text', 'order' => 'bs'],
        'qishloq-qurilish-bank'=> ['name' => 'BRB', 'url' => 'https://brb.uz/api/currency/compare?type=jismoniy', 'parse' => 'brb'],
        'turonbank'            => ['name' => 'Turon bank', 'url' => 'https://turonbank.uz/uz/services/exchange-rates/', 'parse' => 'text', 'order' => 'bs'],
        'poytaxtbank'          => ['name' => 'Poytaxt bank', 'url' => 'https://poytaxtbank.uz/uz/services/exchange-rates/', 'parse' => 'text', 'order' => 'bs'],
        'ziraat-bank-uzbekistan' => ['name' => 'Ziraat Bank', 'url' => 'https://ziraatbank.uz/umbraco/api/Currency/GetCurrencyUz', 'parse' => 'ziraat'],
        'aloqabank'            => ['name' => 'Aloqabank', 'url' => 'https://aloqabank.uz/uz/services/exchange-rates/', 'parse' => 'text', 'order' => 'bs'],
        'sanoat-qurilish-bank' => ['name' => 'Узпромстройбанк', 'url' => 'https://sqb.uz/api/site-kurs-api/', 'parse' => 'sqb'],
        'savdogar-bank'        => ['name' => 'Garant bank', 'url' => 'https://garantbank.uz/uz', 'parse' => 'text', 'order' => 'cbs'],
        'tenge-bank'           => ['name' => 'Tenge Bank', 'url' => 'https://tengebank.uz/api/exchangerates/tables', 'parse' => 'tenge'],
        'mikrokreditbank'      => ['name' => 'MKBank', 'url' => 'https://mkbank.uz/uz/services/exchange-rates/', 'parse' => 'text', 'order' => 'bs'],
        'uzkdb-bank'           => ['name' => 'KDB Bank Uzbekiston', 'url' => 'https://kdb.uz/uz', 'parse' => 'text', 'order' => 'cbs'],
        'asia-alliance-bank'   => ['name' => 'Asia Alliance Bank', 'url' => 'https://aab.uz/uz/', 'parse' => 'text', 'order' => 'bs'],
        'trastbank'            => ['name' => 'Trastbank', 'url' => 'https://trustbank.uz/uz/services/exchange-rates/', 'parse' => 'text', 'order' => 'bs'],
        'davr-bank'            => ['name' => 'Davr bank', 'url' => 'https://abbdavr-bank.uz/uz/exchange-rate', 'parse' => 'text', 'order' => 'csb'],
        'saderat-bank'         => ['name' => 'Saderat Bank', 'url' => 'https://saderatbank.uz/', 'parse' => 'text', 'order' => 'bs', 'only' => ['USD']],
        // octobank.uz (ravnaq-bank) is behind a bot check: bank.uz only.
    ];

    private const NUMERIC = ['840' => 'USD', '978' => 'EUR', '643' => 'RUB', '826' => 'GBP', '398' => 'KZT'];

    /**
     * Parses one site's response.
     * @param array<string, float> $cbu per-unit CBU rate by currency, used to sanity-check quotes
     * @param string[] $currencies
     * @return array<string, array{buy:?float, sell:?float}>
     */
    public static function parse(string $slug, string $body, array $cbu, array $currencies, ?int $now = null): array
    {
        $site = self::SITES[$slug] ?? throw new InvalidArgumentException("unknown bank $slug");
        $now ??= time();
        if ($site['parse'] === 'text') {
            $raw = self::parseText(self::textOf($body), $currencies, $cbu, $site['order'], $site['labels'] ?? []);
        } elseif ($site['parse'] === 'infin') {
            $raw = self::infin(self::textOf($body), $cbu);
        } else {
            $json = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            $raw = match ($site['parse']) {
                'xalq'      => self::xalq($json, $now),
                'asaka'     => self::rows($json['results'] ?? [], fn($r) => ($r['currency_type'] ?? 0) == 1 ? [str_replace('GRB', 'GBP', (string) $r['short_name']), $r['purchase'], $r['sale']] : null),
                'agro'      => self::agro($json),
                'hamkor'    => self::rows($json['data'] ?? [], fn($r) => ($r['destination_code'] ?? '') === '2' && empty($r['begin_sum_i'])
                                    ? [$r['currency_char'], $r['buying_rate'] / 100, $r['selling_rate'] / 100] : null),
                'hayot'     => self::rows($json['data'] ?? [], fn($r) => ($r['typeId'] ?? 0) == 1 && ($r['type']['category'] ?? '') === 'INDIVIDUAL'
                                    ? [self::NUMERIC[(string) ($r['currency']['code'] ?? '')] ?? '', $r['buy'], $r['sell']] : null),
                'universal' => self::rows($json['items'] ?? [], fn($r) => [self::NUMERIC[(string) ($r['code'] ?? '')] ?? '', $r['buyingRate'], $r['sellingRate']]),
                'brb'       => self::rows($json['data'] ?? [], fn($r) => [$r['code'], $r['buy'] / 100, $r['sell'] / 100]),
                'ziraat'    => self::rows($json['data'] ?? [], fn($r) => [$r['name'], $r['value'], $r['oldValue']]),
                'sqb'       => self::rows($json['data']['offline'] ?? [], fn($r) => [$r['code'], $r['buy'] / 100, $r['sell'] / 100]),
                'tenge'     => self::rows(array_map(null, array_keys($json['personal'][0]['currency'] ?? []), array_values($json['personal'][0]['currency'] ?? [])),
                                    fn($r) => [$r[0], $r[1]['buy'] ?? null, $r[1]['sell'] ?? null]),
                default     => throw new RuntimeException('no parser ' . $site['parse']),
            };
        }
        $out = [];
        // 'only': currencies whose place on the page is known; other numbers there are not quotes (e.g. a converter).
        foreach (isset($site['only']) ? array_intersect($currencies, $site['only']) : $currencies as $ccy) {
            if (isset($raw[$ccy]) && ($q = self::check($raw[$ccy][0], $raw[$ccy][1], $cbu[$ccy] ?? null))) {
                $out[$ccy] = $q;
            }
        }
        return $out;
    }

    /** Fetches every site in parallel. @return array{quotes: array, status: array} */
    public static function fetchAll(array $config, array $cbu): array
    {
        $urls = array_map(fn($s) => $s['url'], self::SITES);
        $quotes = $status = [];
        foreach (Http::multiGet($urls, $config, 45) as $slug => $res) {
            try {
                if ($res instanceof Throwable) {
                    throw $res;
                }
                $q = self::parse($slug, $res, $cbu, $config['currencies']);
                if (!$q) {
                    throw new RuntimeException('no rates found: ' . mb_substr(self::textOf($res), 0, 120));
                }
                $quotes[$slug] = $q;
                $status[$slug] = ['ok' => true, 'ccy' => implode(',', array_keys($q))];
            } catch (Throwable $e) {
                $status[$slug] = ['ok' => false, 'error' => mb_substr($e->getMessage(), 0, 200)];
            }
        }
        return ['quotes' => $quotes, 'status' => $status];
    }

    /** Site quotes replace bank.uz ones; banks missing on bank.uz are added. */
    public static function merge(array $banks, array $quotes): array
    {
        foreach ($quotes as $slug => $list) {
            foreach ($list as $ccy => $q) {
                $name = $banks[$ccy][$slug]['name'] ?? self::SITES[$slug]['name'] ?? $slug;
                $banks[$ccy][$slug] = ['name' => $name, 'buy' => $q['buy'], 'sell' => $q['sell'], 'src' => 'site'];
            }
        }
        return $banks;
    }

    /** Plain text of an HTML page: no scripts or styles, one space between everything. */
    public static function textOf(string $html): string
    {
        $html = preg_replace('~<(script|style|noscript)\b[^>]*>.*?</\1>~is', ' ', $html) ?? '';
        $text = html_entity_decode(preg_replace('~<[^>]+>~', ' ', $html) ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $text) ?? '');
    }

    /**
     * Finds "<label> ... number number [number]" for each currency. The numbers must follow the label
     * before the next currency label. The first occurrence that gives a sane quote wins.
     */
    public static function parseText(string $text, array $currencies, array $cbu, string $order, array $labels = []): array
    {
        $stop = '/\b(?!UZS\b)[A-Z]{3}\b|[$€£₽¥₣]/u';
        $out = [];
        foreach ($currencies as $ccy) {
            $label = $labels[$ccy] ?? '\b' . $ccy . '\b';
            if (!preg_match_all('/' . $label . '/u', $text, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($m[0] as [$hit, $pos]) {
                $seg = mb_strcut($text, $pos + strlen($hit), 300, "UTF-8");
                if (preg_match($stop, $seg, $s, PREG_OFFSET_CAPTURE)) {
                    $seg = substr($seg, 0, $s[0][1]);
                }
                $n = self::numbers($seg, $cbu[$ccy] ?? null);
                [$buy, $sell] = match ($order) {
                    'cbs'   => [$n[1] ?? null, $n[2] ?? null],
                    'csb'   => [$n[2] ?? null, $n[1] ?? null],
                    default => [$n[0] ?? null, $n[1] ?? null],
                };
                if (self::check($buy, $sell, $cbu[$ccy] ?? null)) {
                    $out[$ccy] = [$buy, $sell];
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Numbers in a piece of text: "12 090,00", "12101.96", "12045/12175". Changes such as "+ 20,00" are skipped.
     * Digits split by spaces are one number ("12 090") unless that is far off the CBU rate ("118 143" = 118 and 143).
     * @return float[]
     */
    public static function numbers(string $s, ?float $ref): array
    {
        $out = [];
        preg_match_all('/(?<![\d.,])([+\-−]\s?)?(\d{1,3}(?: \d{3}(?!\d))+(?:[.,]\d+)?|\d+(?:[.,]\d+)?)/u', $s, $m, PREG_SET_ORDER);
        foreach ($m as $x) {
            if ($x[1] !== '') {
                continue;
            }
            $whole = (float) str_replace([' ', ','], ['', '.'], $x[2]);
            if (str_contains($x[2], ' ') && $ref && ($whole < $ref * 0.2 || $whole > $ref * 3)) {
                foreach (explode(' ', $x[2]) as $part) {
                    $out[] = (float) str_replace(',', '.', $part);
                }
                continue;
            }
            $out[] = $whole;
        }
        return $out;
    }

    /** A quote is kept only if it looks like a real one. 0 means "not buying/selling". */
    public static function check(mixed $buy, mixed $sell, ?float $ref): ?array
    {
        $f = fn($v) => is_numeric($v) && (float) $v > 0 ? round((float) $v, 4) : null;
        $buy = $f($buy);
        $sell = $f($sell);
        if ($buy === null && $sell === null) {
            return null;
        }
        if ($buy !== null && $sell !== null && $buy > $sell) {
            return null;
        }
        foreach ([$buy, $sell] as $v) {
            if ($v !== null && $ref && ($v < $ref * 0.3 || $v > $ref * 2)) {
                return null;
            }
        }
        return ['buy' => $buy, 'sell' => $sell];
    }

    /** @return array<string, array{0:mixed, 1:mixed}> */
    private static function rows(array $rows, callable $pick): array
    {
        $out = [];
        foreach ($rows as $r) {
            $p = is_array($r) ? $pick($r) : null;
            if ($p && is_string($p[0]) && $p[0] !== '' && !isset($out[$p[0]])) {
                $out[$p[0]] = [$p[1], $p[2]];
            }
        }
        return $out;
    }

    /** Xalq bank: {"840": {"data": {"09-12-2026": {"buying": .., "selling": ..}, ...}}}; newest day, at most a week old. */
    private static function xalq(array $json, int $now): array
    {
        $out = [];
        foreach ($json as $code => $c) {
            $ccy = self::NUMERIC[(string) $code] ?? null;
            if (!$ccy || empty($c['data']) || !is_array($c['data'])) {
                continue;
            }
            $days = $c['data'];
            uksort($days, fn($a, $b) => strcmp(implode('', array_reverse(explode('-', $b))), implode('', array_reverse(explode('-', $a)))));
            $day = array_key_first($days);
            $t = DateTimeImmutable::createFromFormat('!d-m-Y', (string) $day);
            if (!$t || $t->getTimestamp() < $now - 7 * 86400) {
                continue;
            }
            $out[$ccy] = [$days[$day]['buying'] ?? null, $days[$day]['selling'] ?? null];
        }
        return $out;
    }

    /** Agrobank page JSON: a block of type "currency-rates" with items [{alpha3, buy, sale}]. */
    private static function agro(array $json): array
    {
        $out = [];
        $stack = [$json];
        while ($stack) {
            $node = array_pop($stack);
            if (($node['type'] ?? null) === 'currency-rates' && isset($node['content']['items'])) {
                foreach ($node['content']['items'] as $i) {
                    $out[$i['alpha3'] ?? ''] = [$i['buy'] ?? null, $i['sale'] ?? null];
                }
                return $out;
            }
            foreach ($node as $v) {
                if (is_array($v)) {
                    $stack[] = $v;
                }
            }
        }
        return $out;
    }

    /** Infinbank: a table by columns: "Валюта USD EUR ... Обменный пункт Покупка n n ... Продажа n n ...". */
    private static function infin(string $text, array $cbu): array
    {
        if (!preg_match('/Валюта ((?:[A-Z]{3} )+)Курс ЦБ (.*?) Обменный пункт Покупка (.*?) Продажа (.*?) Приложение/u', $text, $m)) {
            return [];
        }
        $codes = explode(' ', trim($m[1]));
        $buy = self::columnNumbers($m[3], $codes, $cbu);
        $sell = self::columnNumbers($m[4], $codes, $cbu);
        $out = [];
        foreach ($codes as $i => $c) {
            $out[$c] = [$buy[$i] ?? null, $sell[$i] ?? null];
        }
        return $out;
    }

    /** Numbers of a column row in currency order: each grouped number is checked against its own currency. */
    private static function columnNumbers(string $s, array $codes, array $cbu): array
    {
        $tokens = preg_split('/ /', trim($s)) ?: [];
        $out = [];
        $i = 0;
        foreach ($codes as $c) {
            // take the fewest tokens that form a number near this currency's CBU rate ("12 090.00" = 2 tokens)
            $val = null;
            for ($k = 1; $k <= 3 && $i + $k <= count($tokens); $k++) {
                $str = implode('', array_slice($tokens, $i, $k));
                if ($str === '-') {
                    $val = 0.0;
                    break;
                }
                $v = (float) str_replace(',', '.', $str);
                if (!isset($cbu[$c]) || ($v >= $cbu[$c] * 0.3 && $v <= $cbu[$c] * 2) || !preg_match('/^\d{3}([.,]\d+)?$/', $tokens[$i + $k] ?? '')) {
                    $val = $v;
                    break;
                }
            }
            $out[] = $val;
            $i += $k;
        }
        return $out;
    }
}

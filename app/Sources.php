<?php
declare(strict_types=1);

/**
 * Parsers for rate sources. Each parser takes raw text and returns plain arrays,
 * so they can be tested without network access.
 */
final class Sources
{
    /**
     * Central Bank of Uzbekistan JSON (cbu.uz/uz/arkhiv-kursov-valyut/json/).
     * @return array<string, array{code:string, nominal:int, rate:float, diff:float, date:string, name_ru:string, name_uz:string}>
     */
    public static function parseCbu(string $json): array
    {
        $rows = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($rows) || $rows === []) {
            throw new RuntimeException('CBU: empty response');
        }
        $out = [];
        foreach ($rows as $r) {
            if (empty($r['Ccy']) || !isset($r['Rate'])) {
                continue;
            }
            $date = DateTimeImmutable::createFromFormat('!d.m.Y', (string) ($r['Date'] ?? ''));
            $out[$r['Ccy']] = [
                'code'    => (string) $r['Ccy'],
                'nominal' => (int) ($r['Nominal'] ?? 1),
                'rate'    => (float) $r['Rate'],
                'diff'    => (float) ($r['Diff'] ?? 0),
                'date'    => $date ? $date->format('Y-m-d') : '',
                'name_ru' => (string) ($r['CcyNm_RU'] ?? $r['Ccy']),
                'name_uz' => (string) ($r['CcyNm_UZ'] ?? $r['Ccy']),
            ];
        }
        if (!isset($out['USD'])) {
            throw new RuntimeException('CBU: USD missing in response');
        }
        return $out;
    }

    /**
     * Backup sources for the CBU rate when cbu.uz does not answer. A row is accepted only if rate - change equals
     * the CBU rate we already have, so a stale or broken page cannot pass. $cur = parseCbu() of the current rate.
     */
    public static function parseCbuMirror(string $source, string $html, array $cur): array
    {
        $num = fn(string $s): float => (float) str_replace(',', '.', preg_replace('~[^\d.,+-]~u', '', str_replace('&nbsp;', '', $s)));
        $rows = []; // [date, code, rate, change]
        if ($source === 'uzrates.uz' && preg_match('~class="cb-date">\s*(\d{2}-\d{2}-\d{4})\s*<(.*?)</table>~s', $html, $m)) {
            $date = DateTimeImmutable::createFromFormat('!d-m-Y', $m[1])->format('Y-m-d');
            preg_match_all('~<td[^>]*>([A-Z]{3})</td>\s*<td>([\d.]+)</td>\s*<td[^>]*>([+-]?[\d.]+)</td>~', $m[2], $all, PREG_SET_ORDER);
            foreach ($all as [, $code, $rate, $diff]) $rows[] = [$date, $code, $num($rate), $num($diff)];
        }
        if ($source === 'goldenpages.uz' && preg_match('~<thead>(?:(?!</thead>).)*?1 USD(.*?)</table>~s', $html, $m)) {
            preg_match_all('~>1 ([A-Z]{3})<~', '>1 USD<' . $m[1], $codes); // column order comes from the header
            preg_match_all('~<tr[^>]*>(.*?)</tr>~s', $m[1], $trs);
            foreach ($trs[1] as $tr) {
                if (!preg_match('~(\d{2}\.\d{2}\.\d{4})~', $tr, $d)) continue;
                $date = DateTimeImmutable::createFromFormat('!d.m.Y', $d[1])->format('Y-m-d');
                preg_match_all('~<span class="text-nowrap">([^<]+)</span>\s*<span[^>]*>\s*([+-]?[^<]+?)\s*</span>~', $tr, $v, PREG_SET_ORDER);
                foreach ($v as $i => [, $rate, $diff]) if (isset($codes[1][$i])) $rows[] = [$date, $codes[1][$i], $num($rate), $num($diff)];
            }
        }
        if ($source === 'spot.uz' && preg_match('~<time datetime="(\d{4})-(\d{2})-\d{2}".*?<table class="exchange-rates quick-rates"(.*?)</table>~s', $html, $m)) {
            $months = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
            $dates = []; // columns "Сегодня, D месяца" and "Завтра, D месяца"
            preg_match_all('~(?:Сегодня|Завтра),\s*(\d{1,2})\s+([а-я]+)~u', $m[3], $h, PREG_SET_ORDER);
            foreach ($h as [, $day, $mon]) {
                $n = array_search($mon, $months, true) + 1;
                $dates[] = sprintf('%04d-%02d-%02d', (int) $m[1] + ($n < (int) $m[2] ? 1 : 0), $n, $day);
            }
            preg_match_all('~<tr[^>]*>(.*?)</tr>~s', $m[3], $trs);
            foreach ($trs[1] as $tr) {
                if (!preg_match('~itemprop="currency"\s*>\s*([A-Z]{3})~', $tr, $c)) continue;
                $text = preg_replace('~<td class="(?:currency-name|rate-chart)".*?</td>~s', '', $tr);
                $text = str_replace(['&nbsp;', "\u{00A0}"], ' ', trim(strip_tags(str_replace('</', ' | </', $text))));
                preg_match_all('~(\d[\d ]*,\d+)[\s|]*([+-−]\s?[\d ]*\d(?:,\d+)?)~u', $text, $pairs, PREG_SET_ORDER);
                foreach ($pairs as $i => [, $rate, $diff]) if (isset($dates[$i])) $rows[] = [$dates[$i], $c[1], $num($rate), $num(str_replace('−', '-', $diff))];
            }
        }
        if (!$rows) {
            throw new RuntimeException('rate table not found');
        }
        $out = [];
        foreach ($rows as [$date, $code, $rate, $diff]) {
            $c = $cur[$code] ?? null;
            if ($c && $date > $c['date'] && $date > ($out[$code]['date'] ?? '') && abs($rate - $diff - $c['rate']) < 0.01) {
                $out[$code] = ['rate' => $rate, 'diff' => $diff, 'date' => $date] + $c;
            }
        }
        if (!isset($out['USD'])) {
            throw new RuntimeException('no new USD rate (page: ' . max(array_column($rows, 0)) . ')');
        }
        return $out;
    }

    /**
     * Last resort: the exchange's weighted average of a session equals the CBU rate of the next working day (USD only).
     * shortcut: "next working day" skips weekends only; around public holidays the date is wrong, add a holiday list if it bites.
     */
    public static function parseExchangeMirror(array $trades, array $cur): array
    {
        $usd = $cur['USD'];
        $day = array_key_first($trades);
        if ($day === null || $day < $usd['date'] || abs($trades[$day] - $usd['rate']) / $usd['rate'] > 0.02) {
            throw new RuntimeException('no new session (archive: ' . ($day ?? 'empty') . ')');
        }
        $next = new DateTimeImmutable($day);
        do { $next = $next->modify('+1 day'); } while ((int) $next->format('N') > 5);
        return ['USD' => ['rate' => (float) $trades[$day], 'diff' => round($trades[$day] - $usd['rate'], 2), 'date' => $next->format('Y-m-d')] + $usd];
    }

    /**
     * Asks every backup source at once and takes the first usable one in the listed order.
     * @return array{0: ?array, 1: array<string,string>} rates (or null) and what each source said
     */
    public static function cbuMirrors(array $config, array $cur, DateTimeImmutable $local): array
    {
        require_once __DIR__ . '/Forecast.php';
        $urls = $config['sources']['cbu_mirrors'];
        $pages = Http::multiGet($urls + ['uzrvb.uz' => Forecast::ARCHIVE], $config, 20);
        $found = null;
        $log = [];
        foreach ($pages as $name => $page) {
            try {
                if ($page instanceof Throwable) throw $page;
                if ($name === 'uzrvb.uz') {
                    $rates = self::parseExchangeMirror(Forecast::parseArchive($page), $cur);
                    // only after the CBU and the full sources have had their chance: this one has no EUR/RUB
                    if ($local->format('H:i') < '18:30') throw new RuntimeException('waiting until 18:30: ' . $rates['USD']['rate']);
                } else {
                    $rates = self::parseCbuMirror($name, $page, $cur);
                }
                $log[$name] = 'ok ' . $rates['USD']['date'] . ' ' . $rates['USD']['rate'];
                $found ??= $rates;
            } catch (Throwable $e) {
                $log[$name] = mb_substr($e->getMessage(), 0, 120);
            }
        }
        return [$found, $log];
    }

    /**
     * bank.uz/currency: per currency a "#best_XXX" pane with a buy list
     * (.bc-inner-block-left) and a sell list (.bc-inner-blocks-right).
     * @param string[] $currencies
     * @return array<string, array<string, array{name:string, buy:?float, sell:?float}>>  [CCY][bankSlug]
     */
    public static function parseBankUz(string $html, array $currencies): array
    {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        $xp = new DOMXPath($doc);

        $out = [];
        foreach ($currencies as $ccy) {
            $pane = $xp->query('//div[@id="best_' . $ccy . '"]')->item(0);
            if (!$pane) {
                continue;
            }
            $banks = [];
            $sides = [
                'buy'  => './/div[contains(concat(" ", normalize-space(@class), " "), " bc-inner-block-left ")]',
                'sell' => './/div[contains(concat(" ", normalize-space(@class), " "), " bc-inner-blocks-right ")]',
            ];
            foreach ($sides as $side => $q) {
                $block = $xp->query($q, $pane)->item(0);
                if (!$block) {
                    continue;
                }
                $items = $xp->query('.//div[contains(concat(" ", normalize-space(@class), " "), " bc-inner-block-left-texts ")]', $block);
                foreach ($items as $item) {
                    $a = $xp->query('.//a', $item)->item(0);
                    $price = $xp->query('.//span[contains(@class, "green-date")]', $item)->item(0);
                    if (!$a || !$price) {
                        continue;
                    }
                    $href = (string) $a->getAttribute('href');
                    $slug = trim((string) preg_replace('~^.*/bank/~', '', $href), '/');
                    $name = trim(preg_replace('/\s+/u', ' ', $a->textContent));
                    $value = self::parseNumber($price->textContent);
                    if ($slug === '' || $value === null) {
                        continue;
                    }
                    $banks[$slug] ??= ['name' => $name, 'buy' => null, 'sell' => null];
                    $banks[$slug][$side] = $value;
                }
            }
            if ($banks) {
                $out[$ccy] = $banks;
            }
        }
        if (!isset($out['USD'])) {
            throw new RuntimeException('bank.uz: USD table not found (markup changed?)');
        }
        return $out;
    }

    /**
     * Adds one day of CBU rates to history and trims it.
     * History shape: ['YYYY-MM-DD' => ['USD' => 12101.96, ...]] per 1 unit of currency.
     * @param string[] $currencies
     */
    public static function addHistory(array $history, array $cbu, array $currencies, int $keepDays): array
    {
        foreach ($cbu as $c) {
            if ($c['date'] === '' || !in_array($c['code'], $currencies, true)) {
                continue;
            }
            $history[$c['date']][$c['code']] = round($c['rate'] / max(1, $c['nominal']), 4);
        }
        ksort($history);
        return array_slice($history, -$keepDays, null, true);
    }

    /**
     * Appends bank quotes to their history when they changed since the last record.
     * Shape: [CCY][slug] => list of [unixTime, buy, sell]. Records older than $keepSeconds are dropped,
     * except the newest of them, which stays as the starting value of the window.
     */
    /**
     * Per currency: banks whose sell / buy quote is now higher or lower than at midnight.
     * @return array<string, array{sell_up:list<string>, sell_down:list<string>, buy_up:list<string>, buy_down:list<string>}>
     */
    public static function dayMoves(array $hist, int $midnight): array
    {
        $out = [];
        foreach ($hist as $ccy => $list) {
            $m = ['sell_up' => [], 'sell_down' => [], 'buy_up' => [], 'buy_down' => []];
            foreach ($list as $slug => $rows) {
                $base = null;
                foreach ($rows as $r) { if ($r[0] < $midnight) $base = $r; }
                $last = $rows[count($rows) - 1] ?? null;
                if (!$base || !$last || $last[0] < $midnight) continue;
                foreach ([2 => 'sell', 1 => 'buy'] as $i => $k) {
                    if ($base[$i] === null || $last[$i] === null || (float) $base[$i] === (float) $last[$i]) continue;
                    $m[$k . ((float) $last[$i] > (float) $base[$i] ? '_up' : '_down')][] = (string) $slug;
                }
            }
            $out[$ccy] = $m;
        }
        return $out;
    }

    public static function addBankSnapshot(array $hist, array $banks, int $now, int $keepSeconds): array
    {
        foreach ($banks as $ccy => $list) {
            foreach ($list as $slug => $b) {
                $buy = isset($b['buy']) ? (float) $b['buy'] : null;
                $sell = isset($b['sell']) ? (float) $b['sell'] : null;
                $rows = $hist[$ccy][$slug] ?? [];
                $last = $rows ? $rows[count($rows) - 1] : null;
                // Stored values come back from JSON as int or float: compare as floats.
                $f = fn($v) => $v === null ? null : (float) $v;
                if (!$last || $f($last[1]) !== $buy || $f($last[2]) !== $sell) {
                    $rows[] = [$now, $buy, $sell];
                }
                $hist[$ccy][$slug] = $rows;
            }
        }
        $from = $now - $keepSeconds;
        foreach ($hist as $ccy => $list) {
            foreach ($list as $slug => $rows) {
                $old = array_values(array_filter($rows, fn($r) => $r[0] < $from));
                $new = array_values(array_filter($rows, fn($r) => $r[0] >= $from));
                if ($old) {
                    array_unshift($new, $old[count($old) - 1]);
                }
                if (!$new) {
                    unset($hist[$ccy][$slug]);
                    continue;
                }
                $hist[$ccy][$slug] = $new;
            }
        }
        return $hist;
    }

    public static function parseNumber(string $s): ?float
    {
        // "12 070 сум", "152,50 сум", "12 070.5"
        $s = preg_replace('/[^\d,.]/u', '', $s) ?? '';
        $s = str_replace(',', '.', $s);
        if ($s === '' || !is_numeric($s)) {
            return null;
        }
        $v = (float) $s;
        return $v > 0 ? $v : null;
    }

    /**
     * CBU archive for the /arxiv/ pages: every currency of every CBU date.
     * Shape: ['names' => [CCY => [uz, ru]], 'days' => [Y-m-d => [CCY => [rate, nominal]]], 'asked' => [Y-m-d => 1]].
     */
    public static function addArchive(array $arc, array $rates, int $keepDays, ?string $today = null): array
    {
        $arc += ['names' => [], 'days' => [], 'asked' => []];
        foreach ($rates as $c) {
            if (($c['date'] ?? '') === '' || ($today !== null && $c['date'] > $today)) {
                continue; // no date, or a future (tomorrow's) rate
            }
            $arc['days'][$c['date']][$c['code']] = [$c['rate'], $c['nominal']];
            $arc['names'][$c['code']] = [$c['name_uz'], $c['name_ru']];
        }
        ksort($arc['days']);
        $arc['days'] = array_slice($arc['days'], -$keepDays, null, true);
        $oldest = array_key_first($arc['days']) ?? '';
        $arc['asked'] = array_filter($arc['asked'], fn($d) => $d >= $oldest, ARRAY_FILTER_USE_KEY);
        return $arc;
    }

    /**
     * Each bank's last quote at or before $endTs, from bank_history rows [[ts, buy, sell], ...] of one currency.
     * Banks with no record by then are left out.
     * @return array<string, array{0: ?float, 1: ?float}>
     */
    public static function closeAt(array $hist, int $endTs): array
    {
        $out = [];
        foreach ($hist as $slug => $rows) {
            $last = null;
            foreach ($rows as $r) {
                if ((int) $r[0] > $endTs) {
                    break;
                }
                $last = $r;
            }
            if ($last !== null) {
                $out[(string) $slug] = [$last[1] !== null ? (float) $last[1] : null, $last[2] !== null ? (float) $last[2] : null];
            }
        }
        return $out;
    }
}

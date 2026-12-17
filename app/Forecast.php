<?php
declare(strict_types=1);

/**
 * Own forecast of tomorrow's CBU dollar rate.
 *
 * The CBU sets tomorrow's official rate from today's trades on the currency exchange (UzRVB / UZCE):
 * the exchange's weighted average for day D equals the CBU rate for D+1 (checked: 11.12.2026 exchange
 * 12172.12 = CBU for 12.12). So:
 *  - in the morning the exchange shows its opening-auction rate: forecast = opening rate + learned correction
 *    (median of "weighted average − opening rate" over past days, once there are 3 or more of them);
 *  - after the session the archive has today's weighted average: forecast = that value (practically exact).
 * State: storage/forecast.json.
 */
final class Forecast
{
    public const MARKET = 'https://www.uzrvb.uz/rynki-i-torgi/valyutnyj-rynok/';
    public const AUCTION = 'https://cabinet.uzrvb.uz/api/call_auction'; // JSON the exchange page loads: {data:{day,symbol,price,...}}
    public const ARCHIVE = 'https://www.uzrvb.uz/rynki-i-torgi/arhiv-kursov/';

    /** Opening-auction USD rate from the exchange's page ("Курс аукциона открытия на УзРВБ: 1 USD = 12 184.50 UZS"). */
    public static function parseOpen(string $html): ?float
    {
        $text = self::text($html);
        if (!preg_match('/аукцион\w*\s+открыти\w*.{0,120}?1\s*USD\s*=\s*([0-9][0-9\s\x{00A0}]*[.,]?[0-9]*)/isu', $text, $m)) {
            return null;
        }
        return self::num($m[1]);
    }

    /** Opening auction from the exchange's JSON: [Y-m-d, rate] or null. {"data":{"day":"14.12.2026","symbol":"USD/UZS","price":"12 193,33"}} */
    public static function parseAuction(string $json): ?array
    {
        $d = json_decode($json, true)['data'] ?? null;
        if (!is_array($d) || ($d['symbol'] ?? '') !== 'USD/UZS' || !preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', (string) ($d['day'] ?? ''), $m)) return null;
        $v = self::num((string) ($d['price'] ?? ''));
        return $v ? [$m[3] . '-' . $m[2] . '-' . $m[1], $v] : null;
    }

    /** Snippet after the opening-auction label, digits and letters only (diagnostics in status.php). */
    public static function openSnippet(string $html): string
    {
        $text = self::text($html);
        $p = mb_stripos($text, 'аукциона открытия');
        if ($p === false) return '';
        return trim((string) preg_replace('/[^\p{L}\p{N}\s.,=:]/u', '', mb_substr($text, $p, 90)));
    }

    /** USD rows of the exchange's rate archive: 'Y-m-d' => weighted average, newest first. */
    public static function parseArchive(string $html): array
    {
        $text = self::text($html);
        preg_match_all('/(\d{2})\.(\d{2})\.(\d{4})\s+USD\s+(\d{4,6}(?:[.,]\d{1,4})?)\s/u', $text, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $r) {
            $d = $r[3] . '-' . $r[2] . '-' . $r[1];
            if (!isset($out[$d])) $out[$d] = self::num($r[4]);
        }
        return $out;
    }

    /** Where the page might load the opening rate from (script files and URLs mentioning rates), diagnostics only. */
    public static function hints(string $html): array
    {
        preg_match_all('#(?:src|href|url|fetch|get|post)\s*[=(:]\s*["\']([^"\'\s<>]{4,160})["\']#i', $html, $m);
        $out = [];
        foreach (array_unique($m[1]) as $u) {
            if (preg_match('/\.(css|png|jpe?g|svg|ico|woff2?)(\?|$)/i', $u) || !preg_match('/\.js|api|ajax|json|kurs|rate|auction|currency|valyut/i', $u)) continue;
            $out[] = mb_substr((string) preg_replace('/[^\w\/.:?=&%-]/', '', $u), 0, 120);
            if (count($out) >= 12) break;
        }
        return $out;
    }

    private static function text(string $html): string
    {
        $html = (string) preg_replace('#<(script|style)\b.*?</\1>#is', ' ', $html);
        $t = html_entity_decode(strip_tags((string) preg_replace('/<[^>]+>/', ' $0 ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return (string) preg_replace('/\s+/u', ' ', $t);
    }

    private static function num(string $s): ?float
    {
        $s = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], trim($s));
        return is_numeric($s) ? (float) $s : null;
    }

    /**
     * Fallback forecast without exchange data. Backtested on 83 CBU days (12-2026): mean abs error 22.8 sum vs 24.4 for
     * "no change", direction right 62% of days. $series = recent official USD rates, oldest first, ending with today's.
     */
    public static function model(float $cbu, array $series, ?float $mid, ?float $midAm): ?float
    {
        $u = [];
        foreach ($series as $x) { $x = (float) $x; if (!$u || abs(end($u) - $x) > 0.001) $u[] = $x; } // weekends repeat the rate
        $series = $u;
        if (count($series) < 6) return null;
        $c = [];
        for ($i = 1; $i < count($series); $i++) $c[] = $series[$i] - $series[$i - 1];
        $last = end($c);
        $c5 = array_slice($c, -5);
        $d = 0.6 * $last + 0.4 * array_sum($c5) / count($c5);
        if ($mid !== null && $midAm !== null) $d += 0.5 * ($mid - $midAm); // banks repricing during the day
        return round($cbu + $d, 2);
    }

    /**
     * Daytime correction: when banks move their mid rate strongly after 10:00, the exchange usually moves more
     * (12-17: banks −8 by 13:00, session result −33 vs the opening). null when the move is small.
     * shortcut: factor 3 fitted on one day (12-17), refit once there are ~10 days of open/wavg/bank-move data.
     */
    public static function intraday(float $open, ?float $mid, ?float $midAm): ?float
    {
        if ($mid === null || $midAm === null || abs($mid - $midAm) < 5) return null;
        return round($open + 3 * ($mid - $midAm), 2);
    }

    /** Median of (weighted average − opening rate) over past days; 0 until there are 3 such days. */
    public static function bias(array $hist): float
    {
        $d = [];
        foreach ($hist as $h) {
            if (isset($h['open'], $h['wavg'])) $d[] = $h['wavg'] - $h['open'];
        }
        if (count($d) < 3) return 0.0;
        sort($d);
        $n = count($d);
        return round($n % 2 ? $d[intdiv($n, 2)] : ($d[$n / 2 - 1] + $d[$n / 2]) / 2, 2);
    }

    /**
     * One step, from cron every 5 minutes. $fetch(url): string. $cbu = today's official USD rate (for sanity checks).
     * Returns the new state (also saved).
     */
    public static function run(Store $store, callable $fetch, ?float $cbu, ?int $now = null, array $series = [], ?float $mid = null): array
    {
        $now ??= time();
        $local = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('Asia/Tashkent'));
        $day = $local->format('Y-m-d');
        $hm = $local->format('H:i');
        $st = ($store->load('forecast') ?? []) + ['day' => '', 'hist' => [], 'diag' => []];
        if ($st['day'] !== $day) {
            $st = ['day' => $day, 'hist' => array_slice($st['hist'], -60), 'diag' => $st['diag'], 'prev_open' => $st['open']['v'] ?? ($st['prev_open'] ?? null)];
        }
        $weekday = (int) $local->format('N') <= 5;
        $plausible = fn(?float $v) => $v !== null && $v > 0 && (!$cbu || abs($v - $cbu) / $cbu < 0.02);

        // Morning: opening auction, every 5 minutes from 10:00 until found.
        if ($hm >= '10:00' && $hm < '18:00' && empty($st['open']) && ($weekday || $now - (int) ($st['open_try'] ?? 0) >= 900)) {
            $st['open_try'] = $now; // weekends: once an hour, diagnostics only
            try {
                // The exchange's own JSON carries the auction date: exact and fresh.
                try {
                    $a = self::parseAuction($fetch(self::AUCTION));
                    $st['diag']['auction'] = $a ? implode(' ', $a) : 'no data';
                    if ($a && $a[0] === $day && $plausible($a[1])) { // dated: valid on any trading day, Saturdays included
                        $st['open'] = ['v' => (float) $a[1], 'at' => $local->format('H:i')];
                    }
                } catch (Throwable $e) {
                    $st['diag']['auction'] = mb_substr($e->getMessage(), 0, 120);
                }
                if (!empty($st['open'])) throw new RuntimeException('done');
                $html = $fetch(self::MARKET);
                $v = self::parseOpen($html);
                $st['diag']['open_snip'] = self::openSnippet($html);
                $st['diag']['open_at'] = $local->format(DATE_ATOM);
                $st['diag']['open_err'] = $v === null ? 'not found' : '';
                if ($v === null) $st['diag']['open_urls'] = self::hints($html);
                // The page may still show yesterday's value right after 10:00: take an unchanged value only from 11:30.
                $prev = isset($st['prev_open']) ? (float) $st['prev_open'] : null;
                $fresh = $v !== null && ($prev === null || abs($v - $prev) >= 0.005 || $hm >= '11:30');
                if ($weekday && $plausible($v) && $fresh) {
                    $st['open'] = ['v' => (float) $v, 'at' => $local->format('H:i')];
                }
            } catch (Throwable $e) {
                if ($e->getMessage() !== 'done') $st['diag']['open_err'] = mb_substr($e->getMessage(), 0, 120);
            }
        }
        // Afternoon: the archive gets today's weighted average after the session (checked every 15 minutes).
        if ($hm >= '11:00' && empty($st['wavg']) && $now - (int) ($st['arch_at'] ?? 0) >= ($weekday ? 900 : 3600)) {
            $st['arch_at'] = $now;
            try {
                $rows = self::parseArchive($fetch(self::ARCHIVE));
                $st['diag']['arch_last'] = array_key_first($rows) ?? '';
                $st['diag']['arch_err'] = $rows ? '' : 'no rows';
                if (isset($rows[$day]) && $plausible($rows[$day])) {
                    $st['wavg'] = ['v' => (float) $rows[$day], 'at' => $local->format('H:i')];
                }
            } catch (Throwable $e) {
                $st['diag']['arch_err'] = mb_substr($e->getMessage(), 0, 120);
            }
        }
        // Market model (always available on trading days): recent CBU momentum + how banks moved since the morning.
        if ($weekday && $hm >= '10:00' && $mid !== null && empty($st['mid_am'])) $st['mid_am'] = $mid;
        $st['model'] = ($weekday && $cbu) ? self::model($cbu, $series, $mid, $st['mid_am'] ?? null) : null;
        // Remember the day's pair for the correction (only when both are known).
        if (!empty($st['open']) && !empty($st['wavg'])) {
            $st['hist'] = array_values(array_filter($st['hist'], fn($h) => ($h['day'] ?? '') !== $day));
            $st['hist'][] = ['day' => $day, 'open' => $st['open']['v'], 'wavg' => $st['wavg']['v']];
        }
        $st['bias'] = self::bias(array_filter($st['hist'], fn($h) => ($h['day'] ?? '') !== $day));
        if (!empty($st['wavg'])) {
            $st['pred'] = (float) $st['wavg']['v'];
            $st['src'] = 'wavg';
        } elseif (!empty($st['open']) && $hm >= '12:00' && ($day_ = self::intraday((float) $st['open']['v'], $mid, $st['mid_am'] ?? null)) !== null) {
            $st['pred'] = $day_;
            $st['src'] = 'day';
        } elseif (!empty($st['open'])) {
            $st['pred'] = round($st['open']['v'] + $st['bias'], 2);
            $st['src'] = 'open';
        } elseif (!empty($st['model']) && $hm >= '10:00') {
            $st['pred'] = $st['model'];
            $st['src'] = 'model';
        } else {
            unset($st['pred'], $st['src']);
        }
        $store->save($st, 'forecast');
        return $st;
    }
}

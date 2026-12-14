<?php
declare(strict_types=1);

final class View
{
    public function __construct(
        public string $lang,
        public array $t,
        public array $config,
        public ?array $data,
        public array $history = [],
        public ?string $pageCcy = null,
    ) {
    }

    public function e(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Translation with {placeholders}. */
    public function tr(string $key, array $vars = []): string
    {
        $s = $this->t[$key] ?? $key;
        foreach ($vars as $k => $v) {
            if (is_array($v)) continue;
            $s = str_replace('{' . $k . '}', (string) $v, $s);
        }
        return $s;
    }

    public function num(?float $v, int $dec = 0): string
    {
        if ($v === null) {
            return '—';
        }
        // Narrow no-break space as thousands separator.
        return number_format($v, $dec, ',', "\u{00A0}");
    }

    public function rate(float $v): string
    {
        return $this->num($v, fmod($v, 1.0) == 0.0 ? 0 : 2);
    }

    /** Page URL; $ccy = currency page, '' = home, null = the current page. */
    public function url(string $lang, ?string $ccy = null): string
    {
        $ccy = $ccy ?? $this->pageCcy;
        return ($lang === 'ru' ? '/ru/' : '/') . ($ccy ? strtolower($ccy) . '/' : '');
    }

    /** Title, description and h1, specific to a currency page when there is one. */
    public function meta(string $key): string
    {
        if ($this->pageCcy && isset($this->t['ccy_' . $key])) {
            $out = $this->tr('ccy_' . $key, [
                'name' => $this->t['ccy_names'][$this->pageCcy] ?? $this->pageCcy,
                'gen'  => $this->t['ccy_gen'][$this->pageCcy] ?? $this->pageCcy,
            ] + $this->metaVars());
            // Titles over 60 characters get cut in Google: drop the tail after the colon (long currency names).
            if ($key === 'title' && mb_strlen($out) > 60) {
                $out = preg_replace('/: [^|]+ \|/u', ' |', $out);
            }
            return $out;
        }
        return $this->tr($key, $this->metaVars());
    }

    /** {date} (today, Tashkent) and {n} (bank count) for titles and descriptions. */
    private function metaVars(): array
    {
        $day = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tashkent')))->format('Y-m-d');
        $long = $this->dateLong($day);
        return ['date' => preg_replace('/,? \d{4}$/', '', $long), 'n' => (string) $this->bankCount()];
    }

    public function dateLong(string $iso): string
    {
        $d = new DateTimeImmutable($iso);
        $m = $this->t['months'][(int) $d->format('n') - 1];
        return $this->lang === 'ru'
            ? $d->format('j') . ' ' . $m . ' ' . $d->format('Y')
            : $d->format('j') . '-' . $m . ', ' . $d->format('Y');
    }

    public function time(?string $iso): string
    {
        if (!$iso) {
            return '—';
        }
        $d = (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone('Asia/Tashkent'));
        return $d->format('d.m.Y H:i');
    }

    public function isStale(): bool
    {
        $ts = $this->data['banks_updated'] ?? $this->data['cbu_updated'] ?? null;
        return !$ts || (time() - strtotime($ts)) > $this->config['stale_after'];
    }

    /** @return array<string, array> */
    public function cbu(): array
    {
        return $this->data['cbu'] ?? [];
    }

    /** Tomorrow's CBU rates, once the CBU has published them (and only while they are still in the future). */
    /**
     * The finder's rate card (user's rule 12-14): tomorrow's official CBU rate once published, else our forecast,
     * else today's official rate, so the card is always there. kind: next|fc|today; v = rate, d = change vs today.
     */
    public function rateCard(): array
    {
        $c = $this->data['cbu']['USD'] ?? null;
        if (!$c) return [];
        $today = $c['rate'] / max(1, $c['nominal']);
        if ($nx = $this->cbuNext()) {
            $r = $nx['USD']['rate'] / max(1, $nx['USD']['nominal'] ?? 1);
            return ['kind' => 'next', 'v' => $r, 'd' => round($r - $today, 2), 'date' => $nx['USD']['date'], 'dec' => 2];
        }
        if ($fc = $this->forecast()) return $fc + ['kind' => 'fc', 'dec' => 0];
        return ['kind' => 'today', 'v' => $today, 'd' => (float) ($c['diff'] ?? 0), 'date' => (string) $c['date'], 'dec' => 2];
    }

    public function cbuNext(): array
    {
        $next = $this->data['cbu_next'] ?? null;
        $today = $this->data['cbu']['USD']['date'] ?? '';
        $local = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tashkent')))->format('Y-m-d');
        $d = $next['USD']['date'] ?? '';
        return is_array($next) && $d > $today && $d > $local ? $next : [];
    }

    /**
     * Own forecast of tomorrow's CBU USD rate, rounded to whole sums (user's wish): ['v','d','src','date'] or [].
     * Shown only for today's forecast and only until the CBU publishes the real rate.
     */
    public function forecast(): array
    {
        $f = $this->data['forecast'] ?? [];
        $tz = new DateTimeZone('Asia/Tashkent');
        $local = new DateTimeImmutable('now', $tz);
        $c = $this->data['cbu']['USD'] ?? null;
        if (empty($f['pred']) || ($f['day'] ?? '') !== $local->format('Y-m-d') || !$c || $this->cbuNext()) return [];
        $today = $c['rate'] / max(1, $c['nominal']);
        return ['v' => round((float) $f['pred']), 'd' => round((float) $f['pred'] - $today), 'src' => (string) ($f['src'] ?? 'model'),
            'date' => $local->modify('+1 day')->format('Y-m-d')];
    }

        public function cbuName(array $c): string
    {
        return $this->lang === 'ru' ? $c['name_ru'] : $c['name_uz'];
    }

    /** Currencies that have bank quotes, in config order. */
    public function bankCurrencies(): array
    {
        return array_values(array_filter($this->config['currencies'], fn($c) => !empty($this->data['banks'][$c])));
    }

    /** Some sources give a bank's Russian full name; the Uzbek pages use the short name people know. */
    private const UZ_NAMES = ['nbu' => 'NBU', 'sanoat-qurilish-bank' => 'SQB'];

    public static function bankName(string $slug, string $name, string $lang): string
    {
        return $lang === 'uz' ? (self::UZ_NAMES[$slug] ?? $name) : $name;
    }

    /**
     * Bank quotes for one currency. Implausible rows are dropped: a bank does not sell
     * noticeably below the CBU rate or buy noticeably above it, so such a quote is a source error
     * (e.g. a euro price copied from the dollar row).
     * @return list<array{slug:string, name:string, buy:?float, sell:?float}>
     */
    public function banks(string $ccy): array
    {
        $cbu = $this->cbu()[$ccy] ?? null;
        $ref = $cbu ? $cbu['rate'] / max(1, $cbu['nominal']) : null;
        $tol = $this->config['outlier_tolerance'] ?? 0.03;
        $out = [];
        foreach ($this->data['banks'][$ccy] ?? [] as $slug => $b) {
            // JSON round-trip turns 12070.0 into int 12070: normalise to float.
            $buy  = isset($b['buy']) ? (float) $b['buy'] : null;
            $sell = isset($b['sell']) ? (float) $b['sell'] : null;
            if ($ref && (($sell !== null && $sell < $ref * (1 - $tol)) || ($buy !== null && $buy > $ref * (1 + $tol)))) {
                continue;
            }
            $out[] = ['slug' => (string) $slug, 'name' => self::bankName((string) $slug, (string) $b['name'], $this->lang), 'buy' => $buy, 'sell' => $sell, 'site' => in_array($b['src'] ?? '', ['site', 'manual'], true)];
        }
        return $out;
    }

    /** Best quotes for one currency: lowest sell, highest buy. */
    public function bestOf(string $ccy): array
    {
        $rows = $this->banks($ccy);
        $sells = array_filter(array_column($rows, 'sell'), fn($v) => $v !== null);
        $buys  = array_filter(array_column($rows, 'buy'), fn($v) => $v !== null);
        return ['sell' => $sells ? min($sells) : null, 'buy' => $buys ? max($buys) : null];
    }

    /**
     * Today's facts for one currency, for the answer block, FAQ and structured data.
     * @return array{sbank:string, sell:?float, bbank:string, buy:?float, cbu:?float, avg:?float}|null
     */
    public function summary(string $ccy): ?array
    {
        $rows = $this->banks($ccy);
        if (!$rows) {
            return null;
        }
        $bySell = array_values(array_filter($rows, fn($r) => $r['sell'] !== null));
        $byBuy = array_values(array_filter($rows, fn($r) => $r['buy'] !== null));
        usort($bySell, fn($a, $b) => $a['sell'] <=> $b['sell'] ?: strnatcasecmp($a['name'], $b['name']));
        usort($byBuy, fn($a, $b) => $b['buy'] <=> $a['buy'] ?: strnatcasecmp($a['name'], $b['name']));
        $c = $this->cbu()[$ccy] ?? null;
        $cbu = $c ? $c['rate'] / max(1, $c['nominal']) : null;
        $avg = $cbu && $bySell ? (array_sum(array_column($bySell, 'sell')) / count($bySell) / $cbu - 1) * 100 : null;
        return [
            'sbank' => $bySell[0]['name'] ?? '', 'sell' => $bySell[0]['sell'] ?? null,
            'wsell' => $bySell ? $bySell[count($bySell) - 1]['sell'] : null,
            'bbank' => $byBuy[0]['name'] ?? '', 'buy' => $byBuy[0]['buy'] ?? null,
            'cbu' => $cbu, 'avg' => $avg,
        ];
    }

    /** Banks sorted for the default view (buying currency): cheapest seller first. */
    public function banksBySell(string $ccy): array
    {
        $rows = $this->banks($ccy);
        usort($rows, fn($a, $b) => ($a['sell'] ?? INF) <=> ($b['sell'] ?? INF) ?: strnatcasecmp($a['name'], $b['name']));
        return $rows;
    }

    public function bankCount(): int
    {
        $all = [];
        foreach ($this->config['currencies'] as $c) {
            foreach ($this->data['banks'][$c] ?? [] as $slug => $_) {
                $all[$slug] = true;
            }
        }
        return count($all);
    }

    /** Everything the page script needs, as JSON. */
    public function jsData(): string
    {
        $banks = [];
        foreach ($this->bankCurrencies() as $ccy) {
            $banks[$ccy] = array_map(fn($b) => [$b['name'], $b['buy'], $b['sell'], $b['slug'], $b['site'] ? 1 : 0], $this->banks($ccy));
        }
        $cbu = [];
        foreach ($this->cbu() as $code => $c) {
            $cbu[$code] = ['r' => round($c['rate'] / max(1, $c['nominal']), 6), 'd' => $c['diff']];
        }
        $dates = array_keys($this->history);
        $hist = ['dates' => $dates];
        foreach ($this->config['cbu_cards'] as $code) {
            $hist[$code] = array_map(fn($d) => $this->history[$d][$code] ?? null, $dates);
        }
        $keys = ['col_bank', 'want_buy', 'want_sell', 'you_pay', 'you_get', 'rate_at', 'save_vs_worst', 'save_short', 'quick', 'best_badge', 'fair_badge',
                 'no_quote', 'src_site', 'src_site_t', 'src_agg_t', 'upd_at', 'chk_at', 'hist_fortnight', 'alt_dearer', 'alt_less', 'alt_more', 'no_results', 'show_all', 'show_less', 'sum', 'col_buy', 'col_sell', 'col_spread',
                 'col_total', 'buy_hint', 'sell_hint', 'spread_hint', 'cbu_on', 'copied', 'share', 'same_rate', 'next_upd', 'you_receive', 'you_need', 'ai_s_tie1', 'ai_badge', 'ai_title', 'ai_lead', 'ai_t_sum', 'ai_t_spread', 'ai_t_trend', 'ai_t_rank', 'ai_t_gap', 'ai_gauge', 'ai_ch_cap', 'ai_ch_tom', 'ai_ch_min', 'ai_ch_max', 'ai_k_best', 'mp_best', 'mp_med', 'mp_worst', 'mp_cbu', 'mp_k_move_n', 'mp_k_peak_n', 'mp_k_changes_n', 'mp_k_active_n', 'mp_feed_none', 'mp_none', 'ai_g_low', 'ai_g_mid', 'ai_g_high', 'ai_trend_lead', 'ai_rank_lead', 'ai_gap_lead', 'ai_best_n', 'ai_s_best', 'ai_s_tie', 'ai_s_gap', 'ai_s_avg', 'ai_s_week', 'ai_s_streak', 'ai_s_range', 'ai_s_leader', 'ai_m_buy', 'ai_m_sell', 'ai_up', 'ai_down', 'ai_flat', 'ai_grow', 'ai_fall', 'ai_dearer', 'ai_cheaper', 'ai_buy_hi', 'ai_buy_lo', 'ai_7d', 'ai_30d', 'ai_next_cap', 'ai_next_today', 'ai_adv_up_buy', 'ai_adv_up_sell', 'ai_adv_down_buy', 'ai_adv_down_sell', 'ai_adv_flat', 'ai_s_next_up', 'ai_s_next_down', 'ai_s_moves', 'ai_s_nomoves', 'ai_k_sell', 'ai_k_buy', 'sp_moves_n', 'ccy_names', 'sp_per', 'sp_of', 'sp_cbu', 'hist_title', 'bank_page', 'hist_day', 'hist_week', 'hist_month', 'hist_quarter', 'hist_year', 'hist_minmax', 'hist_changes_l', 'hist_cbu', 'hist_since', 'near_title', 'near_from_me', 'near_from_center', 'near_show', 'near_all', 'map_only', 'map_all', 'map_locate', 'col_spread', 'hist_changes', 'hist_empty', 'hist_loading', 'map_route', 'map_km', 'map_denied', 'map_near', 'map_hint_sell', 'map_hint_buy'];
        $next = [];
        foreach ($this->cbuNext() as $code => $c) {
            $next[$code] = ['r' => round($c['rate'] / max(1, $c['nominal']), 6), 'd' => round($c['rate'] / max(1, $c['nominal']) - ($cbu[$code]['r'] ?? 0), 2), 'date' => $c['date']];
        }
        return json_encode([
            'lang'   => $this->lang,
            'banks'  => $banks,
            'cbu'    => $cbu,
            'cbuNext' => $next ?: null,
            'moves'  => $this->data['moves'] ?? null,
            'hist'   => $hist,
            't'      => array_intersect_key($this->t, array_flip($keys)),
            'months' => $this->t['months'],
            'checked' => $this->data['checked'] ?? null,
            // Cache key for /api/branches.php, so a fresh import is picked up at once.
            'bv'     => @filemtime($this->config['storage'] . '/branches.json') ?: 0,
        ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    }
}

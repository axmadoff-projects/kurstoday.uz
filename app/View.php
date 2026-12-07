<?php
declare(strict_types=1);

final class View
{
    public function __construct(
        public string $lang,
        public array $t,
        public array $config,
        public ?array $data,
    ) {
    }

    public function e(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function num(?float $v, int $dec = 0): string
    {
        if ($v === null) {
            return '—';
        }
        // Narrow no-break space as thousands separator.
        return number_format($v, $dec, ',', "\u{202F}");
    }

    public function rate(float $v): string
    {
        return $this->num($v, fmod($v, 1.0) == 0.0 ? 0 : 2);
    }

    public function url(string $lang): string
    {
        return $lang === 'ru' ? '/ru/' : '/';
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

    public function cbuName(array $c): string
    {
        return $this->lang === 'ru' ? $c['name_ru'] : $c['name_uz'];
    }

    /**
     * Bank rows for one currency with best flags.
     * Best buy = highest price the bank pays you; best sell = lowest price you pay.
     * @return array{rows: array, bestBuy: ?float, bestSell: ?float, bestBuyBank: ?string, bestSellBank: ?string}
     */
    public function bankTable(string $ccy): array
    {
        // JSON round-trip turns 12070.0 into int 12070: normalise to float for strict comparisons.
        $banks = array_map(fn($b) => [
            'name' => (string) $b['name'],
            'buy'  => isset($b['buy']) ? (float) $b['buy'] : null,
            'sell' => isset($b['sell']) ? (float) $b['sell'] : null,
        ], $this->data['banks'][$ccy] ?? []);
        $buys  = array_filter(array_column($banks, 'buy'), fn($v) => $v !== null);
        $sells = array_filter(array_column($banks, 'sell'), fn($v) => $v !== null);
        $bestBuy  = $buys ? max($buys) : null;
        $bestSell = $sells ? min($sells) : null;

        $rows = array_values($banks);
        usort($rows, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));

        $find = function (?float $v, string $key) use ($rows): ?string {
            foreach ($rows as $r) {
                if ($v !== null && $r[$key] === $v) {
                    return $r['name'];
                }
            }
            return null;
        };

        return [
            'rows'         => $rows,
            'bestBuy'      => $bestBuy,
            'bestSell'     => $bestSell,
            'bestBuyBank'  => $find($bestBuy, 'buy'),
            'bestSellBank' => $find($bestSell, 'sell'),
        ];
    }

    /** Compact data for the converter script. */
    public function jsData(): string
    {
        $out = [];
        foreach ($this->config['currencies'] as $ccy) {
            $c = $this->cbu()[$ccy] ?? null;
            $tb = $this->bankTable($ccy);
            $out[$ccy] = [
                'cbu'      => $c ? $c['rate'] / max(1, $c['nominal']) : null,
                'bestBuy'  => $tb['bestBuy'],
                'bestSell' => $tb['bestSell'],
            ];
        }
        return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    }
}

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
}

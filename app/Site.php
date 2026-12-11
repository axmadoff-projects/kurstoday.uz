<?php
declare(strict_types=1);

/**
 * Settings that the admin panel edits (storage/settings.json) and manual rate overrides
 * (storage/overrides.json), applied when a page is rendered.
 */
final class Site
{
    /** Page blocks after the hero, in default order. */
    public const BLOCKS = ['banks', 'map', 'cbu', 'spread', 'faq'];

    public static function defaults(): array
    {
        return [
            'telegram_url' => '',
            'marquee'      => true,
            'notice_on'    => false,
            'notice_uz'    => '',
            'notice_ru'    => '',
            'blocks'       => array_map(fn($id) => ['id' => $id, 'on' => true], self::BLOCKS),
        ];
    }

    public static function settings(array $config, Store $store): array
    {
        $s = array_merge(self::defaults(), $config['settings'] ?? [], $store->load('settings') ?? []);
        $s['blocks'] = self::normaliseBlocks($s['blocks'] ?? []);
        // Telegram link per site language: the channel of that language when it is set in the admin, else the general link.
        $chats = ($store->load('channel') ?? [])['chats'] ?? [];
        foreach (['uz', 'ru'] as $l) {
            $c = (string) ($chats[$l] ?? '');
            $s['tg'][$l] = preg_match('~^@[A-Za-z0-9_]{5,32}$~', $c) ? 'https://t.me/' . substr($c, 1) : (string) $s['telegram_url'];
        }
        return $s;
    }

    /** Known blocks only, each once; blocks missing from the saved list are appended, switched on. */
    public static function normaliseBlocks(array $list): array
    {
        $out = [];
        foreach ($list as $b) {
            $id = is_array($b) ? ($b['id'] ?? '') : '';
            if (in_array($id, self::BLOCKS, true) && !isset($out[$id])) {
                $out[$id] = ['id' => $id, 'on' => (bool) ($b['on'] ?? true)];
            }
        }
        foreach (self::BLOCKS as $id) {
            $out[$id] ??= ['id' => $id, 'on' => true];
        }
        return array_values($out);
    }

    /** Ids of the blocks to show, in order. */
    public static function visibleBlocks(array $settings): array
    {
        return array_values(array_map(fn($b) => $b['id'], array_filter($settings['blocks'], fn($b) => $b['on'])));
    }

    /**
     * Manual rates win over parsed ones until they expire; hidden banks are removed.
     * overrides.json: {"rates": {"USD": {"slug": {"buy": 12100, "sell": 12200, "until": 0|ts, "at": ts}}}, "hidden": ["slug"]}
     */
    public static function applyOverrides(array $data, ?array $ov, ?int $now = null): array
    {
        if (!$ov) {
            return $data;
        }
        $now ??= time();
        foreach ($ov['rates'] ?? [] as $ccy => $banks) {
            foreach ((array) $banks as $slug => $o) {
                if (!isset($data['banks'][$ccy][$slug]) || self::expired($o, $data['banks'][$ccy][$slug], $now)) {
                    continue;
                }
                $row = &$data['banks'][$ccy][$slug];
                foreach (['buy', 'sell'] as $k) {
                    if (isset($o[$k]) && is_numeric($o[$k]) && $o[$k] > 0) {
                        $row[$k] = (float) $o[$k];
                    }
                }
                $row['src'] = 'manual';
                unset($row);
            }
        }
        foreach ($ov['hidden'] ?? [] as $slug) {
            foreach ($data['banks'] ?? [] as $ccy => $_) {
                unset($data['banks'][$ccy][$slug]);
            }
        }
        return $data;
    }

    /** An override ends at its time limit, or ("base") as soon as the source quotes a different rate. */
    public static function expired(array $o, array $src, int $now): bool
    {
        if (($o['until'] ?? 0) && $o['until'] < $now) {
            return true;
        }
        if (isset($o['base'])) {
            $f = fn($v) => $v === null ? null : (float) $v;
            return [$f($o['base'][0] ?? null), $f($o['base'][1] ?? null)] !== [$f($src['buy'] ?? null), $f($src['sell'] ?? null)];
        }
        return false;
    }
}

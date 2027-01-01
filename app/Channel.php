<?php
declare(strict_types=1);

require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/View.php';
require_once __DIR__ . '/Support.php';
require_once __DIR__ . '/Site.php';

/**
 * Rate posts for the Telegram channel: a picture (drawn with GD) with a short caption, or a text post.
 * Sent by the support bot (it must be an admin of the channel), on a schedule from cron or by hand from the admin panel.
 *
 * storage/channel.json  chat (@name or id), lang (ru|uz), on, schedule [{time:"09:30", kind:"top", ccy:"USD"}], sent {"Y-m-d H:i kind": message_id}
 */
final class Channel
{
    public const KINDS = [
        'series' => 'Утренняя серия: таблицы KZT → RUB → EUR → USD, в конце топ-5 USD',
        'top'   => 'Карточка: где выгоднее купить и продать (топ-5)',
        'table' => 'Таблица всех банков',
        'cbu'   => 'Утренний обзор: курс ЦБ и лучшие курсы',
        'text'  => 'Только текст (таблица в сообщении)',
    ];
    public const CCYS = ['USD', 'EUR', 'RUB', 'KZT'];
    /** The morning series: less popular currencies first, the dollar table last, then the top-5 dollar card. */
    public const SERIES = ['KZT', 'RUB', 'EUR', 'USD'];

    private const W = 1080;
    private string $fonts;
    private array $c = [];
    private array $cbuNow = [];

    public function __construct(private array $config, private Store $store, private Support $sup)
    {
        $this->fonts = __DIR__ . '/fonts/';
    }

    public static function fromConfig(array $config): self
    {
        $store = new Store($config['storage']);
        return new self($config, $store, new Support($store, $config['storage']));
    }

    public function settings(): array
    {
        $s = ($this->store->load('channel') ?? []) + ['chat' => '', 'lang' => 'ru', 'on' => false, 'schedule' => [], 'sent' => [], 'last' => null, 'alert_on' => true, 'alert_min' => 5, 'next_on' => true, 'next_sent' => '', 'next_sig' => '', 'next_upd' => 0, 'fc_on' => true, 'fc_after' => '13:00', 'fc_sent' => '', 'fc_val' => null, 'fc_src' => '', 'fc_at' => 0];
        // One channel per language; older settings had a single channel with one language.
        $s['chats'] = ($s['chats'] ?? []) + ['uz' => '', 'ru' => ''];
        if ($s['chat'] !== '' && $s['chats']['uz'] === '' && $s['chats']['ru'] === '') {
            $s['chats'][$s['lang']] = $s['chat'];
        }
        unset($s['chat'], $s['lang']);
        return $s;
    }

    /** Saturday or Sunday in Tashkent: one short post a day, no alerts/forecast/CBU-tomorrow posts (user's rule 12-14). */
    public static function weekend(?int $now = null): bool
    {
        return (int) (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new DateTimeZone('Asia/Tashkent'))->format('N') >= 6;
    }

    /**
     * A day with nothing new: a weekend, or a holiday (the CBU rate we fetched today still carries an older date).
     * Such a day gets one post with all currencies, no forecast and no change alerts (user 01-01-2027).
     */
    public function quiet(?int $now = null): bool
    {
        if (self::weekend($now)) return true;
        $today = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new DateTimeZone('Asia/Tashkent'))->format('Y-m-d');
        $d = $this->store->load() ?? [];
        $date = $d['cbu']['USD']['date'] ?? '';
        return $date !== '' && $date < $today && str_starts_with((string) ($d['cbu_updated'] ?? ''), $today);
    }

    public function save(array $s): void { $this->store->save($s, 'channel'); }

    public static function gdReady(): bool { return function_exists('imagettftext') && function_exists('imagepng'); }

    // ---------- data ----------

    private function view(string $lang): View
    {
        $t = (require __DIR__ . '/i18n.php')[$lang];
        $data = $this->store->load() ?? [];
        $data = Site::applyOverrides($data, $this->store->load('overrides'));
        return new View($lang, $t, $this->config, $data);
    }

    private static function short(string $slug, string $name, string $lang): string
    {
        return match ($slug) {
            'nbu' => $lang === 'ru' ? 'НБУ' : 'NBU',
            'sanoat-qurilish-bank' => 'SQB',
            default => $name,
        };
    }

    /** Best banks to buy the currency (lowest sell) and to sell it (highest buy). */
    /** Banks that quote both buy and sell: posts leave out banks with a missing side ("—"). */
    private static function quoted(View $v, string $ccy): array
    {
        return array_values(array_filter($v->banks($ccy), fn($b) => $b['buy'] !== null && $b['sell'] !== null));
    }

    private function best(View $v, string $ccy, int $n): array
    {
        $rows = self::quoted($v, $ccy);
        $buy = array_values(array_filter($rows, fn($b) => $b['sell'] !== null));
        usort($buy, fn($a, $b) => $a['sell'] <=> $b['sell'] ?: strnatcasecmp($a['name'], $b['name']));
        $sell = array_values(array_filter($rows, fn($b) => $b['buy'] !== null));
        usort($sell, fn($a, $b) => $b['buy'] <=> $a['buy'] ?: strnatcasecmp($a['name'], $b['name']));
        $tie = fn(array $list, string $k) => count(array_filter($list, fn($b) => $b[$k] === ($list[0][$k] ?? null)));
        return [
            'buy' => array_slice($buy, 0, $n), 'sell' => array_slice($sell, 0, $n), 'all' => $rows,
            'buyTie' => $tie($buy, 'sell'), 'sellTie' => $tie($sell, 'buy'), 'count' => count($v->banks($ccy)),
        ];
    }

    /** All banks, the most profitable first: cheapest to buy the currency; on a tie, the one that pays more when you sell. */
    private static function ranked(View $v, string $ccy): array
    {
        $rows = self::quoted($v, $ccy);
        usort($rows, fn($a, $b) => ($a['sell'] ?? INF) <=> ($b['sell'] ?? INF) ?: ($b['buy'] ?? -INF) <=> ($a['buy'] ?? -INF) ?: strnatcasecmp($a['name'], $b['name']));
        return $rows;
    }

    private function cbuOf(View $v, string $ccy): ?array
    {
        $c = $v->cbu()[$ccy] ?? null;
        return $c ? ['rate' => $c['rate'] / max(1, $c['nominal']), 'diff' => (float) $c['diff'] / max(1, $c['nominal']), 'nominal' => (int) $c['nominal']] : null;
    }

    private static function L(string $lang): array
    {
        return $lang === 'ru' ? [
            'ccy' => ['USD' => 'доллара', 'EUR' => 'евро', 'RUB' => 'рубля', 'KZT' => 'тенге'],
            'title_top' => 'Курс %s в банках', 'title_table' => 'Курс %s во всех банках', 'title_cbu' => 'Курсы валют на сегодня',
            'h_top' => ['Топ-5 банков: где выгодно', 'обменять %s сегодня'], 'h_table' => ['Актуальный курс %s', 'в банках Узбекистана'], 'h_cbu' => ['Курсы валют', 'на сегодня в Узбекистане'],
            'acc' => ['USD' => 'доллар', 'EUR' => 'евро', 'RUB' => 'рубль', 'KZT' => 'тенге'],
            'cbu_official' => 'ОФИЦИАЛЬНЫЙ КУРС ЦБ РУз', 'sum' => 'сум', 'sorted' => 'сверху самые выгодные',
            'buy_h' => 'Где купить дешевле', 'sell_h' => 'Где продать дороже', 'bank' => 'Банк', 'buy' => 'Покупка', 'sell' => 'Продажа',
            'cbu' => 'Курс ЦБ', 'cbu_short' => 'ЦБ', 'more' => 'и ещё %d с тем же курсом', 'footer' => 'Все банки, конвертер и карта отделений',
            'best_buy' => 'Купить дешевле', 'best_sell' => 'Продать дороже', 'updated' => 'обновлено',
            'cap_buy' => 'Купить выгоднее всего', 'cap_sell' => 'Продать выгоднее всего', 'cap_all' => 'Все банки (%d), конвертер и карта отделений',
            'cap_note' => 'Курс может меняться в течение дня, но мы проверяем курсы каждые 30 минут и сообщим, если они изменятся.', 'cap_sub' => 'Подписаться', 'same' => '+ ещё %d', 'banks_n' => 'банков',
            'months' => ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'],
        ] : [
            'ccy' => ['USD' => 'dollar', 'EUR' => 'yevro', 'RUB' => 'rubl', 'KZT' => 'tenge'],
            'title_top' => 'Banklarda %s kursi', 'title_table' => 'Barça banklarda %s kursi', 'title_cbu' => 'Bugungi valyuta kurslari',
            'h_top' => ['Top-5 bank: %sni bugun', 'qayerda almaştiriş foydali'], 'h_table' => ['%s kursi', 'Özbekiston banklarida'], 'h_cbu' => ['Bugungi valyuta', 'kurslari Özbekistonda'],
            'acc' => ['USD' => 'dollar', 'EUR' => 'yevro', 'RUB' => 'rubl', 'KZT' => 'tenge'],
            'cbu_official' => 'MARKAZIY BANK RASMIY KURSI', 'sum' => 'söm', 'sorted' => 'yuqorida eng foydalilari',
            'buy_h' => 'Qayerda arzon sotib oliş', 'sell_h' => 'Qayerda qimmat sotiş', 'bank' => 'Bank', 'buy' => 'Sotib oliş', 'sell' => 'Sotiş',
            'cbu' => 'MB kursi', 'cbu_short' => 'MB', 'more' => 'yana %d ta bank şu kursda', 'footer' => 'Barça banklar, konverter va filiallar xaritasi',
            'best_buy' => 'Arzon sotib oliş', 'best_sell' => 'Qimmat sotiş', 'updated' => 'yangilandi',
            'cap_buy' => 'Eng arzon sotib oliş', 'cap_sell' => 'Eng qimmat sotiş', 'cap_all' => 'Barça banklar (%d), konverter va filiallar xaritasi',
            'cap_note' => 'Kurs kun davomida özgarişi mumkin, ammo biz har 30 daqiqada tekşiramiz va özgariş bölsa, xabar beramiz.', 'cap_sub' => 'Obuna böliş', 'same' => '+ yana %d', 'banks_n' => 'bank',
            'months' => ['yanvar', 'fevral', 'mart', 'aprel', 'may', 'iyun', 'iyul', 'avgust', 'sentabr', 'oktabr', 'noyabr', 'dekabr'],
        ];
    }

    private static function num(float $v, int $dec = 0): string { return number_format($v, $dec, ',', ' '); }
    private static function rate(float $v): string { return self::num($v, fmod($v, 1.0) == 0.0 ? 0 : 2); }

    private function stamp(View $v, string $lang): array
    {
        $tz = new DateTimeZone('Asia/Tashkent');
        $now = new DateTimeImmutable('now', $tz);
        $at = isset($v->data['banks_updated']) ? (new DateTimeImmutable($v->data['banks_updated']))->setTimezone($tz) : $now;
        $m = self::L($lang)['months'][(int) $now->format('n') - 1];
        $date = $lang === 'ru' ? $now->format('j') . ' ' . $m . ' ' . $now->format('Y') : $now->format('j') . '-' . $m . ', ' . $now->format('Y');
        return [$date, $at->format('H:i'), $now->format('d.m.Y')];
    }

    private function site(string $lang, string $path = ''): string
    {
        return rtrim($this->config['site_url'], '/') . ($lang === 'ru' ? '/ru/' : '/') . $path . '?utm_source=telegram&amp;utm_medium=channel';
    }

    // ---------- captions and text ----------

    public function caption(string $kind, string $ccy, string $lang): string
    {
        $v = $this->view($lang);
        $L = self::L($lang);
        [$date, $time, $dmy] = $this->stamp($v, $lang);
        $h = fn($s) => htmlspecialchars((string) $s, ENT_NOQUOTES);
        $sub = $this->subLine($lang);
        if ($kind === 'cbu' && $this->quiet()) {
            $ru = $lang === 'ru';
            $cb = $this->cbuOf($v, 'USD');
            return '🗓 <b>' . ($ru ? 'Курс на сегодня, без изменений' : 'Bugungi kurs özgarmadi') . ' · ' . $dmy . "</b>\n"
                . ($cb ? '💵 ' . ($ru ? 'Доллар по курсу ЦБ: ' : 'Dollar, MB kursi: ') . '<b>' . self::rate($cb['rate']) . "</b>\n" : '')
                . "\n📊 <a href=\"" . $this->site($lang) . '">' . $h(sprintf($L['cap_all'], $v->bankCount())) . "</a>\n" . $sub;
        }
        if ($kind === 'cbu') {
            $out = '🗓 <b>' . $h($L['title_cbu']) . ' · ' . $dmy . "</b>\n\n";
            foreach (['USD', 'EUR', 'RUB'] as $c) {
                $cb = $this->cbuOf($v, $c);
                $b = $this->best($v, $c, 1);
                if (!$cb) continue;
                $out .= self::flag($c) . ' <b>' . $c . '</b>  ' . $L['cbu_short'] . ' ' . self::rate($cb['rate']) . ' ' . self::arrow($cb['diff']);
                if ($b['buy'] && $b['sell']) {
                    $out .= "\n    " . $h($L['best_buy']) . ': <b>' . self::rate($b['buy'][0]['sell']) . '</b> · ' . $h($L['best_sell']) . ': <b>' . self::rate($b['sell'][0]['buy']) . '</b>';
                }
                $out .= "\n";
            }
            return $out . "\n📊 <a href=\"" . $this->site($lang) . '">' . $h(sprintf($L['cap_all'], $v->bankCount())) . "</a>\n" . $sub;
        }
        $b = $this->best($v, $ccy, 50);
        $cb = $this->cbuOf($v, $ccy);
        $title = sprintf($kind === 'table' ? $L['title_table'] : $L['title_top'], $L['ccy'][$ccy]);
        $out = self::flag($ccy) . ' <b>' . $h($title) . "</b>\n📆 " . $dmy . ' · 🕑 ' . $time . "\n\n";
        if ($b['buy']) {
            $out .= $this->bestLine($b, 'buy', $lang);
        }
        if ($b['sell']) {
            $out .= $this->bestLine($b, 'sell', $lang);
        }
        if ($cb) {
            $out .= "\n🏛 " . $h($L['cbu']) . ': ' . self::rate($cb['rate']) . ' ' . self::arrow($cb['diff']) . "\n";
        }
        return $out . "\n📊 <a href=\"" . $this->site($lang, strtolower($ccy) . '/') . '">' . $h(sprintf($L['cap_all'], $b['count'])) . "</a>\n" . $sub . "\n<i>" . $h($L['cap_note']) . '</i>';
    }

    /** "🟢 Buy cheapest: 12 130" and, on the next line, every bank with that rate (a tie lists them all, up to 6 names). */
    private function bestLine(array $b, string $side, string $lang): string
    {
        $L = self::L($lang);
        $key = $side === 'buy' ? 'sell' : 'buy';
        $rate = $b[$side][0][$key];
        $tied = array_values(array_filter($b[$side], fn($r) => $r[$key] == $rate));
        $names = array_map(fn($r) => htmlspecialchars(self::short($r['slug'], $r['name'], $lang), ENT_NOQUOTES), array_slice($tied, 0, 6));
        $more = count($tied) - count($names);
        $list = '<b>' . implode('</b>, <b>', $names) . '</b>' . ($more > 0 ? ($lang === 'ru' ? ' и ещё ' . $more : ' va yana ' . $more . ' ta bank') : '');
        return ($side === 'buy' ? '🟢 ' : '🔵 ') . htmlspecialchars($L[$side === 'buy' ? 'cap_buy' : 'cap_sell'], ENT_NOQUOTES) . ': <b>' . self::rate((float) $rate) . "</b>\n"
            . '🏦 ' . $list . "\n" . ($side === 'buy' ? "\n" : '');
    }

    /** Text-only post: a monospace table that reads well on a phone. */
    public function text(string $ccy, string $lang): string
    {
        $v = $this->view($lang);
        $L = self::L($lang);
        [$date, $time, $dmy] = $this->stamp($v, $lang);
        $h = fn($s) => htmlspecialchars((string) $s, ENT_NOQUOTES);
        $rows = self::ranked($v, $ccy);
        $minSell = min(array_map(fn($b) => $b['sell'] ?? INF, $rows) ?: [INF]);
        $maxBuy = max(array_map(fn($b) => $b['buy'] ?? -INF, $rows) ?: [-INF]);
        $pad = fn(string $s, int $w, bool $left = true) => $left ? $s . str_repeat(' ', max(0, $w - mb_strlen($s))) : str_repeat(' ', max(0, $w - mb_strlen($s))) . $s;
        $tbl = $pad($L['bank'], 14) . $pad($L['buy'] === 'Покупка' ? 'Покуп.' : 'Oliş', 8, false) . $pad($L['sell'] === 'Продажа' ? 'Прод.' : 'Sotiş', 8, false) . "\n";
        foreach (array_slice($rows, 0, 15) as $b) {
            $name = mb_strimwidth(self::short($b['slug'], $b['name'], $lang), 0, 13, '…');
            $buy = $b['buy'] !== null ? self::num($b['buy']) . ($b['buy'] == $maxBuy ? '•' : ' ') : '—  ';
            $sell = $b['sell'] !== null ? self::num($b['sell']) . ($b['sell'] == $minSell ? '•' : ' ') : '—  ';
            $tbl .= $pad($name, 14) . $pad($buy, 8, false) . $pad($sell, 8, false) . "\n";
        }
        $cb = $this->cbuOf($v, $ccy);
        $title = sprintf($L['title_top'], $L['ccy'][$ccy]);
        return self::flag($ccy) . ' <b>' . $h($title) . "</b>\n📆 " . $dmy . ' · 🕑 ' . $time . ($cb ? "\n🏛 " . $h($L['cbu']) . ': <b>' . self::rate($cb['rate']) . '</b> ' . self::arrow($cb['diff']) : '') . "\n\n"
            . '<pre>' . $h(rtrim($tbl)) . "</pre>\n"
            . '• ' . $h($lang === 'ru' ? 'лучший курс' : 'eng yaxshi kurs') . "\n\n"
            . '📊 <a href="' . $this->site($lang, strtolower($ccy) . '/') . '">' . $h(sprintf($L['cap_all'], count($v->banks($ccy)))) . "</a>\n" . $this->subLine($lang);
    }

    private function subLine(string $lang): string
    {
        $ch = $this->settings()['chats'][$lang] ?? '';
        $tg = str_starts_with($ch, '@') ? 'https://t.me/' . substr($ch, 1) : (string) (($this->store->load('settings') ?? [])['telegram_url'] ?? '');
        return $tg !== '' ? '👉 <a href="' . htmlspecialchars($tg) . '">' . (self::L($lang)['cap_sub']) . '</a>' : '';
    }

    private static function flag(string $c): string { return ['USD' => '🇺🇸', 'EUR' => '🇪🇺', 'RUB' => '🇷🇺', 'GBP' => '🇬🇧', 'KZT' => '🇰🇿', 'CNY' => '🇨🇳'][$c] ?? '💱'; }
    private static function arrow(float $d): string { return abs($d) < 0.005 ? '' : ($d > 0 ? '🔺 +' . self::rate(round($d, 2)) : '🔻 −' . self::rate(round(abs($d), 2))); }

    // ---------- pictures ----------

    /** PNG bytes of a post picture. */
    public function image(string $kind, string $ccy, string $lang): string
    {
        if (!self::gdReady()) {
            throw new RuntimeException('На сервере нет PHP-расширения GD (картинки). Установите php8.3-gd или используйте текстовый пост.');
        }
        $v = $this->view($lang);
        $this->cbuNow = [];
        foreach (['USD', 'EUR', 'RUB', 'KZT', 'GBP', 'CNY'] as $c) {
            if ($x = $this->cbuOf($v, $c)) { $this->cbuNow[$c] = $x; }
        }
        $im = match ($kind) {
            'table' => $this->drawTable($v, $ccy, $lang),
            'cbu' => $this->drawCbu($v, $lang),
            default => $this->drawTop($v, $ccy, $lang),
        };
        ob_start();
        imagepng($im, null, 6);
        imagedestroy($im);
        return (string) ob_get_clean();
    }

    private function col($im, string $hex, int $alpha = 0): int
    {
        $k = $hex . '/' . $alpha;
        return $this->c[$k] ??= imagecolorallocatealpha($im, hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2)), $alpha);
    }

    private function font(int $w): string { return $this->fonts . ($w >= 800 ? 'Manrope_800ExtraBold.ttf' : ($w >= 700 ? 'Manrope_700Bold.ttf' : 'Manrope_500Medium.ttf')); }

    private function tw(string $s, float $px, int $w): int
    {
        $b = imagettfbbox($px * 0.75, 0, $this->font($w), $s);
        return (int) abs($b[2] - $b[0]);
    }

    /** Text with its baseline at y; align l|r|c relative to x. Long text is cut to maxW with an ellipsis. */
    private function txt($im, string $s, float $px, int $w, int $x, int $y, string $color, string $align = 'l', int $maxW = 0, int $alpha = 0): int
    {
        $s = strtr($s, ['ʻ' => '‘', 'ʼ' => '’']); // Manrope has no U+02BB/02BC
        if ($maxW > 0 && $this->tw($s, $px, $w) > $maxW) {
            while (mb_strlen($s) > 1 && $this->tw($s . '…', $px, $w) > $maxW) {
                $s = mb_substr($s, 0, -1);
            }
            $s = rtrim($s) . '…';
        }
        $tw = $this->tw($s, $px, $w);
        $xx = $align === 'r' ? $x - $tw : ($align === 'c' ? $x - intdiv($tw, 2) : $x);
        imagettftext($im, $px * 0.75, 0, $xx, $y, $this->col($im, $color, $alpha), $this->font($w), $s);
        return $tw;
    }

    private function rrect($im, int $x1, int $y1, int $x2, int $y2, int $r, int $color): void
    {
        imagefilledrectangle($im, $x1 + $r, $y1, $x2 - $r, $y2, $color);
        imagefilledrectangle($im, $x1, $y1 + $r, $x2, $y2 - $r, $color);
        foreach ([[$x1 + $r, $y1 + $r], [$x2 - $r, $y1 + $r], [$x1 + $r, $y2 - $r], [$x2 - $r, $y2 - $r]] as [$cx, $cy]) {
            imagefilledellipse($im, $cx, $cy, $r * 2, $r * 2, $color);
        }
    }

    private function canvas(int $h)
    {
        $this->c = [];
        $im = imagecreatetruecolor(self::W, $h);
        imagealphablending($im, true);
        imageantialias($im, true);
        imagefilledrectangle($im, 0, 0, self::W, $h, $this->col($im, '#f2f5fc'));
        return $im;
    }

    /**
     * Header of every picture: currency badge, two-line title, then a white strip with the date and time
     * on the left and the official CBU rate ("1 $ = 12 101,96 сум") on the right. Returns its height.
     */
    private function header($im, string $ccy, string $l1, string $l2, string $when, string $lang, int $h = 380): int
    {
        for ($x = 0; $x < self::W; $x++) {
            $t = $x / self::W;
            $r = (int) (7 + (22 - 7) * $t); $g = (int) (26 + (82 - 26) * $t); $b = (int) (92 + (240 - 92) * $t);
            imageline($im, $x, 0, $x, $h, imagecolorallocate($im, $r, $g, $b));
        }
        $grid = $this->col($im, '#ffffff', 118);
        for ($x = 0; $x < self::W; $x += 36) { imageline($im, $x, 0, $x, $h, $grid); }
        for ($y = 0; $y < $h; $y += 36) { imageline($im, 0, $y, self::W, $y, $grid); }
        // brand, top right
        $logo = __DIR__ . '/../logo/icon-192.png';
        $bw = $this->tw('kurstoday.uz', 24, 800);
        if (is_file($logo) && ($lg = @imagecreatefrompng($logo))) {
            imagecopyresampled($im, $lg, self::W - 60 - $bw - 46, 38, 0, 0, 36, 36, imagesx($lg), imagesy($lg));
            imagedestroy($lg);
        }
        $this->txt($im, 'kurstoday.uz', 24, 800, self::W - 60, 65, '#ffffff', 'r');
        // currency badge
        imagefilledellipse($im, 122, 158, 132, 132, $this->col($im, '#ffffff'));
        imagefilledellipse($im, 122, 158, 112, 112, $this->col($im, '#e9effe'));
        $sym = self::sym($ccy);
        if ($sym === '₸') {
            $blue = $this->col($im, '#1652f0');
            imagefilledrectangle($im, 96, 120, 148, 130, $blue);
            imagefilledrectangle($im, 96, 140, 148, 150, $blue);
            imagefilledrectangle($im, 117, 140, 127, 198, $blue);
        } else {
            $this->txt($im, $sym, 76, 800, 122, 186, '#1652f0', 'c');
        }
        // title
        $this->txt($im, $l1, 46, 800, 214, 140, '#ffffff', 'l', self::W - 274);
        $this->txt($im, $l2, 46, 800, 214, 196, '#ffffff', 'l', self::W - 274);
        // strip: date and time | official CBU rate
        $this->rrect($im, 40, 250, self::W - 40, 346, 22, $this->col($im, '#ffffff'));
        $this->txt($im, $when, 34, 800, 76, 311, '#0e1a33');
        $L = self::L($lang);
        $cb = $this->cbuNow[$ccy] ?? null;
        if ($cb) {
            $val = self::num($cb['rate'] * $cb['nominal'], 2) . ' ' . $L['sum'];
            $this->txt($im, $L['cbu_official'], 20, 700, self::W - 76, 284, '#6b7891', 'r');
            $vw = $this->txt($im, $val, 36, 800, self::W - 76, 328, '#12a150', 'r');
            $this->txt($im, $cb['nominal'] . ' ' . ($sym === '₸' ? 'KZT' : $sym) . ' =', 36, 800, self::W - 76 - $vw - 12, 328, '#0e1a33', 'r');
        }
        return $h;
    }

    private static function sym(string $ccy): string
    {
        return ['USD' => '$', 'EUR' => '€', 'RUB' => '₽', 'KZT' => '₸', 'GBP' => '£', 'CNY' => '¥'][$ccy] ?? $ccy;
    }

    private function footer($im, int $y, string $lang): void
    {
        $L = self::L($lang);
        $this->txt($im, $L['footer'], 26, 500, 60, $y, '#6b7891');
        $this->txt($im, 'kurstoday.uz', 30, 800, self::W - 60, $y, '#1652f0', 'r');
    }

    private function triangle($im, int $x, int $y, bool $up, string $color): void
    {
        $pts = $up ? [$x, $y - 14, $x - 9, $y, $x + 9, $y] : [$x, $y, $x - 9, $y - 14, $x + 9, $y - 14];
        imagefilledpolygon($im, $pts, $this->col($im, $color));
    }

    private function drawTop(View $v, string $ccy, string $lang)
    {
        $L = self::L($lang);
        [$date, $time, $dmy] = $this->stamp($v, $lang);
        $b = $this->best($v, $ccy, 5);
        $cb = $this->cbuOf($v, $ccy);
        $im = $this->canvas(1350);
        $this->header($im, $ccy, sprintf($L['h_top'][0], $L['acc'][$ccy]), sprintf($L['h_top'][1], $L['acc'][$ccy]), $dmy . '   ' . $time, $lang);
        $y = 408;
        foreach ([['buy', 'sell', $L['buy_h'], '#12a150', $b['buyTie']], ['sell', 'buy', $L['sell_h'], '#1652f0', $b['sellTie']]] as [$list, $key, $head, $accent, $tie]) {
            $cardH = 400;
            $this->rrect($im, 40, $y, self::W - 40, $y + $cardH, 28, $this->col($im, '#ffffff'));
            imagefilledrectangle($im, 40, $y + 28, 48, $y + $cardH - 28, $this->col($im, $accent));
            $this->txt($im, $head, 32, 800, 80, $y + 62, '#0e1a33');
            $this->txt($im, $ccy, 26, 700, self::W - 80, $y + 60, $accent, 'r');
            $ry = $y + 120;
            foreach ($b[$list] as $i => $row) {
                $best = $row[$key] === ($b[$list][0][$key] ?? null);
                if ($i === 0) {
                    $this->rrect($im, 64, $ry - 44, self::W - 64, $ry + 18, 16, $this->col($im, $accent === '#12a150' ? '#e7f6ee' : '#e9effe'));
                }
                $this->txt($im, (string) ($i + 1), 26, 700, 90, $ry, '#8a95ab');
                $this->txt($im, self::short($row['slug'], $row['name'], $lang), 32, $i === 0 ? 800 : 700, 130, $ry, '#0e1a33', 'l', 560);
                $this->txt($im, self::rate($row[$key]), 36, 800, self::W - 90, $ry, $best ? $accent : '#0e1a33', 'r');
                $ry += 58;
            }
            if ($tie > 5) {
                $this->txt($im, sprintf($L['more'], $tie - 5), 24, 500, 130, $y + $cardH - 22, '#6b7891');
            }
            $y += $cardH + 24;
        }
        $this->footer($im, 1350 - 50, $lang);
        return $im;
    }

    private function drawTable(View $v, string $ccy, string $lang)
    {
        $L = self::L($lang);
        [$date, $time, $dmy] = $this->stamp($v, $lang);
        $rows = self::ranked($v, $ccy);
        $rows = array_slice($rows, 0, 24);
        $minSell = min(array_map(fn($b) => $b['sell'] ?? INF, $rows) ?: [INF]);
        $maxBuy = max(array_map(fn($b) => $b['buy'] ?? -INF, $rows) ?: [-INF]);
        $cb = $this->cbuOf($v, $ccy);
        $rowH = 50;
        $h = max(800, 400 + 70 + count($rows) * $rowH + 20 + 130);
        $im = $this->canvas($h);
        $this->header($im, $ccy, sprintf($L['h_table'][0], $lang === 'ru' ? $L['ccy'][$ccy] : mb_convert_case($L['acc'][$ccy], MB_CASE_TITLE)), $L['h_table'][1], $dmy . '   ' . $time, $lang);
        $top = 400;
        $this->rrect($im, 40, $top, self::W - 40, $top + 70 + count($rows) * $rowH + 20, 28, $this->col($im, '#ffffff'));
        $cBuy = 760; $cSell = self::W - 80;
        $this->txt($im, mb_strtoupper($L['bank']), 22, 700, 80, $top + 50, '#6b7891');
        $this->txt($im, mb_strtoupper($L['buy']), 22, 700, $cBuy, $top + 50, '#6b7891', 'r');
        $this->txt($im, mb_strtoupper($L['sell']), 22, 800, $cSell, $top + 50, '#12a150', 'r');
        $sw = $this->tw(mb_strtoupper($L['sell']), 22, 800);
        $this->triangle($im, $cSell - $sw - 16, $top + 48, false, '#12a150');
        $this->txt($im, '↓ ' . $L['sorted'], 20, 500, 80 + $this->tw(mb_strtoupper($L['bank']), 22, 700) + 18, $top + 50, '#8a95ab');
        $y = $top + 70;
        foreach ($rows as $i => $r) {
            if ($i % 2 === 0) {
                imagefilledrectangle($im, 56, $y, self::W - 56, $y + $rowH - 2, $this->col($im, '#f6f8fd'));
            }
            $base = $y + 34;
            $this->txt($im, (string) ($i + 1), 22, 700, 80, $base, '#8a95ab');
            $this->txt($im, self::short($r['slug'], $r['name'], $lang), 28, 700, 124, $base, '#0e1a33', 'l', 470);
            foreach ([['buy', $cBuy, $r['buy'] !== null && $r['buy'] == $maxBuy, '#1652f0'], ['sell', $cSell, $r['sell'] !== null && $r['sell'] == $minSell, '#12a150']] as [$k, $x, $best, $col]) {
                if ($r[$k] === null) {
                    $this->txt($im, '—', 28, 700, $x, $base, '#b8c3d8', 'r');
                    continue;
                }
                if ($best) {
                    $tw = $this->tw(self::rate($r[$k]), 30, 800);
                    $this->rrect($im, $x - $tw - 16, $y + 6, $x + 12, $y + $rowH - 8, 12, $this->col($im, $col === '#12a150' ? '#e2f5ea' : '#e5ecfe'));
                }
                $this->txt($im, self::rate($r[$k]), 30, $best ? 800 : 700, $x, $base, $best ? $col : '#0e1a33', 'r');
            }
            $y += $rowH;
        }
        $this->footer($im, $h - 50, $lang);
        return $im;
    }

    /** Forecast picture: header, big predicted USD rate with the change vs today, today's rate and a one-line hint. */
    public function forecastImage(string $lang, array $st): string
    {
        if (!self::gdReady()) throw new RuntimeException('GD missing');
        $v = $this->view($lang);
        $ru = $lang === 'ru';
        $L = self::L($lang);
        $t = $this->cbuOf($v, 'USD');
        if (!$t || empty($st['pred'])) throw new RuntimeException('no forecast');
        $this->cbuNow = ['USD' => $t];
        $today = (float) $t['rate'];
        $pred = round((float) $st['pred']);
        $d = round((float) $st['pred'] - $today);
        $dt = (new DateTimeImmutable(($st['day'] ?: 'today') . ' 12:00', new DateTimeZone('Asia/Tashkent')))->modify('+1 day');
        $date = $dt->format('j') . ($ru ? ' ' : '-') . $L['months'][(int) $dt->format('n') - 1];
        [, , $dmy] = $this->stamp($v, $lang);
        $h = 1000;
        $im = $this->canvas($h);
        $this->header($im, 'USD', $ru ? 'Прогноз курса ЦБ' : 'Ertangi MB kursi', $ru ? 'на завтра, ' . $date : 'prognozi, ' . $date, $dmy, $lang);
        $y = 400;
        $this->rrect($im, 40, $y, self::W - 40, $y + 420, 28, $this->col($im, '#ffffff'));
        $col = $d > 0 ? '#12a150' : ($d < 0 ? '#d43c3c' : '#6b7891');
        $this->txt($im, $ru ? 'ДОЛЛАР США, ПРОГНОЗ' : 'AQSH DOLLARI, PROGNOZ', 24, 700, 80, $y + 70, '#6b7891');
        $bw = $this->txt($im, '≈ ' . self::rate($pred), 110, 800, 80, $y + 210, '#0e1a33');
        if (abs($d) >= 1) {
            $this->triangle($im, 80 + $bw + 50, $y + 190, $d > 0, $col);
            $this->txt($im, ($d > 0 ? '+' : '−') . self::rate(abs($d)), 56, 800, 80 + $bw + 72, $y + 200, $col);
        } else {
            $this->txt($im, $ru ? 'без изменений' : 'özgarişsiz', 40, 800, 80 + $bw + 30, $y + 200, $col);
        }
        imageline($im, 80, $y + 260, self::W - 80, $y + 260, $this->col($im, '#e3e9f4'));
        $this->txt($im, ($ru ? 'Сегодня по курсу ЦБ: ' : 'Bugun MB kursi: ') . self::rate(round($today, 2)) . ' ' . $L['sum'], 30, 700, 80, $y + 315, '#0e1a33');
        $hint = abs($d) < 1 ? ($ru ? 'Курс почти не изменится' : 'Kurs deyarli özgarmaydi')
            : ($d > 0 ? ($ru ? 'Ожидается рост: купить выгоднее сегодня' : 'Oşiş kutilmoqda: bugun sotib olgan ma’qul')
                      : ($ru ? 'Ожидается снижение: продать выгоднее сегодня' : 'Pasayiş kutilmoqda: bugun sotgan ma’qul'));
        $this->txt($im, $hint, 28, 500, 80, $y + 375, $col, 'l', self::W - 160);
        $this->txt($im, $ru ? 'Прогноз kurstoday.uz, не официальный курс' : 'kurstoday.uz prognozi, rasmiy kurs emas', 24, 500, 60, $h - 110, '#8a95ab');
        $this->footer($im, $h - 50, $lang);
        ob_start();
        imagepng($im, null, 6);
        imagedestroy($im);
        return (string) ob_get_clean();
    }

    /** Title, period and per-bank change time of a rate-change alert (shared by the text and the picture). */
    private function alertMeta(array $changed, string $lang, ?int $from): array
    {
        $v = $this->view($lang);
        $ru = $lang === 'ru';
        [, $time, $dmy] = $this->stamp($v, $lang);
        $tz = new DateTimeZone('Asia/Tashkent');
        $hm = fn(int $t) => (new DateTimeImmutable('@' . $t))->setTimezone($tz)->format('H:i');
        $since = $from && $hm($from) >= '07:00' && $hm($from) < $time ? $hm($from) : null;
        $n = count($changed);
        $hist = ($this->store->load('bank_history') ?? [])['USD'] ?? [];
        $when = [];
        foreach ($changed as $slug => $_) {
            foreach (array_reverse($hist[$slug] ?? []) as $r) {
                if ($from && $r[0] > $from) { $when[$slug] = $hm((int) $r[0]); break; }
            }
        }
        $names = [];
        foreach ($v->banks('USD') as $b) { $names[$b['slug']] = self::short($b['slug'], $b['name'], $lang); }
        return ['v' => $v, 'time' => $time, 'dmy' => $dmy, 'since' => $since, 'n' => $n, 'when' => $when, 'names' => $names,
            'banksWord' => $ru ? self::plural($n, 'банке', 'банках', 'банках') : 'ta bankda'];
    }

    /** Picture for a rate-change alert: header with the period, a table old -> new per bank, best rates now. */
    public function alertImage(array $changed, string $lang, ?int $from = null): string
    {
        if (!self::gdReady()) throw new RuntimeException('GD missing');
        $m = $this->alertMeta($changed, $lang, $from);
        $v = $m['v'];
        $ru = $lang === 'ru';
        $L = self::L($lang);
        $this->cbuNow = [];
        if ($x = $this->cbuOf($v, 'USD')) $this->cbuNow['USD'] = $x;
        $rows = array_slice($changed, 0, 12, true);
        $rowH = 76;
        $tableH = 76 + count($rows) * $rowH + 16;
        $h = 400 + $tableH + 24 + 200 + 110;
        $im = $this->canvas($h);
        $l1 = $ru ? 'Курс доллара в течение дня' : 'Dollar kursi kun davomida';
        $l2 = $ru ? 'изменился в ' . $m['n'] . ' ' . $m['banksWord'] : $m['n'] . ' ta bankda özgardi';
        $period = $m['since'] ? $m['since'] . ' – ' . $m['time'] : $m['time'];
        $this->header($im, 'USD', $l1, $l2, $m['dmy'] . '   ' . $period, $lang);
        // table
        $top = 400;
        $this->rrect($im, 40, $top, self::W - 40, $top + $tableH, 28, $this->col($im, '#ffffff'));
        $cBuy = 700; $cSell = self::W - 80;
        $this->txt($im, mb_strtoupper($L['bank']), 22, 700, 80, $top + 50, '#6b7891');
        $this->txt($im, mb_strtoupper($L['buy']), 22, 700, $cBuy, $top + 50, '#6b7891', 'r');
        $this->txt($im, mb_strtoupper($L['sell']), 22, 700, $cSell, $top + 50, '#6b7891', 'r');
        $y = $top + 76;
        $i = 0;
        foreach ($rows as $slug => [$old, $new]) {
            if ($i++ % 2 === 0) imagefilledrectangle($im, 56, $y, self::W - 56, $y + $rowH - 4, $this->col($im, '#f6f8fd'));
            $this->txt($im, $m['names'][$slug] ?? $slug, 28, 800, 80, isset($m['when'][$slug]) ? $y + 36 : $y + 48, '#0e1a33', 'l', 340);
            if (isset($m['when'][$slug])) $this->txt($im, $m['when'][$slug], 20, 500, 80, $y + 62, '#8a95ab');
            foreach ([[0, $cBuy], [1, $cSell]] as [$k, $x]) {
                $a = $old[$k]; $b = $new[$k];
                if ($b === null) { $this->txt($im, '—', 30, 700, $x, $y + 48, '#b8c3d8', 'r'); continue; }
                if ($a == $b || $a === null) { $this->txt($im, self::rate($b), 30, 700, $x, $y + 48, '#8a95ab', 'r'); continue; }
                $up = $b > $a;
                $col = $up ? '#12a150' : '#d43c3c';
                $bw = $this->txt($im, self::rate($b), 32, 800, $x, $y + 48, '#0e1a33', 'r');
                $this->triangle($im, $x - $bw - 18, $y + 44, $up, $col);
                $aw = $this->tw(self::rate($a), 22, 500);
                $ax = $x - $bw - 38;
                $this->txt($im, self::rate($a), 22, 500, $ax, $y + 46, '#8a95ab', 'r');
                imageline($im, $ax - $aw, $y + 38, $ax, $y + 38, $this->col($im, '#8a95ab'));
            }
            $y += $rowH;
        }
        // best now
        $b = $this->best($v, 'USD', 50);
        $by = $top + $tableH + 24;
        $half = (int) ((self::W - 80 - 24) / 2);
        foreach ([['buy', 'sell', $L['cap_buy'], '#12a150', '#e7f6ee', 40], ['sell', 'buy', $L['cap_sell'], '#1652f0', '#e9effe', 40 + $half + 24]] as [$list, $key, $head, $accent, $bg, $x0]) {
            $this->rrect($im, $x0, $by, $x0 + $half, $by + 200, 24, $this->col($im, '#ffffff'));
            imagefilledrectangle($im, $x0, $by + 24, $x0 + 8, $by + 176, $this->col($im, $accent));
            $this->txt($im, $head, 24, 700, $x0 + 36, $by + 50, '#6b7891', 'l', $half - 60);
            if (!empty($b[$list])) {
                $rate = $b[$list][0][$key];
                $this->txt($im, self::rate((float) $rate), 54, 800, $x0 + 36, $by + 118, $accent);
                $tied = array_values(array_filter($b[$list], fn($r) => $r[$key] == $rate));
                $nm = implode(', ', array_map(fn($r) => self::short($r['slug'], $r['name'], $lang), array_slice($tied, 0, 3))) . (count($tied) > 3 ? ' +' . (count($tied) - 3) : '');
                $this->txt($im, $nm, 24, 700, $x0 + 36, $by + 164, '#0e1a33', 'l', $half - 60);
            }
        }
        $this->footer($im, $h - 50, $lang);
        ob_start();
        imagepng($im, null, 6);
        imagedestroy($im);
        return (string) ob_get_clean();
    }

    /** Short caption under the alert picture. */
    public function alertCaption(array $changed, string $lang, ?int $from = null): string
    {
        $m = $this->alertMeta($changed, $lang, $from);
        $ru = $lang === 'ru';
        $h = fn($x) => htmlspecialchars((string) $x, ENT_NOQUOTES);
        $title = $m['since']
            ? ($ru ? 'С ' . $m['since'] . ' до ' . $m['time'] . ' курс доллара изменился в ' . $m['n'] . ' ' . $m['banksWord'] : $m['since'] . ' dan ' . $m['time'] . ' gaça ' . $m['n'] . ' ta bankda dollar kursi özgardi')
            : ($ru ? 'Курс доллара изменился в ' . $m['n'] . ' ' . $m['banksWord'] : $m['n'] . ' ta bankda dollar kursi özgardi');
        $b = $this->best($m['v'], 'USD', 50);
        $L = self::L($lang);
        return '🔔 <b>' . $h($title) . "</b>\n\n"
            . '📊 <a href="' . $this->site($lang, 'usd/') . '">' . $h(sprintf($L['cap_all'], $b['count'])) . "</a>\n" . $this->subLine($lang);
    }

    private function drawCbu(View $v, string $lang)
    {
        $L = self::L($lang);
        [$date, $time, $dmy] = $this->stamp($v, $lang);
        $im = $this->canvas(1440);
        $quiet = $this->quiet();
        $ru = $lang === 'ru';
        $h1 = !$quiet ? $L['h_cbu'] : ($ru ? ['Курс валют на сегодня', 'без изменений'] : ['Bugungi valyuta kursi', 'özgarmadi']);
        $this->header($im, 'USD', $h1[0], $h1[1], $dmy . '   ' . $time, $lang);
        // CBU cards: 3 x 2
        $list = array_values(array_filter(['USD', 'EUR', 'RUB', 'GBP', 'KZT', 'CNY'], fn($c) => $this->cbuOf($v, $c)));
        $cw = 316; $ch = 170; $gx = 26;
        $this->txt($im, $L['cbu'], 30, 800, 60, 436, '#0e1a33');
        foreach (array_slice($list, 0, 6) as $i => $c) {
            $x = 40 + ($i % 3) * ($cw + $gx); $y = 464 + intdiv($i, 3) * ($ch + 22);
            $cb = $this->cbuOf($v, $c);
            $this->rrect($im, $x, $y, $x + $cw, $y + $ch, 24, $this->col($im, '#ffffff'));
            $this->txt($im, $c . ($cb['nominal'] > 1 ? ' ×' . $cb['nominal'] : ''), 26, 800, $x + 28, $y + 50, '#6b7891');
            $this->txt($im, self::rate(round($cb['rate'], 2)), 42, 800, $x + 28, $y + 112, '#0e1a33', 'l', $cw - 40);
            if ($quiet) { // "diff" is the change before the holiday, it would read as today's
                $this->txt($im, $ru ? 'без изменений' : 'özgarişsiz', 24, 700, $x + 28, $y + 148, '#6b7891');
            } elseif (abs($cb['diff']) >= 0.005) {
                $up = $cb['diff'] > 0;
                $this->triangle($im, $x + 38, $y + 146, $up, $up ? '#12a150' : '#d93a3a');
                $this->txt($im, ($up ? '+' : '−') . self::rate(round(abs($cb['diff']), 2)), 24, 700, $x + 56, $y + 148, $up ? '#12a150' : '#d93a3a');
            }
        }
        // best bank rates per currency
        $y = 464 + 2 * ($ch + 22) + 30;
        $this->txt($im, $L['best_buy'] . ' / ' . mb_strtolower($L['best_sell']), 30, 800, 60, $y + 12, '#0e1a33');
        $y += 40;
        foreach (['USD', 'EUR', 'RUB'] as $c) {
            $b = $this->best($v, $c, 1);
            if (!$b['buy'] || !$b['sell']) continue;
            $this->rrect($im, 40, $y, self::W - 40, $y + 118, 24, $this->col($im, '#ffffff'));
            $this->txt($im, $c, 34, 800, 76, $y + 72, '#0e1a33');
            foreach ([[220, $b['buy'][0], 'sell', $L['best_buy'], '#12a150'], [640, $b['sell'][0], 'buy', $L['best_sell'], '#1652f0']] as [$x, $row, $k, $lbl, $col]) {
                $this->txt($im, $lbl . ' · ' . self::short($row['slug'], $row['name'], $lang), 22, 500, $x, $y + 46, '#6b7891', 'l', 380);
                $this->txt($im, self::rate($row[$k]), 36, 800, $x, $y + 92, $col);
            }
            $y += 134;
        }
        $this->footer($im, 1440 - 50, $lang);
        return $im;
    }

    // ---------- sending ----------

    /** Posts one item to the channel. Returns the Telegram message id. */
    public function send(string $kind, string $ccy, ?string $lang = null): int
    {
        $s = $this->settings();
        $lang ??= 'uz';
        $chat = $s['chats'][$lang] ?? '';
        if ($chat === '') {
            throw new RuntimeException('Не указан канал для языка ' . strtoupper($lang) . '.');
        }
        if ($kind === 'series') {
            $v = $this->view($lang);
            $id = 0;
            foreach (self::SERIES as $c) {
                if (!self::quoted($v, $c)) continue; // no bank quotes for this currency today
                $id = $this->send('table', $c, $lang);
                sleep(2);
            }
            return $this->send('top', 'USD', $lang);
        }
        if ($kind === 'text' || !self::gdReady()) {
            $r = $this->sup->api('sendMessage', ['chat_id' => $chat, 'text' => $this->text($ccy, $lang), 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]]);
        } else {
            $png = $this->image($kind, $ccy, $lang);
            $r = $this->sendPhoto($chat, $png, $this->caption($kind, $ccy, $lang));
        }
        $id = (int) ($r['message_id'] ?? 0);
        $this->sup->log('info', 'Канал ' . $chat . ': опубликован пост «' . (self::KINDS[$kind] ?? $kind) . '»' . ($kind === 'cbu' ? '' : ' ' . $ccy));
        return $id;
    }

    /** Posts to every language channel that is set. Returns [lang => message id]; throws only if nothing was posted. */
    public function sendAll(string $kind, string $ccy): array
    {
        $out = [];
        $errors = [];
        foreach ($this->settings()['chats'] as $lang => $chat) {
            if ($chat === '') continue;
            try {
                $out[$lang] = $this->send($kind, $ccy, $lang);
            } catch (Throwable $e) {
                $errors[] = strtoupper($lang) . ': ' . $e->getMessage();
            }
        }
        if (!$out) {
            throw new RuntimeException($errors ? implode('; ', $errors) : 'Не указан ни один канал.');
        }
        return $out;
    }

    private function sendPhoto(string $chat, string $png, string $caption): array
    {
        $token = $this->sup->settings()['token'];
        if ($token === '') {
            throw new RuntimeException('Бот не подключён: сначала подключите его в «Чат поддержки» (тот же бот публикует в канал).');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'kt') . '.png';
        file_put_contents($tmp, $png);
        $ch = curl_init('https://api.telegram.org/bot' . $token . '/sendPhoto');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => ['chat_id' => $chat, 'caption' => $caption, 'parse_mode' => 'HTML', 'photo' => new CURLFile($tmp, 'image/png', 'kurstoday.png')],
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        @unlink($tmp);
        $r = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($r) || empty($r['ok'])) {
            $msg = 'Telegram sendPhoto: ' . (is_array($r) ? (string) ($r['description'] ?? 'error') : ($err ?: 'нет ответа'));
            $this->sup->log('error', 'Канал: ' . $msg . self::channelHint($msg));
            throw new RuntimeException($msg . self::channelHint($msg));
        }
        return $r['result'];
    }

    public static function channelHint(string $e): string
    {
        $e = strtolower($e);
        return match (true) {
            str_contains($e, 'chat not found') => ' → Проверьте имя канала (@...) и что бот добавлен в канал.',
            str_contains($e, 'not enough rights') || str_contains($e, 'need administrator') || str_contains($e, 'not a member') => ' → Сделайте бота администратором канала с правом «Публикация сообщений».',
            default => Support::hint($e),
        };
    }

    /**
     * Called from cron every 30 minutes: posts every scheduled item whose time has come today and that was not posted yet.
     * A post more than 40 minutes late (cron was down) is skipped, so old rates are not published.
     */
    public function runSchedule(?int $now = null): array
    {
        $s = $this->settings();
        if (!$s['on'] || !array_filter($s['chats']) || !$s['schedule']) {
            return [];
        }
        $tz = new DateTimeZone('Asia/Tashkent');
        $now ??= time();
        $day = (new DateTimeImmutable('@' . $now))->setTimezone($tz)->format('Y-m-d');
        $done = [];
        $items = $s['schedule'];
        if ($this->quiet($now)) {
            // one post only (all currencies in one picture), at the first scheduled time
            if (array_filter(array_keys($s['sent']), fn($k) => str_starts_with((string) $k, $day))) return [];
            usort($items, fn($a, $b) => strcmp($a['time'], $b['time']));
            $items = [['time' => $items[0]['time'], 'kind' => 'cbu', 'ccy' => 'USD']];
        }
        foreach ($items as $item) {
            $at = DateTimeImmutable::createFromFormat('Y-m-d H:i', $day . ' ' . $item['time'], $tz);
            if (!$at) continue;
            $key = $day . ' ' . $item['time'] . ' ' . $item['kind'] . ' ' . ($item['ccy'] ?? '');
            $late = $now - $at->getTimestamp();
            if ($late < 0 || $late > 40 * 60 || isset($s['sent'][$key])) continue;
            try {
                $s['sent'][$key] = $this->sendAll($item['kind'], $item['ccy'] ?? 'USD');
                $done[] = $key;
                if (($item['ccy'] ?? 'USD') === 'USD' || in_array($item['kind'], ['series', 'cbu'], true)) {
                    // the alert counts changes from what was just published
                    $s['alert_base'] = ['day' => $day, 'q' => $this->usdSnapshot(), 'at' => time()];
                }
            } catch (Throwable $e) {
                $s['sent'][$key] = 0; // do not retry every run; the error is in the log
                $this->sup->log('error', 'Канал: пост по расписанию ' . $item['time'] . ' не отправлен: ' . $e->getMessage());
            }
        }
        // keep a week of marks
        $s['sent'] = array_filter($s['sent'], fn($k) => substr($k, 0, 10) >= date('Y-m-d', $now - 7 * 86400), ARRAY_FILTER_USE_KEY);
        $this->save($s);
        return $done;
    }

    // ---------- tomorrow's CBU rate ----------

    /** Text post with tomorrow's CBU rates and what it means for buying/selling dollars. */
    /** Fingerprint of tomorrow's main rates: a change means the CBU revised them after the first post. */
    public static function nextSig(array $next): string
    {
        $p = [];
        foreach (['USD', 'EUR', 'RUB', 'KZT'] as $c) {
            if (isset($next[$c])) $p[] = $c . ':' . round($next[$c]['rate'] / max(1, $next[$c]['nominal']), 2);
        }
        return ($next['USD']['date'] ?? '') . '|' . implode(',', $p);
    }

    public function nextText(string $lang, bool $update = false): string
    {
        $v = $this->view($lang);
        $next = $v->cbuNext();
        if (!$next) return '';
        $ru = $lang === 'ru';
        $h = fn($x) => htmlspecialchars((string) $x, ENT_NOQUOTES);
        $dt = new DateTimeImmutable($next['USD']['date']);
        $months = self::L($lang)['months'];
        $date = $dt->format('j') . ($ru ? ' ' : '-') . $months[(int) $dt->format('n') - 1];
        $names = $ru ? ['USD' => 'Доллар', 'EUR' => 'Евро', 'RUB' => 'Рубль', 'KZT' => 'Тенге'] : ['USD' => 'Dollar', 'EUR' => 'Yevro', 'RUB' => 'Rubl', 'KZT' => 'Tenge'];
        $out = $update
            ? '🔄 <b>' . ($ru ? 'Обновление курса ЦБ на завтра, ' . $date : 'Ertangi MB kursi yangilandi, ' . $date) . "</b>\n\n"
            : '📅 <b>' . ($ru ? 'Курс ЦБ на завтра, ' . $date : 'Ertangi MB kursi, ' . $date) . "</b>\n\n";
        $usdD = 0.0;
        foreach (self::CCYS as $c) {
            $n = $next[$c] ?? null; $t = $v->cbu()[$c] ?? null;
            if (!$n || !$t) continue;
            $r = $n['rate'] / max(1, $n['nominal']);
            $d = round($r - $t['rate'] / max(1, $t['nominal']), 2);
            if ($c === 'USD') $usdD = $d;
            $out .= self::flag($c) . ' ' . $names[$c] . ': <b>' . self::rate(round($r, 2)) . '</b> ' . (self::arrow($d) ?: ($ru ? 'без изменений' : 'özgarişsiz')) . "\n";
        }
        $abs = self::rate(abs(round($usdD)));
        $out .= "\n" . (abs($usdD) < 1
            ? ($ru ? '➖ Курс доллара почти не меняется.' : '➖ Dollar kursi deyarli özgarmaydi.')
            : ($usdD > 0
                ? ($ru ? '⬆️ <b>Ожидается повышение курса доллара на +' . $abs . ' сум.</b>'
                       : '⬆️ <b>Dollar kursi +' . $abs . ' sömga oşişi kutilmoqda.</b>')
                : ($ru ? '⬇️ <b>Ожидается снижение курса доллара на −' . $abs . ' сум.</b>'
                       : '⬇️ <b>Dollar kursi −' . $abs . ' sömga pasayişi kutilmoqda.</b>')))
            . "\n\n📊 <a href=\"" . $this->site($lang, 'usd/') . '">' . $h($ru ? 'Курсы всех банков сейчас' : 'Barça banklar kurslari hozir') . "</a>\n" . $this->subLine($lang);
        return $out;
    }

    /** Tomorrow's official CBU rates as [ccy => [rate, diff vs today]]; USD first. */
    private function nextRows(View $v): array
    {
        $next = $v->cbuNext();
        $out = [];
        foreach (self::CCYS as $c) {
            $n = $next[$c] ?? null; $t = $v->cbu()[$c] ?? null;
            if (!$n || !$t) continue;
            $r = $n['rate'] / max(1, $n['nominal']);
            $out[$c] = [round($r, 2), round($r - $t['rate'] / max(1, $t['nominal']), 2)];
        }
        return $out;
    }

    /** Picture for "CBU rate for tomorrow": big USD with its change, then the other currencies (user 12-23). */
    public function nextImage(string $lang, bool $update = false): string
    {
        if (!self::gdReady()) throw new RuntimeException('GD missing');
        $v = $this->view($lang);
        $next = $v->cbuNext();
        $rows = $this->nextRows($v);
        if (!$next || !isset($rows['USD'])) throw new RuntimeException('no tomorrow rate');
        $ru = $lang === 'ru';
        $L = self::L($lang);
        $dt = new DateTimeImmutable($next['USD']['date']);
        $date = $dt->format('j') . ($ru ? ' ' : '-') . $L['months'][(int) $dt->format('n') - 1];
        [, , $dmy] = $this->stamp($v, $lang);
        $this->cbuNow = ['USD' => $this->cbuOf($v, 'USD')];
        $others = array_slice(array_diff_key($rows, ['USD' => 1]), 0, 3, true);
        $h = 400 + 400 + 24 + 30 + count($others) * 100 + 150;
        $im = $this->canvas($h);
        $this->header($im, 'USD', $update ? ($ru ? 'Обновление курса ЦБ' : 'MB kursi yangilandi') : ($ru ? 'Курс ЦБ на завтра' : 'Ertangi MB kursi'),
            $update ? ($ru ? 'на завтра, ' : 'ertaga, ') . $date : $date, $dmy, $lang);
        $red = '#d43c3c'; $green = '#12a150'; $grey = '#6b7891';
        [$r, $d] = $rows['USD'];
        $col = $d >= 0.5 ? $green : ($d <= -0.5 ? $red : $grey);
        $y = 400;
        $this->rrect($im, 40, $y, self::W - 40, $y + 400, 28, $this->col($im, '#ffffff'));
        $this->txt($im, $ru ? 'ДОЛЛАР США, ОФИЦИАЛЬНЫЙ КУРС' : 'AQSH DOLLARI, RASMIY KURS', 24, 700, 80, $y + 70, $grey);
        $bw = $this->txt($im, self::rate($r), 100, 800, 80, $y + 200, '#0e1a33');
        if (abs($d) >= 0.5) {
            $this->triangle($im, 80 + $bw + 50, $y + 180, $d > 0, $col);
            $this->txt($im, ($d > 0 ? '+' : '−') . self::rate(abs($d)), 52, 800, 80 + $bw + 72, $y + 190, $col);
        } else {
            $this->txt($im, $ru ? 'без изменений' : 'özgarişsiz', 40, 800, 80 + $bw + 30, $y + 190, $col);
        }
        imageline($im, 80, $y + 250, self::W - 80, $y + 250, $this->col($im, '#e3e9f4'));
        $hint = abs($d) < 1 ? ($ru ? 'Курс доллара почти не меняется' : 'Dollar kursi deyarli özgarmaydi')
            : ($d > 0 ? ($ru ? 'Завтра доллар дороже: покупать выгоднее сегодня' : 'Ertaga dollar qimmatroq: bugun sotib olgan ma’qul')
                      : ($ru ? 'Завтра доллар дешевле: продавать выгоднее сегодня' : 'Ertaga dollar arzonroq: bugun sotgan ma’qul'));
        $this->txt($im, $hint, 30, 700, 80, $y + 315, $col, 'l', self::W - 160);
        $this->txt($im, $ru ? 'Установлен Центральным банком Узбекистана' : 'Özbekiston Markaziy banki belgilagan', 24, 500, 80, $y + 365, $grey, 'l', self::W - 160);
        $y += 424;
        if ($others) {
            $this->rrect($im, 40, $y, self::W - 40, $y + 30 + count($others) * 100, 28, $this->col($im, '#ffffff'));
            $names = $ru ? ['EUR' => 'Евро', 'RUB' => 'Рубль', 'KZT' => 'Тенге'] : ['EUR' => 'Yevro', 'RUB' => 'Rubl', 'KZT' => 'Tenge'];
            $i = 0;
            foreach ($others as $c => [$r, $d]) {
                $ry = $y + 15 + $i * 100;
                if ($i++) imageline($im, 80, $ry, self::W - 80, $ry, $this->col($im, '#eef2f9'));
                $this->txt($im, $c, 34, 800, 80, $ry + 64, '#0e1a33');
                $this->txt($im, $names[$c] ?? '', 26, 500, 190, $ry + 62, $grey);
                $c2 = $d > 0 ? $green : ($d < 0 ? $red : $grey);
                $dw = abs($d) >= 0.005 ? $this->txt($im, ($d > 0 ? '+' : '−') . self::rate(abs($d)), 28, 700, self::W - 80, $ry + 62, $c2, 'r') : 0;
                if ($dw) $this->triangle($im, self::W - 80 - $dw - 22, $ry + 56, $d > 0, $c2);
                $this->txt($im, self::rate($r), 40, 800, self::W - 80 - max($dw, 120) - 60, $ry + 66, '#0e1a33', 'r');
            }
        }
        $this->footer($im, $h - 50, $lang);
        ob_start();
        imagepng($im, null, 6);
        imagedestroy($im);
        return (string) ob_get_clean();
    }

    /** Short caption under the tomorrow's-rate picture. */
    public function nextCaption(string $lang, bool $update = false): string
    {
        $v = $this->view($lang);
        $next = $v->cbuNext();
        $rows = $this->nextRows($v);
        if (!$next || !isset($rows['USD'])) return '';
        $ru = $lang === 'ru';
        $h = fn($x) => htmlspecialchars((string) $x, ENT_NOQUOTES);
        $dt = new DateTimeImmutable($next['USD']['date']);
        $date = $dt->format('j') . ($ru ? ' ' : '-') . self::L($lang)['months'][(int) $dt->format('n') - 1];
        [$r, $d] = $rows['USD'];
        return ($update ? '🔄 <b>' . ($ru ? 'Обновление курса ЦБ на завтра, ' : 'Ertangi MB kursi yangilandi, ') : '📅 <b>' . ($ru ? 'Курс ЦБ на завтра, ' : 'Ertangi MB kursi, ')) . $date . "</b>\n"
            . '💵 ' . ($ru ? 'Доллар' : 'Dollar') . ': <b>' . self::rate($r) . '</b> ' . (self::arrow($d) ?: ($ru ? 'без изменений' : 'özgarişsiz')) . "\n\n"
            . '📊 <a href="' . $this->site($lang, 'usd/') . '">' . $h($ru ? 'Курсы всех банков сейчас' : 'Barça banklar kurslari hozir') . "</a>\n" . $this->subLine($lang);
    }

    /** "Our forecast was X" line under the official rate, when a forecast for that date was posted today. */
    private function fcCompare(string $lang, array $next): string
    {
        $s = $this->settings();
        $f = $this->store->load('forecast') ?? [];
        if ($s['fc_val'] === null || $s['fc_sent'] === '' || ($f['day'] ?? '') !== $s['fc_sent'] || ($next['USD']['date'] ?? '') <= $s['fc_sent']) return '';
        $r = $next['USD']['rate'] / max(1, $next['USD']['nominal']);
        $diff = abs(round($r - (float) $s['fc_val'], 2));
        return "\n\n🎯 " . ($lang === 'ru'
            ? 'Наш прогноз был ' . self::rate(round((float) $s['fc_val'])) . ($diff < 0.5 ? ': совпал.' : ', разница ' . self::rate($diff) . ' сум.')
            : 'Bizning prognoz ' . self::rate(round((float) $s['fc_val'])) . ' edi' . ($diff < 0.5 ? ': töğri çiqdi.' : ', farq ' . self::rate($diff) . ' söm.'));
    }

    /** From cron: posts tomorrow's CBU rate once, as soon as the CBU has published it (until 22:00). */
    /**
     * Posts tomorrow's CBU rate once per date. If the CBU later revises it, posts one "update" post per change
     * (at most 3 a day), titled as an update.
     */
    public function runCbuNext(?int $now = null): ?string
    {
        $s = $this->settings();
        if (empty($s['next_on']) || !array_filter($s['chats']) || self::weekend($now)) return null;
        $next = $this->view('ru')->cbuNext();
        $date = $next['USD']['date'] ?? '';
        if ($date === '') return null;
        $sig = self::nextSig($next);
        $first = $s['next_sent'] !== $date;
        if (!$first && $s['next_sig'] === '') { // posted before revisions were tracked: just remember what was posted
            $s['next_sig'] = $sig;
            $this->save($s);
            return null;
        }
        if (!$first && ($s['next_sig'] === $sig || (int) $s['next_upd'] >= 3)) return null;
        $hour = (int) (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new DateTimeZone('Asia/Tashkent'))->format('G');
        if ($hour >= 22) return null;
        foreach ($s['chats'] as $lang => $chat) {
            if ($chat === '') continue;
            try {
                if (self::gdReady()) $this->sendPhoto($chat, $this->nextImage($lang, !$first), $this->nextCaption($lang, !$first));
                else $this->sup->api('sendMessage', ['chat_id' => $chat, 'text' => $this->nextText($lang, !$first), 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]]);
            } catch (Throwable $e) {
                $this->sup->log('error', 'Канал ' . $chat . ': пост «курс ЦБ на завтра» не отправлен: ' . $e->getMessage());
            }
        }
        $s = $this->settings();
        $s['next_sent'] = $date;
        $s['next_sig'] = $sig;
        $s['next_upd'] = $first ? 0 : (int) $s['next_upd'] + 1;
        $this->save($s);
        $this->sup->log('info', 'Канал: ' . ($first ? 'опубликован' : 'обновлён') . ' курс ЦБ на ' . $date);
        return $date;
    }

    // ---------- own forecast of tomorrow's CBU rate ----------

    /** Forecast post text; '' when there is no forecast for today. $st = storage/forecast.json. */
    public function forecastText(string $lang, ?array $st = null): string
    {
        $st ??= $this->store->load('forecast') ?? [];
        if (empty($st['pred'])) return '';
        $v = $this->view($lang);
        $t = $v->cbu()['USD'] ?? null;
        if (!$t) return '';
        $ru = $lang === 'ru';
        $h = fn($x) => htmlspecialchars((string) $x, ENT_NOQUOTES);
        $today = $t['rate'] / max(1, $t['nominal']);
        $pred = round((float) $st['pred']); // whole sums in posts (user's wish): 12 193,33 -> 12 193, +7,56 -> +8
        $d = round((float) $st['pred'] - $today);
        $dt = (new DateTimeImmutable(($st['day'] ?: 'today') . ' 12:00', new DateTimeZone('Asia/Tashkent')))->modify('+1 day');
        $months = self::L($lang)['months'];
        $date = $dt->format('j') . ($ru ? ' ' : '-') . $months[(int) $dt->format('n') - 1];
        $abs = self::rate(abs(round($d)));
        $out = '🔮 <b>' . ($ru ? 'Прогноз курса ЦБ на завтра, ' . $date : 'Ertangi MB kursi prognozi, ' . $date) . "</b>\n\n"
            . '🇺🇸 ' . ($ru ? 'Доллар' : 'Dollar') . ': <b>≈ ' . self::rate($pred) . '</b> ' . (self::arrow($d) ?: ($ru ? 'без изменений' : 'özgarişsiz'))
            . ' (' . ($ru ? 'сегодня ' : 'bugun ') . self::rate(round($today, 2)) . ")\n\n"
            . (abs($d) < 1
                ? ($ru ? '➖ Курс почти не изменится.' : '➖ Kurs deyarli özgarmaydi.')
                : ($d > 0
                    ? ($ru ? '⬆️ Ожидается рост: купить выгоднее сегодня.' : '⬆️ Oşiş kutilmoqda: bugun sotib olgan ma’qul.')
                    : ($ru ? '⬇️ Ожидается снижение: продать выгоднее сегодня.' : '⬇️ Pasayiş kutilmoqda: bugun sotgan ma’qul.')))
            . "\n\n📊 <a href=\"" . $this->site($lang, 'usd/') . '">' . $h($ru ? 'Курсы всех банков сейчас' : 'Barça banklar kurslari hozir') . "</a>\n" . $this->subLine($lang);
        return $out;
    }

    /**
     * One forecast post a day (user 12-28): as soon as there is an exchange-based forecast, else the model's at fc_after.
     * Nothing once the CBU has published tomorrow's rate: that has its own post.
     */
    public function runForecast(?int $now = null): ?float
    {
        $s = $this->settings();
        if (empty($s['fc_on']) || !array_filter($s['chats'])) return null;
        $now ??= time();
        if ($this->quiet($now)) return null;
        $tz = new DateTimeZone('Asia/Tashkent');
        $local = (new DateTimeImmutable('@' . $now))->setTimezone($tz);
        $day = $local->format('Y-m-d');
        $st = $this->store->load('forecast') ?? [];
        if (($st['day'] ?? '') !== $day || empty($st['pred']) || $local->format('H:i') >= '20:00') return null;
        $next = $this->view('ru')->cbuNext();
        if ($next && ($next['USD']['date'] ?? '') > $day) return null;
        $pred = (float) $st['pred'];
        if ($s['fc_sent'] === $day) return null;
        // Rate-change alerts wait for this post (user's rule 12-14).
        $exch = in_array($st['src'] ?? '', ['open', 'wavg'], true);
        if (!$exch && $local->format('H:i') < ($s['fc_after'] ?: '13:00')) return null;
        $n = 0;
        foreach ($s['chats'] as $lang => $chat) {
            if ($chat === '') continue;
            try {
                if (self::gdReady()) { // picture + the short text as caption (user's wish 12-17)
                    $this->sendPhoto($chat, $this->forecastImage($lang, $st), $this->forecastText($lang, $st));
                } else {
                    $this->sup->api('sendMessage', ['chat_id' => $chat, 'text' => $this->forecastText($lang, $st), 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]]);
                }
                $n++;
            } catch (Throwable $e) {
                $this->sup->log('error', 'Канал ' . $chat . ': прогноз курса ЦБ не отправлен: ' . $e->getMessage());
            }
        }
        $s = $this->settings();
        $s['fc_at'] = $now;
        $s['fc_sent'] = $day;
        $s['fc_val'] = $pred;
        $s['fc_src'] = (string) ($st['src'] ?? '');
        $this->save($s);
        if ($n) $this->sup->log('info', 'Канал: прогноз курса ЦБ на завтра ' . $pred . ' (' . ($st['src'] ?? '') . ')');
        return $pred;
    }

    // ---------- rate change alerts ----------

    /**
     * True when alerts may go: the forecast post went out today at least 5 minutes ago, or forecasts are off,
     * or there is no forecast at all today and it is past fc_after (so a broken source never silences alerts).
     */
    private function forecastDone(array $s, DateTimeImmutable $local, int $now): bool
    {
        if (empty($s['fc_on'])) return true;
        $day = $local->format('Y-m-d');
        if ($s['fc_sent'] === $day) return $now - (int) ($s['fc_at'] ?? 0) >= 300;
        $st = $this->store->load('forecast') ?? [];
        $has = ($st['day'] ?? '') === $day && !empty($st['pred']);
        return !$has && $local->format('H:i') >= ($s['fc_after'] ?: '13:00');
    }

    /** USD quotes now: slug => [buy, sell]. */
    private function usdSnapshot(): array
    {
        $out = [];
        foreach (self::quoted($this->view('ru'), 'USD') as $b) {
            $out[$b['slug']] = [$b['buy'], $b['sell']];
        }
        return $out;
    }

    /**
     * Called from cron after each rate update. When the dollar rate changed in at least alert_min banks
     * since the last published dollar post or alert, posts what changed to every language channel.
     * Works in the daytime only (from alertStart() to 18:00, user 12-12); overnight and morning changes are covered by the morning post.
     */
    /**
     * When change alerts start each day: at the morning series post (else the first scheduled dollar post) (it publishes the morning rates
     * and resets the base), or at 10:00 when no such post is scheduled. Never before 08:00.
     */
    public static function alertStart(array $s): string
    {
        $series = $times = [];
        if (!empty($s['on'])) {
            foreach ($s['schedule'] ?? [] as $item) {
                if (($item['kind'] ?? '') === 'series') {
                    $series[] = (string) $item['time'];
                } elseif (($item['ccy'] ?? 'USD') === 'USD' || ($item['kind'] ?? '') === 'cbu') {
                    $times[] = (string) $item['time'];
                }
            }
        }
        // the morning series comes first if there is one (user's rule), else the first dollar post
        return max('08:00', $series ? min($series) : ($times ? min($times) : '10:00'));
    }

    public function runAlerts(?int $now = null): ?int
    {
        $s = $this->settings();
        if (empty($s['alert_on']) || !array_filter($s['chats'])) {
            return null;
        }
        $now ??= time();
        $local = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('Asia/Tashkent'));
        $day = $local->format('Y-m-d');
        $cur = $this->usdSnapshot();
        $base = $s['alert_base'] ?? [];
        $hour = (int) $local->format('G');
        if ($this->quiet($now) || empty($base['q']) || ($base['day'] ?? '') !== $day || $local->format('H:i') < self::alertStart($s) || $local->format('H:i') > '18:05') { // until the 18:00 run (user's choice)
            // a new day, the night, or the banks' morning repricing before the first morning post:
            // keep counting from the current rates (morning rates are covered by that post)
            $s['alert_base'] = ['day' => $day, 'q' => $cur, 'at' => $now];
            $this->save($s);
            return null;
        }
        $changed = [];
        foreach ($cur as $slug => [$buy, $sell]) {
            $old = $base['q'][$slug] ?? null;
            if ($old && ($old[0] != $buy || $old[1] != $sell)) {
                $changed[$slug] = [$old, [$buy, $sell]];
            }
        }
        $min = max(1, (int) ($s['alert_min'] ?? 5));
        if (!$this->forecastDone($s, $local, $now)) {
            return null; // alerts only after the day's forecast post (user's rule 12-14); base keeps counting
        }
        if (count($changed) < $min) {
            return null;
        }
        $n = 0;
        foreach ($s['chats'] as $lang => $chat) {
            if ($chat === '') continue;
            try {
                if (self::gdReady()) { // picture + short caption (user's wish 12-17)
                    $this->sendPhoto($chat, $this->alertImage($changed, $lang, $base['at'] ?? null), $this->alertCaption($changed, $lang, $base['at'] ?? null));
                } else {
                    $this->sup->api('sendMessage', ['chat_id' => $chat, 'text' => $this->alertText($changed, $lang, $base['at'] ?? null), 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]]);
                }
                $n++;
            } catch (Throwable $e) {
                $this->sup->log('error', 'Канал ' . $chat . ': уведомление об изменении курса не отправлено: ' . $e->getMessage());
            }
        }
        $s = $this->settings();
        $s['alert_base'] = ['day' => $day, 'q' => $cur, 'at' => $now];
        $s['alert_last'] = $now;
        $this->save($s);
        if ($n) {
            $this->sup->log('info', 'Канал: уведомление, курс доллара изменился в ' . count($changed) . ' банках');
        }
        return count($changed);
    }

    /** Changes counted so far against the base, and a text preview (sample data when nothing has changed yet). */
    public function alertPreview(string $lang): array
    {
        $s = $this->settings();
        $cur = $this->usdSnapshot();
        $changed = [];
        foreach ($cur as $slug => [$buy, $sell]) {
            $old = $s['alert_base']['q'][$slug] ?? null;
            if ($old && ($old[0] != $buy || $old[1] != $sell)) $changed[$slug] = [$old, [$buy, $sell]];
        }
        $count = count($changed);
        $sample = false;
        if ($count < 2) {
            $sample = true;
            $changed = [];
            foreach (array_slice($cur, 0, max(2, (int) $s['alert_min']), true) as $slug => [$buy, $sell]) {
                $changed[$slug] = [[$buy === null ? null : $buy - 20, $sell === null ? null : $sell - 10], [$buy, $sell]];
            }
        }
        return ['count' => $count, 'sample' => $sample, 'text' => $this->alertText($changed, $lang, $s['alert_base']['at'] ?? null)];
    }

    /** After a dollar post the alert counts changes from what was just published. */
    public function resetAlertBase(): void
    {
        $s = $this->settings();
        $s['alert_base'] = ['day' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Tashkent')))->format('Y-m-d'), 'q' => $this->usdSnapshot(), 'at' => time()];
        $this->save($s);
    }

    public function alertText(array $changed, string $lang, ?int $from = null): string
    {
        $v = $this->view($lang);
        $L = self::L($lang);
        $ru = $lang === 'ru';
        [, $time, $dmy] = $this->stamp($v, $lang);
        $h = fn($x) => htmlspecialchars((string) $x, ENT_NOQUOTES);
        $names = [];
        foreach ($v->banks('USD') as $b) { $names[$b['slug']] = self::short($b['slug'], $b['name'], $lang); }
        $fmt = function (?float $a, ?float $b): string {
            if ($a == $b) return $b === null ? '—' : self::rate($b);
            $arrow = $a === null || $b === null ? '' : ($b > $a ? ' 🔺' : ' 🔻');
            return ($a === null ? '—' : self::rate($a)) . ' → <b>' . ($b === null ? '—' : self::rate($b)) . '</b>' . $arrow;
        };
        $tz = new DateTimeZone('Asia/Tashkent');
        $hm = fn(int $t) => (new DateTimeImmutable('@' . $t))->setTimezone($tz)->format('H:i');
        // Period since the previous post (user's wish: "from 12:00 to 18:00 these banks changed"); a base set before 07:00 means "since the morning".
        $since = $from && $hm($from) >= '07:00' && $hm($from) < $time ? $hm($from) : null;
        $n = count($changed);
        $title = $since
            ? ($ru ? 'С ' . $since . ' до ' . $time . ' курс доллара изменился в ' . $n . ' ' . self::plural($n, 'банке', 'банках', 'банках') : $since . ' dan ' . $time . ' gaça ' . $n . ' ta bankda dollar kursi özgardi')
            : ($ru ? 'В течение дня курс доллара изменился в ' . $n . ' ' . self::plural($n, 'банке', 'банках', 'банках') : 'Kun davomida ' . $n . ' ta bankda dollar kursi özgardi');
        // When each bank changed (last change in the period), from the rate history.
        $hist = ($this->store->load('bank_history') ?? [])['USD'] ?? [];
        $when = [];
        foreach ($changed as $slug => $_) {
            foreach (array_reverse($hist[$slug] ?? []) as $r) {
                if ($from && $r[0] > $from) { $when[$slug] = $hm((int) $r[0]); break; }
            }
        }
        $out = '🔔 <b>' . $title . "</b>\n"
            . '📆 ' . $dmy . ' · 🕑 ' . $time . "\n\n";
        $i = 0;
        foreach ($changed as $slug => [$old, $new]) {
            if (++$i > 12) break;
            $out .= '🏦 <b>' . $h($names[$slug] ?? $slug) . '</b>' . (isset($when[$slug]) ? ' · ' . $when[$slug] : '') . "\n"
                . '   ' . ($ru ? 'Покупка' : 'Sotib oliş') . ': ' . $fmt($old[0], $new[0]) . "\n"
                . '   ' . ($ru ? 'Продажа' : 'Sotiş') . ': ' . $fmt($old[1], $new[1]) . "\n";
        }
        if (count($changed) > 12) {
            $out .= ($ru ? '…и ещё ' . (count($changed) - 12) : '…yana ' . (count($changed) - 12) . ' ta bank') . "\n";
        }
        $b = $this->best($v, 'USD', 50);
        $out .= "\n";
        if ($b['buy']) $out .= $this->bestLine($b, 'buy', $lang);
        if ($b['sell']) $out .= $this->bestLine($b, 'sell', $lang);
        return $out . "\n📊 <a href=\"" . $this->site($lang, 'usd/') . '">' . $h(sprintf($L['cap_all'], $b['count'])) . "</a>\n" . $this->subLine($lang);
    }

    private static function plural(int $n, string $one, string $few, string $many): string
    {
        $m10 = $n % 10; $m100 = $n % 100;
        return $m10 === 1 && $m100 !== 11 ? $one : ($m10 >= 2 && $m10 <= 4 && ($m100 < 12 || $m100 > 14) ? $few : $many);
    }
}

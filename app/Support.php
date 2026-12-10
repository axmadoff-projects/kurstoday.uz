<?php
declare(strict_types=1);

/**
 * Support chat: visitors write from the site widget, each conversation becomes a topic ("room") in a
 * Telegram group with Topics turned on; operator replies in that topic come back to the visitor.
 *
 * storage/support.json  bot settings: token, secret (webhook), bot, chat_id, chat_title, forum, bind_code, on
 * storage/chat/{key}.json  one conversation: id, created, name, contact, page, lang, thread, closed, msgs[]
 * storage/chat/index.json  seq, thread id -> key, telegram message id -> key, recent new-conversation times per IP hash
 */
final class Support
{
    public const MAX_TEXT = 1000;

    private string $dir;

    public function __construct(private Store $store, string $storage)
    {
        $this->dir = $storage . '/chat';
    }

    public static function fromConfig(array $config): self
    {
        require_once __DIR__ . '/Store.php';
        return new self(new Store($config['storage']), $config['storage']);
    }

    public function settings(): array
    {
        return ($this->store->load('support') ?? []) + ['token' => '', 'secret' => '', 'bot' => '', 'chat_id' => 0, 'chat_title' => '', 'forum' => false, 'bind_code' => '', 'on' => false];
    }

    public function saveSettings(array $s): void { $this->store->save($s, 'support'); }

    /** The widget is shown only when switched on and a group is connected. */
    public function enabled(): bool
    {
        $s = $this->settings();
        return $s['on'] && $s['token'] !== '' && $s['chat_id'] !== 0;
    }

    /** The widget's script tag for a page, or '' when the chat is off. Errors never break the page. */
    public static function tag(array $config, bool $ru): string
    {
        try {
            if (!self::fromConfig($config)->enabled()) {
                return '';
            }
        } catch (Throwable) {
            return '';
        }
        $v = @filemtime(__DIR__ . '/../assets/chat.js') ?: 1;
        return '<script src="/assets/chat.js?v=' . $v . '" data-lang="' . ($ru ? 'ru' : 'uz') . '" defer></script>' . "\n";
    }

    // ---------- Telegram Bot API ----------

    public function api(string $method, array $params = [], ?string $token = null, bool $retried = false): array
    {
        $token ??= $this->settings()['token'];
        if ($token === '') {
            throw new RuntimeException('Токен бота не задан');
        }
        $ch = curl_init('https://api.telegram.org/bot' . $token . '/' . $method);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($params, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        $r = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($r) || empty($r['ok'])) {
            // The group became a supergroup (happens when Topics are switched on): it has a new id. Follow it once.
            $new = (int) ($r['parameters']['migrate_to_chat_id'] ?? 0);
            if ($new && !$retried && isset($params['chat_id'])) {
                $s = $this->settings();
                if ((int) $params['chat_id'] === (int) $s['chat_id']) {
                    $s['chat_id'] = $new;
                    $this->saveSettings($s);
                    $this->log('info', 'Группа стала супергруппой, новый ID сохранён автоматически');
                }
                $params['chat_id'] = $new;
                return $this->api($method, $params, $token, true);
            }
            // Never put the token into the message: the URL is not repeated here.
            $msg = 'Telegram ' . $method . ': ' . (is_array($r) ? (string) ($r['description'] ?? 'error') : ($err ?: 'нет ответа'));
            $this->log('error', $msg . self::hint($msg));
            throw new RuntimeException($msg);
        }
        return is_array($r['result'] ?? null) ? $r['result'] : ['value' => $r['result'] ?? null];
    }

    /** A plain-language fix for common Telegram errors. */
    public static function hint(string $error): string
    {
        $e = strtolower($error);
        return match (true) {
            str_contains($e, 'not enough rights') && str_contains($e, 'topic') => ' → Сделайте бота администратором группы с правом «Управление темами».',
            str_contains($e, 'not enough rights') => ' → Сделайте бота администратором группы (права: отправка сообщений, управление темами).',
            str_contains($e, 'chat not found') => ' → Бот не состоит в группе: добавьте его снова и отправьте /bind с новым кодом («Сменить группу»).',
            str_contains($e, 'bot was kicked') || str_contains($e, 'not a member') => ' → Бота удалили из группы: добавьте его снова администратором.',
            str_contains($e, 'chat is not a forum') || str_contains($e, 'topic') && str_contains($e, 'not') => ' → В группе выключены «Темы»: включите их в настройках группы.',
            str_contains($e, 'unauthorized') => ' → Токен неверный или отозван: вставьте новый токен от @BotFather.',
            str_contains($e, 'too many requests') => ' → Telegram просит подождать: повторится автоматически.',
            default => '',
        };
    }

    // ---------- log ----------

    public function log(string $level, string $text): void
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
        $f = $this->dir . '/log.jsonl';
        if (is_file($f) && filesize($f) > 512 * 1024) {
            $lines = file($f, FILE_IGNORE_NEW_LINES) ?: [];
            file_put_contents($f, implode("\n", array_slice($lines, -1000)) . "\n", LOCK_EX);
        }
        @file_put_contents($f, json_encode(['t' => time(), 'l' => $level, 'x' => mb_substr($text, 0, 400)], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    }

    /** Newest first. */
    public function logLines(int $limit = 200): array
    {
        $f = $this->dir . '/log.jsonl';
        $lines = is_file($f) ? array_slice(file($f, FILE_IGNORE_NEW_LINES) ?: [], -$limit) : [];
        return array_reverse(array_values(array_filter(array_map(fn($l) => json_decode($l, true), $lines), 'is_array')));
    }

    // ---------- admin tools ----------

    /**
     * Checks every link of the chain and says what to fix.
     * @return list<array{0:bool|null,1:string,2:string}> [ok, check, detail]
     */
    public function diagnose(string $siteUrl): array
    {
        $s = $this->settings();
        $out = [];
        if ($s['token'] === '') {
            return [[false, 'Токен бота', 'Не задан. Вставьте токен от @BotFather и сохраните.']];
        }
        try {
            $me = $this->api('getMe');
            $out[] = [true, 'Бот', '@' . ($me['username'] ?? '?')];
            $botId = (int) ($me['id'] ?? 0);
        } catch (Throwable $e) {
            return [[false, 'Бот', $e->getMessage() . self::hint($e->getMessage())]];
        }
        try {
            $w = $this->api('getWebhookInfo');
            $want = rtrim($siteUrl, '/') . '/api/tg.php';
            if (($w['url'] ?? '') !== $want) {
                $out[] = [false, 'Связь Telegram → сайт', 'Вебхук не установлен. Нажмите «Переподключить вебхук».'];
            } elseif (!empty($w['last_error_message']) && time() - (int) ($w['last_error_date'] ?? 0) < 3600) {
                $out[] = [false, 'Связь Telegram → сайт', 'Последняя ошибка ' . date('H:i', (int) $w['last_error_date']) . ': ' . $w['last_error_message'] . ' → Нажмите «Переподключить вебхук».'];
            } else {
                $out[] = [true, 'Связь Telegram → сайт', 'В норме' . (!empty($w['pending_update_count']) ? ', в очереди ' . $w['pending_update_count'] : '')];
            }
        } catch (Throwable $e) {
            $out[] = [false, 'Связь Telegram → сайт', $e->getMessage()];
        }
        if (!$s['chat_id']) {
            $out[] = [false, 'Группа', $s['bind_code'] ? 'Не подключена. Отправьте в группу /bind ' . $s['bind_code'] : 'Не подключена. Нажмите «Сменить группу», чтобы получить код.'];
            return $out;
        }
        try {
            $chat = $this->api('getChat', ['chat_id' => $s['chat_id']]);
            $s = $this->settings();
            $forum = (bool) ($chat['is_forum'] ?? false);
            if ($forum !== $s['forum'] || ($chat['title'] ?? '') !== $s['chat_title']) {
                $s['forum'] = $forum;
                $s['chat_title'] = mb_substr((string) ($chat['title'] ?? ''), 0, 80);
                $this->saveSettings($s);
            }
            $out[] = [true, 'Группа', $s['chat_title'] ?: (string) $s['chat_id']];
            $out[] = [$forum, 'Темы в группе', $forum ? 'Включены: каждое обращение будет отдельной темой' : 'Выключены. Включите «Темы» в настройках группы, иначе обращения идут общим списком.'];
        } catch (Throwable $e) {
            $out[] = [false, 'Группа', $e->getMessage() . self::hint($e->getMessage())];
            return $out;
        }
        try {
            $m = $this->api('getChatMember', ['chat_id' => $s['chat_id'], 'user_id' => $botId]);
            $admin = in_array($m['status'] ?? '', ['administrator', 'creator'], true);
            $out[] = [$admin, 'Бот — администратор', $admin ? 'Да' : 'Нет. Сделайте бота администратором группы.'];
            if ($admin && $s['forum']) {
                $topics = (bool) ($m['can_manage_topics'] ?? false);
                $out[] = [$topics, 'Право «Управление темами»', $topics ? 'Есть' : 'Нет. В правах администратора бота включите «Управление темами».'];
            }
        } catch (Throwable $e) {
            $out[] = [false, 'Права бота', $e->getMessage()];
        }
        $out[] = [$s['on'], 'Чат на сайте', $s['on'] ? 'Включён' : 'Выключен переключателем «Показывать чат на сайте»'];
        return $out;
    }

    /** Sends a test message, as a topic when Topics are on, so the whole path is tried. */
    public function testMessage(): string
    {
        $s = $this->settings();
        $p = ['chat_id' => $s['chat_id'], 'text' => 'Проверка: чат поддержки kurstoday.uz работает. Эту тему можно удалить.'];
        if ($s['forum']) {
            $t = $this->api('createForumTopic', ['chat_id' => $s['chat_id'], 'name' => 'Проверка связи']);
            $p['message_thread_id'] = (int) $t['message_thread_id'];
        }
        $this->api('sendMessage', $p);
        $this->log('info', 'Тестовое сообщение отправлено' . ($s['forum'] ? ' (создана тема «Проверка связи»)' : ''));
        return $s['forum'] ? 'В группе создана тема «Проверка связи» с тестовым сообщением.' : 'Тестовое сообщение отправлено в группу.';
    }

    /** Forgets the bot and the group (and removes the webhook). Conversations stay. */
    public function disconnect(): void
    {
        try { $this->api('deleteWebhook'); } catch (Throwable) {}
        $this->store->save(['on' => false], 'support');
        $this->log('info', 'Подключение сброшено');
    }

    /** Deletes all conversations and the topic index. Returns how many were removed. */
    public function clearHistory(): int
    {
        $n = 0;
        foreach (glob($this->dir . '/*.json') ?: [] as $f) {
            if (basename($f) === 'index.json') {
                continue;
            }
            @unlink($f) && $n++;
        }
        $this->withIndex(function (array &$idx) { $seq = $idx['seq']; $idx = ['seq' => $seq, 'threads' => [], 'msgs' => [], 'ips' => []]; return null; });
        $this->log('info', 'История обращений очищена: ' . $n);
        return $n;
    }

    // ---------- conversations ----------

    public static function validToken(mixed $t): bool { return is_string($t) && preg_match('~^[a-f0-9]{32}$~', $t) === 1; }
    private function key(string $token): string { return substr(hash('sha256', 'kt-chat|' . $token), 0, 24); }
    private function file(string $key): string { return $this->dir . '/' . $key . '.json'; }

    public function load(string $token): ?array { return $this->loadKey($this->key($token)); }

    private function loadKey(string $key): ?array
    {
        if (!preg_match('~^[a-f0-9]{24}$~', $key) || !is_file($this->file($key))) {
            return null;
        }
        $c = json_decode((string) file_get_contents($this->file($key)), true);
        return is_array($c) ? $c : null;
    }

    private function saveConv(array $c): void
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
        $tmp = $this->file($c['key']) . '.' . getmypid() . '.tmp';
        file_put_contents($tmp, json_encode($c, JSON_UNESCAPED_UNICODE), LOCK_EX);
        rename($tmp, $this->file($c['key']));
    }

    /** Runs $fn on the index under an exclusive lock and saves what it returns. */
    private function withIndex(callable $fn): mixed
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
        $fh = fopen($this->dir . '/index.json', 'c+');
        flock($fh, LOCK_EX);
        $idx = json_decode((string) stream_get_contents($fh), true);
        $idx = (is_array($idx) ? $idx : []) + ['seq' => 0, 'threads' => [], 'msgs' => [], 'ips' => []];
        $out = $fn($idx);
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($idx));
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);
        return $out;
    }

    /** Visitor message. Returns the conversation, or an error string for the widget. */
    public function visitorSays(string $token, string $text, array $meta, string $ip): array|string
    {
        $text = trim(preg_replace('~[\x00-\x08\x0B\x0C\x0E-\x1F]~u', '', $text) ?? '');
        if ($text === '' || mb_strlen($text) > self::MAX_TEXT) {
            return 'text';
        }
        $s = $this->settings();
        if (!$this->enabled()) {
            return 'off';
        }
        $c = $this->load($token);
        $now = time();
        if ($c) {
            $recent = array_filter($c['msgs'], fn($m) => $m['f'] === 'u' && $m['t'] > $now - 60);
            if (count($recent) >= 8) {
                return 'slow';
            }
        } else {
            $ipKey = substr(hash('sha256', 'kt-ip|' . $ip), 0, 16);
            $id = $this->withIndex(function (array &$idx) use ($ipKey, $now) {
                $times = array_values(array_filter($idx['ips'][$ipKey] ?? [], fn($t) => $t > $now - 3600));
                foreach ($idx['ips'] as $k => $v) {
                    if (max($v ?: [0]) < $now - 3600) {
                        unset($idx['ips'][$k]);
                    }
                }
                if (count($times) >= 5) {
                    return 0;
                }
                $times[] = $now;
                $idx['ips'][$ipKey] = $times;
                return ++$idx['seq'];
            });
            if (!$id) {
                return 'slow';
            }
            $c = [
                'key' => $this->key($token), 'id' => $id, 'created' => $now, 'thread' => 0, 'closed' => false,
                'name' => mb_substr(trim((string) ($meta['name'] ?? '')), 0, 40),
                'contact' => mb_substr(trim((string) ($meta['contact'] ?? '')), 0, 60),
                'page' => mb_substr((string) ($meta['page'] ?? ''), 0, 120),
                'lang' => ($meta['lang'] ?? '') === 'ru' ? 'ru' : 'uz',
                'device' => ($meta['device'] ?? '') === 'm' ? 'телефон' : 'компьютер',
                'msgs' => [],
            ];
        }
        $c['msgs'][] = ['f' => 'u', 't' => $now, 'x' => $text];
        unset($c['err']);
        $this->saveConv($c);
        try {
            $this->forward($c, $text, $s);
        } catch (Throwable $e) {
            $c['err'] = mb_substr($e->getMessage() . self::hint($e->getMessage()), 0, 300);
            $this->log('error', 'Обращение #' . $c['id'] . ' не доставлено в Telegram: ' . $e->getMessage());
        }
        $this->saveConv($c);
        return $c;
    }

    /** Sends the visitor's message to the group: into the conversation's topic, opening one if needed. */
    private function forward(array &$c, string $text, array $s): void
    {
        $chat = $s['chat_id'];
        $isNew = count($c['msgs']) === 1 || ($c['closed'] ?? false);
        if ($s['forum'] && !$c['thread']) {
            $title = '#' . $c['id'] . ' · ' . ($c['name'] !== '' ? $c['name'] : ($c['lang'] === 'ru' ? 'Гость' : 'Mehmon'));
            try {
                $t = $this->api('createForumTopic', ['chat_id' => $chat, 'name' => mb_substr($title, 0, 120), 'icon_color' => 7322096]);
                $c['thread'] = (int) $t['message_thread_id'];
                $tid = $c['thread'];
                $key = $c['key'];
                $this->withIndex(function (array &$idx) use ($tid, $key) { $idx['threads'][(string) $tid] = $key; return null; });
                $this->log('info', 'Обращение #' . $c['id'] . ': создана тема');
            } catch (Throwable) {
                // No topic (no rights?): still deliver to the general chat; the operator answers with reply.
                $isNew = true;
                $chat = $this->settings()['chat_id'];
            }
        } elseif ($s['forum'] && ($c['closed'] ?? false)) {
            try { $this->api('reopenForumTopic', ['chat_id' => $chat, 'message_thread_id' => $c['thread']]); } catch (Throwable) {}
        }
        $c['closed'] = false;
        $h = fn($v) => htmlspecialchars((string) $v, ENT_NOQUOTES);
        $head = '';
        if ($isNew) {
            $head = '<b>Обращение #' . $c['id'] . '</b>'
                . ($c['name'] !== '' ? "\nИмя: " . $h($c['name']) : '')
                . ($c['contact'] !== '' ? "\nКонтакт: " . $h($c['contact']) : '')
                . "\nСтраница: " . $h($c['page'] ?: '/') . ' · ' . ($c['lang'] === 'ru' ? 'RU' : 'UZ') . ' · ' . $c['device']
                . "\n\n";
        } elseif (!$s['forum']) {
            $head = '<b>#' . $c['id'] . '</b> ';
        }
        if (!$c['thread'] && $s['forum'] && !$isNew) {
            $head = '<b>#' . $c['id'] . '</b> ';
        }
        if (!$c['thread'] && $isNew) {
            $head .= "<i>Ответьте на это сообщение (reply), чтобы ответ ушёл посетителю.</i>\n\n";
        }
        $p = ['chat_id' => $chat, 'text' => $head . $h($text), 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]];
        if ($c['thread']) {
            $p['message_thread_id'] = $c['thread'];
        }
        $m = $this->api('sendMessage', $p);
        $mid = (int) ($m['message_id'] ?? 0);
        $key = $c['key'];
        if ($mid) {
            $this->withIndex(function (array &$idx) use ($mid, $key) {
                $idx['msgs'][(string) $mid] = $key;
                if (count($idx['msgs']) > 3000) {
                    $idx['msgs'] = array_slice($idx['msgs'], -2000, null, true);
                }
                return null;
            });
        }
    }

    /** A Telegram update from the webhook. */
    public function handleUpdate(array $u): void
    {
        $m = $u['message'] ?? null;
        if (!is_array($m) || ($m['from']['is_bot'] ?? false)) {
            return;
        }
        $s = $this->settings();
        $chatId = (int) ($m['chat']['id'] ?? 0);
        $text = (string) ($m['text'] ?? $m['caption'] ?? '');
        if (!empty($m['migrate_to_chat_id']) && $chatId === (int) $s['chat_id']) {
            $s['chat_id'] = (int) $m['migrate_to_chat_id'];
            $this->saveSettings($s);
            $this->log('info', 'Группа стала супергруппой, новый ID сохранён автоматически');
            return;
        }

        // Binding the group: "/bind CODE" (also "/bind@bot CODE") from the code shown in the admin panel.
        if (preg_match('~^/bind(?:@\w+)?\s+([A-Za-z0-9]{6,20})\s*$~', $text, $b)) {
            if ($s['bind_code'] === '' || !hash_equals($s['bind_code'], $b[1])) {
                $this->log('warn', 'Команда /bind с неверным или устаревшим кодом');
            }
            if ($s['bind_code'] !== '' && hash_equals($s['bind_code'], $b[1]) && in_array($m['chat']['type'] ?? '', ['group', 'supergroup'], true)) {
                $s['chat_id'] = $chatId;
                $s['chat_title'] = mb_substr((string) ($m['chat']['title'] ?? ''), 0, 80);
                $s['forum'] = (bool) ($m['chat']['is_forum'] ?? false);
                $s['bind_code'] = '';
                $this->saveSettings($s);
                $this->log('info', 'Подключена группа «' . $s['chat_title'] . '»' . ($s['forum'] ? ' (темы включены)' : ' (темы выключены)'));
                $this->api('sendMessage', ['chat_id' => $chatId, 'text' => $s['forum']
                    ? 'Группа подключена. Каждое обращение с сайта будет отдельной темой. Отвечайте в теме, /close закрывает обращение.'
                    : 'Группа подключена. Включите «Темы» в настройках группы, чтобы каждое обращение было отдельной темой. Пока отвечайте ответом (reply) на сообщение бота.']);
            }
            return;
        }
        if ($chatId === 0 || $chatId !== (int) $s['chat_id']) {
            return;
        }
        // Group switched to/from topics later: keep in step.
        $forum = (bool) ($m['chat']['is_forum'] ?? false);
        if ($forum !== $s['forum']) {
            $s['forum'] = $forum;
            $this->saveSettings($s);
        }
        $tid = !empty($m['is_topic_message']) ? (int) ($m['message_thread_id'] ?? 0) : 0;
        $replyTo = (int) ($m['reply_to_message']['message_id'] ?? 0);
        $key = $this->withIndex(fn(array &$idx) => ($tid ? $idx['threads'][(string) $tid] ?? null : null) ?? ($replyTo ? $idx['msgs'][(string) $replyTo] ?? null : null));
        $c = $key ? $this->loadKey($key) : null;
        if (!$c) {
            if ($text !== '' && $text[0] !== '/' && ($tid || $replyTo)) {
                $this->log('warn', 'Ответ в группе не связан ни с одним обращением (тема удалена или история очищена)');
            }
            return;
        }
        if (preg_match('~^/close(?:@\w+)?\s*$~', $text)) {
            $c['closed'] = true;
            $c['msgs'][] = ['f' => 's', 't' => time(), 'x' => 'closed'];
            $this->saveConv($c);
            $this->log('info', 'Обращение #' . $c['id'] . ' закрыто');
            if ($c['thread']) {
                try { $this->api('closeForumTopic', ['chat_id' => $chatId, 'message_thread_id' => $c['thread']]); } catch (Throwable) {}
            }
            return;
        }
        if ($text === '' || $text[0] === '/') {
            if ($text === '' && $c['thread']) {
                $this->api('sendMessage', ['chat_id' => $chatId, 'message_thread_id' => $c['thread'], 'text' => 'В чат на сайте уходит только текст.']);
            }
            return;
        }
        $first = trim((string) ($m['from']['first_name'] ?? ''));
        $c['msgs'][] = ['f' => 'o', 't' => time(), 'x' => mb_substr($text, 0, 3000), 'n' => mb_substr($first, 0, 30)];
        $c['closed'] = false;
        $this->saveConv($c);
        $this->log('info', 'Обращение #' . $c['id'] . ': ответ оператора доставлен на сайт');
    }

    /** Messages for the widget after the first $after ones. */
    public static function publicMsgs(array $c, int $after = 0): array
    {
        return array_map(fn($m) => array_filter(['f' => $m['f'], 't' => $m['t'], 'x' => $m['x'], 'n' => $m['n'] ?? null]), array_slice($c['msgs'], max(0, $after)));
    }

    /** Recent conversations for the admin panel. */
    public function recent(int $limit = 30): array
    {
        $files = glob($this->dir . '/*.json') ?: [];
        $files = array_filter($files, fn($f) => basename($f) !== 'index.json');  // log is .jsonl, not matched
        usort($files, fn($a, $b) => filemtime($b) <=> filemtime($a));
        $out = [];
        foreach (array_slice($files, 0, $limit) as $f) {
            $c = json_decode((string) file_get_contents($f), true);
            if (is_array($c)) {
                $out[] = $c;
            }
        }
        return $out;
    }
}

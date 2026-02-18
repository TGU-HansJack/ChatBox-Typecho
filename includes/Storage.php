<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/Util.php';

class ChatBox_Storage
{
    private const DIR = __DIR__ . '/../storage';
    private const MESSAGE_DIR = self::DIR . '/messages';
    private const UPLOAD_DIR = self::DIR . '/uploads';
    private const LOG_DIR = self::DIR . '/logs';

    private static bool $ready = false;
    private static bool $initializing = false;

    private static array $defaults = [
        'channels' => [],
        'channel_members' => [],
        'conversations' => [],
        'reads' => [],
        'online' => [],
        'typing' => [],
        'restrictions' => ['bans' => [], 'globalMutes' => [], 'mutes' => []],
        'mentions' => [],
        'alerts' => [],
        'keyword_subscriptions' => [],
        'user_settings' => [],
        'attachments' => [],
        'webhooks' => [],
        'moderation' => [],
        'meta' => [
            'nextChannelId' => 1,
            'nextGroupId' => 1,
            'nextMessageId' => 1,
            'nextWebhookId' => 1,
        ],
    ];

    public static function ensureReady(): void
    {
        if (self::$ready || self::$initializing) {
            return;
        }

        self::$initializing = true;
        try {
            self::ensureDir(self::DIR);
            self::ensureDir(self::MESSAGE_DIR);
            self::ensureDir(self::UPLOAD_DIR);
            self::ensureDir(self::LOG_DIR);

            self::touchFile(self::DIR . '/index.html', '');
            self::touchFile(self::MESSAGE_DIR . '/index.html', '');
            self::touchFile(self::UPLOAD_DIR . '/index.html', '');
            self::touchFile(self::LOG_DIR . '/index.html', '');
            self::touchFile(self::DIR . '/.htaccess', "Order allow,deny\nDeny from all\n");

            foreach (self::$defaults as $name => $default) {
                $path = self::path($name);
                if (!is_file($path)) {
                    self::write($name, $default);
                }
            }

            self::$ready = true;
        } finally {
            self::$initializing = false;
        }
    }

    public static function storageDir(): string
    {
        self::ensureReady();
        return self::DIR;
    }

    public static function uploadDir(): string
    {
        self::ensureReady();
        return self::UPLOAD_DIR;
    }

    public static function health(): array
    {
        self::ensureReady();

        $health = [
            'storageDir' => self::DIR,
            'messageDir' => self::MESSAGE_DIR,
            'uploadDir' => self::UPLOAD_DIR,
            'logDir' => self::LOG_DIR,
            'storageWritable' => is_writable(self::DIR),
            'messageWritable' => is_writable(self::MESSAGE_DIR),
            'uploadWritable' => is_writable(self::UPLOAD_DIR),
            'logWritable' => is_writable(self::LOG_DIR),
        ];

        foreach (array_keys(self::$defaults) as $name) {
            $path = self::path($name);
            $health[$name . 'File'] = $path;
            $health[$name . 'Writable'] = is_file($path) ? is_writable($path) : (is_dir(dirname($path)) && is_writable(dirname($path)));
        }

        return $health;
    }

    public static function path(string $name): string
    {
        return self::DIR . '/' . $name . '.json';
    }

    public static function read(string $name, $default = null)
    {
        self::ensureReady();
        $path = self::path($name);
        if (!is_file($path)) {
            return $default ?? (self::$defaults[$name] ?? []);
        }

        $raw = @file_get_contents($path);
        if (!is_string($raw) || trim($raw) === '') {
            return $default ?? (self::$defaults[$name] ?? []);
        }

        return ChatBox_Util::safeJsonDecode($raw, $default ?? (self::$defaults[$name] ?? []));
    }

    public static function write(string $name, $data): bool
    {
        self::ensureReady();
        $path = self::path($name);
        $bytes = @file_put_contents($path, ChatBox_Util::safeJsonEncode($data), LOCK_EX);
        if ($bytes === false) {
            self::appendLog('storage.log', 'write_fail', ['path' => $path]);
            return false;
        }
        return true;
    }

    public static function update(string $name, $default, callable $callback)
    {
        self::ensureReady();
        $path = self::path($name);

        $fp = @fopen($path, 'c+');
        if (!$fp) {
            self::appendLog('storage.log', 'open_fail', ['path' => $path]);
            return $default;
        }
        if (!@flock($fp, LOCK_EX)) {
            fclose($fp);
            self::appendLog('storage.log', 'lock_fail', ['path' => $path]);
            return $default;
        }

        $raw = stream_get_contents($fp);
        $current = $default;
        if (is_string($raw) && trim($raw) !== '') {
            $current = ChatBox_Util::safeJsonDecode($raw, $default);
        }
        if ($current === null) {
            $current = $default;
        }

        $next = $callback($current);
        if ($next === null) {
            $next = $current;
        }

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, ChatBox_Util::safeJsonEncode($next));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);

        return $next;
    }

    public static function conversationFile(string $conversationId): string
    {
        self::ensureReady();
        $name = preg_replace('/[^a-zA-Z0-9._\-]+/', '_', $conversationId);
        if (!is_string($name) || $name === '') {
            $name = 'conversation';
        }
        return self::MESSAGE_DIR . '/' . $name . '.json';
    }

    public static function readMessages(string $conversationId): array
    {
        $path = self::conversationFile($conversationId);
        if (!is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $rows = ChatBox_Util::safeJsonDecode($raw, []);
        return is_array($rows) ? $rows : [];
    }

    public static function writeMessages(string $conversationId, array $messages): bool
    {
        $path = self::conversationFile($conversationId);
        $ok = @file_put_contents($path, ChatBox_Util::safeJsonEncode(array_values($messages)), LOCK_EX);
        if ($ok === false) {
            self::appendLog('storage.log', 'write_messages_fail', ['conversation' => $conversationId]);
            return false;
        }
        return true;
    }

    public static function updateMessages(string $conversationId, callable $callback): array
    {
        $path = self::conversationFile($conversationId);
        $fp = @fopen($path, 'c+');
        if (!$fp) {
            self::appendLog('storage.log', 'open_messages_fail', ['conversation' => $conversationId]);
            return [];
        }
        if (!@flock($fp, LOCK_EX)) {
            fclose($fp);
            self::appendLog('storage.log', 'lock_messages_fail', ['conversation' => $conversationId]);
            return [];
        }

        $raw = stream_get_contents($fp);
        $current = [];
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = ChatBox_Util::safeJsonDecode($raw, []);
            $current = is_array($decoded) ? $decoded : [];
        }

        $next = $callback($current);
        if (!is_array($next)) {
            $next = $current;
        }

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, ChatBox_Util::safeJsonEncode(array_values($next)));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);

        return array_values($next);
    }

    public static function nextId(string $field): int
    {
        $current = 1;
        self::update('meta', self::$defaults['meta'], function ($meta) use ($field, &$current) {
            if (!is_array($meta)) {
                $meta = self::$defaults['meta'];
            }
            if (!isset($meta[$field])) {
                $meta[$field] = 1;
            }
            $next = (int) $meta[$field];
            if ($next <= 0) {
                $next = 1;
            }
            $current = $next;
            $meta[$field] = $next + 1;
            return $meta;
        });

        return $current;
    }

    public static function appendLog(string $file, string $message, array $context = []): void
    {
        self::ensureReady();
        $path = self::LOG_DIR . '/' . basename($file);
        $line = '[' . date('Y-m-d H:i:s') . '] ' . $message;
        if (!empty($context)) {
            $line .= ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $line .= PHP_EOL;
        @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
    }

    public static function readLog(string $file, int $limit = 100): array
    {
        self::ensureReady();
        $path = self::LOG_DIR . '/' . basename($file);
        if (!is_file($path)) {
            return [];
        }
        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }
        if (count($lines) > $limit) {
            return array_slice($lines, -$limit);
        }
        return $lines;
    }

    public static function clearLogs(): int
    {
        self::ensureReady();
        $files = ['event.log', 'storage.log', 'threat.log'];
        $n = 0;
        foreach ($files as $file) {
            $path = self::LOG_DIR . '/' . $file;
            if (!is_file($path)) {
                continue;
            }
            $ok = @file_put_contents($path, '', LOCK_EX);
            if ($ok !== false) {
                $n++;
            }
        }
        return $n;
    }

    private static function ensureDir(string $dir): void
    {
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
    }

    private static function touchFile(string $path, string $content): void
    {
        if (is_file($path)) {
            return;
        }
        @file_put_contents($path, $content, LOCK_EX);
    }
}

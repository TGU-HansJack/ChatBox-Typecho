<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

class ChatBox_Util
{
    public static function boolValue($value): bool
    {
        if (is_array($value)) {
            return in_array('1', $value, true) || in_array(1, $value, true);
        }
        if (is_bool($value)) {
            return $value;
        }
        $text = strtolower(trim((string) $value));
        return in_array($text, ['1', 'true', 'yes', 'on'], true);
    }

    public static function cut(string $text, int $len): string
    {
        if ($len <= 0) {
            return '';
        }
        if (function_exists('mb_substr')) {
            return (string) mb_substr($text, 0, $len, 'UTF-8');
        }
        return substr($text, 0, $len);
    }

    public static function lower(string $text): string
    {
        if (function_exists('mb_strtolower')) {
            return (string) mb_strtolower($text, 'UTF-8');
        }
        return strtolower($text);
    }

    public static function normalizeText(string $text, int $max = 6000): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        $text = preg_replace('/\x00/u', '', $text);
        return self::cut((string) $text, $max);
    }

    public static function sanitizeFilename(string $filename): string
    {
        $filename = trim($filename);
        if ($filename === '') {
            return 'file';
        }
        $filename = preg_replace('/[^a-zA-Z0-9._\-\x{4e00}-\x{9fa5}]+/u', '_', $filename);
        $filename = trim((string) $filename, '._-');
        if ($filename === '') {
            $filename = 'file';
        }
        return self::cut($filename, 120);
    }

    public static function parseIntList($raw): array
    {
        $items = is_array($raw) ? $raw : preg_split('/[\s,]+/', (string) $raw);
        if (!is_array($items)) {
            return [];
        }

        $out = [];
        foreach ($items as $item) {
            $text = trim((string) $item);
            if ($text === '' || !ctype_digit($text)) {
                continue;
            }
            $num = (int) $text;
            if ($num > 0) {
                $out[$num] = $num;
            }
        }
        return array_values($out);
    }

    public static function parseKeywordList($raw): array
    {
        $items = is_array($raw) ? $raw : preg_split('/[\r\n,]+/', (string) $raw);
        if (!is_array($items)) {
            return [];
        }

        $out = [];
        foreach ($items as $item) {
            $text = trim((string) $item);
            if ($text === '') {
                continue;
            }
            $key = self::lower($text);
            if ($key === '') {
                continue;
            }
            $out[$key] = self::cut($text, 80);
        }
        return array_values($out);
    }

    public static function slugify(string $text, string $fallback = 'channel'): string
    {
        $text = self::lower(trim($text));
        if ($text === '') {
            return $fallback;
        }
        $text = preg_replace('/[^a-z0-9\-\_]+/u', '-', $text);
        $text = trim((string) $text, '-_');
        if ($text === '') {
            return $fallback;
        }
        return self::cut($text, 60);
    }

    public static function safeJsonEncode($data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!is_string($json) || $json === '') {
            return '{}';
        }
        return $json;
    }

    public static function safeJsonDecode(string $raw, $default)
    {
        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $default;
        }
        return $decoded;
    }

    public static function randomToken(int $bytes = 24): string
    {
        try {
            return rtrim(strtr(base64_encode(random_bytes(max(8, $bytes))), '+/', '-_'), '=');
        } catch (Throwable $e) {
            return sha1(uniqid('', true) . mt_rand());
        }
    }

    public static function randomHex(int $bytes = 12): string
    {
        try {
            return bin2hex(random_bytes(max(8, $bytes)));
        } catch (Throwable $e) {
            return sha1(uniqid('', true) . mt_rand());
        }
    }

    public static function actionUrl(array $query = []): string
    {
        $url = Typecho_Common::url('/action/chatbox', Helper::options()->index);
        if (!empty($query)) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($query);
        }
        return $url;
    }

    public static function pluginUrl(string $path = ''): string
    {
        $base = rtrim((string) Helper::options()->pluginUrl, '/') . '/ChatBox';
        if ($path !== '') {
            return $base . '/' . ltrim($path, '/');
        }
        return $base;
    }

    public static function formatTime(int $ts): string
    {
        if ($ts <= 0) {
            return '-';
        }
        return date('Y-m-d H:i:s', $ts);
    }

    public static function html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }

    public static function renderMarkdown(string $raw): string
    {
        $raw = self::normalizeText($raw, 6000);
        if ($raw === '') {
            return '';
        }

        $safe = htmlspecialchars($raw, ENT_QUOTES, 'UTF-8');
        $safe = preg_replace('/```([\s\S]*?)```/u', '<pre><code>$1</code></pre>', $safe);
        $safe = preg_replace('/`([^`]+)`/u', '<code>$1</code>', $safe);
        $safe = preg_replace('/\*\*([^*]+)\*\*/u', '<strong>$1</strong>', $safe);
        $safe = preg_replace('/\*([^*]+)\*/u', '<em>$1</em>', $safe);
        $safe = preg_replace('/\[(.+?)\]\((https?:\/\/[^\s)]+)\)/u', '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>', $safe);
        $safe = preg_replace('/(^|\s)(https?:\/\/[^\s<]+)/u', '$1<a href="$2" target="_blank" rel="noopener noreferrer">$2</a>', $safe);
        $safe = nl2br((string) $safe);

        return (string) $safe;
    }

    public static function containsKeywords(string $text, array $keywords, ?string &$hit = null): bool
    {
        $haystack = self::lower($text);
        foreach ($keywords as $word) {
            $word = trim((string) $word);
            if ($word === '') {
                continue;
            }
            if (self::containsInsensitive($haystack, self::lower($word))) {
                $hit = $word;
                return true;
            }
        }
        return false;
    }

    public static function getCurrentUserSummary(): array
    {
        $widget = Typecho_Widget::widget('Widget_User');
        $uid = (int) ($widget->uid ?? 0);
        $isLogin = false;
        if (method_exists($widget, 'hasLogin')) {
            $isLogin = (bool) $widget->hasLogin();
        }
        if (!$isLogin && $uid > 0) {
            $isLogin = true;
        }

        $mail = (string) ($widget->mail ?? '');
        $screenName = trim((string) ($widget->screenName ?? ''));
        $name = trim((string) ($widget->name ?? ''));

        return [
            'isLogin' => $isLogin,
            'uid' => $isLogin ? $uid : 0,
            'name' => $name,
            'screenName' => $screenName !== '' ? $screenName : ($name !== '' ? $name : 'Guest'),
            'mail' => $mail,
            'group' => (string) ($widget->group ?? ''),
            'isAdmin' => $isLogin && (string) ($widget->group ?? '') === 'administrator',
            'avatar' => self::avatarByEmail($mail),
        ];
    }

    public static function avatarByEmail(string $email): string
    {
        $hash = md5(strtolower(trim($email)));
        return 'https://www.gravatar.com/avatar/' . $hash . '?s=80&d=identicon';
    }

    public static function userSummaryByUid(int $uid): array
    {
        if ($uid <= 0) {
            return [
                'uid' => 0,
                'name' => '访客',
                'screenName' => '访客',
                'mail' => '',
                'group' => 'visitor',
                'isAdmin' => false,
                'avatar' => self::avatarByEmail('visitor@example.com'),
            ];
        }

        $db = Typecho_Db::get();
        $row = $db->fetchRow(
            $db->select('uid', 'name', 'screenName', 'mail', 'group')
                ->from('table.users')
                ->where('uid = ?', $uid)
                ->limit(1)
        );

        if (!is_array($row)) {
            return [
                'uid' => $uid,
                'name' => '用户#' . $uid,
                'screenName' => '用户#' . $uid,
                'mail' => '',
                'group' => 'subscriber',
                'isAdmin' => false,
                'avatar' => self::avatarByEmail('user-' . $uid . '@example.com'),
            ];
        }

        $name = trim((string) ($row['name'] ?? ''));
        $screenName = trim((string) ($row['screenName'] ?? ''));
        $mail = (string) ($row['mail'] ?? '');
        $group = (string) ($row['group'] ?? 'subscriber');

        return [
            'uid' => (int) ($row['uid'] ?? $uid),
            'name' => $name,
            'screenName' => $screenName !== '' ? $screenName : ($name !== '' ? $name : ('用户#' . $uid)),
            'mail' => $mail,
            'group' => $group,
            'isAdmin' => $group === 'administrator',
            'avatar' => self::avatarByEmail($mail),
        ];
    }

    public static function listUsers(): array
    {
        $db = Typecho_Db::get();
        $rows = $db->fetchAll(
            $db->select('uid', 'name', 'screenName', 'mail', 'group')
                ->from('table.users')
                ->order('uid', Typecho_Db::SORT_ASC)
        );

        $list = [];
        foreach ((array) $rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $uid = (int) ($row['uid'] ?? 0);
            if ($uid <= 0) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            $screenName = trim((string) ($row['screenName'] ?? ''));
            $mail = (string) ($row['mail'] ?? '');
            $group = (string) ($row['group'] ?? 'subscriber');
            $list[] = [
                'uid' => $uid,
                'name' => $name,
                'screenName' => $screenName !== '' ? $screenName : ($name !== '' ? $name : ('用户#' . $uid)),
                'mail' => $mail,
                'group' => $group,
                'isAdmin' => $group === 'administrator',
                'avatar' => self::avatarByEmail($mail),
            ];
        }

        return $list;
    }

    public static function buildMentionIndex(array $users): array
    {
        $idx = [];
        foreach ($users as $u) {
            if (!is_array($u)) {
                continue;
            }
            $uid = (int) ($u['uid'] ?? 0);
            if ($uid <= 0) {
                continue;
            }
            $screenName = trim((string) ($u['screenName'] ?? ''));
            $name = trim((string) ($u['name'] ?? ''));
            if ($screenName !== '') {
                $idx[self::lower($screenName)] = $uid;
            }
            if ($name !== '') {
                $idx[self::lower($name)] = $uid;
            }
            $idx[(string) $uid] = $uid;
        }
        return $idx;
    }

    public static function parseMentions(string $text, array $mentionIndex): array
    {
        $found = [];
        if (!preg_match_all('/@([^\s@]{1,32})/u', $text, $matches)) {
            return [];
        }

        foreach ((array) ($matches[1] ?? []) as $token) {
            $key = self::lower(trim((string) $token));
            if ($key === '') {
                continue;
            }
            if (!isset($mentionIndex[$key])) {
                continue;
            }
            $uid = (int) $mentionIndex[$key];
            if ($uid > 0) {
                $found[$uid] = $uid;
            }
        }
        return array_values($found);
    }

    public static function conversationLabel(array $meta): string
    {
        $type = (string) ($meta['type'] ?? 'channel');
        if ($type === 'dm') {
            return '私信';
        }
        if ($type === 'group') {
            return '群聊';
        }
        if ($type === 'post') {
            return '文章聊天室';
        }
        if ($type === 'announcement') {
            return '公告频道';
        }
        return '频道';
    }

    public static function limitArray(array $rows, int $max): array
    {
        if ($max <= 0) {
            return [];
        }
        if (count($rows) <= $max) {
            return $rows;
        }
        return array_slice($rows, -$max);
    }

    public static function containsInsensitive(string $haystack, string $needle): bool
    {
        if ($needle === '') {
            return false;
        }
        if (function_exists('mb_stripos')) {
            return mb_stripos($haystack, $needle, 0, 'UTF-8') !== false;
        }
        return stripos($haystack, $needle) !== false;
    }
}

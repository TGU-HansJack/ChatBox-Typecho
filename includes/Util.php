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
        // Typecho stores timestamps as unix seconds, but formats dates via its own timezone offset logic.
        // Using plain `date()` here will follow the server's PHP timezone, which can be off by 8 hours (UTC vs UTC+8).
        try {
            static $tzInited = false;
            if (!$tzInited && class_exists('Typecho_Date') && class_exists('Helper')) {
                $options = Helper::options();
                if ($options && isset($options->timezone)) {
                    Typecho_Date::setTimezoneOffset((int) $options->timezone);
                }
                $tzInited = true;
            }
            if (class_exists('Typecho_Date')) {
                $d = new Typecho_Date($ts);
                return $d->format('Y-m-d H:i:s');
            }
        } catch (Throwable $e) {
            // fall back to server timezone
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

        $safe = htmlspecialchars(str_replace(["\r\n", "\r"], "\n", $raw), ENT_QUOTES, 'UTF-8');
        $lines = explode("\n", $safe);

        $out = [];
        $para = [];
        $listType = '';
        $inCode = false;
        $codeLang = '';
        $codeLines = [];

        $flushPara = function () use (&$para, &$out) {
            if (empty($para)) {
                return;
            }
            $out[] = '<p>' . implode('<br>', $para) . '</p>';
            $para = [];
        };

        $closeList = function () use (&$listType, &$out) {
            if ($listType === '') {
                return;
            }
            $out[] = $listType === 'ol' ? '</ol>' : '</ul>';
            $listType = '';
        };

        $openList = function (string $type) use (&$listType, &$out, &$closeList) {
            if ($listType === $type) {
                return;
            }
            $closeList();
            if ($type === 'ol') {
                $out[] = '<ol class="cb-md-list">';
            } elseif ($type === 'task') {
                $out[] = '<ul class="cb-md-list cb-md-task-list">';
            } else {
                $out[] = '<ul class="cb-md-list">';
            }
            $listType = $type;
        };

        $flushCode = function () use (&$inCode, &$codeLang, &$codeLines, &$out) {
            if (!$inCode) {
                return;
            }
            $lang = $codeLang !== '' ? ' class="language-' . $codeLang . '"' : '';
            $out[] = '<pre class="cb-md-code"><code' . $lang . '>' . implode("\n", $codeLines) . '</code></pre>';
            $inCode = false;
            $codeLang = '';
            $codeLines = [];
        };

        foreach ($lines as $line) {
            // fenced code blocks
            if ($inCode) {
                if (preg_match('/^```/u', $line)) {
                    $flushCode();
                } else {
                    $codeLines[] = $line;
                }
                continue;
            }

            if (preg_match('/^```\\s*([A-Za-z0-9_-]+)?\\s*$/u', $line, $m)) {
                $flushPara();
                $closeList();
                $inCode = true;
                $codeLang = isset($m[1]) ? trim((string) $m[1]) : '';
                $codeLines = [];
                continue;
            }

            if (trim($line) === '') {
                $flushPara();
                $closeList();
                continue;
            }

            // task list: - [ ] item / - [x] item
            if (preg_match('/^\\s*[-*+]\\s+\\[( |x|X)\\]\\s+(.*)$/u', $line, $m)) {
                $flushPara();
                $openList('task');
                $done = strtolower((string) $m[1]) === 'x';
                $text = self::mdInline(trim((string) $m[2]));
                $out[] = '<li class="cb-md-task' . ($done ? ' is-done' : '') . '"><span class="cb-md-task-box" aria-hidden="true"></span><span class="cb-md-task-text">' . $text . '</span></li>';
                continue;
            }

            // ordered list: 1. item
            if (preg_match('/^\\s*\\d+\\.\\s+(.*)$/u', $line, $m)) {
                $flushPara();
                $openList('ol');
                $out[] = '<li>' . self::mdInline(trim((string) $m[1])) . '</li>';
                continue;
            }

            // unordered list: - item
            if (preg_match('/^\\s*[-*+]\\s+(.*)$/u', $line, $m)) {
                $flushPara();
                $openList('ul');
                $out[] = '<li>' . self::mdInline(trim((string) $m[1])) . '</li>';
                continue;
            }

            $closeList();
            $para[] = self::mdInline(rtrim($line));
        }

        if ($inCode) {
            $flushCode();
        }
        $flushPara();
        $closeList();

        return '<div class="cb-md">' . implode("\n", $out) . '</div>';
    }

    private static function mdInline(string $text): string
    {
        if ($text === '') {
            return '';
        }

        // Protect inline code spans from other inline rules.
        $code = [];
        $text = (string) preg_replace_callback('/`([^`]+)`/u', function ($m) use (&$code) {
            $idx = count($code);
            $code[$idx] = '<code>' . $m[1] . '</code>';
            return '{{CB_CODE_' . $idx . '}}';
        }, $text);

        // Images: ![alt](url)
        $text = (string) preg_replace_callback('/!\\[([^\\]]*)\\]\\((https?:\\/\\/[^\\s)]+)\\)/u', function ($m) {
            $alt = (string) ($m[1] ?? '');
            $url = (string) ($m[2] ?? '');
            $caption = $alt !== '' ? $alt : '图片';
            return '<a class="cb-md-image" href="' . $url . '" data-fancybox="cb-md" data-caption="' . $caption . '"><img class="cb-md-img" src="' . $url . '" alt="' . $caption . '" loading="lazy"></a>';
        }, $text);

        // Links: [text](url)
        $text = (string) preg_replace_callback('/(?<!\\!)\\[([^\\]]+?)\\]\\((https?:\\/\\/[^\\s)]+)\\)/u', function ($m) {
            $label = (string) ($m[1] ?? '');
            $url = (string) ($m[2] ?? '');
            return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . $label . '</a>';
        }, $text);

        // Bold/italic
        $text = (string) preg_replace('/\\*\\*([^*]+)\\*\\*/u', '<strong>$1</strong>', $text);
        $text = (string) preg_replace('/(?<!\\*)\\*([^*]+)\\*(?!\\*)/u', '<em>$1</em>', $text);

        // Protect existing tags to avoid autolink inside attributes.
        $tags = [];
        $text = (string) preg_replace_callback('/<[^>]+>/u', function ($m) use (&$tags) {
            $idx = count($tags);
            $tags[$idx] = $m[0];
            return '{{CB_TAG_' . $idx . '}}';
        }, $text);

        // Auto-link plain URLs
        $text = (string) preg_replace(
            '/(^|\\s)(https?:\\/\\/[^\\s<]+)/u',
            '$1<a href="$2" target="_blank" rel="noopener noreferrer">$2</a>',
            $text
        );

        foreach ($tags as $idx => $tag) {
            $text = str_replace('{{CB_TAG_' . $idx . '}}', (string) $tag, $text);
        }
        foreach ($code as $idx => $html) {
            $text = str_replace('{{CB_CODE_' . $idx . '}}', (string) $html, $text);
        }
        return $text;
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
        $mail = strtolower(trim($email));
        $hash = md5($mail);
        $prefix = defined('__TYPECHO_GRAVATAR_PREFIX__') ? (string) __TYPECHO_GRAVATAR_PREFIX__ : 'https://cdn.sep.cc/avatar/';
        $prefix = rtrim($prefix, '/') . '/';
        $base = $prefix . $hash;
        $qs = http_build_query(['s' => 80, 'd' => 'identicon', 'r' => 'g'], '', '&', PHP_QUERY_RFC3986);
        return $qs !== '' ? ($base . '?' . $qs) : $base;
    }

    public static function clientIp(): string
    {
        $candidates = [
            'HTTP_CF_CONNECTING_IP',
            'HTTP_X_REAL_IP',
            'HTTP_X_FORWARDED_FOR',
            'REMOTE_ADDR',
        ];
        foreach ($candidates as $key) {
            $raw = trim((string) ($_SERVER[$key] ?? ''));
            if ($raw === '') {
                continue;
            }
            if ($key === 'HTTP_X_FORWARDED_FOR') {
                $parts = array_map('trim', explode(',', $raw));
                $raw = (string) ($parts[0] ?? '');
            }
            if ($raw !== '' && filter_var($raw, FILTER_VALIDATE_IP)) {
                return $raw;
            }
        }
        return '';
    }

    public static function threatSignals(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        $signals = [];
        $rules = [
            'script_tag' => '/<\\s*script\\b/i',
            'iframe_tag' => '/<\\s*iframe\\b/i',
            'svg_tag' => '/<\\s*svg\\b/i',
            'event_handler' => '/\\bon[a-z]+\\s*=/i',
            'javascript_url' => '/javascript\\s*:/i',
            'data_url' => '/data\\s*:/i',
            'base64_payload' => '/base64\\s*,/i',
        ];
        foreach ($rules as $name => $re) {
            if (preg_match($re, $text)) {
                $signals[] = $name;
            }
        }
        $signals = array_values(array_unique($signals));
        return count($signals) > 12 ? array_slice($signals, 0, 12) : $signals;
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

    public static function userExists(int $uid): bool
    {
        static $cache = [];
        if ($uid <= 0) {
            return false;
        }
        if (isset($cache[$uid])) {
            return (bool) $cache[$uid];
        }
        $db = Typecho_Db::get();
        $row = $db->fetchRow(
            $db->select('uid')
                ->from('table.users')
                ->where('uid = ?', $uid)
                ->limit(1)
        );
        $ok = is_array($row) && (int) ($row['uid'] ?? 0) === $uid;
        $cache[$uid] = $ok ? 1 : 0;
        return $ok;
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

<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/Util.php';
require_once __DIR__ . '/Storage.php';

class ChatBox_Service
{
    private const ONLINE_TTL = 120;
    private const TYPING_TTL = 8;
    private static bool $bootstrapped = false;

    public static function normalizeConfig(array $cfg): array
    {
        $cfg['guestMode'] = in_array((string) ($cfg['guestMode'] ?? 'readonly'), ['readonly', 'hidden'], true)
            ? (string) $cfg['guestMode']
            : 'readonly';
        $cfg['pollInterval'] = max(2, min(20, (int) ($cfg['pollInterval'] ?? 4)));
        $cfg['messagesPerPage'] = max(10, min(100, (int) ($cfg['messagesPerPage'] ?? 30)));
        $cfg['maxUploadMb'] = max(1, min(50, (int) ($cfg['maxUploadMb'] ?? 8)));
        $cfg['moderateMode'] = in_array((string) ($cfg['moderateMode'] ?? 'off'), ['off', 'reject', 'review'], true)
            ? (string) $cfg['moderateMode']
            : 'off';
        $cfg['enableMarkdown'] = ChatBox_Util::boolValue($cfg['enableMarkdown'] ?? true);
        $cfg['enableEmoji'] = ChatBox_Util::boolValue($cfg['enableEmoji'] ?? true);
        $cfg['enableImageUpload'] = ChatBox_Util::boolValue($cfg['enableImageUpload'] ?? true);
        $cfg['enableFileUpload'] = ChatBox_Util::boolValue($cfg['enableFileUpload'] ?? true);
        $cfg['enableBrowserNotice'] = ChatBox_Util::boolValue($cfg['enableBrowserNotice'] ?? true);
        $cfg['enablePostRoom'] = ChatBox_Util::boolValue($cfg['enablePostRoom'] ?? true);
        $cfg['enableCommentBridge'] = ChatBox_Util::boolValue($cfg['enableCommentBridge'] ?? true);
        $cfg['recallWindowMins'] = max(1, min(1440, (int) ($cfg['recallWindowMins'] ?? 15)));
        $cfg['blockedKeywords'] = ChatBox_Util::parseKeywordList($cfg['blockedKeywords'] ?? '');
        return $cfg;
    }

    public static function bootstrap(array $cfg): void
    {
        ChatBox_Storage::ensureReady();
        if (self::$bootstrapped) {
            return;
        }
        self::seedChannels();
        self::$bootstrapped = true;
    }

    private static function seedChannels(): void
    {
        $rows = ChatBox_Storage::read('channels', []);
        if (!is_array($rows)) {
            $rows = [];
        }
        $hasLobby = false;
        $hasNotice = false;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ((string) ($row['slug'] ?? '') === 'lobby') {
                $hasLobby = true;
            }
            if ((string) ($row['slug'] ?? '') === 'announcement') {
                $hasNotice = true;
            }
        }
        if ($hasLobby && $hasNotice) {
            return;
        }
        $maxSort = 10;
        foreach ($rows as $row) {
            $maxSort = max($maxSort, (int) ($row['sortOrder'] ?? 0));
        }
        if (!$hasLobby) {
            $rows[] = [
                'id' => ChatBox_Storage::nextId('nextChannelId'),
                'name' => '大厅',
                'slug' => 'lobby',
                'description' => '默认公开频道',
                'type' => 'public',
                'sortOrder' => $maxSort + 10,
                'allowGuestRead' => true,
                'allowedUsers' => [],
                'ownerId' => 0,
                'isDefault' => true,
                'postCid' => 0,
                'createdAt' => time(),
                'updatedAt' => time(),
            ];
            $maxSort += 10;
        }
        if (!$hasNotice) {
            $rows[] = [
                'id' => ChatBox_Storage::nextId('nextChannelId'),
                'name' => '公告频道',
                'slug' => 'announcement',
                'description' => '管理员广播频道',
                'type' => 'announcement',
                'sortOrder' => $maxSort + 10,
                'allowGuestRead' => true,
                'allowedUsers' => [],
                'ownerId' => 0,
                'isDefault' => true,
                'postCid' => 0,
                'createdAt' => time(),
                'updatedAt' => time(),
            ];
        }
        ChatBox_Storage::write('channels', $rows);
    }

    public static function viewerPayload(array $viewer): array
    {
        return [
            'uid' => (int) ($viewer['uid'] ?? 0),
            'isLogin' => !empty($viewer['isLogin']),
            'screenName' => (string) ($viewer['screenName'] ?? '访客'),
            'avatar' => (string) ($viewer['avatar'] ?? ''),
            'isAdmin' => !empty($viewer['isAdmin']),
        ];
    }

    private static function channels(): array
    {
        $rows = ChatBox_Storage::read('channels', []);
        if (!is_array($rows)) {
            return [];
        }
        usort($rows, function ($a, $b) {
            return (int) ($a['sortOrder'] ?? 0) <=> (int) ($b['sortOrder'] ?? 0);
        });
        return $rows;
    }

    public static function channelById(int $channelId): ?array
    {
        if ($channelId <= 0) {
            return null;
        }
        foreach (self::channels() as $row) {
            if ((int) ($row['id'] ?? 0) === $channelId) {
                return $row;
            }
        }
        return null;
    }

    private static function channelBySlug(string $slug): ?array
    {
        $slug = trim($slug);
        if ($slug === '') {
            return null;
        }
        foreach (self::channels() as $row) {
            if ((string) ($row['slug'] ?? '') === $slug) {
                return $row;
            }
        }
        return null;
    }

    public static function channelConversationId(int $channelId): string
    {
        return 'ch:' . $channelId;
    }

    private static function channelMembersMap(): array
    {
        $rows = ChatBox_Storage::read('channel_members', []);
        return is_array($rows) ? $rows : [];
    }

    public static function allConversationIds(): array
    {
        $ids = [];
        foreach (self::channels() as $channel) {
            $cid = (int) ($channel['id'] ?? 0);
            if ($cid > 0) {
                $ids[] = self::channelConversationId($cid);
            }
        }
        $convs = ChatBox_Storage::read('conversations', []);
        foreach ((array) $convs as $conv) {
            $id = (string) ($conv['id'] ?? '');
            if ($id !== '') {
                $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }

    private static function conversationById(string $conversationId): ?array
    {
        $rows = ChatBox_Storage::read('conversations', []);
        if (!is_array($rows)) {
            return null;
        }
        foreach ($rows as $row) {
            if ((string) ($row['id'] ?? '') === $conversationId) {
                return $row;
            }
        }
        return null;
    }

    private static function ensureDmConversation(int $uidA, int $uidB): array
    {
        $x = min($uidA, $uidB);
        $y = max($uidA, $uidB);
        $id = 'dm:' . $x . ':' . $y;
        $exists = self::conversationById($id);
        if ($exists) {
            return $exists;
        }
        $row = [
            'id' => $id,
            'type' => 'dm',
            'title' => '',
            'ownerId' => $uidA,
            'memberUserIds' => [$x, $y],
            'createdAt' => time(),
            'updatedAt' => time(),
            'lastMessageId' => 0,
            'lastMessageAt' => 0,
        ];
        ChatBox_Storage::update('conversations', [], function ($rows) use ($row) {
            if (!is_array($rows)) {
                $rows = [];
            }
            $rows[] = $row;
            return $rows;
        });
        return $row;
    }

    public static function ensurePostChannel(int $postCid, string $postTitle = ''): ?array
    {
        if ($postCid <= 0) {
            return null;
        }
        foreach (self::channels() as $row) {
            if ((string) ($row['type'] ?? '') === 'post' && (int) ($row['postCid'] ?? 0) === $postCid) {
                return $row;
            }
        }
        $name = trim($postTitle);
        if ($name === '') {
            $name = '文章聊天室 #' . $postCid;
        }
        $row = [
            'id' => ChatBox_Storage::nextId('nextChannelId'),
            'name' => ChatBox_Util::cut($name, 80),
            'slug' => 'post-' . $postCid,
            'description' => '文章 #' . $postCid . ' 专属讨论',
            'type' => 'post',
            'sortOrder' => 99900 + $postCid,
            'allowGuestRead' => true,
            'allowedUsers' => [],
            'ownerId' => 0,
            'isDefault' => false,
            'postCid' => $postCid,
            'createdAt' => time(),
            'updatedAt' => time(),
        ];
        ChatBox_Storage::update('channels', [], function ($rows) use ($row) {
            if (!is_array($rows)) {
                $rows = [];
            }
            $rows[] = $row;
            return $rows;
        });
        return $row;
    }

    private static function canAccessChannel(array $channel, array $viewer, array $cfg, bool $forWrite = false): bool
    {
        $type = (string) ($channel['type'] ?? 'public');
        $uid = (int) ($viewer['uid'] ?? 0);
        $isAdmin = !empty($viewer['isAdmin']);
        $isLogin = !empty($viewer['isLogin']);

        if ($type === 'admin') {
            return $isAdmin;
        }
        if ($type === 'announcement' && $forWrite) {
            return $isAdmin;
        }
        if ($type === 'private') {
            if (!$isLogin) {
                return false;
            }
            if ($isAdmin) {
                return true;
            }
            $allow = ChatBox_Util::parseIntList($channel['allowedUsers'] ?? []);
            if (in_array($uid, $allow, true)) {
                return true;
            }
            $members = self::channelMembersMap();
            $list = ChatBox_Util::parseIntList($members[(string) ((int) ($channel['id'] ?? 0))] ?? []);
            return in_array($uid, $list, true);
        }
        if (!$isLogin && !$forWrite) {
            if ((string) ($cfg['guestMode'] ?? 'readonly') === 'hidden') {
                return false;
            }
            return !empty($channel['allowGuestRead']);
        }
        if (!$isLogin && $forWrite) {
            return false;
        }
        return true;
    }

    public static function listChannelsForViewer(array $viewer, array $cfg, int $postCid = 0): array
    {
        self::bootstrap($cfg);
        $membersMap = self::channelMembersMap();
        $uid = (int) ($viewer['uid'] ?? 0);
        $joined = [];
        $browse = [];

        foreach (self::channels() as $channel) {
            if (!is_array($channel)) {
                continue;
            }
            if (!self::canAccessChannel($channel, $viewer, $cfg, false)) {
                continue;
            }
            $cid = (int) ($channel['id'] ?? 0);
            if ($cid <= 0) {
                continue;
            }

            $convId = self::channelConversationId($cid);
            $members = ChatBox_Util::parseIntList($membersMap[(string) $cid] ?? []);
            $isJoined = false;
            if ($uid > 0) {
                $isJoined = in_array($uid, $members, true)
                    || !empty($channel['isDefault'])
                    || (string) ($channel['type'] ?? '') === 'post';
            }
            if ((string) ($channel['type'] ?? '') === 'post' && $postCid > 0 && (int) ($channel['postCid'] ?? 0) === $postCid) {
                $isJoined = true;
            }

            $item = [
                'id' => $cid,
                'conversationId' => $convId,
                'name' => (string) ($channel['name'] ?? ''),
                'slug' => (string) ($channel['slug'] ?? ''),
                'description' => (string) ($channel['description'] ?? ''),
                'type' => (string) ($channel['type'] ?? 'public'),
                'isDefault' => !empty($channel['isDefault']),
                'postCid' => (int) ($channel['postCid'] ?? 0),
                'sortOrder' => (int) ($channel['sortOrder'] ?? 0),
                'allowGuestRead' => !empty($channel['allowGuestRead']),
                'onlineCount' => self::onlineCount($convId),
                'unread' => $uid > 0 ? self::conversationUnread($uid, $convId, $viewer) : 0,
                'isJoined' => $isJoined,
            ];

            if ($isJoined) {
                $joined[] = $item;
            } else {
                $browse[] = $item;
            }
        }

        usort($joined, function ($a, $b) {
            return (int) ($a['sortOrder'] ?? 0) <=> (int) ($b['sortOrder'] ?? 0);
        });
        usort($browse, function ($a, $b) {
            return (int) ($a['sortOrder'] ?? 0) <=> (int) ($b['sortOrder'] ?? 0);
        });

        return ['joined' => $joined, 'browse' => $browse];
    }

    public static function listSessions(array $viewer): array
    {
        $uid = (int) ($viewer['uid'] ?? 0);
        if ($uid <= 0) {
            return [];
        }
        $rows = ChatBox_Storage::read('conversations', []);
        if (!is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (string) ($row['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $members = ChatBox_Util::parseIntList($row['memberUserIds'] ?? []);
            if (!in_array($uid, $members, true)) {
                continue;
            }
            $type = (string) ($row['type'] ?? 'dm');
            $title = (string) ($row['title'] ?? '会话');
            $avatar = ChatBox_Util::avatarByEmail('group-' . md5($id) . '@chatbox.local');
            if ($type === 'dm') {
                $peerUid = 0;
                foreach ($members as $m) {
                    if ($m !== $uid) {
                        $peerUid = $m;
                        break;
                    }
                }
                $peer = ChatBox_Util::userSummaryByUid($peerUid);
                $title = (string) ($peer['screenName'] ?? ('用户#' . $peerUid));
                $avatar = (string) ($peer['avatar'] ?? $avatar);
            }
            $out[] = [
                'id' => $id,
                'type' => $type,
                'title' => $title,
                'avatar' => $avatar,
                'memberUserIds' => $members,
                'updatedAt' => (int) ($row['updatedAt'] ?? 0),
                'lastMessageId' => (int) ($row['lastMessageId'] ?? 0),
                'unread' => self::conversationUnread($uid, $id, $viewer),
            ];
        }

        usort($out, function ($a, $b) {
            return (int) ($b['updatedAt'] ?? 0) <=> (int) ($a['updatedAt'] ?? 0);
        });
        return $out;
    }

    private static function pickInitialConversation(array $viewer, array $channelsBundle, array $sessions, int $postCid = 0): string
    {
        if ($postCid > 0) {
            foreach ((array) ($channelsBundle['joined'] ?? []) as $row) {
                if ((int) ($row['postCid'] ?? 0) === $postCid) {
                    return (string) ($row['conversationId'] ?? '');
                }
            }
        }
        if (!empty($channelsBundle['joined'])) {
            return (string) ($channelsBundle['joined'][0]['conversationId'] ?? '');
        }
        if (!empty($sessions)) {
            return (string) ($sessions[0]['id'] ?? '');
        }
        if (!empty($channelsBundle['browse'])) {
            return (string) ($channelsBundle['browse'][0]['conversationId'] ?? '');
        }
        return '';
    }

    private static function accessibleConversationIds(array $viewer, array $cfg): array
    {
        $ids = [];
        $uid = (int) ($viewer['uid'] ?? 0);
        $membersMap = self::channelMembersMap();

        foreach (self::channels() as $channel) {
            if (!is_array($channel)) {
                continue;
            }
            if (!self::canAccessChannel($channel, $viewer, $cfg, false)) {
                continue;
            }
            $channelId = (int) ($channel['id'] ?? 0);
            if ($channelId <= 0) {
                continue;
            }
            $convId = self::channelConversationId($channelId);
            if ($uid > 0) {
                $members = ChatBox_Util::parseIntList($membersMap[(string) $channelId] ?? []);
                $isJoined = in_array($uid, $members, true)
                    || !empty($channel['isDefault'])
                    || (string) ($channel['type'] ?? '') === 'post';
                if ($isJoined) {
                    $ids[$convId] = $convId;
                }
            } else {
                if ((string) ($cfg['guestMode'] ?? 'readonly') !== 'hidden' && !empty($channel['allowGuestRead'])) {
                    $ids[$convId] = $convId;
                }
            }
        }

        if ($uid > 0) {
            $conversations = ChatBox_Storage::read('conversations', []);
            foreach ((array) $conversations as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $convId = (string) ($row['id'] ?? '');
                if ($convId === '') {
                    continue;
                }
                $members = ChatBox_Util::parseIntList($row['memberUserIds'] ?? []);
                if (in_array($uid, $members, true)) {
                    $ids[$convId] = $convId;
                }
            }
        }
        return array_values($ids);
    }

    public static function canReadConversation(array $viewer, string $conversationId, array $cfg): bool
    {
        if ($conversationId === '') {
            return false;
        }
        if (strpos($conversationId, 'ch:') === 0) {
            $channel = self::channelById((int) substr($conversationId, 3));
            if (!$channel) {
                return false;
            }
            return self::canAccessChannel($channel, $viewer, $cfg, false);
        }
        $uid = (int) ($viewer['uid'] ?? 0);
        if ($uid <= 0) {
            return false;
        }
        $conv = self::conversationById($conversationId);
        if (!$conv) {
            return false;
        }
        $members = ChatBox_Util::parseIntList($conv['memberUserIds'] ?? []);
        return in_array($uid, $members, true);
    }

    public static function canWriteConversation(array $viewer, string $conversationId, array $cfg): bool
    {
        if ((int) ($viewer['uid'] ?? 0) <= 0) {
            return false;
        }
        if (!self::canReadConversation($viewer, $conversationId, $cfg)) {
            return false;
        }
        if (strpos($conversationId, 'ch:') === 0) {
            $channel = self::channelById((int) substr($conversationId, 3));
            if (!$channel) {
                return false;
            }
            $type = (string) ($channel['type'] ?? 'public');
            if ($type === 'announcement' || $type === 'admin') {
                return !empty($viewer['isAdmin']);
            }
        }
        return true;
    }

    public static function startDm(array $viewer, int $peerUid, array $cfg): array
    {
        self::bootstrap($cfg);
        $uid = (int) ($viewer['uid'] ?? 0);
        if ($uid <= 0) {
            return ['ok' => false, 'message' => '请先登录'];
        }
        if ($peerUid <= 0 || $peerUid === $uid) {
            return ['ok' => false, 'message' => '私信对象无效'];
        }
        $conv = self::ensureDmConversation($uid, $peerUid);
        return ['ok' => true, 'conversationId' => (string) ($conv['id'] ?? ''), 'conversation' => $conv];
    }

    public static function createGroup(array $viewer, string $title, array $memberUids, array $cfg): array
    {
        self::bootstrap($cfg);
        $uid = (int) ($viewer['uid'] ?? 0);
        if ($uid <= 0) {
            return ['ok' => false, 'message' => '请先登录'];
        }
        $memberUids = ChatBox_Util::parseIntList($memberUids);
        $memberUids[] = $uid;
        $memberUids = ChatBox_Util::parseIntList($memberUids);
        if (count($memberUids) < 3) {
            return ['ok' => false, 'message' => '群聊至少 3 人（含你）'];
        }
        $title = ChatBox_Util::cut(trim($title), 80);
        if ($title === '') {
            $title = '群聊 ' . date('md-His');
        }
        $row = [
            'id' => 'grp:' . ChatBox_Storage::nextId('nextGroupId'),
            'type' => 'group',
            'title' => $title,
            'ownerId' => $uid,
            'memberUserIds' => $memberUids,
            'createdAt' => time(),
            'updatedAt' => time(),
            'lastMessageId' => 0,
            'lastMessageAt' => 0,
        ];
        ChatBox_Storage::update('conversations', [], function ($rows) use ($row) {
            if (!is_array($rows)) {
                $rows = [];
            }
            $rows[] = $row;
            return $rows;
        });
        return ['ok' => true, 'conversationId' => (string) $row['id'], 'conversation' => $row];
    }

    public static function joinChannel(array $viewer, int $channelId, array $cfg): array
    {
        self::bootstrap($cfg);
        $channel = self::channelById($channelId);
        if (!$channel) {
            return ['ok' => false, 'message' => '频道不存在'];
        }
        $uid = (int) ($viewer['uid'] ?? 0);
        if ($uid <= 0) {
            return ['ok' => false, 'message' => '请先登录'];
        }
        if (!self::canAccessChannel($channel, $viewer, $cfg, false)) {
            return ['ok' => false, 'message' => '无权限加入该频道'];
        }
        ChatBox_Storage::update('channel_members', [], function ($rows) use ($channelId, $uid) {
            if (!is_array($rows)) {
                $rows = [];
            }
            $key = (string) $channelId;
            $list = ChatBox_Util::parseIntList($rows[$key] ?? []);
            $list[] = $uid;
            $rows[$key] = ChatBox_Util::parseIntList($list);
            return $rows;
        });
        return ['ok' => true, 'message' => '已加入频道'];
    }

    public static function leaveChannel(array $viewer, int $channelId, array $cfg): array
    {
        self::bootstrap($cfg);
        $uid = (int) ($viewer['uid'] ?? 0);
        if ($uid <= 0) {
            return ['ok' => false, 'message' => '请先登录'];
        }
        $channel = self::channelById($channelId);
        if (!$channel) {
            return ['ok' => false, 'message' => '频道不存在'];
        }
        if (!empty($channel['isDefault'])) {
            return ['ok' => false, 'message' => '默认频道不可退出'];
        }
        ChatBox_Storage::update('channel_members', [], function ($rows) use ($channelId, $uid) {
            if (!is_array($rows)) {
                $rows = [];
            }
            $key = (string) $channelId;
            $next = [];
            foreach (ChatBox_Util::parseIntList($rows[$key] ?? []) as $x) {
                if ($x !== $uid) {
                    $next[$x] = $x;
                }
            }
            $rows[$key] = array_values($next);
            return $rows;
        });
        return ['ok' => true, 'message' => '已退出频道'];
    }

    public static function bootstrapPayload(array $viewer, array $cfg, int $postCid = 0, string $postTitle = ''): array
    {
        self::bootstrap($cfg);
        self::cleanupPresence();
        if ($postCid > 0 && !empty($cfg['enablePostRoom'])) {
            self::ensurePostChannel($postCid, $postTitle);
        }

        $channels = self::listChannelsForViewer($viewer, $cfg, $postCid);
        $sessions = self::listSessions($viewer);
        $activeConversationId = self::pickInitialConversation($viewer, $channels, $sessions, $postCid);
        if ((int) ($viewer['uid'] ?? 0) > 0 && $activeConversationId !== '') {
            self::touchOnline((int) $viewer['uid'], $activeConversationId);
        }

        $messages = [];
        $lastMessageId = 0;
        if ($activeConversationId !== '') {
            $list = self::listMessages($viewer, $activeConversationId, 1, (int) $cfg['messagesPerPage'], 0);
            $messages = $list['messages'];
            $lastMessageId = (int) ($list['lastMessageId'] ?? 0);
            if ((int) ($viewer['uid'] ?? 0) > 0 && $lastMessageId > 0) {
                self::markRead((int) $viewer['uid'], $activeConversationId, $lastMessageId);
            }
        }

        $userPicker = [];
        foreach (ChatBox_Util::listUsers() as $u) {
            $uid = (int) ($u['uid'] ?? 0);
            if ($uid <= 0 || $uid === (int) ($viewer['uid'] ?? 0)) {
                continue;
            }
            $userPicker[] = [
                'uid' => $uid,
                'screenName' => (string) ($u['screenName'] ?? ''),
                'avatar' => (string) ($u['avatar'] ?? ''),
                'isAdmin' => !empty($u['isAdmin']),
            ];
        }

        $unread = (int) ($viewer['uid'] ?? 0) > 0 ? self::conversationUnreadMap((int) $viewer['uid'], $viewer) : [];

        return [
            'ok' => true,
            'viewer' => self::viewerPayload($viewer),
            'channels' => $channels,
            'sessions' => $sessions,
            'activeConversationId' => $activeConversationId,
            'messages' => $messages,
            'lastMessageId' => $lastMessageId,
            'onlineCount' => $activeConversationId !== '' ? self::onlineCount($activeConversationId) : 0,
            'typingUsers' => $activeConversationId !== '' ? self::typingUsers($activeConversationId, (int) ($viewer['uid'] ?? 0)) : [],
            'unread' => $unread,
            'globalUnread' => (int) ($viewer['uid'] ?? 0) > 0 ? self::globalUnread((int) $viewer['uid'], $viewer) : 0,
            'mentionUnread' => (int) ($viewer['uid'] ?? 0) > 0 ? self::mentionUnread((int) $viewer['uid']) : 0,
            'alertUnread' => (int) ($viewer['uid'] ?? 0) > 0 ? self::alertUnread((int) $viewer['uid']) : 0,
            'keywordSubscriptions' => (int) ($viewer['uid'] ?? 0) > 0 ? self::keywordSubscriptions((int) $viewer['uid']) : [],
            'userPicker' => $userPicker,
            'features' => [
                'guestMode' => (string) ($cfg['guestMode'] ?? 'readonly'),
                'pollInterval' => (int) ($cfg['pollInterval'] ?? 4),
                'messagesPerPage' => (int) ($cfg['messagesPerPage'] ?? 30),
                'maxUploadMb' => (int) ($cfg['maxUploadMb'] ?? 8),
                'enableMarkdown' => !empty($cfg['enableMarkdown']),
                'enableEmoji' => !empty($cfg['enableEmoji']),
                'enableImageUpload' => !empty($cfg['enableImageUpload']),
                'enableFileUpload' => !empty($cfg['enableFileUpload']),
                'enableBrowserNotice' => !empty($cfg['enableBrowserNotice']),
            ],
            'pendingModeration' => !empty($viewer['isAdmin']) ? count(self::pendingModeration()) : 0,
        ];
    }

    public static function poll(array $viewer, array $cfg, string $conversationId, int $afterMessageId = 0): array
    {
        self::bootstrap($cfg);
        if ((int) ($viewer['uid'] ?? 0) > 0 && $conversationId !== '') {
            self::touchOnline((int) $viewer['uid'], $conversationId);
        }
        $messages = [];
        $lastMessageId = max(0, $afterMessageId);
        if ($conversationId !== '' && self::canReadConversation($viewer, $conversationId, $cfg)) {
            $rows = self::listMessages($viewer, $conversationId, 1, 100, max(0, $afterMessageId));
            $messages = $rows['messages'];
            $lastMessageId = max($afterMessageId, (int) ($rows['lastMessageId'] ?? 0));
        }
        return [
            'ok' => true,
            'messages' => $messages,
            'lastMessageId' => $lastMessageId,
            'onlineCount' => $conversationId !== '' ? self::onlineCount($conversationId) : 0,
            'typingUsers' => $conversationId !== '' ? self::typingUsers($conversationId, (int) ($viewer['uid'] ?? 0)) : [],
            'unread' => (int) ($viewer['uid'] ?? 0) > 0 ? self::conversationUnreadMap((int) $viewer['uid'], $viewer) : [],
            'globalUnread' => (int) ($viewer['uid'] ?? 0) > 0 ? self::globalUnread((int) $viewer['uid'], $viewer) : 0,
            'mentionUnread' => (int) ($viewer['uid'] ?? 0) > 0 ? self::mentionUnread((int) $viewer['uid']) : 0,
            'alertUnread' => (int) ($viewer['uid'] ?? 0) > 0 ? self::alertUnread((int) $viewer['uid']) : 0,
            'pendingModeration' => !empty($viewer['isAdmin']) ? count(self::pendingModeration()) : 0,
        ];
    }

    public static function loadMessagesForConversation(array $viewer, array $cfg, string $conversationId, int $page = 1, int $afterMessageId = 0): array
    {
        self::bootstrap($cfg);
        if (!self::canReadConversation($viewer, $conversationId, $cfg)) {
            return ['ok' => false, 'message' => '你没有访问该会话的权限'];
        }
        $rows = self::listMessages($viewer, $conversationId, $page, (int) ($cfg['messagesPerPage'] ?? 30), $afterMessageId);
        $last = (int) ($rows['lastMessageId'] ?? 0);
        if ((int) ($viewer['uid'] ?? 0) > 0 && $last > 0) {
            self::markRead((int) $viewer['uid'], $conversationId, $last);
        }
        return [
            'ok' => true,
            'messages' => $rows['messages'],
            'hasMore' => !empty($rows['hasMore']),
            'lastMessageId' => $last,
            'onlineCount' => self::onlineCount($conversationId),
        ];
    }

    public static function sendMessage(array $viewer, array $cfg, string $conversationId, string $content, array $attachments = [], int $replyTo = 0, string $source = 'web'): array
    {
        self::bootstrap($cfg);
        $uid = (int) ($viewer['uid'] ?? 0);
        if ($uid <= 0) {
            return ['ok' => false, 'message' => '请先登录再发送消息'];
        }
        if (!self::canWriteConversation($viewer, $conversationId, $cfg)) {
            return ['ok' => false, 'message' => '你没有发送权限'];
        }
        $ban = self::banInfo($uid);
        if (!empty($ban['active'])) {
            return ['ok' => false, 'message' => '你已被封禁，暂时无法发言'];
        }
        $mute = self::muteInfo($uid, $conversationId);
        if (!empty($mute['active'])) {
            return ['ok' => false, 'message' => '你当前被禁言，暂时无法发言'];
        }

        $content = ChatBox_Util::normalizeText($content, 6000);
        $attachments = self::normalizeAttachments($attachments);
        if ($content === '' && empty($attachments)) {
            return ['ok' => false, 'message' => '消息内容不能为空'];
        }

        $status = 'active';
        $hitKeyword = '';
        if (!empty($cfg['blockedKeywords']) && ChatBox_Util::containsKeywords($content, $cfg['blockedKeywords'], $hitKeyword)) {
            if ((string) ($cfg['moderateMode'] ?? 'off') === 'reject') {
                return ['ok' => false, 'message' => '消息包含敏感词，发送被拒绝'];
            }
            if ((string) ($cfg['moderateMode'] ?? 'off') === 'review') {
                $status = 'pending';
            }
        }

        $mentions = ChatBox_Util::parseMentions($content, ChatBox_Util::buildMentionIndex(ChatBox_Util::listUsers()));
        $message = [
            'id' => ChatBox_Storage::nextId('nextMessageId'),
            'conversationId' => $conversationId,
            'senderId' => $uid,
            'senderName' => (string) ($viewer['name'] ?? ''),
            'senderScreenName' => (string) ($viewer['screenName'] ?? ''),
            'senderAvatar' => (string) ($viewer['avatar'] ?? ''),
            'content' => $content,
            'format' => !empty($cfg['enableMarkdown']) ? 'markdown' : 'plain',
            'attachments' => $attachments,
            'replyTo' => max(0, $replyTo),
            'mentions' => $mentions,
            'status' => $status,
            'source' => ChatBox_Util::cut($source, 20),
            'createdAt' => time(),
            'updatedAt' => time(),
        ];

        ChatBox_Storage::updateMessages($conversationId, function ($rows) use ($message) {
            $rows = is_array($rows) ? $rows : [];
            $rows[] = $message;
            return ChatBox_Util::limitArray($rows, 5000);
        });
        self::touchConversation($conversationId, $message);
        if ($status === 'pending') {
            self::pushModeration($conversationId, (int) $message['id'], $hitKeyword);
        } else {
            self::pushMentionsAndAlerts($message);
        }
        return [
            'ok' => true,
            'message' => $status === 'pending' ? '消息已提交，等待审核' : '发送成功',
            'payload' => self::formatMessage($message, $viewer),
            'pending' => $status === 'pending',
        ];
    }

    public static function sendBotMessage(array $cfg, string $conversationId, string $botName, string $content): array
    {
        self::bootstrap($cfg);
        $content = ChatBox_Util::normalizeText($content, 6000);
        if ($content === '') {
            return ['ok' => false, 'message' => '消息内容不能为空'];
        }
        $message = [
            'id' => ChatBox_Storage::nextId('nextMessageId'),
            'conversationId' => $conversationId,
            'senderId' => 0,
            'senderName' => ChatBox_Util::cut($botName, 80),
            'senderScreenName' => ChatBox_Util::cut($botName, 80),
            'senderAvatar' => ChatBox_Util::avatarByEmail('bot@chatbox.local'),
            'content' => $content,
            'format' => !empty($cfg['enableMarkdown']) ? 'markdown' : 'plain',
            'attachments' => [],
            'replyTo' => 0,
            'mentions' => [],
            'status' => 'active',
            'source' => 'webhook',
            'createdAt' => time(),
            'updatedAt' => time(),
        ];
        ChatBox_Storage::updateMessages($conversationId, function ($rows) use ($message) {
            $rows = is_array($rows) ? $rows : [];
            $rows[] = $message;
            return ChatBox_Util::limitArray($rows, 5000);
        });
        self::touchConversation($conversationId, $message);
        return ['ok' => true, 'message' => '发送成功'];
    }

    public static function listMessages(array $viewer, string $conversationId, int $page = 1, int $pageSize = 30, int $afterMessageId = 0): array
    {
        $page = max(1, $page);
        $pageSize = max(1, min(100, $pageSize));
        $afterMessageId = max(0, $afterMessageId);
        $rows = ChatBox_Storage::readMessages($conversationId);
        if (empty($rows)) {
            return ['messages' => [], 'hasMore' => false, 'lastMessageId' => 0];
        }
        usort($rows, function ($a, $b) {
            return (int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0);
        });

        $visible = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (!self::messageVisibleToViewer($row, $viewer)) {
                continue;
            }
            $mid = (int) ($row['id'] ?? 0);
            if ($afterMessageId > 0 && $mid <= $afterMessageId) {
                continue;
            }
            $visible[] = $row;
        }
        $lastMessageId = $afterMessageId > 0 ? $afterMessageId : 0;
        if (!empty($visible)) {
            $last = end($visible);
            $lastMessageId = max($lastMessageId, (int) ($last['id'] ?? 0));
        }

        if ($afterMessageId > 0) {
            $slice = array_slice($visible, -$pageSize);
            $payload = [];
            foreach ($slice as $msg) {
                $payload[] = self::formatMessage($msg, $viewer);
            }
            return ['messages' => $payload, 'hasMore' => false, 'lastMessageId' => $lastMessageId];
        }

        $total = count($visible);
        $offset = max(0, $total - ($page * $pageSize));
        $slice = array_slice($visible, $offset, $pageSize);
        $payload = [];
        foreach ($slice as $msg) {
            $payload[] = self::formatMessage($msg, $viewer);
        }
        return [
            'messages' => $payload,
            'hasMore' => $offset > 0,
            'lastMessageId' => $lastMessageId,
        ];
    }

    private static function messageVisibleToViewer(array $message, array $viewer): bool
    {
        $status = (string) ($message['status'] ?? 'active');
        if (in_array($status, ['active', 'recalled'], true)) {
            return true;
        }
        if ($status === 'pending' || $status === 'rejected') {
            if (!empty($viewer['isAdmin'])) {
                return true;
            }
            $uid = (int) ($viewer['uid'] ?? 0);
            return $uid > 0 && $uid === (int) ($message['senderId'] ?? 0);
        }
        return false;
    }

    private static function formatMessage(array $msg, array $viewer): array
    {
        $status = (string) ($msg['status'] ?? 'active');
        $content = (string) ($msg['content'] ?? '');
        $format = (string) ($msg['format'] ?? 'plain');
        $createdAt = (int) ($msg['createdAt'] ?? 0);
        $updatedAt = (int) ($msg['updatedAt'] ?? 0);
        $updatedAtText = ChatBox_Util::formatTime($updatedAt);
        $createdAtText = ChatBox_Util::formatTime($createdAt);
        $senderName = (string) ($msg['senderScreenName'] ?? '');
        $systemText = '';

        if ($status === 'recalled') {
            $contentHtml = '';
            $systemText = trim($senderName !== '' ? ($senderName . ' 撤回一个消息 ' . $updatedAtText) : ('撤回一个消息 ' . $updatedAtText));
        } elseif ($status === 'deleted') {
            $contentHtml = '';
        } elseif ($status === 'rejected') {
            $contentHtml = '<em>该消息审核未通过</em>';
        } elseif ($format === 'markdown') {
            $contentHtml = ChatBox_Util::renderMarkdown($content);
        } else {
            $contentHtml = nl2br(ChatBox_Util::html($content));
        }

        $replySnippet = null;
        $replyTo = (int) ($msg['replyTo'] ?? 0);
        if ($replyTo > 0) {
            $replyMsg = self::messageById((string) ($msg['conversationId'] ?? ''), $replyTo);
            if ($replyMsg) {
                $replySnippet = [
                    'id' => (int) ($replyMsg['id'] ?? 0),
                    'senderScreenName' => (string) ($replyMsg['senderScreenName'] ?? ''),
                    'content' => ChatBox_Util::cut((string) ($replyMsg['content'] ?? ''), 80),
                ];
            }
        }

        return [
            'id' => (int) ($msg['id'] ?? 0),
            'conversationId' => (string) ($msg['conversationId'] ?? ''),
            'senderId' => (int) ($msg['senderId'] ?? 0),
            'senderScreenName' => (string) ($msg['senderScreenName'] ?? ''),
            'senderAvatar' => (string) ($msg['senderAvatar'] ?? ''),
            'content' => $content,
            'contentHtml' => $contentHtml,
            'format' => $format,
            'status' => $status,
            'attachments' => is_array($msg['attachments'] ?? null) ? array_values($msg['attachments']) : [],
            'replyTo' => $replyTo,
            'replySnippet' => $replySnippet,
            'mentions' => ChatBox_Util::parseIntList($msg['mentions'] ?? []),
            'source' => (string) ($msg['source'] ?? 'web'),
            'createdAt' => $createdAt,
            'updatedAt' => $updatedAt,
            'createdAtText' => $createdAtText,
            'updatedAtText' => $updatedAtText,
            'systemText' => $systemText,
            'isOwn' => (int) ($viewer['uid'] ?? 0) > 0 && (int) ($viewer['uid'] ?? 0) === (int) ($msg['senderId'] ?? 0),
            'canManage' => $status === 'active'
                && (!empty($viewer['isAdmin']) || ((int) ($viewer['uid'] ?? 0) > 0 && (int) ($viewer['uid'] ?? 0) === (int) ($msg['senderId'] ?? 0))),
        ];
    }

    private static function messageById(string $conversationId, int $messageId): ?array
    {
        if ($conversationId === '' || $messageId <= 0) {
            return null;
        }
        foreach (ChatBox_Storage::readMessages($conversationId) as $row) {
            if ((int) ($row['id'] ?? 0) === $messageId) {
                return $row;
            }
        }
        return null;
    }

    private static function normalizeAttachments(array $attachments): array
    {
        $out = [];
        foreach ($attachments as $item) {
            if (!is_array($item)) {
                continue;
            }
            $path = trim((string) ($item['path'] ?? ''));
            if ($path === '' || strpos($path, 'storage/uploads/') !== 0) {
                continue;
            }
            $out[] = [
                'id' => (string) ($item['id'] ?? ChatBox_Util::randomHex(10)),
                'name' => ChatBox_Util::cut((string) ($item['name'] ?? 'file'), 120),
                'path' => $path,
                'url' => (string) ($item['url'] ?? ChatBox_Util::pluginUrl($path)),
                'mime' => ChatBox_Util::cut((string) ($item['mime'] ?? ''), 80),
                'size' => (int) ($item['size'] ?? 0),
                'kind' => (string) ($item['kind'] ?? 'file'),
            ];
        }
        return $out;
    }

    private static function touchConversation(string $conversationId, array $message): void
    {
        if (strpos($conversationId, 'ch:') === 0) {
            $channelId = (int) substr($conversationId, 3);
            ChatBox_Storage::update('channels', [], function ($rows) use ($channelId, $message) {
                if (!is_array($rows)) {
                    return [];
                }
                foreach ($rows as $idx => $row) {
                    if ((int) ($row['id'] ?? 0) !== $channelId) {
                        continue;
                    }
                    $rows[$idx]['updatedAt'] = time();
                    $rows[$idx]['lastMessageId'] = (int) ($message['id'] ?? 0);
                    $rows[$idx]['lastMessageAt'] = (int) ($message['createdAt'] ?? time());
                    break;
                }
                return $rows;
            });
            return;
        }
        ChatBox_Storage::update('conversations', [], function ($rows) use ($conversationId, $message) {
            if (!is_array($rows)) {
                return [];
            }
            foreach ($rows as $idx => $row) {
                if ((string) ($row['id'] ?? '') !== $conversationId) {
                    continue;
                }
                $rows[$idx]['updatedAt'] = time();
                $rows[$idx]['lastMessageId'] = (int) ($message['id'] ?? 0);
                $rows[$idx]['lastMessageAt'] = (int) ($message['createdAt'] ?? time());
                break;
            }
            return $rows;
        });
    }

    public static function markRead(int $uid, string $conversationId, int $messageId): void
    {
        if ($uid <= 0 || $conversationId === '' || $messageId <= 0) {
            return;
        }
        ChatBox_Storage::update('reads', [], function ($rows) use ($uid, $conversationId, $messageId) {
            if (!is_array($rows)) {
                $rows = [];
            }
            $key = (string) $uid;
            $map = isset($rows[$key]) && is_array($rows[$key]) ? $rows[$key] : [];
            $prev = (int) ($map[$conversationId] ?? 0);
            if ($messageId > $prev) {
                $map[$conversationId] = $messageId;
            }
            $rows[$key] = $map;
            return $rows;
        });
        self::markMentionAndAlertRead($uid, $conversationId, $messageId);
    }

    public static function markConversationReadForViewer(array $viewer, string $conversationId, int $messageId): array
    {
        $uid = (int) ($viewer['uid'] ?? 0);
        if ($uid <= 0) {
            return ['ok' => false, 'message' => '请先登录'];
        }
        self::markRead($uid, $conversationId, $messageId);
        return ['ok' => true, 'message' => '已标记为已读'];
    }

    public static function conversationUnreadMap(int $uid, array $viewer): array
    {
        $cfg = self::normalizeConfig(ChatBox_Plugin::getConfig());
        $out = [];
        foreach (self::accessibleConversationIds($viewer, $cfg) as $cid) {
            $count = self::unreadCountForConversation($uid, $cid, $viewer);
            if ($count > 0) {
                $out[$cid] = $count;
            }
        }
        return $out;
    }

    public static function conversationUnread(int $uid, string $conversationId, array $viewer): int
    {
        return self::unreadCountForConversation($uid, $conversationId, $viewer);
    }

    public static function globalUnread(int $uid, array $viewer): int
    {
        $sum = 0;
        foreach (self::conversationUnreadMap($uid, $viewer) as $n) {
            $sum += (int) $n;
        }
        $sum += self::mentionUnread($uid);
        $sum += self::alertUnread($uid);
        return $sum;
    }

    public static function mentionUnread(int $uid): int
    {
        $rows = ChatBox_Storage::read('mentions', []);
        $list = isset($rows[(string) $uid]) && is_array($rows[(string) $uid]) ? $rows[(string) $uid] : [];
        $count = 0;
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (empty($row['read'])) {
                $count++;
            }
        }
        return $count;
    }

    public static function alertUnread(int $uid): int
    {
        $rows = ChatBox_Storage::read('alerts', []);
        $list = isset($rows[(string) $uid]) && is_array($rows[(string) $uid]) ? $rows[(string) $uid] : [];
        $count = 0;
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (empty($row['read'])) {
                $count++;
            }
        }
        return $count;
    }

    public static function keywordSubscriptions(int $uid): array
    {
        $rows = ChatBox_Storage::read('keyword_subscriptions', []);
        if (!is_array($rows)) {
            return [];
        }
        return ChatBox_Util::parseKeywordList($rows[(string) $uid] ?? []);
    }

    public static function updateKeywordSubscriptions(int $uid, array $keywords): void
    {
        ChatBox_Storage::update('keyword_subscriptions', [], function ($rows) use ($uid, $keywords) {
            if (!is_array($rows)) {
                $rows = [];
            }
            $rows[(string) $uid] = ChatBox_Util::parseKeywordList($keywords);
            return $rows;
        });
    }

    public static function touchOnline(int $uid, string $conversationId): void
    {
        if ($uid <= 0 || $conversationId === '') {
            return;
        }
        ChatBox_Storage::update('online', [], function ($rows) use ($uid, $conversationId) {
            if (!is_array($rows)) {
                $rows = [];
            }
            $key = $conversationId;
            $list = isset($rows[$key]) && is_array($rows[$key]) ? $rows[$key] : [];
            $list[(string) $uid] = time();
            foreach ($list as $k => $ts) {
                if ((int) $ts < (time() - self::ONLINE_TTL)) {
                    unset($list[$k]);
                }
            }
            $rows[$key] = $list;
            return $rows;
        });
    }

    public static function setTyping(int $uid, string $conversationId, bool $typing): void
    {
        if ($uid <= 0 || $conversationId === '') {
            return;
        }
        ChatBox_Storage::update('typing', [], function ($rows) use ($uid, $conversationId, $typing) {
            if (!is_array($rows)) {
                $rows = [];
            }
            $list = isset($rows[$conversationId]) && is_array($rows[$conversationId]) ? $rows[$conversationId] : [];
            if ($typing) {
                $list[(string) $uid] = time();
            } else {
                unset($list[(string) $uid]);
            }
            foreach ($list as $k => $ts) {
                if ((int) $ts < (time() - self::TYPING_TTL)) {
                    unset($list[$k]);
                }
            }
            $rows[$conversationId] = $list;
            return $rows;
        });
    }

    public static function typingUsers(string $conversationId, int $selfUid = 0): array
    {
        $rows = ChatBox_Storage::read('typing', []);
        $list = isset($rows[$conversationId]) && is_array($rows[$conversationId]) ? $rows[$conversationId] : [];
        $out = [];
        foreach ($list as $uidText => $ts) {
            $uid = (int) $uidText;
            if ($uid <= 0 || $uid === $selfUid) {
                continue;
            }
            if ((int) $ts < (time() - self::TYPING_TTL)) {
                continue;
            }
            $u = ChatBox_Util::userSummaryByUid($uid);
            $out[] = ['uid' => $uid, 'screenName' => (string) ($u['screenName'] ?? ('用户#' . $uid))];
        }
        return $out;
    }

    public static function onlineCount(string $conversationId): int
    {
        $rows = ChatBox_Storage::read('online', []);
        $list = isset($rows[$conversationId]) && is_array($rows[$conversationId]) ? $rows[$conversationId] : [];
        $count = 0;
        foreach ($list as $uid => $ts) {
            if ((int) $uid <= 0) {
                continue;
            }
            if ((int) $ts < (time() - self::ONLINE_TTL)) {
                continue;
            }
            $count++;
        }
        return $count;
    }

    private static function cleanupPresence(): void
    {
        ChatBox_Storage::update('online', [], function ($rows) {
            if (!is_array($rows)) {
                return [];
            }
            foreach ($rows as $conv => $list) {
                if (!is_array($list)) {
                    unset($rows[$conv]);
                    continue;
                }
                foreach ($list as $uid => $ts) {
                    if ((int) $ts < (time() - self::ONLINE_TTL)) {
                        unset($rows[$conv][$uid]);
                    }
                }
                if (empty($rows[$conv])) {
                    unset($rows[$conv]);
                }
            }
            return $rows;
        });
        ChatBox_Storage::update('typing', [], function ($rows) {
            if (!is_array($rows)) {
                return [];
            }
            foreach ($rows as $conv => $list) {
                if (!is_array($list)) {
                    unset($rows[$conv]);
                    continue;
                }
                foreach ($list as $uid => $ts) {
                    if ((int) $ts < (time() - self::TYPING_TTL)) {
                        unset($rows[$conv][$uid]);
                    }
                }
                if (empty($rows[$conv])) {
                    unset($rows[$conv]);
                }
            }
            return $rows;
        });
    }

    private static function unreadCountForConversation(int $uid, string $conversationId, array $viewer): int
    {
        if ($uid <= 0 || $conversationId === '') {
            return 0;
        }
        $reads = ChatBox_Storage::read('reads', []);
        $userReads = isset($reads[(string) $uid]) && is_array($reads[(string) $uid]) ? $reads[(string) $uid] : [];
        $lastRead = (int) ($userReads[$conversationId] ?? 0);

        $count = 0;
        foreach (ChatBox_Storage::readMessages($conversationId) as $row) {
            if (!is_array($row) || !self::messageVisibleToViewer($row, $viewer)) {
                continue;
            }
            if ((string) ($row['status'] ?? '') !== 'active') {
                continue;
            }
            $mid = (int) ($row['id'] ?? 0);
            if ($mid <= $lastRead) {
                continue;
            }
            if ((int) ($row['senderId'] ?? 0) === $uid) {
                continue;
            }
            $count++;
        }
        return $count;
    }

    private static function pushModeration(string $conversationId, int $messageId, string $hitKeyword = ''): void
    {
        ChatBox_Storage::update('moderation', [], function ($rows) use ($conversationId, $messageId, $hitKeyword) {
            if (!is_array($rows)) {
                $rows = [];
            }
            $rows[] = [
                'id' => ChatBox_Util::randomHex(8),
                'conversationId' => $conversationId,
                'messageId' => $messageId,
                'hitKeyword' => $hitKeyword,
                'status' => 'pending',
                'createdAt' => time(),
                'updatedAt' => time(),
            ];
            return $rows;
        });
    }

    private static function pushMentionsAndAlerts(array $message): void
    {
        $senderId = (int) ($message['senderId'] ?? 0);
        $conversationId = (string) ($message['conversationId'] ?? '');
        $messageId = (int) ($message['id'] ?? 0);
        if ($conversationId === '' || $messageId <= 0) {
            return;
        }
        $mentions = ChatBox_Util::parseIntList($message['mentions'] ?? []);
        if (!empty($mentions)) {
            ChatBox_Storage::update('mentions', [], function ($rows) use ($mentions, $senderId, $conversationId, $messageId) {
                if (!is_array($rows)) {
                    $rows = [];
                }
                foreach ($mentions as $uid) {
                    if ($uid <= 0 || $uid === $senderId) {
                        continue;
                    }
                    $key = (string) $uid;
                    $list = isset($rows[$key]) && is_array($rows[$key]) ? $rows[$key] : [];
                    $list[] = [
                        'id' => ChatBox_Util::randomHex(6),
                        'conversationId' => $conversationId,
                        'messageId' => $messageId,
                        'read' => false,
                        'createdAt' => time(),
                    ];
                    $rows[$key] = count($list) > 400 ? array_slice($list, -400) : $list;
                }
                return $rows;
            });
        }
        $subscriptions = ChatBox_Storage::read('keyword_subscriptions', []);
        if (!is_array($subscriptions) || empty($subscriptions)) {
            return;
        }
        $content = ChatBox_Util::lower((string) ($message['content'] ?? ''));
        if ($content === '') {
            return;
        }
        ChatBox_Storage::update('alerts', [], function ($rows) use ($subscriptions, $content, $senderId, $conversationId, $messageId) {
            if (!is_array($rows)) {
                $rows = [];
            }
            foreach ($subscriptions as $uidText => $words) {
                $uid = (int) $uidText;
                if ($uid <= 0 || $uid === $senderId) {
                    continue;
                }
                $hit = '';
                foreach (ChatBox_Util::parseKeywordList($words) as $word) {
                    if ($word !== '' && ChatBox_Util::containsInsensitive($content, ChatBox_Util::lower($word))) {
                        $hit = $word;
                        break;
                    }
                }
                if ($hit === '') {
                    continue;
                }
                $key = (string) $uid;
                $list = isset($rows[$key]) && is_array($rows[$key]) ? $rows[$key] : [];
                $list[] = [
                    'id' => ChatBox_Util::randomHex(6),
                    'conversationId' => $conversationId,
                    'messageId' => $messageId,
                    'keyword' => $hit,
                    'read' => false,
                    'createdAt' => time(),
                ];
                $rows[$key] = count($list) > 400 ? array_slice($list, -400) : $list;
            }
            return $rows;
        });
    }

    private static function markMentionAndAlertRead(int $uid, string $conversationId, int $messageId): void
    {
        ChatBox_Storage::update('mentions', [], function ($rows) use ($uid, $conversationId, $messageId) {
            if (!is_array($rows)) {
                $rows = [];
            }
            $key = (string) $uid;
            $list = isset($rows[$key]) && is_array($rows[$key]) ? $rows[$key] : [];
            foreach ($list as $idx => $row) {
                if (!is_array($row)) {
                    continue;
                }
                if ((string) ($row['conversationId'] ?? '') !== $conversationId) {
                    continue;
                }
                if ((int) ($row['messageId'] ?? 0) <= $messageId) {
                    $list[$idx]['read'] = true;
                }
            }
            $rows[$key] = $list;
            return $rows;
        });
        ChatBox_Storage::update('alerts', [], function ($rows) use ($uid, $conversationId, $messageId) {
            if (!is_array($rows)) {
                $rows = [];
            }
            $key = (string) $uid;
            $list = isset($rows[$key]) && is_array($rows[$key]) ? $rows[$key] : [];
            foreach ($list as $idx => $row) {
                if (!is_array($row)) {
                    continue;
                }
                if ((string) ($row['conversationId'] ?? '') !== $conversationId) {
                    continue;
                }
                if ((int) ($row['messageId'] ?? 0) <= $messageId) {
                    $list[$idx]['read'] = true;
                }
            }
            $rows[$key] = $list;
            return $rows;
        });
    }

    public static function pendingModeration(): array
    {
        $rows = ChatBox_Storage::read('moderation', []);
        if (!is_array($rows)) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || (string) ($row['status'] ?? '') !== 'pending') {
                continue;
            }
            $convId = (string) ($row['conversationId'] ?? '');
            $messageId = (int) ($row['messageId'] ?? 0);
            $message = self::messageById($convId, $messageId);
            if (!$message) {
                continue;
            }
            $out[] = [
                'conversationId' => $convId,
                'messageId' => $messageId,
                'senderId' => (int) ($message['senderId'] ?? 0),
                'senderScreenName' => (string) ($message['senderScreenName'] ?? ''),
                'content' => (string) ($message['content'] ?? ''),
                'hitKeyword' => (string) ($row['hitKeyword'] ?? ''),
                'createdAt' => (int) ($row['createdAt'] ?? 0),
            ];
        }
        usort($out, function ($a, $b) {
            return (int) ($b['createdAt'] ?? 0) <=> (int) ($a['createdAt'] ?? 0);
        });
        return $out;
    }

    public static function reviewMessage(int $adminUid, string $conversationId, int $messageId, string $decision): array
    {
        $decision = strtolower(trim($decision));
        if (!in_array($decision, ['approve', 'reject'], true)) {
            return ['ok' => false, 'message' => '审核动作无效'];
        }
        $changed = false;
        $nextStatus = $decision === 'approve' ? 'active' : 'rejected';
        ChatBox_Storage::updateMessages($conversationId, function ($rows) use ($messageId, $nextStatus, &$changed) {
            if (!is_array($rows)) {
                return [];
            }
            foreach ($rows as $idx => $row) {
                if ((int) ($row['id'] ?? 0) !== $messageId) {
                    continue;
                }
                $rows[$idx]['status'] = $nextStatus;
                $rows[$idx]['updatedAt'] = time();
                $changed = true;
                break;
            }
            return $rows;
        });
        if (!$changed) {
            return ['ok' => false, 'message' => '消息不存在'];
        }
        ChatBox_Storage::update('moderation', [], function ($rows) use ($conversationId, $messageId, $decision, $adminUid) {
            if (!is_array($rows)) {
                $rows = [];
            }
            foreach ($rows as $idx => $row) {
                if ((string) ($row['conversationId'] ?? '') !== $conversationId || (int) ($row['messageId'] ?? 0) !== $messageId) {
                    continue;
                }
                $rows[$idx]['status'] = $decision === 'approve' ? 'approved' : 'rejected';
                $rows[$idx]['reviewedBy'] = $adminUid;
                $rows[$idx]['updatedAt'] = time();
                break;
            }
            return $rows;
        });
        return ['ok' => true, 'message' => $decision === 'approve' ? '消息已通过审核' : '消息已驳回'];
    }

    private static function banInfo(int $uid): array
    {
        $rows = ChatBox_Storage::read('restrictions', ['bans' => [], 'globalMutes' => [], 'mutes' => []]);
        $ban = is_array($rows['bans'] ?? null) ? ($rows['bans'][(string) $uid] ?? null) : null;
        if (!is_array($ban)) {
            return ['active' => false];
        }
        $until = (int) ($ban['until'] ?? 0);
        if ($until <= time()) {
            return ['active' => false];
        }
        return ['active' => true, 'until' => $until, 'reason' => (string) ($ban['reason'] ?? '')];
    }

    private static function muteInfo(int $uid, string $conversationId): array
    {
        $rows = ChatBox_Storage::read('restrictions', ['bans' => [], 'globalMutes' => [], 'mutes' => []]);
        $global = is_array($rows['globalMutes'] ?? null) ? ($rows['globalMutes'][(string) $uid] ?? null) : null;
        if (is_array($global) && (int) ($global['until'] ?? 0) > time()) {
            return ['active' => true, 'scope' => 'global', 'until' => (int) ($global['until'] ?? 0)];
        }
        $mutes = is_array($rows['mutes'] ?? null) ? $rows['mutes'] : [];
        if (!empty($mutes[$conversationId]) && is_array($mutes[$conversationId])) {
            $one = $mutes[$conversationId][(string) $uid] ?? null;
            if (is_array($one) && (int) ($one['until'] ?? 0) > time()) {
                return ['active' => true, 'scope' => 'conversation', 'until' => (int) ($one['until'] ?? 0)];
            }
        }
        return ['active' => false];
    }

    public static function setBan(int $adminUid, int $targetUid, int $untilTs, string $reason = ''): array
    {
        if ($targetUid <= 0) {
            return ['ok' => false, 'message' => '目标用户无效'];
        }
        ChatBox_Storage::update('restrictions', ['bans' => [], 'globalMutes' => [], 'mutes' => []], function ($rows) use ($adminUid, $targetUid, $untilTs, $reason) {
            if (!is_array($rows)) {
                $rows = ['bans' => [], 'globalMutes' => [], 'mutes' => []];
            }
            if (!isset($rows['bans']) || !is_array($rows['bans'])) {
                $rows['bans'] = [];
            }
            if ($untilTs <= time()) {
                unset($rows['bans'][(string) $targetUid]);
                return $rows;
            }
            $rows['bans'][(string) $targetUid] = [
                'until' => $untilTs,
                'reason' => ChatBox_Util::cut($reason, 120),
                'by' => $adminUid,
                'createdAt' => time(),
            ];
            return $rows;
        });
        return ['ok' => true, 'message' => $untilTs > time() ? '封禁已设置' : '封禁已解除'];
    }

    public static function setMute(int $adminUid, int $targetUid, int $untilTs, string $conversationId = '', string $reason = ''): array
    {
        if ($targetUid <= 0) {
            return ['ok' => false, 'message' => '目标用户无效'];
        }
        ChatBox_Storage::update('restrictions', ['bans' => [], 'globalMutes' => [], 'mutes' => []], function ($rows) use ($adminUid, $targetUid, $untilTs, $conversationId, $reason) {
            if (!is_array($rows)) {
                $rows = ['bans' => [], 'globalMutes' => [], 'mutes' => []];
            }
            if (!isset($rows['globalMutes']) || !is_array($rows['globalMutes'])) {
                $rows['globalMutes'] = [];
            }
            if (!isset($rows['mutes']) || !is_array($rows['mutes'])) {
                $rows['mutes'] = [];
            }
            $record = [
                'until' => $untilTs,
                'reason' => ChatBox_Util::cut($reason, 120),
                'by' => $adminUid,
                'createdAt' => time(),
            ];
            if ($conversationId === '') {
                if ($untilTs <= time()) {
                    unset($rows['globalMutes'][(string) $targetUid]);
                } else {
                    $rows['globalMutes'][(string) $targetUid] = $record;
                }
                return $rows;
            }
            if (!isset($rows['mutes'][$conversationId]) || !is_array($rows['mutes'][$conversationId])) {
                $rows['mutes'][$conversationId] = [];
            }
            if ($untilTs <= time()) {
                unset($rows['mutes'][$conversationId][(string) $targetUid]);
            } else {
                $rows['mutes'][$conversationId][(string) $targetUid] = $record;
            }
            return $rows;
        });
        return ['ok' => true, 'message' => $untilTs > time() ? '禁言已设置' : '禁言已解除'];
    }

    public static function recallMessage(array $viewer, array $cfg, string $conversationId, int $messageId): array
    {
        $uid = (int) ($viewer['uid'] ?? 0);
        if ($uid <= 0) {
            return ['ok' => false, 'message' => '请先登录'];
        }
        $updated = false;
        $err = '';
        ChatBox_Storage::updateMessages($conversationId, function ($rows) use ($uid, $viewer, $cfg, $messageId, &$updated, &$err) {
            if (!is_array($rows)) {
                return [];
            }
            foreach ($rows as $idx => $row) {
                if ((int) ($row['id'] ?? 0) !== $messageId) {
                    continue;
                }
                $senderId = (int) ($row['senderId'] ?? 0);
                $isAdmin = !empty($viewer['isAdmin']);
                if (!$isAdmin && $senderId !== $uid) {
                    $err = '只能撤回自己的消息';
                    return $rows;
                }
                $createdAt = (int) ($row['createdAt'] ?? 0);
                $window = max(1, (int) ($cfg['recallWindowMins'] ?? 15)) * 60;
                if (!$isAdmin && $createdAt > 0 && (time() - $createdAt) > $window) {
                    $err = '已超过可撤回时限';
                    return $rows;
                }
                $rows[$idx]['status'] = 'recalled';
                $rows[$idx]['content'] = '';
                $rows[$idx]['attachments'] = [];
                $rows[$idx]['updatedAt'] = time();
                $updated = true;
                return $rows;
            }
            $err = '消息不存在';
            return $rows;
        });
        if (!$updated) {
            return ['ok' => false, 'message' => $err !== '' ? $err : '撤回失败'];
        }
        return ['ok' => true, 'message' => '消息已撤回'];
    }

    public static function deleteMessage(array $viewer, string $conversationId, int $messageId): array
    {
        $uid = (int) ($viewer['uid'] ?? 0);
        if ($uid <= 0) {
            return ['ok' => false, 'message' => '请先登录'];
        }
        $updated = false;
        $err = '';
        ChatBox_Storage::updateMessages($conversationId, function ($rows) use ($uid, $viewer, $messageId, &$updated, &$err) {
            if (!is_array($rows)) {
                return [];
            }
            foreach ($rows as $idx => $row) {
                if ((int) ($row['id'] ?? 0) !== $messageId) {
                    continue;
                }
                $senderId = (int) ($row['senderId'] ?? 0);
                if (empty($viewer['isAdmin']) && $senderId !== $uid) {
                    $err = '只能删除自己的消息';
                    return $rows;
                }
                $rows[$idx]['status'] = 'deleted';
                $rows[$idx]['content'] = '';
                $rows[$idx]['attachments'] = [];
                $rows[$idx]['updatedAt'] = time();
                $updated = true;
                return $rows;
            }
            $err = '消息不存在';
            return $rows;
        });
        if (!$updated) {
            return ['ok' => false, 'message' => $err !== '' ? $err : '删除失败'];
        }
        return ['ok' => true, 'message' => '消息已删除'];
    }

    public static function upload(array $viewer, array $cfg, array $file): array
    {
        self::bootstrap($cfg);
        $uid = (int) ($viewer['uid'] ?? 0);
        if ($uid <= 0) {
            return ['ok' => false, 'message' => '请先登录'];
        }
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return ['ok' => false, 'message' => '上传文件无效'];
        }
        $maxBytes = (int) ($cfg['maxUploadMb'] ?? 8) * 1024 * 1024;
        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxBytes) {
            return ['ok' => false, 'message' => '文件大小超出限制'];
        }

        $name = ChatBox_Util::sanitizeFilename((string) ($file['name'] ?? 'file'));
        $mime = (string) ($file['type'] ?? 'application/octet-stream');
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $imageExt = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];
        $fileExt = ['pdf', 'zip', 'rar', '7z', 'txt', 'md', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx'];

        $kind = 'file';
        if (in_array($ext, $imageExt, true)) {
            if (empty($cfg['enableImageUpload'])) {
                return ['ok' => false, 'message' => '图片上传未启用'];
            }
            $kind = 'image';
        } else {
            if (empty($cfg['enableFileUpload'])) {
                return ['ok' => false, 'message' => '文件上传未启用'];
            }
            if (!in_array($ext, $fileExt, true)) {
                return ['ok' => false, 'message' => '该文件类型不支持'];
            }
        }

        $sub = date('Y/m');
        $dir = ChatBox_Storage::uploadDir() . '/' . $sub;
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        if (!is_dir($dir)) {
            return ['ok' => false, 'message' => '上传目录不可写'];
        }
        $target = date('His') . '-' . ChatBox_Util::randomHex(8) . '-' . $name;
        $path = $dir . '/' . $target;
        if (!@move_uploaded_file($file['tmp_name'], $path)) {
            return ['ok' => false, 'message' => '保存文件失败'];
        }
        $relative = 'storage/uploads/' . $sub . '/' . $target;
        return [
            'ok' => true,
            'message' => '上传成功',
            'attachment' => [
                'id' => ChatBox_Util::randomHex(10),
                'name' => $name,
                'path' => $relative,
                'url' => ChatBox_Util::pluginUrl($relative),
                'mime' => $mime,
                'size' => $size,
                'kind' => $kind,
                'uploaderId' => $uid,
                'createdAt' => time(),
            ],
        ];
    }

    public static function search(array $viewer, array $cfg, string $keyword, string $conversationId = '', int $limit = 50): array
    {
        self::bootstrap($cfg);
        $keyword = ChatBox_Util::normalizeText($keyword, 80);
        if ($keyword === '') {
            return ['ok' => false, 'message' => '请输入关键词'];
        }

        $targets = [];
        if ($conversationId !== '') {
            if (!self::canReadConversation($viewer, $conversationId, $cfg)) {
                return ['ok' => false, 'message' => '无权限搜索该会话'];
            }
            $targets[] = $conversationId;
        } else {
            $targets = self::accessibleConversationIds($viewer, $cfg);
        }

        $hits = [];
        foreach ($targets as $cid) {
            foreach (ChatBox_Storage::readMessages($cid) as $row) {
                if (!is_array($row) || !self::messageVisibleToViewer($row, $viewer)) {
                    continue;
                }
                if ((string) ($row['status'] ?? '') !== 'active') {
                    continue;
                }
                $content = (string) ($row['content'] ?? '');
                if ($content === '' || !ChatBox_Util::containsInsensitive($content, $keyword)) {
                    continue;
                }
                $msg = self::formatMessage($row, $viewer);
                $msg['conversationId'] = $cid;
                $msg['conversationLabel'] = self::conversationTitle($viewer, $cid);
                $hits[] = $msg;
            }
        }

        usort($hits, function ($a, $b) {
            return (int) ($b['id'] ?? 0) <=> (int) ($a['id'] ?? 0);
        });
        if (count($hits) > $limit) {
            $hits = array_slice($hits, 0, $limit);
        }

        return ['ok' => true, 'hits' => $hits, 'keyword' => $keyword];
    }

    public static function conversationTitle(array $viewer, string $conversationId): string
    {
        if (strpos($conversationId, 'ch:') === 0) {
            $channel = self::channelById((int) substr($conversationId, 3));
            return $channel ? (string) ($channel['name'] ?? '频道') : '频道';
        }
        $conv = self::conversationById($conversationId);
        if (!$conv) {
            return '会话';
        }
        if ((string) ($conv['type'] ?? '') === 'dm') {
            $uid = (int) ($viewer['uid'] ?? 0);
            $members = ChatBox_Util::parseIntList($conv['memberUserIds'] ?? []);
            $peer = 0;
            foreach ($members as $m) {
                if ($m !== $uid) {
                    $peer = $m;
                    break;
                }
            }
            $u = ChatBox_Util::userSummaryByUid($peer);
            return (string) ($u['screenName'] ?? ('用户#' . $peer));
        }
        return (string) ($conv['title'] ?? '群聊');
    }

    public static function createChannel(int $adminUid, array $payload, array $cfg): array
    {
        self::bootstrap($cfg);
        $name = ChatBox_Util::cut(trim((string) ($payload['name'] ?? '')), 80);
        if ($name === '') {
            return ['ok' => false, 'message' => '频道名称不能为空'];
        }
        $type = strtolower(trim((string) ($payload['type'] ?? 'public')));
        if (!in_array($type, ['public', 'private', 'admin', 'announcement'], true)) {
            $type = 'public';
        }
        $slug = ChatBox_Util::slugify((string) ($payload['slug'] ?? $name), 'channel-' . time());
        if (self::channelBySlug($slug)) {
            return ['ok' => false, 'message' => '频道标识重复，请更换'];
        }
        $row = [
            'id' => ChatBox_Storage::nextId('nextChannelId'),
            'name' => $name,
            'slug' => $slug,
            'description' => ChatBox_Util::cut(trim((string) ($payload['description'] ?? '')), 240),
            'type' => $type,
            'sortOrder' => (int) ($payload['sortOrder'] ?? 100),
            'allowGuestRead' => ChatBox_Util::boolValue($payload['allowGuestRead'] ?? ($type === 'public' || $type === 'announcement')),
            'allowedUsers' => ChatBox_Util::parseIntList($payload['allowedUsers'] ?? []),
            'ownerId' => $adminUid,
            'isDefault' => false,
            'postCid' => 0,
            'createdAt' => time(),
            'updatedAt' => time(),
        ];
        ChatBox_Storage::update('channels', [], function ($rows) use ($row) {
            if (!is_array($rows)) {
                $rows = [];
            }
            $rows[] = $row;
            return $rows;
        });
        if ($adminUid > 0) {
            ChatBox_Storage::update('channel_members', [], function ($rows) use ($row, $adminUid) {
                if (!is_array($rows)) {
                    $rows = [];
                }
                $rows[(string) ((int) $row['id'])] = [$adminUid];
                return $rows;
            });
        }
        return ['ok' => true, 'message' => '频道已创建', 'channel' => $row];
    }

    public static function updateChannel(int $adminUid, int $channelId, array $payload, array $cfg): array
    {
        self::bootstrap($cfg);
        $updated = false;
        $msg = '频道不存在';
        ChatBox_Storage::update('channels', [], function ($rows) use ($channelId, $payload, $adminUid, &$updated, &$msg) {
            if (!is_array($rows)) {
                $rows = [];
            }
            foreach ($rows as $idx => $row) {
                if ((int) ($row['id'] ?? 0) !== $channelId) {
                    continue;
                }
                if (isset($payload['name'])) {
                    $name = ChatBox_Util::cut(trim((string) $payload['name']), 80);
                    if ($name !== '') {
                        $rows[$idx]['name'] = $name;
                    }
                }
                if (isset($payload['slug'])) {
                    $slug = ChatBox_Util::slugify((string) $payload['slug'], 'channel-' . $channelId);
                    if ($slug !== '') {
                        $rows[$idx]['slug'] = $slug;
                    }
                }
                if (isset($payload['description'])) {
                    $rows[$idx]['description'] = ChatBox_Util::cut(trim((string) $payload['description']), 240);
                }
                if (isset($payload['type']) && empty($rows[$idx]['isDefault'])) {
                    $type = strtolower(trim((string) $payload['type']));
                    if (in_array($type, ['public', 'private', 'admin', 'announcement', 'post'], true)) {
                        $rows[$idx]['type'] = $type;
                    }
                }
                if (isset($payload['sortOrder'])) {
                    $rows[$idx]['sortOrder'] = (int) $payload['sortOrder'];
                }
                if (isset($payload['allowGuestRead'])) {
                    $rows[$idx]['allowGuestRead'] = ChatBox_Util::boolValue($payload['allowGuestRead']);
                }
                if (isset($payload['allowedUsers'])) {
                    $rows[$idx]['allowedUsers'] = ChatBox_Util::parseIntList($payload['allowedUsers']);
                }
                $rows[$idx]['updatedAt'] = time();
                $rows[$idx]['updatedBy'] = $adminUid;
                $updated = true;
                $msg = '频道已更新';
                break;
            }
            return $rows;
        });
        return ['ok' => $updated, 'message' => $msg];
    }

    public static function deleteChannel(int $channelId, array $cfg): array
    {
        self::bootstrap($cfg);
        $channel = self::channelById($channelId);
        if (!$channel) {
            return ['ok' => false, 'message' => '频道不存在'];
        }
        if (!empty($channel['isDefault'])) {
            return ['ok' => false, 'message' => '默认频道不可删除'];
        }
        ChatBox_Storage::update('channels', [], function ($rows) use ($channelId) {
            $next = [];
            foreach ((array) $rows as $row) {
                if ((int) ($row['id'] ?? 0) === $channelId) {
                    continue;
                }
                $next[] = $row;
            }
            return $next;
        });
        ChatBox_Storage::update('channel_members', [], function ($rows) use ($channelId) {
            if (!is_array($rows)) {
                $rows = [];
            }
            unset($rows[(string) $channelId]);
            return $rows;
        });
        $file = ChatBox_Storage::conversationFile(self::channelConversationId($channelId));
        if (is_file($file)) {
            @unlink($file);
        }
        return ['ok' => true, 'message' => '频道已删除'];
    }

    public static function sortChannels(array $ids): array
    {
        $ids = ChatBox_Util::parseIntList($ids);
        if (empty($ids)) {
            return ['ok' => false, 'message' => '排序参数无效'];
        }
        $orderMap = [];
        $seq = 10;
        foreach ($ids as $id) {
            $orderMap[$id] = $seq;
            $seq += 10;
        }
        ChatBox_Storage::update('channels', [], function ($rows) use ($orderMap) {
            if (!is_array($rows)) {
                return [];
            }
            foreach ($rows as $idx => $row) {
                $id = (int) ($row['id'] ?? 0);
                if (isset($orderMap[$id])) {
                    $rows[$idx]['sortOrder'] = $orderMap[$id];
                    $rows[$idx]['updatedAt'] = time();
                }
            }
            return $rows;
        });
        return ['ok' => true, 'message' => '频道排序已更新'];
    }

    public static function createWebhook(int $adminUid, string $name, string $conversationId): array
    {
        $name = ChatBox_Util::cut(trim($name), 80);
        if ($name === '') {
            $name = 'Webhook-' . date('md-His');
        }
        if ($conversationId === '') {
            return ['ok' => false, 'message' => '请选择会话'];
        }
        $hook = [
            'id' => ChatBox_Storage::nextId('nextWebhookId'),
            'name' => $name,
            'token' => ChatBox_Util::randomToken(24),
            'conversationId' => $conversationId,
            'enabled' => true,
            'createdBy' => $adminUid,
            'createdAt' => time(),
        ];
        ChatBox_Storage::update('webhooks', [], function ($rows) use ($hook) {
            if (!is_array($rows)) {
                $rows = [];
            }
            $rows[] = $hook;
            return $rows;
        });
        return ['ok' => true, 'message' => 'Webhook 已创建', 'webhook' => $hook];
    }

    public static function deleteWebhook(int $hookId): array
    {
        $deleted = false;
        ChatBox_Storage::update('webhooks', [], function ($rows) use ($hookId, &$deleted) {
            if (!is_array($rows)) {
                $rows = [];
            }
            $next = [];
            foreach ($rows as $row) {
                if ((int) ($row['id'] ?? 0) === $hookId) {
                    $deleted = true;
                    continue;
                }
                $next[] = $row;
            }
            return $next;
        });
        return ['ok' => $deleted, 'message' => $deleted ? 'Webhook 已删除' : 'Webhook 不存在'];
    }

    public static function listWebhooks(): array
    {
        $rows = ChatBox_Storage::read('webhooks', []);
        if (!is_array($rows)) {
            return [];
        }
        usort($rows, function ($a, $b) {
            return (int) ($b['createdAt'] ?? 0) <=> (int) ($a['createdAt'] ?? 0);
        });
        return $rows;
    }

    public static function webhookSend(array $cfg, string $token, string $content, string $botName = 'ChatBot'): array
    {
        self::bootstrap($cfg);
        $token = trim($token);
        if ($token === '') {
            return ['ok' => false, 'message' => 'token 缺失'];
        }
        foreach (self::listWebhooks() as $hook) {
            if ((string) ($hook['token'] ?? '') !== $token) {
                continue;
            }
            if (empty($hook['enabled'])) {
                return ['ok' => false, 'message' => 'Webhook 已禁用'];
            }
            $convId = (string) ($hook['conversationId'] ?? '');
            if ($convId === '') {
                return ['ok' => false, 'message' => 'Webhook 会话未配置'];
            }
            return self::sendBotMessage($cfg, $convId, $botName, $content);
        }
        return ['ok' => false, 'message' => 'Webhook token 无效'];
    }

    public static function exportData(): array
    {
        $files = ['channels', 'channel_members', 'conversations', 'reads', 'restrictions', 'webhooks', 'moderation', 'keyword_subscriptions'];
        $out = [];
        foreach ($files as $file) {
            $out[$file] = ChatBox_Storage::read($file, []);
        }
        $messages = [];
        foreach ((array) glob(ChatBox_Storage::storageDir() . '/messages/*.json') as $filePath) {
            if (!is_string($filePath) || !is_file($filePath)) {
                continue;
            }
            $name = basename($filePath);
            $raw = @file_get_contents($filePath);
            if (!is_string($raw)) {
                continue;
            }
            $messages[$name] = ChatBox_Util::safeJsonDecode($raw, []);
        }
        $out['messages'] = $messages;
        return $out;
    }

    public static function adminStats(array $cfg): array
    {
        self::bootstrap($cfg);
        $messageCount = 0;
        foreach (self::allConversationIds() as $cid) {
            $messageCount += count(ChatBox_Storage::readMessages($cid));
        }
        return [
            'channelCount' => count(self::channels()),
            'conversationCount' => count((array) ChatBox_Storage::read('conversations', [])),
            'messageCount' => $messageCount,
            'userCount' => count(ChatBox_Util::listUsers()),
            'pendingModeration' => count(self::pendingModeration()),
            'webhookCount' => count(self::listWebhooks()),
            'storage' => ChatBox_Storage::health(),
        ];
    }

    public static function bridgeComment(array $cfg, int $postCid, string $content, string $authorName, int $authorUid = 0): void
    {
        self::bootstrap($cfg);
        if (empty($cfg['enableCommentBridge']) || $postCid <= 0) {
            return;
        }
        $channel = self::ensurePostChannel($postCid, '文章 ' . $postCid);
        if (!$channel) {
            return;
        }
        $convId = self::channelConversationId((int) ($channel['id'] ?? 0));
        $message = [
            'id' => ChatBox_Storage::nextId('nextMessageId'),
            'conversationId' => $convId,
            'senderId' => $authorUid > 0 ? $authorUid : 0,
            'senderName' => $authorUid > 0 ? (string) (ChatBox_Util::userSummaryByUid($authorUid)['name'] ?? $authorName) : $authorName,
            'senderScreenName' => $authorUid > 0 ? (string) (ChatBox_Util::userSummaryByUid($authorUid)['screenName'] ?? $authorName) : $authorName,
            'senderAvatar' => $authorUid > 0 ? (string) (ChatBox_Util::userSummaryByUid($authorUid)['avatar'] ?? ChatBox_Util::avatarByEmail($authorName . '@guest.local')) : ChatBox_Util::avatarByEmail($authorName . '@guest.local'),
            'content' => ChatBox_Util::normalizeText('[评论互通] ' . trim($content), 6000),
            'format' => 'plain',
            'attachments' => [],
            'replyTo' => 0,
            'mentions' => [],
            'status' => 'active',
            'source' => 'comment',
            'createdAt' => time(),
            'updatedAt' => time(),
        ];
        if ($message['content'] === '[评论互通]') {
            return;
        }
        ChatBox_Storage::updateMessages($convId, function ($rows) use ($message) {
            if (!is_array($rows)) {
                $rows = [];
            }
            $rows[] = $message;
            return ChatBox_Util::limitArray($rows, 5000);
        });
        self::touchConversation($convId, $message);
    }
}

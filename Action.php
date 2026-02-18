<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/Plugin.php';

class ChatBox_Action extends Typecho_Widget implements Widget_Interface_Do
{
    private ?array $jsonBody = null;

    public function action()
    {
        try {
            $do = (string) $this->request->get('do');
            switch ($do) {
                case 'bootstrap':
                    $this->bootstrap();
                    break;
                case 'poll':
                    $this->poll();
                    break;
                case 'load_messages':
                    $this->loadMessages();
                    break;
                case 'send_message':
                    $this->sendMessage();
                    break;
                case 'join_channel':
                    $this->joinChannel();
                    break;
                case 'leave_channel':
                    $this->leaveChannel();
                    break;
                case 'mark_read':
                    $this->markRead();
                    break;
                case 'typing':
                    $this->typing();
                    break;
                case 'presence_ping':
                    $this->presencePing();
                    break;
                case 'upload':
                    $this->upload();
                    break;
                case 'file':
                    $this->file();
                    break;
                case 'start_dm':
                    $this->startDm();
                    break;
                case 'create_group':
                    $this->createGroup();
                    break;
                case 'group_info':
                    $this->groupInfo();
                    break;
                case 'group_leave':
                    $this->groupLeave();
                    break;
                case 'group_dissolve':
                    $this->groupDissolve();
                    break;
                case 'group_add_members':
                    $this->groupAddMembers();
                    break;
                case 'group_remove_member':
                    $this->groupRemoveMember();
                    break;
                case 'group_files':
                    $this->groupFiles();
                    break;
                case 'search':
                    $this->search();
                    break;
                case 'recall_message':
                    $this->recallMessage();
                    break;
                case 'edit_message':
                    $this->editMessage();
                    break;
                case 'delete_message':
                    $this->deleteMessage();
                    break;
                case 'set_keyword_subscriptions':
                    $this->setKeywordSubscriptions();
                    break;
                case 'set_settings':
                    $this->setSettings();
                    break;
                case 'my_attachments':
                    $this->myAttachments();
                    break;
                case 'delete_attachment':
                    $this->deleteAttachment();
                    break;
                case 'clear_my_attachments':
                    $this->clearMyAttachments();
                    break;
                case 'webhook':
                    $this->webhook();
                    break;
                case 'admin_create_channel':
                    $this->adminCreateChannel();
                    break;
                case 'admin_update_channel':
                    $this->adminUpdateChannel();
                    break;
                case 'admin_delete_channel':
                    $this->adminDeleteChannel();
                    break;
                case 'admin_sort_channels':
                    $this->adminSortChannels();
                    break;
                case 'admin_review_message':
                    $this->adminReviewMessage();
                    break;
                case 'admin_set_ban':
                    $this->adminSetBan();
                    break;
                case 'admin_set_mute':
                    $this->adminSetMute();
                    break;
                case 'admin_create_webhook':
                    $this->adminCreateWebhook();
                    break;
                case 'admin_delete_webhook':
                    $this->adminDeleteWebhook();
                    break;
                case 'admin_export':
                    $this->adminExport();
                    break;
                case 'admin_clear_logs':
                    $this->adminClearLogs();
                    break;
                case 'admin_clear_invalid_attachments':
                    $this->adminClearInvalidAttachments();
                    break;
                default:
                    $this->response->throwJson(['ok' => false, 'message' => '无效操作']);
            }
        } catch (Throwable $e) {
            ChatBox_Storage::appendLog('event.log', 'action_error', [
                'do' => (string) $this->request->get('do'),
                'error' => $e->getMessage(),
                'trace' => $e->getFile() . ':' . $e->getLine(),
            ]);
            $this->response->throwJson(['ok' => false, 'message' => 'ChatBox 内部错误：' . $e->getMessage()]);
        }
    }

    private function bootstrap(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $postCid = (int) $this->request->get('postCid', 0);
        $postTitle = (string) $this->request->get('postTitle', '');
        $this->response->throwJson(ChatBox_Service::bootstrapPayload($viewer, $cfg, $postCid, $postTitle));
    }

    private function poll(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $conversationId = (string) $this->param('conversationId', '');
        $after = (int) $this->param('afterMessageId', 0);
        $afterUpdatedAt = (int) $this->param('afterUpdatedAt', 0);
        $this->response->throwJson(ChatBox_Service::poll($viewer, $cfg, $conversationId, $after, $afterUpdatedAt));
    }

    private function loadMessages(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $conversationId = (string) $this->param('conversationId', '');
        $page = (int) $this->param('page', 1);
        $after = (int) $this->param('afterMessageId', 0);
        $this->response->throwJson(ChatBox_Service::loadMessagesForConversation($viewer, $cfg, $conversationId, $page, $after));
    }

    private function sendMessage(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $conversationId = (string) $this->param('conversationId', '');
        $content = (string) $this->param('content', '');
        $replyTo = (int) $this->param('replyTo', 0);
        $source = (string) $this->param('source', 'web');
        // Typecho Request getter will return $default when value type differs from default type.
        // Attachments are posted as JSON string from the frontend, so default must be a string.
        $attachmentsRaw = $this->param('attachments', '');
        if (is_string($attachmentsRaw)) {
            $decoded = json_decode($attachmentsRaw, true);
            $attachmentsRaw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($attachmentsRaw)) {
            $attachmentsRaw = [];
        }

        $norm = ChatBox_Util::normalizeText($content, 6000);
        $signals = ChatBox_Util::threatSignals($norm);
        if (!empty($signals)) {
            ChatBox_Storage::appendLog('threat.log', 'threat_detected', [
                'uid' => (int) ($viewer['uid'] ?? 0),
                'screenName' => (string) ($viewer['screenName'] ?? ''),
                'ip' => ChatBox_Util::clientIp(),
                'conversationId' => $conversationId,
                'signals' => $signals,
                'content' => ChatBox_Util::cut($norm, 200),
                'ua' => ChatBox_Util::cut((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 160),
            ]);
        }
        $this->response->throwJson(ChatBox_Service::sendMessage($viewer, $cfg, $conversationId, $content, $attachmentsRaw, $replyTo, $source));
    }

    private function joinChannel(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $channelId = (int) $this->param('channelId', 0);
        $this->response->throwJson(ChatBox_Service::joinChannel($viewer, $channelId, $cfg));
    }

    private function leaveChannel(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $channelId = (int) $this->param('channelId', 0);
        $this->response->throwJson(ChatBox_Service::leaveChannel($viewer, $channelId, $cfg));
    }

    private function markRead(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $conversationId = (string) $this->param('conversationId', '');
        $messageId = (int) $this->param('messageId', 0);
        $this->response->throwJson(ChatBox_Service::markConversationReadForViewer($viewer, $conversationId, $messageId));
    }

    private function typing(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $uid = (int) ($viewer['uid'] ?? 0);
        if ($uid <= 0) {
            $this->response->throwJson(['ok' => false, 'message' => '请先登录']);
        }
        $cfg = ChatBox_Plugin::getConfig();
        $conversationId = (string) $this->param('conversationId', '');
        if ($conversationId === '' || !ChatBox_Service::canWriteConversation($viewer, $conversationId, $cfg)) {
            $this->response->throwJson(['ok' => false, 'message' => '你没有访问该会话的权限']);
        }
        $typing = (string) $this->param('typing', '1');
        ChatBox_Service::setTyping($uid, $conversationId, $typing === '1' || $typing === 'true');
        $this->response->throwJson(['ok' => true]);
    }

    private function presencePing(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $uid = (int) ($viewer['uid'] ?? 0);
        if ($uid <= 0) {
            $this->response->throwJson(['ok' => false, 'message' => '请先登录']);
        }
        $cfg = ChatBox_Plugin::getConfig();
        $conversationId = (string) $this->param('conversationId', '');
        if ($conversationId === '' || !ChatBox_Service::canReadConversation($viewer, $conversationId, $cfg)) {
            $this->response->throwJson(['ok' => false, 'message' => '你没有访问该会话的权限']);
        }
        ChatBox_Service::touchOnline($uid, $conversationId);
        $this->response->throwJson(['ok' => true, 'onlineCount' => ChatBox_Service::onlineCount($conversationId)]);
    }

    private function upload(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $file = $_FILES['file'] ?? [];
        if (!is_array($file)) {
            $file = [];
        }
        $this->response->throwJson(ChatBox_Service::upload($viewer, $cfg, $file));
    }

    private function file(): void
    {
        ChatBox_Storage::ensureReady();

        $path = (string) $this->request->get('path', '');
        $path = str_replace('\\', '/', $path);
        if ($path === '' || strpos($path, 'storage/uploads/') !== 0) {
            $this->response->setStatus(404);
            exit;
        }

        $sub = substr($path, strlen('storage/uploads/'));
        $baseDir = ChatBox_Storage::uploadDir();
        $baseReal = realpath($baseDir);
        $full = realpath($baseDir . '/' . $sub);
        if (!$baseReal || !$full || strpos($full, $baseReal) !== 0 || !is_file($full)) {
            $this->response->setStatus(404);
            exit;
        }
        if (!ChatBox_Service::attachmentIsAccessible($path, $full)) {
            $this->response->setStatus(404);
            exit;
        }

        $mime = '';
        if (function_exists('mime_content_type')) {
            $mime = (string) @mime_content_type($full);
        }
        $name = basename($full);
        $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        if ($mime === '' || $mime === 'application/octet-stream') {
            // Fallback for hosts without fileinfo, otherwise images will fail with nosniff.
            $map = [
                'jpg' => 'image/jpeg',
                'jpeg' => 'image/jpeg',
                'png' => 'image/png',
                'gif' => 'image/gif',
                'webp' => 'image/webp',
                'bmp' => 'image/bmp',
                'pdf' => 'application/pdf',
                'txt' => 'text/plain; charset=UTF-8',
                'md' => 'text/plain; charset=UTF-8',
                'zip' => 'application/zip',
                'rar' => 'application/vnd.rar',
                '7z' => 'application/x-7z-compressed',
            ];
            if (isset($map[$ext])) {
                $mime = $map[$ext];
            }
        }
        if ($mime === '') {
            $mime = 'application/octet-stream';
        }

        $size = (int) (@filesize($full) ?: 0);
        $disp = strpos($mime, 'image/') === 0 ? 'inline' : 'attachment';

        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=86400');
        header('Pragma: public');
        if ($size > 0) {
            header('Content-Length: ' . $size);
        }

        $safe = addcslashes($name, "\"\\");
        header("Content-Disposition: {$disp}; filename=\"{$safe}\"; filename*=UTF-8''" . rawurlencode($name));

        @readfile($full);
        exit;
    }

    private function startDm(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $peerUid = (int) $this->param('peerUid', 0);
        $this->response->throwJson(ChatBox_Service::startDm($viewer, $peerUid, $cfg));
    }

    private function createGroup(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $title = (string) $this->param('title', '');
        // Frontend posts members as comma-separated string.
        $members = $this->param('members', '');
        if (is_string($members)) {
            $members = preg_split('/[\s,]+/', $members) ?: [];
        }
        if (!is_array($members)) {
            $members = [];
        }
        $this->response->throwJson(ChatBox_Service::createGroup($viewer, $title, $members, $cfg));
    }

    private function groupInfo(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $conversationId = (string) $this->param('conversationId', '');
        $this->response->throwJson(ChatBox_Service::groupInfo($viewer, $cfg, $conversationId));
    }

    private function groupLeave(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $conversationId = (string) $this->param('conversationId', '');
        $this->response->throwJson(ChatBox_Service::leaveGroup($viewer, $cfg, $conversationId));
    }

    private function groupDissolve(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $conversationId = (string) $this->param('conversationId', '');
        $this->response->throwJson(ChatBox_Service::dissolveGroup($viewer, $cfg, $conversationId));
    }

    private function groupAddMembers(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $conversationId = (string) $this->param('conversationId', '');

        // Frontend posts members as comma-separated string or JSON array.
        $members = $this->param('members', '');
        if (is_string($members)) {
            $decoded = json_decode($members, true);
            if (is_array($decoded)) {
                $members = $decoded;
            } else {
                $members = preg_split('/[\s,]+/', $members) ?: [];
            }
        }
        if (!is_array($members)) {
            $members = [];
        }

        $this->response->throwJson(ChatBox_Service::addGroupMembers($viewer, $cfg, $conversationId, $members));
    }

    private function groupRemoveMember(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $conversationId = (string) $this->param('conversationId', '');
        $memberUid = (int) $this->param('memberUid', 0);
        $this->response->throwJson(ChatBox_Service::removeGroupMember($viewer, $cfg, $conversationId, $memberUid));
    }

    private function groupFiles(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $conversationId = (string) $this->param('conversationId', '');
        $limit = (int) $this->param('limit', 200);
        $this->response->throwJson(ChatBox_Service::groupFiles($viewer, $cfg, $conversationId, $limit));
    }

    private function search(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $keyword = (string) $this->param('keyword', '');
        $conversationId = (string) $this->param('conversationId', '');
        $limit = (int) $this->param('limit', 50);
        $this->response->throwJson(ChatBox_Service::search($viewer, $cfg, $keyword, $conversationId, $limit));
    }

    private function recallMessage(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $conversationId = (string) $this->param('conversationId', '');
        $messageId = (int) $this->param('messageId', 0);
        $this->response->throwJson(ChatBox_Service::recallMessage($viewer, $cfg, $conversationId, $messageId));
    }

    private function editMessage(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $conversationId = (string) $this->param('conversationId', '');
        $messageId = (int) $this->param('messageId', 0);
        $content = (string) $this->param('content', '');

        // Attachments are posted as JSON string from the frontend, so default must be a string.
        $attachmentsRaw = $this->param('attachments', '');
        if (is_string($attachmentsRaw)) {
            $decoded = json_decode($attachmentsRaw, true);
            $attachmentsRaw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($attachmentsRaw)) {
            $attachmentsRaw = [];
        }

        $this->response->throwJson(ChatBox_Service::editMessage($viewer, $cfg, $conversationId, $messageId, $content, $attachmentsRaw));
    }

    private function deleteMessage(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $conversationId = (string) $this->param('conversationId', '');
        $messageId = (int) $this->param('messageId', 0);
        $this->response->throwJson(ChatBox_Service::deleteMessage($viewer, $conversationId, $messageId));
    }

    private function setKeywordSubscriptions(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $uid = (int) ($viewer['uid'] ?? 0);
        if ($uid <= 0) {
            $this->response->throwJson(['ok' => false, 'message' => '请先登录']);
        }
        // Frontend posts keywords as comma/newline separated string.
        $keywords = $this->param('keywords', '');
        if (is_string($keywords)) {
            $keywords = preg_split('/[\r\n,]+/', $keywords) ?: [];
        }
        if (!is_array($keywords)) {
            $keywords = [];
        }
        ChatBox_Service::updateKeywordSubscriptions($uid, $keywords);
        $this->response->throwJson(['ok' => true, 'keywords' => ChatBox_Service::keywordSubscriptions($uid)]);
    }

    private function setSettings(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $uid = (int) ($viewer['uid'] ?? 0);
        if ($uid <= 0) {
            $this->response->throwJson(['ok' => false, 'message' => '请先登录']);
        }

        $avatarUrl = (string) $this->param('avatarUrl', '');
        $keywords = $this->param('keywords', '');
        if (is_string($keywords)) {
            $keywords = preg_split('/[\r\n,]+/', $keywords) ?: [];
        }
        if (!is_array($keywords)) {
            $keywords = [];
        }

        $viewerSettings = ChatBox_Service::updateUserSettings($uid, ['avatarUrl' => $avatarUrl]);
        ChatBox_Service::updateKeywordSubscriptions($uid, $keywords);

        $this->response->throwJson([
            'ok' => true,
            'message' => '保存成功',
            'viewer' => ChatBox_Service::viewerPayload($viewer),
            'viewerSettings' => $viewerSettings,
            'keywords' => ChatBox_Service::keywordSubscriptions($uid),
        ]);
    }

    private function myAttachments(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $this->response->throwJson(ChatBox_Service::myAttachments($viewer, $cfg));
    }

    private function deleteAttachment(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $path = (string) $this->param('path', '');
        $this->response->throwJson(ChatBox_Service::deleteMyAttachment($viewer, $path, $cfg));
    }

    private function clearMyAttachments(): void
    {
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $this->response->throwJson(ChatBox_Service::clearMyAttachments($viewer, $cfg));
    }

    private function webhook(): void
    {
        $cfg = ChatBox_Plugin::getConfig();
        $token = (string) $this->param('token', '');
        $content = (string) $this->param('content', '');
        $botName = (string) $this->param('botName', 'ChatBot');
        $this->response->throwJson(ChatBox_Service::webhookSend($cfg, $token, $content, $botName));
    }

    private function adminCreateChannel(): void
    {
        $this->adminGuard();
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $res = ChatBox_Service::createChannel((int) ($viewer['uid'] ?? 0), [
            'name' => (string) $this->request->get('name', ''),
            'slug' => (string) $this->request->get('slug', ''),
            'description' => (string) $this->request->get('description', ''),
            'type' => (string) $this->request->get('type', 'public'),
            'sortOrder' => (int) $this->request->get('sort_order', 100),
            'allowGuestRead' => (string) $this->request->get('allow_guest_read', '0') === '1',
            'allowedUsers' => ChatBox_Util::parseIntList((string) $this->request->get('allowed_users', '')),
        ], $cfg);
        $this->adminBack((string) ($res['message'] ?? ''), !empty($res['ok']) ? 'success' : 'error');
    }

    private function adminUpdateChannel(): void
    {
        $this->adminGuard();
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $channelId = (int) $this->request->get('channel_id', 0);
        $res = ChatBox_Service::updateChannel((int) ($viewer['uid'] ?? 0), $channelId, [
            'name' => (string) $this->request->get('name', ''),
            'slug' => (string) $this->request->get('slug', ''),
            'description' => (string) $this->request->get('description', ''),
            'type' => (string) $this->request->get('type', 'public'),
            'sortOrder' => (int) $this->request->get('sort_order', 100),
            'allowGuestRead' => (string) $this->request->get('allow_guest_read', '0') === '1',
            'allowedUsers' => ChatBox_Util::parseIntList((string) $this->request->get('allowed_users', '')),
        ], $cfg);
        $this->adminBack((string) ($res['message'] ?? ''), !empty($res['ok']) ? 'success' : 'error');
    }

    private function adminDeleteChannel(): void
    {
        $this->adminGuard();
        $cfg = ChatBox_Plugin::getConfig();
        $channelId = (int) $this->request->get('channel_id', 0);
        $res = ChatBox_Service::deleteChannel($channelId, $cfg);
        $this->adminBack((string) ($res['message'] ?? ''), !empty($res['ok']) ? 'success' : 'error');
    }

    private function adminSortChannels(): void
    {
        $this->adminGuard();
        $ids = ChatBox_Util::parseIntList((string) $this->request->get('channel_ids', ''));
        $res = ChatBox_Service::sortChannels($ids);
        $this->adminBack((string) ($res['message'] ?? ''), !empty($res['ok']) ? 'success' : 'error');
    }

    private function adminReviewMessage(): void
    {
        $this->adminGuard();
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $conversationId = (string) $this->request->get('conversation_id', '');
        $messageId = (int) $this->request->get('message_id', 0);
        $decision = (string) $this->request->get('decision', 'approve');
        $res = ChatBox_Service::reviewMessage((int) ($viewer['uid'] ?? 0), $conversationId, $messageId, $decision);
        $this->adminBack((string) ($res['message'] ?? ''), !empty($res['ok']) ? 'success' : 'error');
    }

    private function adminSetBan(): void
    {
        $this->adminGuard();
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $targetUid = (int) $this->request->get('target_uid', 0);
        $minutes = (int) $this->request->get('minutes', 0);
        $reason = (string) $this->request->get('reason', '');
        $until = $minutes > 0 ? (time() + ($minutes * 60)) : 0;
        $res = ChatBox_Service::setBan((int) ($viewer['uid'] ?? 0), $targetUid, $until, $reason);
        $this->adminBack((string) ($res['message'] ?? ''), !empty($res['ok']) ? 'success' : 'error');
    }

    private function adminSetMute(): void
    {
        $this->adminGuard();
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $targetUid = (int) $this->request->get('target_uid', 0);
        $minutes = (int) $this->request->get('minutes', 0);
        $reason = (string) $this->request->get('reason', '');
        $conversationId = (string) $this->request->get('conversation_id', '');
        $until = $minutes > 0 ? (time() + ($minutes * 60)) : 0;
        $res = ChatBox_Service::setMute((int) ($viewer['uid'] ?? 0), $targetUid, $until, $conversationId, $reason);
        $this->adminBack((string) ($res['message'] ?? ''), !empty($res['ok']) ? 'success' : 'error');
    }

    private function adminCreateWebhook(): void
    {
        $this->adminGuard();
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $name = (string) $this->request->get('name', '');
        $conversationId = (string) $this->request->get('conversation_id', '');
        $res = ChatBox_Service::createWebhook((int) ($viewer['uid'] ?? 0), $name, $conversationId);
        $this->adminBack((string) ($res['message'] ?? ''), !empty($res['ok']) ? 'success' : 'error');
    }

    private function adminDeleteWebhook(): void
    {
        $this->adminGuard();
        $hookId = (int) $this->request->get('webhook_id', 0);
        $res = ChatBox_Service::deleteWebhook($hookId);
        $this->adminBack((string) ($res['message'] ?? ''), !empty($res['ok']) ? 'success' : 'error');
    }

    private function adminExport(): void
    {
        Typecho_Widget::widget('Widget_User')->pass('administrator');
        $payload = ChatBox_Service::exportData();
        header('Content-Type: application/json; charset=UTF-8');
        header('Content-Disposition: attachment; filename="chatbox-export-' . date('Ymd-His') . '.json"');
        echo ChatBox_Util::safeJsonEncode($payload);
        exit;
    }

    private function adminClearLogs(): void
    {
        $this->adminGuard();
        $n = ChatBox_Storage::clearLogs();
        $this->adminBack('日志清理完成：' . (int) $n . ' 个文件', 'success');
    }

    private function adminClearInvalidAttachments(): void
    {
        $this->adminGuard();
        $viewer = ChatBox_Util::getCurrentUserSummary();
        $cfg = ChatBox_Plugin::getConfig();
        $res = ChatBox_Service::clearInvalidAttachments($viewer, $cfg);
        $this->adminBack('失效附件清理完成：' . (int) ($res['cleared'] ?? 0) . ' 个', !empty($res['ok']) ? 'success' : 'error');
    }

    private function adminGuard(): void
    {
        Typecho_Widget::widget('Widget_User')->pass('administrator');
        Helper::security()->protect();
    }

    private function adminBack(string $message, string $type = 'success'): void
    {
        $url = Typecho_Common::url('extending.php?panel=ChatBox%2Fmanage.php', Helper::options()->adminUrl);
        $url .= '&cb_msg=' . rawurlencode($message) . '&cb_type=' . rawurlencode($type);
        $this->response->redirect($url);
        exit;
    }

    private function param(string $key, $default = '')
    {
        $json = $this->jsonBody();
        if (array_key_exists($key, $json)) {
            return $json[$key];
        }
        return $this->request->get($key, $default);
    }

    private function jsonBody(): array
    {
        if (is_array($this->jsonBody)) {
            return $this->jsonBody;
        }
        $raw = @file_get_contents('php://input');
        if (!is_string($raw) || trim($raw) === '') {
            $this->jsonBody = [];
            return $this->jsonBody;
        }
        $decoded = json_decode($raw, true);
        $this->jsonBody = is_array($decoded) ? $decoded : [];
        return $this->jsonBody;
    }
}

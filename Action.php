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
                case 'start_dm':
                    $this->startDm();
                    break;
                case 'create_group':
                    $this->createGroup();
                    break;
                case 'search':
                    $this->search();
                    break;
                case 'recall_message':
                    $this->recallMessage();
                    break;
                case 'delete_message':
                    $this->deleteMessage();
                    break;
                case 'set_keyword_subscriptions':
                    $this->setKeywordSubscriptions();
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
        $this->response->throwJson(ChatBox_Service::poll($viewer, $cfg, $conversationId, $after));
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
        $attachmentsRaw = $this->param('attachments', []);
        if (is_string($attachmentsRaw)) {
            $decoded = json_decode($attachmentsRaw, true);
            $attachmentsRaw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($attachmentsRaw)) {
            $attachmentsRaw = [];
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
        $conversationId = (string) $this->param('conversationId', '');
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
        $conversationId = (string) $this->param('conversationId', '');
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
        $members = $this->param('members', []);
        if (is_string($members)) {
            $members = preg_split('/[\s,]+/', $members) ?: [];
        }
        if (!is_array($members)) {
            $members = [];
        }
        $this->response->throwJson(ChatBox_Service::createGroup($viewer, $title, $members, $cfg));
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
        $keywords = $this->param('keywords', []);
        if (is_string($keywords)) {
            $keywords = preg_split('/[\r\n,]+/', $keywords) ?: [];
        }
        if (!is_array($keywords)) {
            $keywords = [];
        }
        ChatBox_Service::updateKeywordSubscriptions($uid, $keywords);
        $this->response->throwJson(['ok' => true, 'keywords' => ChatBox_Service::keywordSubscriptions($uid)]);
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

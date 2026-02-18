<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

include 'common.php';
include 'header.php';
include 'menu.php';

require_once __DIR__ . '/Plugin.php';
require_once __DIR__ . '/Action.php';

$user->pass('administrator');

$cfg = ChatBox_Plugin::getConfig();
$stats = ChatBox_Service::adminStats($cfg);
$channels = ChatBox_Storage::read('channels', []);
if (!is_array($channels)) {
    $channels = [];
}
$pending = ChatBox_Service::pendingModeration();
$webhooks = ChatBox_Service::listWebhooks();
$threatLines = ChatBox_Storage::readLog('threat.log', 120);
$users = ChatBox_Util::listUsers();
$conversations = ChatBox_Storage::read('conversations', []);
if (!is_array($conversations)) {
    $conversations = [];
}

$conversationOptions = [];
foreach ($channels as $channel) {
    if (!is_array($channel)) {
        continue;
    }
    $cid = (int) ($channel['id'] ?? 0);
    if ($cid <= 0) {
        continue;
    }
    $conversationOptions[] = [
        'id' => ChatBox_Service::channelConversationId($cid),
        'label' => '频道 / ' . (string) ($channel['name'] ?? ('#' . $cid)),
    ];
}
foreach ($conversations as $conv) {
    if (!is_array($conv)) {
        continue;
    }
    $id = (string) ($conv['id'] ?? '');
    if ($id === '') {
        continue;
    }
    $type = (string) ($conv['type'] ?? 'dm');
    $title = (string) ($conv['title'] ?? $id);
    if ($type === 'dm') {
        $members = ChatBox_Util::parseIntList($conv['memberUserIds'] ?? []);
        $title = '私信 / ' . implode('-', $members);
    } elseif ($type === 'group') {
        $title = '群聊 / ' . $title;
    }
    $conversationOptions[] = ['id' => $id, 'label' => $title];
}

$actionUrl = $security->getIndex('/action/chatbox');
$msg = (string) $request->get('cb_msg', '');
$msgType = (string) $request->get('cb_type', 'success');
$storage = (array) ($stats['storage'] ?? []);
$storagePath = (string) ($storage['storageDir'] ?? (__DIR__ . '/storage'));
$invalidAttachments = ChatBox_Service::invalidAttachmentsReport($cfg);
$invalidAttachmentItems = is_array($invalidAttachments['items'] ?? null) ? $invalidAttachments['items'] : [];

function cb_h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$threatEvents = [];
foreach ((array) $threatLines as $line) {
    $line = trim((string) $line);
    if ($line === '') {
        continue;
    }
    if (!preg_match('/^\\[([^\\]]+)\\]\\s+([^\\s]+)\\s+(\\{.*\\})\\s*$/u', $line, $m)) {
        continue;
    }
    $ctx = json_decode((string) ($m[3] ?? ''), true);
    if (!is_array($ctx)) {
        $ctx = [];
    }
    $threatEvents[] = [
        'time' => (string) ($m[1] ?? ''),
        'uid' => (int) ($ctx['uid'] ?? 0),
        'screenName' => (string) ($ctx['screenName'] ?? ''),
        'ip' => (string) ($ctx['ip'] ?? ''),
        'conversationId' => (string) ($ctx['conversationId'] ?? ''),
        'signals' => is_array($ctx['signals'] ?? null) ? $ctx['signals'] : [],
        'content' => (string) ($ctx['content'] ?? ''),
    ];
}
$threatEvents = array_reverse($threatEvents);
?>

<style>
.sm-wrap,.sm-wrap *{box-sizing:border-box}
.sm-wrap{--sm-bg:#f6f9ff;--sm-card:#ffffff;--sm-line:#dfe7f5;--sm-text:#223049;--sm-muted:#5c6b84;--sm-primary:#2557d6;--sm-ok:#188f4b;--sm-bad:#d44646;color:var(--sm-text)}
.sm-stack{display:flex;flex-direction:column;gap:14px;padding:18px}
.sm-banner{padding:14px 16px;border:1px solid var(--sm-line);border-radius:12px;background:linear-gradient(130deg,#f9fbff,#eef3ff)}
.sm-banner h2{margin:0 0 4px;font-size:18px}
.sm-banner p{margin:0;color:var(--sm-muted);font-size:13px;line-height:1.7}
.sm-grid{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:12px}
.sm-card{background:var(--sm-card);border:1px solid var(--sm-line);border-radius:12px;padding:14px;box-shadow:0 1px 2px rgba(35,72,164,.06)}
.sm-k{font-size:12px;color:var(--sm-muted)}
.sm-v{font-size:24px;font-weight:700;line-height:1.2;margin-top:4px}
.sm-title{font-size:15px;font-weight:700;margin:0 0 10px}
.sm-row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.sm-row input[type="text"],.sm-row input[type="number"],.sm-row input[type="email"],.sm-row select,.sm-area{border:1px solid var(--sm-line);border-radius:8px;padding:8px 10px;background:#fff;color:var(--sm-text)}
.sm-row input[type="text"],.sm-row input[type="number"],.sm-row input[type="email"],.sm-row select{height:34px;min-width:160px}
.sm-area{width:100%;min-height:120px;line-height:1.6}
.sm-btn{display:inline-flex;align-items:center;justify-content:center;height:34px;padding:0 12px;border:1px solid var(--sm-line);border-radius:8px;background:#fff;color:var(--sm-text);line-height:1;font-size:13px;text-decoration:none;vertical-align:middle;cursor:pointer}
.sm-btn.primary{background:var(--sm-primary);border-color:var(--sm-primary);color:#fff}
.sm-btn.danger{border-color:#f3c7c7;color:var(--sm-bad)}
.sm-row form{margin:0}
.sm-note{padding:10px 12px;border-radius:8px;border:1px solid var(--sm-line);font-size:13px}
.sm-note.ok{background:rgba(24,143,75,.08);border-color:rgba(24,143,75,.25)}
.sm-note.bad{background:rgba(212,70,70,.08);border-color:rgba(212,70,70,.25)}
.sm-table-wrap{overflow:auto}
.sm-table{width:100%;border-collapse:collapse;background:#fff;border-radius:12px;overflow:hidden}
.sm-table th,.sm-table td{border-bottom:1px solid var(--sm-line);padding:10px 12px;font-size:13px;text-align:left;vertical-align:top}
.sm-table th{background:#f2f6ff;color:var(--sm-muted);font-weight:600}
.sm-table tr:last-child td{border-bottom:0}
.sm-code{font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:12px;background:#eef2ff;padding:2px 6px;border-radius:6px}
.sm-cert{white-space:pre-wrap;background:#f8faff;border:1px dashed var(--sm-line);border-radius:10px;padding:12px;font-size:12px;line-height:1.7}
@media (max-width: 1200px){.sm-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width: 680px){.sm-grid{grid-template-columns:1fr}.sm-stack{padding:14px}}
</style>

<main class="main">
    <div class="body container sm-wrap">
        <?php include 'page-title.php'; ?>
        <div class="typecho-page-main" role="main">
            <div class="sm-stack">
                <section class="sm-banner">
                    <h2>ChatBox 管理中心</h2>
                    <p>频道聊天、私信、群聊、审核、禁言封禁、Webhook 与本地文件存储。功能清单：<span class="sm-code"><?php echo cb_h(__DIR__ . '/FEATURES.md'); ?></span></p>
                </section>

                <?php if ($msg !== ''): ?>
                    <div class="sm-note <?php echo $msgType === 'error' ? 'bad' : 'ok'; ?>"><?php echo cb_h($msg); ?></div>
                <?php endif; ?>

                <section class="sm-grid">
                    <article class="sm-card"><div class="sm-k">频道数</div><div class="sm-v"><?php echo (int) ($stats['channelCount'] ?? 0); ?></div></article>
                    <article class="sm-card"><div class="sm-k">会话数</div><div class="sm-v"><?php echo (int) ($stats['conversationCount'] ?? 0); ?></div></article>
                    <article class="sm-card"><div class="sm-k">消息数</div><div class="sm-v"><?php echo (int) ($stats['messageCount'] ?? 0); ?></div></article>
                    <article class="sm-card"><div class="sm-k">待审核</div><div class="sm-v"><?php echo (int) ($stats['pendingModeration'] ?? 0); ?></div></article>
                    <article class="sm-card"><div class="sm-k">Webhook</div><div class="sm-v"><?php echo (int) ($stats['webhookCount'] ?? 0); ?></div></article>
                </section>

                <section class="sm-card">
                    <h3 class="sm-title">存储状态</h3>
                    <div class="sm-cert"><?php echo cb_h(
                        '存储目录：' . $storagePath . PHP_EOL
                        . 'storage 可写=' . (!empty($storage['storageWritable']) ? '1' : '0')
                        . '，messages 可写=' . (!empty($storage['messageWritable']) ? '1' : '0')
                        . '，uploads 可写=' . (!empty($storage['uploadWritable']) ? '1' : '0')
                        . '，logs 可写=' . (!empty($storage['logWritable']) ? '1' : '0')
                    ); ?></div>
                </section>

                <section class="sm-card">
                    <h3 class="sm-title">创建频道</h3>
                    <form method="post" action="<?php echo cb_h($actionUrl); ?>">
                        <input type="hidden" name="do" value="admin_create_channel">
                        <div class="sm-row">
                            <input type="text" name="name" placeholder="频道名称" required>
                            <input type="text" name="slug" placeholder="频道标识 slug">
                            <select name="type">
                                <option value="public">公开频道</option>
                                <option value="private">私密频道</option>
                                <option value="admin">管理频道</option>
                                <option value="announcement">公告频道</option>
                            </select>
                            <input type="number" name="sort_order" value="100" min="0" step="1">
                        </div>
                        <div class="sm-row" style="margin-top:10px">
                            <input type="text" name="allowed_users" placeholder="私密频道允许用户 UID，逗号分隔" style="flex:1 1 340px;min-width:240px">
                            <input type="text" name="description" placeholder="频道描述" style="flex:1 1 340px;min-width:240px">
                            <label><input type="checkbox" name="allow_guest_read" value="1"> 游客可读</label>
                            <button type="submit" class="sm-btn primary">创建</button>
                        </div>
                    </form>
                </section>

                <section class="sm-card">
                    <h3 class="sm-title">频道管理</h3>
                    <div class="sm-table-wrap">
                        <table class="sm-table">
                            <thead>
                            <tr>
                                <th>ID</th>
                                <th>名称</th>
                                <th>类型</th>
                                <th>排序</th>
                                <th>访客读</th>
                                <th>操作</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (empty($channels)): ?>
                                <tr><td colspan="6">暂无频道</td></tr>
                            <?php else: ?>
                                <?php foreach ($channels as $channel): ?>
                                    <?php $cid = (int) ($channel['id'] ?? 0); ?>
                                    <tr>
                                        <td><span class="sm-code"><?php echo $cid; ?></span></td>
                                        <td>
                                            <strong><?php echo cb_h((string) ($channel['name'] ?? '')); ?></strong><br>
                                            <span class="sm-code"><?php echo cb_h((string) ($channel['slug'] ?? '')); ?></span>
                                        </td>
                                        <td><?php echo cb_h((string) ($channel['type'] ?? 'public')); ?></td>
                                        <td><?php echo (int) ($channel['sortOrder'] ?? 0); ?></td>
                                        <td><?php echo !empty($channel['allowGuestRead']) ? '是' : '否'; ?></td>
                                        <td>
                                            <div class="sm-row">
                                                <form method="post" action="<?php echo cb_h($actionUrl); ?>" class="sm-row">
                                                    <input type="hidden" name="do" value="admin_update_channel">
                                                    <input type="hidden" name="channel_id" value="<?php echo $cid; ?>">
                                                    <input type="text" name="name" value="<?php echo cb_h((string) ($channel['name'] ?? '')); ?>" style="width:120px">
                                                    <input type="number" name="sort_order" value="<?php echo (int) ($channel['sortOrder'] ?? 0); ?>" style="width:90px">
                                                    <button type="submit" class="sm-btn">更新</button>
                                                </form>
                                                <form method="post" action="<?php echo cb_h($actionUrl); ?>">
                                                    <input type="hidden" name="do" value="admin_delete_channel">
                                                    <input type="hidden" name="channel_id" value="<?php echo $cid; ?>">
                                                    <button type="submit" class="sm-btn danger" onclick="return confirm('确认删除该频道？');">删除</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <form method="post" action="<?php echo cb_h($actionUrl); ?>" class="sm-row" style="margin-top:10px">
                        <input type="hidden" name="do" value="admin_sort_channels">
                        <input type="text" name="channel_ids" placeholder="按顺序填写频道 ID（逗号分隔）" style="flex:1 1 420px;min-width:260px">
                        <button type="submit" class="sm-btn">保存排序</button>
                    </form>
                </section>

                <section class="sm-card">
                    <h3 class="sm-title">消息审核</h3>
                    <div class="sm-table-wrap">
                        <table class="sm-table">
                            <thead>
                            <tr>
                                <th>会话</th>
                                <th>消息</th>
                                <th>发送者</th>
                                <th>敏感词</th>
                                <th>操作</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (empty($pending)): ?>
                                <tr><td colspan="5">暂无待审核消息</td></tr>
                            <?php else: ?>
                                <?php foreach ($pending as $row): ?>
                                    <tr>
                                        <td><span class="sm-code"><?php echo cb_h((string) ($row['conversationId'] ?? '')); ?></span></td>
                                        <td><?php echo cb_h((string) ($row['content'] ?? '')); ?></td>
                                        <td><?php echo cb_h((string) ($row['senderScreenName'] ?? '')); ?></td>
                                        <td><?php echo cb_h((string) ($row['hitKeyword'] ?? '-')); ?></td>
                                        <td>
                                            <div class="sm-row">
                                                <form method="post" action="<?php echo cb_h($actionUrl); ?>">
                                                    <input type="hidden" name="do" value="admin_review_message">
                                                    <input type="hidden" name="conversation_id" value="<?php echo cb_h((string) ($row['conversationId'] ?? '')); ?>">
                                                    <input type="hidden" name="message_id" value="<?php echo (int) ($row['messageId'] ?? 0); ?>">
                                                    <input type="hidden" name="decision" value="approve">
                                                    <button type="submit" class="sm-btn primary">通过</button>
                                                </form>
                                                <form method="post" action="<?php echo cb_h($actionUrl); ?>">
                                                    <input type="hidden" name="do" value="admin_review_message">
                                                    <input type="hidden" name="conversation_id" value="<?php echo cb_h((string) ($row['conversationId'] ?? '')); ?>">
                                                    <input type="hidden" name="message_id" value="<?php echo (int) ($row['messageId'] ?? 0); ?>">
                                                    <input type="hidden" name="decision" value="reject">
                                                    <button type="submit" class="sm-btn danger">驳回</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="sm-card">
                    <h3 class="sm-title">威胁监测</h3>
                    <div class="sm-k">记录可疑 XSS / 危险协议等内容（UID / 用户名 / IP / 时间）。</div>
                    <div class="sm-table-wrap" style="margin-top:10px">
                        <table class="sm-table">
                            <thead>
                            <tr>
                                <th>时间</th>
                                <th>UID</th>
                                <th>用户</th>
                                <th>IP</th>
                                <th>会话</th>
                                <th>命中</th>
                                <th>内容</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (empty($threatEvents)): ?>
                                <tr><td colspan="7">暂无威胁记录</td></tr>
                            <?php else: ?>
                                <?php foreach ($threatEvents as $ev): ?>
                                    <tr>
                                        <td><?php echo cb_h((string) ($ev['time'] ?? '')); ?></td>
                                        <td><span class="sm-code"><?php echo (int) ($ev['uid'] ?? 0); ?></span></td>
                                        <td><?php echo cb_h((string) ($ev['screenName'] ?? '')); ?></td>
                                        <td><span class="sm-code"><?php echo cb_h((string) ($ev['ip'] ?? '')); ?></span></td>
                                        <td><span class="sm-code"><?php echo cb_h((string) ($ev['conversationId'] ?? '')); ?></span></td>
                                        <td><?php echo cb_h(is_array($ev['signals'] ?? null) ? implode(', ', (array) $ev['signals']) : ''); ?></td>
                                        <td><?php echo cb_h((string) ($ev['content'] ?? '')); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="sm-card">
                    <h3 class="sm-title">失效附件</h3>
                    <div class="sm-k">附件有效期 7 天；被删除用户的附件将自动失效。可在此一键清理释放空间。</div>
                    <div class="sm-row" style="margin-top:10px">
                        <form method="post" action="<?php echo cb_h($actionUrl); ?>">
                            <input type="hidden" name="do" value="admin_clear_invalid_attachments">
                            <button type="submit" class="sm-btn danger" onclick="return confirm('确认清理所有失效附件？');">一键清理失效附件</button>
                        </form>
                    </div>
                    <div class="sm-table-wrap" style="margin-top:10px">
                        <table class="sm-table">
                            <thead>
                            <tr>
                                <th>原因</th>
                                <th>UID</th>
                                <th>名称</th>
                                <th>上传</th>
                                <th>过期</th>
                                <th>路径</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (empty($invalidAttachmentItems)): ?>
                                <tr><td colspan="6">暂无失效附件</td></tr>
                            <?php else: ?>
                                <?php foreach ($invalidAttachmentItems as $it): ?>
                                    <tr>
                                        <td><?php echo cb_h((string) ($it['reason'] ?? '')); ?></td>
                                        <td><span class="sm-code"><?php echo (int) ($it['uid'] ?? 0); ?></span></td>
                                        <td><?php echo cb_h((string) ($it['name'] ?? '')); ?></td>
                                        <td><?php echo cb_h((string) ($it['createdAtText'] ?? '')); ?></td>
                                        <td><?php echo cb_h((string) ($it['expiresAtText'] ?? '')); ?></td>
                                        <td><span class="sm-code"><?php echo cb_h((string) ($it['path'] ?? '')); ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="sm-card">
                    <h3 class="sm-title">禁言 / 封禁</h3>
                    <div class="sm-row">
                        <form method="post" action="<?php echo cb_h($actionUrl); ?>" class="sm-row">
                            <input type="hidden" name="do" value="admin_set_ban">
                            <input type="number" name="target_uid" placeholder="UID" min="1" required>
                            <input type="number" name="minutes" placeholder="分钟（0 为解除）" min="0" required>
                            <input type="text" name="reason" placeholder="原因">
                            <button type="submit" class="sm-btn danger">设置封禁</button>
                        </form>
                    </div>
                    <div class="sm-row" style="margin-top:10px">
                        <form method="post" action="<?php echo cb_h($actionUrl); ?>" class="sm-row">
                            <input type="hidden" name="do" value="admin_set_mute">
                            <input type="number" name="target_uid" placeholder="UID" min="1" required>
                            <input type="number" name="minutes" placeholder="分钟（0 为解除）" min="0" required>
                            <select name="conversation_id">
                                <option value="">全局禁言</option>
                                <?php foreach ($conversationOptions as $opt): ?>
                                    <option value="<?php echo cb_h((string) ($opt['id'] ?? '')); ?>"><?php echo cb_h((string) ($opt['label'] ?? '')); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <input type="text" name="reason" placeholder="原因">
                            <button type="submit" class="sm-btn">设置禁言</button>
                        </form>
                    </div>
                </section>

                <section class="sm-card">
                    <h3 class="sm-title">Webhook 管理</h3>
                    <form method="post" action="<?php echo cb_h($actionUrl); ?>" class="sm-row">
                        <input type="hidden" name="do" value="admin_create_webhook">
                        <input type="text" name="name" placeholder="Webhook 名称">
                        <select name="conversation_id" required>
                            <option value="">选择会话</option>
                            <?php foreach ($conversationOptions as $opt): ?>
                                <option value="<?php echo cb_h((string) ($opt['id'] ?? '')); ?>"><?php echo cb_h((string) ($opt['label'] ?? '')); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="sm-btn primary">创建</button>
                    </form>
                    <div class="sm-table-wrap" style="margin-top:10px">
                        <table class="sm-table">
                            <thead>
                            <tr>
                                <th>ID</th>
                                <th>名称</th>
                                <th>会话</th>
                                <th>Token</th>
                                <th>操作</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (empty($webhooks)): ?>
                                <tr><td colspan="5">暂无 Webhook</td></tr>
                            <?php else: ?>
                                <?php foreach ($webhooks as $hook): ?>
                                    <tr>
                                        <td><?php echo (int) ($hook['id'] ?? 0); ?></td>
                                        <td><?php echo cb_h((string) ($hook['name'] ?? '')); ?></td>
                                        <td><span class="sm-code"><?php echo cb_h((string) ($hook['conversationId'] ?? '')); ?></span></td>
                                        <td><span class="sm-code"><?php echo cb_h((string) ($hook['token'] ?? '')); ?></span></td>
                                        <td>
                                            <form method="post" action="<?php echo cb_h($actionUrl); ?>">
                                                <input type="hidden" name="do" value="admin_delete_webhook">
                                                <input type="hidden" name="webhook_id" value="<?php echo (int) ($hook['id'] ?? 0); ?>">
                                                <button type="submit" class="sm-btn danger">删除</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="sm-card">
                    <h3 class="sm-title">运维工具</h3>
                    <div class="sm-row">
                        <form method="get" action="<?php echo cb_h($actionUrl); ?>">
                            <input type="hidden" name="do" value="admin_export">
                            <button type="submit" class="sm-btn">导出聊天数据 JSON</button>
                        </form>
                        <form method="post" action="<?php echo cb_h($actionUrl); ?>" onsubmit="return confirm('确认清空日志文件？');">
                            <input type="hidden" name="do" value="admin_clear_logs">
                            <button type="submit" class="sm-btn danger">清空日志</button>
                        </form>
                    </div>
                </section>
            </div>
        </div>
    </div>
</main>

<?php include 'footer.php'; ?>

<?php
/**
 * ChatBox：为 Typecho 提供频道聊天、私信与实时讨论的站内即时通讯插件
 *
 * @package ChatBox
 * @author 寒士杰克
 * @version 0.1.36
 * @link https://www.hansjack.com/
 */

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/includes/Util.php';
require_once __DIR__ . '/includes/Storage.php';
require_once __DIR__ . '/includes/Service.php';

class ChatBox_Plugin implements Typecho_Plugin_Interface
{
    private const VERSION = '0.1.36';
    private static bool $footerRendered = false;

    public static function activate()
    {
        ChatBox_Storage::ensureReady();
        ChatBox_Service::bootstrap(self::getConfig());

        Helper::addAction('chatbox', 'ChatBox_Action');
        Helper::addPanel(1, 'ChatBox/manage.php', 'ChatBox', 'ChatBox', 'administrator');

        Typecho_Plugin::factory('Widget_Archive')->footer = [__CLASS__, 'renderFooter'];
        Typecho_Plugin::factory('Widget_Abstract_Contents')->contentEx = [__CLASS__, 'filterContent'];
        Typecho_Plugin::factory('Widget_Abstract_Contents')->excerptEx = [__CLASS__, 'filterContent'];
        Typecho_Plugin::factory('Widget_Contents_Post_Edit')->finishPublish = [__CLASS__, 'finishPublish'];
        Typecho_Plugin::factory('Widget_Feedback')->finishComment = [__CLASS__, 'finishComment'];

        return _t('ChatBox 已启用');
    }

    public static function deactivate()
    {
        Helper::removeAction('chatbox');
        Helper::removePanel(1, 'ChatBox/manage.php');
    }

    public static function config(Typecho_Widget_Helper_Form $form)
    {
        echo '<p>功能清单：<code>' . htmlspecialchars(__DIR__ . '/FEATURES.md', ENT_QUOTES, 'UTF-8') . '</code></p>';
        echo '<p>本地数据目录：<code>' . htmlspecialchars(__DIR__ . '/storage', ENT_QUOTES, 'UTF-8') . '</code></p>';

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Select(
            'guestMode',
            ['readonly' => '游客只读', 'hidden' => '游客不可见'],
            'readonly',
            _t('游客模式')
        ));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('pollInterval', null, '4', _t('轮询间隔（秒）')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('messagesPerPage', null, '30', _t('每页消息数')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('maxUploadMb', null, '8', _t('上传大小上限（MB）')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('recallWindowMins', null, '15', _t('撤回时限（分钟）')));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox(
            'enableMarkdown',
            ['1' => _t('启用 Markdown 消息渲染')],
            ['1'],
            _t('Markdown')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox(
            'enableEmoji',
            ['1' => _t('启用 Emoji 选择器')],
            ['1'],
            _t('Emoji')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox(
            'enableImageUpload',
            ['1' => _t('允许图片上传')],
            ['1'],
            _t('图片上传')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox(
            'enableFileUpload',
            ['1' => _t('允许文件上传')],
            ['1'],
            _t('文件上传')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox(
            'enableBrowserNotice',
            ['1' => _t('启用浏览器新消息通知')],
            ['1'],
            _t('浏览器通知')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox(
            'enablePostRoom',
            ['1' => _t('启用文章专属聊天室')],
            ['1'],
            _t('文章聊天室')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox(
            'enableCommentBridge',
            ['1' => _t('启用评论区互通聊天')],
            ['1'],
            _t('评论互通')
        ));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Select(
            'moderateMode',
            ['off' => '关闭', 'reject' => '命中关键词直接拒绝', 'review' => '命中关键词进入审核'],
            'off',
            _t('内容审核模式')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Textarea(
            'blockedKeywords',
            null,
            '',
            _t('敏感词列表'),
            _t('每行一个关键词，或逗号分隔')
        ));
    }

    public static function personalConfig(Typecho_Widget_Helper_Form $form)
    {
    }

    public static function getConfig(): array
    {
        $defaults = [
            'guestMode' => 'readonly',
            'pollInterval' => 4,
            'messagesPerPage' => 30,
            'maxUploadMb' => 8,
            'recallWindowMins' => 15,
            'enableMarkdown' => true,
            'enableEmoji' => true,
            'enableImageUpload' => true,
            'enableFileUpload' => true,
            'enableBrowserNotice' => true,
            'enablePostRoom' => true,
            'enableCommentBridge' => true,
            'moderateMode' => 'off',
            'blockedKeywords' => '',
        ];

        try {
            $raw = Helper::options()->plugin('ChatBox')->toArray();
            if (!is_array($raw)) {
                $raw = [];
            }
        } catch (Throwable $e) {
            $raw = [];
        }

        return ChatBox_Service::normalizeConfig(array_merge($defaults, $raw));
    }

    public static function renderFooter($archive): void
    {
        if (self::$footerRendered || self::isAdminRequest()) {
            return;
        }
        self::$footerRendered = true;

        $cfg = self::getConfig();
        $viewer = ChatBox_Util::getCurrentUserSummary();
        if (!$viewer['isLogin'] && (string) ($cfg['guestMode'] ?? 'readonly') === 'hidden') {
            return;
        }

        $postCid = 0;
        $postTitle = '';
        $isPost = is_object($archive) && method_exists($archive, 'is') && $archive->is('post');
        if ($isPost) {
            $postCid = (int) ($archive->cid ?? 0);
            $postTitle = (string) ($archive->title ?? '');
        }

        $vendorCss = ChatBox_Util::pluginUrl('assets/vendor/fancybox/fancybox.css?v=' . self::VERSION);
        $vendorJs = ChatBox_Util::pluginUrl('assets/vendor/fancybox/fancybox.umd.js?v=' . self::VERSION);
        $css = ChatBox_Util::pluginUrl('assets/chatbox.css?v=' . self::VERSION);
        $js = ChatBox_Util::pluginUrl('assets/chatbox.js?v=' . self::VERSION);
        $action = ChatBox_Util::actionUrl();

        echo '<link rel="stylesheet" href="' . htmlspecialchars($vendorCss, ENT_QUOTES, 'UTF-8') . '">';
        echo '<link rel="stylesheet" href="' . htmlspecialchars($css, ENT_QUOTES, 'UTF-8') . '">';
        echo '<div id="chatbox-root"'
            . ' data-chatbox-action="' . htmlspecialchars($action, ENT_QUOTES, 'UTF-8') . '"'
            . ' data-chatbox-post-cid="' . (int) $postCid . '"'
            . ' data-chatbox-post-title="' . htmlspecialchars($postTitle, ENT_QUOTES, 'UTF-8') . '"'
            . ' data-chatbox-guest-mode="' . htmlspecialchars((string) ($cfg['guestMode'] ?? 'readonly'), ENT_QUOTES, 'UTF-8') . '"'
            . ' data-chatbox-version="' . self::VERSION . '"'
            . '></div>';
        echo '<script src="' . htmlspecialchars($vendorJs, ENT_QUOTES, 'UTF-8') . '" defer></script>';
        echo '<script src="' . htmlspecialchars($js, ENT_QUOTES, 'UTF-8') . '" defer></script>';
    }

    public static function filterContent($text, $widget, $lastResult)
    {
        $html = empty($lastResult) ? $text : $lastResult;
        if (!is_string($html) || $html === '' || self::isAdminRequest()) {
            return $html;
        }

        if (strpos($html, '[chatbox]') === false) {
            return $html;
        }

        $btn = '<div class="chatbox-shortcode-tip">ChatBox 已加载，可在页面右下角打开聊天面板。</div>';
        return str_replace('[chatbox]', $btn, $html);
    }

    public static function finishComment($feedback): void
    {
        $cfg = self::getConfig();
        if (empty($cfg['enableCommentBridge'])) {
            return;
        }
        try {
            $cid = (int) ($feedback->cid ?? ($_POST['cid'] ?? 0));
            $content = (string) ($feedback->text ?? ($_POST['text'] ?? ''));
            $author = (string) ($feedback->author ?? ($_POST['author'] ?? '访客'));
            $authorId = (int) ($feedback->authorId ?? 0);
            if ($cid <= 0 || trim($content) === '') {
                return;
            }
            ChatBox_Service::bridgeComment($cfg, $cid, $content, $author, $authorId);
        } catch (Throwable $e) {
            ChatBox_Storage::appendLog('event.log', 'comment_bridge_error', ['error' => $e->getMessage()]);
        }
    }

    public static function finishPublish($contents, $widget): void
    {
        $cfg = self::getConfig();
        if (empty($cfg['enablePostRoom'])) {
            return;
        }
        try {
            $status = (string) ($widget->status ?? '');
            if ($status !== 'publish') {
                return;
            }
            $cid = (int) ($widget->cid ?? 0);
            if ($cid <= 0) {
                return;
            }
            $title = (string) ($widget->title ?? ('文章 ' . $cid));
            ChatBox_Service::ensurePostChannel($cid, $title);
        } catch (Throwable $e) {
            ChatBox_Storage::appendLog('event.log', 'post_room_publish_error', ['error' => $e->getMessage()]);
        }
    }

    private static function isAdminRequest(): bool
    {
        return defined('__TYPECHO_ADMIN__') && __TYPECHO_ADMIN__;
    }
}

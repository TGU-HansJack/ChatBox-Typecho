# ChatBox

为 Typecho 提供频道聊天、私信与实时讨论的站内即时通讯插件。

- 插件名：`ChatBox`
- 作者：寒士杰克
- 网站：`https://www.hansjack.com/`
- 目录：`blog/usr/plugins/ChatBox`

## 核心目录

- `Plugin.php`：插件入口、配置项、前端注入、评论互通挂载
- `Action.php`：聊天与后台管理 API
- `manage.php`：后台管理面板（样式参考 MailFlow）
- `includes/Storage.php`：本地存储与文件锁
- `includes/Service.php`：会话、消息、权限、审核、Webhook 业务层
- `assets/chatbox.css` / `assets/chatbox.js`：前端聊天 UI 与交互
- `FEATURES.md`：功能清单

## 本地化存储

数据与文件均存储在插件目录：

- `storage/*.json`：结构化数据
- `storage/messages/*.json`：会话消息
- `storage/uploads/*`：图片/文件附件
- `storage/logs/*.log`：运行日志

(function () {
  const rootHost = document.getElementById("chatbox-root");
  if (!rootHost) {
    return;
  }

  const actionUrl = rootHost.dataset.chatboxAction || "";
  const postCid = parseInt(rootHost.dataset.chatboxPostCid || "0", 10) || 0;
  const postTitle = rootHost.dataset.chatboxPostTitle || "";

  const state = {
    open: false,
    viewer: { uid: 0, isLogin: false, isAdmin: false, screenName: "访客" },
    viewerSettings: { avatarUrl: "" },
    features: {
      guestMode: "readonly",
      pollInterval: 4,
      messagesPerPage: 30,
      maxUploadMb: 8,
      enableMarkdown: true,
      enableEmoji: true,
      enableImageUpload: true,
      enableFileUpload: true,
      enableBrowserNotice: true,
    },
    channels: { joined: [], browse: [] },
    sessions: [],
    activeConversationId: "",
	    messages: [],
	    messageIds: new Set(),
	    lastMessageId: 0,
	    lastUpdatedAt: 0,
	    unread: {},
	    globalUnread: 0,
	    mentionUnread: 0,
	    alertUnread: 0,
    onlineCount: 0,
    typingUsers: [],
    keywordSubscriptions: [],
	    pendingAttachments: [],
	    replyTo: 0,
	    editingMessageId: 0,
	    historyPage: 1,
	    historyHasMore: false,
	    historyLoading: false,
	    historyReqToken: 0,
    loadingConversation: false,
    pollInFlight: false,
    pollTimer: 0,
    typingStopTimer: 0,
    typingFlag: false,
    newMsgCount: 0,
  };

  const els = {};

  function html(text) {
    return String(text || "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }

  function uid() {
    return Number(state.viewer.uid || 0);
  }

	  function msgId(msg) {
	    return Number((msg && msg.id) || 0) || 0;
	  }

	  function maxUpdatedAt(rows) {
	    if (!Array.isArray(rows) || !rows.length) return 0;
	    let max = 0;
	    rows.forEach((m) => {
	      const t = Number((m && m.updatedAt) || 0) || 0;
	      if (t > max) max = t;
	    });
	    return max;
	  }

	  function rebuildMessageIndex() {
	    state.messageIds = new Set();
    (state.messages || []).forEach((m) => {
      const id = msgId(m);
      if (id > 0) state.messageIds.add(id);
    });
  }

  function upsertMessages(rows) {
    if (!Array.isArray(rows) || !rows.length) return [];
    const added = [];
    rows.forEach((m) => {
      const id = msgId(m);
      if (id <= 0) return;
      if (state.messageIds.has(id)) {
        return;
      }
      state.messageIds.add(id);
      state.messages.push(m);
      added.push(m);
      if (id > state.lastMessageId) state.lastMessageId = id;
    });
    return added;
  }

  function request(doName, payload, asFormData) {
    payload = payload || {};
    if (asFormData) {
      payload.append("do", doName);
      return fetch(actionUrl, { method: "POST", body: payload, credentials: "same-origin" }).then((res) =>
        res.json()
      );
    }
    const data = new URLSearchParams();
    data.set("do", doName);
    Object.keys(payload).forEach((k) => {
      if (payload[k] === undefined || payload[k] === null) return;
      data.set(k, String(payload[k]));
    });
    return fetch(actionUrl, {
      method: "POST",
      body: data,
      credentials: "same-origin",
      headers: { "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8" },
    }).then((res) => res.json());
  }

  let fancyboxBound = false;
  function initFancybox() {
    if (fancyboxBound) return;
    fancyboxBound = true;
    const w = window;
    if (!w || !w.Fancybox || typeof w.Fancybox.bind !== "function") return;
    try {
      w.Fancybox.bind(".cb-root [data-fancybox]", {
        placeFocusBack: false,
      });
    } catch (e) {
      // ignore vendor init failures
    }
  }

  function mountUI() {
    const box = document.createElement("div");
    box.className = "cb-root";
    box.innerHTML = `
      <button class="cb-toggle" type="button" aria-label="ChatBox">
        <svg class="cb-icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M16 10a2 2 0 0 1-2 2H6.828a2 2 0 0 0-1.414.586l-2.202 2.202A.71.71 0 0 1 2 14.286V4a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"></path>
          <path d="M20 9a2 2 0 0 1 2 2v10.286a.71.71 0 0 1-1.212.502l-2.202-2.202A2 2 0 0 0 17.172 19H10a2 2 0 0 1-2-2v-1"></path>
        </svg>
        <span class="cb-dot" data-cb-unread-dot>0</span>
      </button>
      <section class="cb-panel" data-cb-panel>
        <aside class="cb-sidebar">
          <div class="cb-side-head">
            <div class="cb-side-top">
              <div class="cb-title">ChatBox</div>
              <button class="cb-icon-btn cb-only-mobile" type="button" data-cb-side-close title="关闭侧栏" aria-label="关闭侧栏">
                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <rect width="18" height="18" x="3" y="3" rx="2"></rect>
                  <path d="M9 3v18"></path>
                  <path d="m16 15-3-3 3-3"></path>
                </svg>
              </button>
            </div>
            <div class="cb-sub" data-cb-viewer-name>加载中...</div>
            <div class="cb-side-tools cb-side-tools-top">
              <button class="cb-icon-btn" type="button" data-cb-refresh title="刷新" aria-label="刷新">
                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"></path>
                  <path d="M21 3v5h-5"></path>
                  <path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"></path>
                  <path d="M8 16H3v5"></path>
                </svg>
              </button>
              <button class="cb-icon-btn" type="button" data-cb-group title="建群" aria-label="建群">
                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M12.35 21H5a2 2 0 0 1-2-2v-9a2 2 0 0 1 .71-1.53l7-6a2 2 0 0 1 2.58 0l7 6A2 2 0 0 1 21 10v2.35"></path>
                  <path d="M14.8 12.4A1 1 0 0 0 14 12h-4a1 1 0 0 0-1 1v8"></path>
                  <path d="M15 18h6"></path>
                  <path d="M18 15v6"></path>
                </svg>
              </button>
              <button class="cb-icon-btn" type="button" data-cb-settings title="设置" aria-label="设置">
                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M9.671 4.136a2.34 2.34 0 0 1 4.659 0 2.34 2.34 0 0 0 3.319 1.915 2.34 2.34 0 0 1 2.33 4.033 2.34 2.34 0 0 0 0 3.831 2.34 2.34 0 0 1-2.33 4.033 2.34 2.34 0 0 0-3.319 1.915 2.34 2.34 0 0 1-4.659 0 2.34 2.34 0 0 0-3.32-1.915 2.34 2.34 0 0 1-2.33-4.033 2.34 2.34 0 0 0 0-3.831A2.34 2.34 0 0 1 6.35 6.051a2.34 2.34 0 0 0 3.319-1.915"></path>
                  <circle cx="12" cy="12" r="3"></circle>
                </svg>
              </button>
              <div class="cb-dm-tools" data-cb-dm-tools>
                <input class="cb-input" data-cb-user-uid placeholder="输入 UID" inputmode="numeric" autocomplete="off" spellcheck="false">
              </div>
              <button class="cb-icon-btn" type="button" data-cb-start-dm title="私信" aria-label="私信">
                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M2.992 16.342a2 2 0 0 1 .094 1.167l-1.065 3.29a1 1 0 0 0 1.236 1.168l3.413-.998a2 2 0 0 1 1.099.092 10 10 0 1 0-4.777-4.719"></path>
                  <path d="M8 12h8"></path>
                  <path d="M12 8v8"></path>
                </svg>
              </button>
            </div>
          </div>
          <div class="cb-list-wrap" data-cb-side-list>
            <div class="cb-list-title">已加入频道</div>
            <div data-cb-joined-list></div>
            <div class="cb-list-title">可浏览频道</div>
            <div data-cb-browse-list></div>
            <div class="cb-list-title">最近会话</div>
            <div data-cb-session-list></div>
          </div>
        </aside>
        <div class="cb-side-mask" data-cb-side-mask></div>
        <div class="cb-main">
            <div class="cb-main-head">
              <div class="cb-main-left">
                <div class="cb-main-title-row">
                  <button class="cb-icon-btn cb-only-mobile" type="button" data-cb-side-open title="打开侧栏" aria-label="打开侧栏">
                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                      <rect width="18" height="18" x="3" y="3" rx="2"></rect>
                      <path d="M9 3v18"></path>
                      <path d="m14 9 3 3-3 3"></path>
                    </svg>
                  </button>
                  <div class="cb-main-title" data-cb-conv-title>未选择会话</div>
                  <button class="cb-icon-btn cb-only-mobile" type="button" data-cb-panel-close title="关闭" aria-label="关闭">
                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                      <path d="M18 6 6 18"></path>
                      <path d="m6 6 12 12"></path>
                    </svg>
                  </button>
                </div>
                <div class="cb-main-sub" data-cb-conv-sub>在线 0 人</div>
              </div>
              <div class="cb-search">
                <div class="cb-mobile-online cb-only-mobile" data-cb-conv-sub-mobile></div>
                <input class="cb-input" data-cb-search-input placeholder="搜索聊天记录">
                <button class="cb-icon-btn" type="button" data-cb-search-btn title="搜索" aria-label="搜索">
                  <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="m21 21-4.34-4.34"></path>
                    <circle cx="11" cy="11" r="8"></circle>
                  </svg>
                </button>
              </div>
          </div>
          <div class="cb-messages" data-cb-messages></div>
          <button class="cb-new-tip" type="button" data-cb-new-tip title="新消息" aria-label="新消息">
            <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="m7 6 5 5 5-5"></path>
              <path d="m7 13 5 5 5-5"></path>
            </svg>
            <span class="cb-new-count" data-cb-new-count>0</span>
          </button>
	          <div class="cb-input-wrap">
	            <div class="cb-input-tools">
	              <button class="cb-icon-btn" type="button" data-cb-emoji-btn title="表情" aria-label="表情">
	                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
	                  <path d="M22 11v1a10 10 0 1 1-9-10"></path>
	                  <path d="M8 14s1.5 2 4 2 4-2 4-2"></path>
	                  <line x1="9" x2="9.01" y1="9" y2="9"></line>
	                  <line x1="15" x2="15.01" y1="9" y2="9"></line>
	                  <path d="M16 5h6"></path>
	                  <path d="M19 2v6"></path>
	                </svg>
	              </button>
	              <button class="cb-icon-btn" type="button" data-cb-upload-btn title="上传" aria-label="上传">
	                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
	                  <path d="M12 3v12"></path>
	                  <path d="m17 8-5-5-5 5"></path>
	                  <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
	                </svg>
	              </button>
	              <button class="cb-icon-btn" type="button" data-cb-group-files-btn title="群文件" aria-label="群文件" style="display:none">
	                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
	                  <path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"></path>
	                </svg>
	              </button>
	              <input type="file" data-cb-file-input hidden multiple>
	            </div>
	            <textarea class="cb-textarea" data-cb-input placeholder="输入消息，Enter 发送，Shift+Enter 换行"></textarea>
	            <div class="cb-pending-files" data-cb-pending-files></div>
            <div class="cb-status-row">
              <div>
                <span data-cb-reply-tip></span>
                <span class="cb-typing" data-cb-typing></span>
              </div>
              <div>
                <button class="cb-btn primary" type="button" data-cb-send>发送</button>
              </div>
            </div>
            <div class="cb-login-tip" data-cb-login-tip style="display:none">当前为游客模式，无法发送消息。</div>
          </div>
          <div class="cb-emoji" data-cb-emoji></div>
        </div>
      </section>
      <div class="cb-modal" data-cb-settings-modal aria-hidden="true">
        <div class="cb-modal-mask" data-cb-modal-close></div>
        <div class="cb-modal-card" role="dialog" aria-modal="true" aria-label="ChatBox 设置">
          <div class="cb-modal-head">
            <div class="cb-modal-title">设置</div>
            <button class="cb-icon-btn" type="button" data-cb-modal-close title="关闭" aria-label="关闭">
              <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M18 6 6 18"></path>
                <path d="m6 6 12 12"></path>
              </svg>
            </button>
          </div>
          <div class="cb-modal-body">
            <div class="cb-form-row">
              <div class="cb-form-label">头像</div>
              <div class="cb-form-control">
                <div class="cb-avatar-setting">
                  <img class="cb-avatar-preview" data-cb-settings-avatar-preview src="" alt="">
                  <input class="cb-input" data-cb-settings-avatar-url placeholder="头像 URL（留空使用默认）" autocomplete="off" spellcheck="false">
                </div>
              </div>
            </div>
            <div class="cb-form-row">
              <div class="cb-form-label">关键词订阅</div>
              <div class="cb-form-control">
                <input class="cb-input" data-cb-settings-keywords placeholder="关键词订阅（逗号分隔）" autocomplete="off" spellcheck="false">
                <div class="cb-form-help">用于关键词提醒与未读统计</div>
              </div>
            </div>
            <div class="cb-form-row">
              <div class="cb-form-label">附件</div>
              <div class="cb-form-control">
                <div class="cb-attach-tools">
                  <div class="cb-attach-usage" data-cb-attach-usage>已用 0 / 1GB</div>
                  <button class="cb-btn" type="button" data-cb-attach-clear>一键清空</button>
                </div>
                <div class="cb-attach-list" data-cb-attach-list>
                  <div class="cb-item"><div class="cb-meta">加载中...</div></div>
                </div>
                <div class="cb-form-help">附件有效期 7 天，过期后将失效</div>
              </div>
            </div>
          </div>
          <div class="cb-modal-foot">
            <button class="cb-btn primary" type="button" data-cb-settings-save>保存设置</button>
          </div>
        </div>
      </div>
      <div class="cb-modal" data-cb-group-modal aria-hidden="true">
        <div class="cb-modal-mask" data-cb-modal-close></div>
        <div class="cb-modal-card" role="dialog" aria-modal="true" aria-label="创建群聊">
          <div class="cb-modal-head">
            <div class="cb-modal-title">创建群聊</div>
            <button class="cb-icon-btn" type="button" data-cb-modal-close title="关闭" aria-label="关闭">
              <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M18 6 6 18"></path>
                <path d="m6 6 12 12"></path>
              </svg>
            </button>
          </div>
          <div class="cb-modal-body">
            <div class="cb-form-row">
              <div class="cb-form-label">群聊名称</div>
              <div class="cb-form-control">
                <input class="cb-input" data-cb-group-title placeholder="可留空" autocomplete="off" spellcheck="false">
              </div>
            </div>
            <div class="cb-form-row">
              <div class="cb-form-label">成员 UID</div>
              <div class="cb-form-control">
                <input class="cb-input" data-cb-group-members placeholder="逗号分隔，如 4,6,8" autocomplete="off" spellcheck="false">
                <div class="cb-form-help">至少包含 2 个其他用户</div>
              </div>
            </div>
            <div class="cb-modal-alert" data-cb-group-alert style="display:none"></div>
          </div>
          <div class="cb-modal-foot">
            <button class="cb-btn primary" type="button" data-cb-group-create>创建群聊</button>
          </div>
        </div>
      </div>
	      <div class="cb-modal" data-cb-search-modal aria-hidden="true">
	        <div class="cb-modal-mask" data-cb-modal-close></div>
	        <div class="cb-modal-card" role="dialog" aria-modal="true" aria-label="搜索聊天记录">
	          <div class="cb-modal-head">
	            <div class="cb-modal-title">搜索聊天记录</div>
            <button class="cb-icon-btn" type="button" data-cb-modal-close title="关闭" aria-label="关闭">
              <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M18 6 6 18"></path>
                <path d="m6 6 12 12"></path>
              </svg>
            </button>
          </div>
          <div class="cb-modal-body">
            <div class="cb-search-modal-top">
              <input class="cb-input" data-cb-search-modal-input placeholder="输入关键词" autocomplete="off" spellcheck="false">
              <button class="cb-icon-btn" type="button" data-cb-search-modal-btn title="搜索" aria-label="搜索">
                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="m21 21-4.34-4.34"></path>
                  <circle cx="11" cy="11" r="8"></circle>
                </svg>
              </button>
            </div>
            <div class="cb-search-modal-results" data-cb-search-modal-results>
              <div class="cb-item"><div class="cb-meta">请输入关键词开始搜索</div></div>
            </div>
	          </div>
	        </div>
	      </div>
	      <div class="cb-modal" data-cb-group-settings-modal aria-hidden="true">
	        <div class="cb-modal-mask" data-cb-modal-close></div>
	        <div class="cb-modal-card" role="dialog" aria-modal="true" aria-label="群聊设置">
	          <div class="cb-modal-head">
	            <div class="cb-modal-title">群聊设置</div>
	            <button class="cb-icon-btn" type="button" data-cb-modal-close title="关闭" aria-label="关闭">
	              <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
	                <path d="M18 6 6 18"></path>
	                <path d="m6 6 12 12"></path>
	              </svg>
	            </button>
	          </div>
	          <div class="cb-modal-body">
	            <div class="cb-modal-alert" data-cb-group-settings-alert style="display:none"></div>
	            <div class="cb-form-row">
	              <div class="cb-form-label">群聊</div>
	              <div class="cb-form-control">
	                <div class="cb-group-settings-title" data-cb-group-settings-title>加载中...</div>
	                <div class="cb-form-help" data-cb-group-settings-meta></div>
	              </div>
	            </div>
	            <div class="cb-form-row" data-cb-group-settings-add-row style="display:none">
	              <div class="cb-form-label">添加成员</div>
	              <div class="cb-form-control">
	                <div class="cb-group-add">
	                  <input class="cb-input" data-cb-group-settings-add-input placeholder="成员 UID（逗号分隔）" autocomplete="off" spellcheck="false">
	                  <button class="cb-icon-btn" type="button" data-cb-group-settings-add-btn title="添加成员" aria-label="添加成员">
	                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
	                      <path d="M2 21a8 8 0 0 1 13.292-6"></path>
	                      <circle cx="10" cy="8" r="5"></circle>
	                      <path d="M19 16v6"></path>
	                      <path d="M22 19h-6"></path>
	                    </svg>
	                  </button>
	                </div>
	                <div class="cb-form-help">仅管理员可管理成员</div>
	              </div>
	            </div>
	            <div class="cb-form-row">
	              <div class="cb-form-label">成员</div>
	              <div class="cb-form-control">
	                <div class="cb-member-list" data-cb-group-settings-members>
	                  <div class="cb-item"><div class="cb-meta">加载中...</div></div>
	                </div>
	              </div>
	            </div>
	          </div>
	          <div class="cb-modal-foot cb-group-settings-foot">
	            <button class="cb-btn danger" type="button" data-cb-group-settings-leave style="display:none">退出群聊</button>
	            <button class="cb-btn danger" type="button" data-cb-group-settings-dissolve style="display:none">解散群聊</button>
	          </div>
	        </div>
	      </div>
	      <div class="cb-modal" data-cb-group-files-modal aria-hidden="true">
	        <div class="cb-modal-mask" data-cb-modal-close></div>
	        <div class="cb-modal-card" role="dialog" aria-modal="true" aria-label="群文件">
	          <div class="cb-modal-head">
	            <div class="cb-modal-title">群文件</div>
	            <button class="cb-icon-btn" type="button" data-cb-modal-close title="关闭" aria-label="关闭">
	              <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
	                <path d="M18 6 6 18"></path>
	                <path d="m6 6 12 12"></path>
	              </svg>
	            </button>
	          </div>
	          <div class="cb-modal-body">
	            <div class="cb-modal-alert" data-cb-group-files-alert style="display:none"></div>
	            <div class="cb-group-files-list" data-cb-group-files-list>
	              <div class="cb-item"><div class="cb-meta">加载中...</div></div>
	            </div>
	          </div>
	        </div>
	      </div>
	    `;
	    rootHost.appendChild(box);

    els.toggle = box.querySelector(".cb-toggle");
    els.unreadDot = box.querySelector("[data-cb-unread-dot]");
    els.panel = box.querySelector("[data-cb-panel]");
    els.sideMask = box.querySelector("[data-cb-side-mask]");
    els.viewerName = box.querySelector("[data-cb-viewer-name]");
    els.joinedList = box.querySelector("[data-cb-joined-list]");
    els.browseList = box.querySelector("[data-cb-browse-list]");
    els.sessionList = box.querySelector("[data-cb-session-list]");
    els.sideList = box.querySelector("[data-cb-side-list]");
    els.refresh = box.querySelector("[data-cb-refresh]");
    els.group = box.querySelector("[data-cb-group]");
    els.settings = box.querySelector("[data-cb-settings]");
    els.userUid = box.querySelector("[data-cb-user-uid]");
    els.startDm = box.querySelector("[data-cb-start-dm]");
    els.sideOpen = box.querySelector("[data-cb-side-open]");
    els.sideClose = box.querySelector("[data-cb-side-close]");
    els.panelClose = box.querySelector("[data-cb-panel-close]");
    els.convTitle = box.querySelector("[data-cb-conv-title]");
    els.convSub = box.querySelector("[data-cb-conv-sub]");
    els.convSubMobile = box.querySelector("[data-cb-conv-sub-mobile]");
    els.messages = box.querySelector("[data-cb-messages]");
    els.newTip = box.querySelector("[data-cb-new-tip]");
    els.newTipCount = box.querySelector("[data-cb-new-count]");
    els.main = box.querySelector(".cb-main");
    els.inputWrap = box.querySelector(".cb-input-wrap");
    els.searchInput = box.querySelector("[data-cb-search-input]");
    els.searchBtn = box.querySelector("[data-cb-search-btn]");
	    els.emojiBtn = box.querySelector("[data-cb-emoji-btn]");
	    els.emojiPanel = box.querySelector("[data-cb-emoji]");
	    els.uploadBtn = box.querySelector("[data-cb-upload-btn]");
	    els.groupFilesBtn = box.querySelector("[data-cb-group-files-btn]");
	    els.fileInput = box.querySelector("[data-cb-file-input]");
	    els.input = box.querySelector("[data-cb-input]");
	    els.send = box.querySelector("[data-cb-send]");
	    els.pendingFiles = box.querySelector("[data-cb-pending-files]");
    els.replyTip = box.querySelector("[data-cb-reply-tip]");
    els.typing = box.querySelector("[data-cb-typing]");
    els.loginTip = box.querySelector("[data-cb-login-tip]");

    els.settingsModal = box.querySelector("[data-cb-settings-modal]");
    els.settingsAvatarPreview = box.querySelector("[data-cb-settings-avatar-preview]");
    els.settingsAvatarUrl = box.querySelector("[data-cb-settings-avatar-url]");
    els.settingsKeywords = box.querySelector("[data-cb-settings-keywords]");
    els.settingsSave = box.querySelector("[data-cb-settings-save]");
    els.attachUsage = box.querySelector("[data-cb-attach-usage]");
    els.attachClear = box.querySelector("[data-cb-attach-clear]");
    els.attachList = box.querySelector("[data-cb-attach-list]");

    els.groupModal = box.querySelector("[data-cb-group-modal]");
    els.groupTitle = box.querySelector("[data-cb-group-title]");
    els.groupMembers = box.querySelector("[data-cb-group-members]");
    els.groupAlert = box.querySelector("[data-cb-group-alert]");
    els.groupCreate = box.querySelector("[data-cb-group-create]");

    els.searchModal = box.querySelector("[data-cb-search-modal]");
	    els.searchModalInput = box.querySelector("[data-cb-search-modal-input]");
	    els.searchModalBtn = box.querySelector("[data-cb-search-modal-btn]");
	    els.searchModalResults = box.querySelector("[data-cb-search-modal-results]");

	    els.groupSettingsModal = box.querySelector("[data-cb-group-settings-modal]");
	    els.groupSettingsAlert = box.querySelector("[data-cb-group-settings-alert]");
	    els.groupSettingsTitle = box.querySelector("[data-cb-group-settings-title]");
	    els.groupSettingsMeta = box.querySelector("[data-cb-group-settings-meta]");
	    els.groupSettingsAddRow = box.querySelector("[data-cb-group-settings-add-row]");
	    els.groupSettingsAddInput = box.querySelector("[data-cb-group-settings-add-input]");
	    els.groupSettingsAddBtn = box.querySelector("[data-cb-group-settings-add-btn]");
	    els.groupSettingsMembers = box.querySelector("[data-cb-group-settings-members]");
	    els.groupSettingsLeave = box.querySelector("[data-cb-group-settings-leave]");
	    els.groupSettingsDissolve = box.querySelector("[data-cb-group-settings-dissolve]");

	    els.groupFilesModal = box.querySelector("[data-cb-group-files-modal]");
	    els.groupFilesAlert = box.querySelector("[data-cb-group-files-alert]");
	    els.groupFilesList = box.querySelector("[data-cb-group-files-list]");
	  }

  let composerOffsetRaf = 0;
  function scheduleComposerOffsetSync() {
    if (!els.main || !els.inputWrap) return;
    if (composerOffsetRaf) {
      window.cancelAnimationFrame(composerOffsetRaf);
    }
    composerOffsetRaf = window.requestAnimationFrame(() => {
      composerOffsetRaf = 0;
      const mainRect = els.main.getBoundingClientRect();
      const wrapRect = els.inputWrap.getBoundingClientRect();
      if (!mainRect.height || !wrapRect.height) return;
      // Distance from main bottom to composer top, with a small gap.
      const offset = Math.max(64, Math.round(mainRect.bottom - wrapRect.top + 8));
      els.main.style.setProperty("--cb-composer-offset", `${offset}px`);
    });
  }

  function setStatusText() {
    const onlineHtml = (count) => {
      const n = Number(count || 0) || 0;
      return `<span class="cb-online">
        <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M18 21a8 8 0 0 0-16 0"></path>
          <circle cx="10" cy="8" r="5"></circle>
          <path d="M22 20c0-3.37-2-6.5-4-8a5 5 0 0 0-.45-8.3"></path>
        </svg>
        <span class="cb-online-count">${n}</span>
        <span class="cb-online-unit">人</span>
      </span>`;
    };

    if (!state.activeConversationId) {
      els.convTitle.textContent = "未选择会话";
      els.convSub.innerHTML = onlineHtml(0);
      if (els.convSubMobile) {
        els.convSubMobile.innerHTML = onlineHtml(0);
      }
      return;
    }
    els.convTitle.textContent = conversationTitleById(state.activeConversationId);
    const typingText = state.typingUsers.length
      ? `${state.typingUsers.map((x) => x.screenName).join("、")} 正在输入...`
      : "";
    els.convSub.innerHTML = onlineHtml(state.onlineCount);
    if (els.convSubMobile) {
      els.convSubMobile.innerHTML = onlineHtml(state.onlineCount);
    }
    els.typing.textContent = typingText;
  }

  function renderUnreadDot() {
    const total = Number(state.globalUnread || 0);
    if (total > 0) {
      els.unreadDot.style.display = "inline-block";
      els.unreadDot.textContent = total > 99 ? "99+" : String(total);
    } else {
      els.unreadDot.style.display = "none";
    }
  }

  function renderNewTip() {
    if (!els.newTip || !els.newTipCount) return;
    const n = Number(state.newMsgCount || 0) || 0;
    if (!state.activeConversationId || n <= 0) {
      els.newTip.classList.remove("is-show");
      els.newTipCount.textContent = "0";
      return;
    }
    els.newTipCount.textContent = n > 99 ? "99+" : String(n);
    els.newTip.classList.add("is-show");
  }

  function renderMyAttachments(res) {
    if (!els.attachList) return;
    if (!res || !res.ok) {
      els.attachList.innerHTML = `<div class="cb-item"><div class="cb-meta">${html(
        (res && res.message) || "加载失败"
      )}</div></div>`;
      if (els.attachUsage) {
        els.attachUsage.textContent = "已用 0 / 1GB";
      }
      return;
    }

    const quota = Number(res.quotaBytes || 0) || 0;
    const used = Number(res.usedBytes || 0) || 0;
    if (els.attachUsage) {
      const qText = quota ? formatBytes(quota) : "1GB";
      els.attachUsage.textContent = `已用 ${formatBytes(used)} / ${qText}`;
    }

    const items = Array.isArray(res.items) ? res.items : [];
    if (!items.length) {
      els.attachList.innerHTML = `<div class="cb-item"><div class="cb-meta">暂无附件</div></div>`;
      return;
    }
    els.attachList.innerHTML = items
      .map((it) => {
        const path = String(it.path || "");
        const name = String(it.name || "file");
        const time = String(it.createdAtText || "");
        const expired = it.valid === false ? " is-expired" : "";
        return `<div class="cb-attach-row${expired}">
          <div class="cb-attach-main">
            <div class="cb-attach-name" title="${html(name)}">${html(name)}</div>
            <div class="cb-attach-time">${html(time)}${it.valid === false ? " · 已过期" : ""}</div>
          </div>
          <button class="cb-icon-btn danger" type="button" data-cb-attach-del data-path="${html(
            path
          )}" title="删除" aria-label="删除">
            <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M18 6 6 18"></path>
              <path d="m6 6 12 12"></path>
            </svg>
          </button>
        </div>`;
      })
      .join("");
  }

  function loadMyAttachments() {
    if (!els.attachList) return;
    if (!state.viewer.isLogin) {
      els.attachList.innerHTML = `<div class="cb-item"><div class="cb-meta">请先登录后管理附件</div></div>`;
      if (els.attachUsage) {
        els.attachUsage.textContent = "已用 0 / 1GB";
      }
      return;
    }
    els.attachList.innerHTML = `<div class="cb-item"><div class="cb-meta">加载中...</div></div>`;
    request("my_attachments", {}).then((res) => renderMyAttachments(res));
  }

  function conversationTitleById(convId) {
    const ch = [...state.channels.joined, ...state.channels.browse].find((x) => x.conversationId === convId);
    if (ch) {
      return ch.name;
    }
    const s = state.sessions.find((x) => x.id === convId);
    if (s) {
      return s.title;
    }
    return convId || "会话";
  }

  function channelTypeLabel(type) {
    const map = {
      public: "公开",
      private: "私密",
      admin: "管理",
      announcement: "公告",
      post: "文章",
    };
    return map[String(type || "").toLowerCase()] || String(type || "频道");
  }

  function inlineOnlineHtml(count) {
    const n = Number(count || 0) || 0;
    if (n <= 0) return "";
    return `<span class="cb-inline-online" title="在线" aria-label="在线">
      <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M18 21a8 8 0 0 0-16 0"></path>
        <circle cx="10" cy="8" r="5"></circle>
        <path d="M22 20c0-3.37-2-6.5-4-8a5 5 0 0 0-.45-8.3"></path>
      </svg>
      <span class="cb-inline-online-count">${n}</span>
    </span>`;
  }

	  function renderListSection(list, type) {
	    if (!list.length) {
	      return `<div class="cb-item"><div class="cb-meta">暂无</div></div>`;
	    }
	    return list
	      .map((item) => {
	        const convId = type === "session" ? item.id : item.conversationId;
	        const unread = Number(state.unread[convId] || item.unread || 0);
	        const active = state.activeConversationId === convId ? " is-active" : "";
	        const right = unread > 0 ? `<span class="cb-badge">${unread > 99 ? "99+" : unread}</span>` : "";
        const descHtml =
          type === "session"
            ? html(item.type === "dm" ? "私信" : "群聊")
            : (() => {
                const label = html(channelTypeLabel(item.type));
                const online = inlineOnlineHtml(item.onlineCount);
                return online ? `${label} · ${online}` : label;
              })();
	        const btn =
	          type === "browse"
	            ? `<button class="cb-icon-btn" type="button" data-cb-act="join" data-id="${item.id}" title="加入" aria-label="加入">
	                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
	                  <path d="M2.992 16.342a2 2 0 0 1 .094 1.167l-1.065 3.29a1 1 0 0 0 1.236 1.168l3.413-.998a2 2 0 0 1 1.099.092 10 10 0 1 0-4.777-4.719"></path>
	                  <path d="M8 12h8"></path>
	                  <path d="M12 8v8"></path>
	                </svg>
	              </button>`
	            : !item.isDefault && type === "joined"
	            ? `<button class="cb-icon-btn danger" type="button" data-cb-act="leave" data-id="${item.id}" title="退出" aria-label="退出">
	                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
	                  <path d="m2 2 20 20"></path>
	                  <path d="M4.93 4.929a10 10 0 0 0-1.938 11.412 2 2 0 0 1 .094 1.167l-1.065 3.29a1 1 0 0 0 1.236 1.168l3.413-.998a2 2 0 0 1 1.099.092 10 10 0 0 0 11.302-1.989"></path>
	                  <path d="M8.35 2.69A10 10 0 0 1 21.3 15.65"></path>
	                </svg>
	              </button>`
	            : "";
	        const groupSettingsBtn =
	          type === "session" && String(item.type || "") === "group"
	            ? `<button class="cb-icon-btn" type="button" data-cb-act="group_settings" data-conv="${html(
	                convId
	              )}" title="群设置" aria-label="群设置">
	                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
	                  <path d="M9.671 4.136a2.34 2.34 0 0 1 4.659 0 2.34 2.34 0 0 0 3.319 1.915 2.34 2.34 0 0 1 2.33 4.033 2.34 2.34 0 0 0 0 3.831 2.34 2.34 0 0 1-2.33 4.033 2.34 2.34 0 0 0-3.319 1.915 2.34 2.34 0 0 1-4.659 0 2.34 2.34 0 0 0-3.32-1.915 2.34 2.34 0 0 1-2.33-4.033 2.34 2.34 0 0 0 0-3.831A2.34 2.34 0 0 1 6.35 6.051a2.34 2.34 0 0 0 3.319-1.915"></path>
	                  <circle cx="12" cy="12" r="3"></circle>
	                </svg>
	              </button>`
	            : "";
	        return `<div class="cb-item${active}" data-cb-act="open" data-conv="${html(convId)}">
	            <div>
	              <div class="cb-name">${html(item.name || item.title || convId)}</div>
	              <div class="cb-meta">${descHtml}</div>
	            </div>
	            <div style="display:flex;align-items:center;gap:6px">${right}${groupSettingsBtn}${btn}</div>
	          </div>`;
	      })
	      .join("");
	  }

  function renderSidebar() {
    els.joinedList.innerHTML = renderListSection(state.channels.joined || [], "joined");
    els.browseList.innerHTML = renderListSection(state.channels.browse || [], "browse");
    els.sessionList.innerHTML = renderListSection(state.sessions || [], "session");
    renderUnreadDot();
  }

  function formatBytes(bytes) {
    const b = Number(bytes || 0);
    if (!b || !Number.isFinite(b) || b <= 0) return "";
    const units = ["B", "KB", "MB", "GB", "TB"];
    let v = b;
    let i = 0;
    while (v >= 1024 && i < units.length - 1) {
      v /= 1024;
      i++;
    }
    const s = i === 0 ? String(Math.round(v)) : v < 10 ? v.toFixed(1) : v.toFixed(0);
    return `${s} ${units[i]}`;
  }

  function attachmentHtml(att, fancyGroup) {
    const name = html(att.name || "文件");
    const url = html(att.url || "");
    if (!url) return "";
    if (att.kind === "image") {
      return `<a class="cb-attach cb-attach-image" href="${url}" data-fancybox="${html(
        fancyGroup || "cb"
      )}" data-caption="${name}">
          <img src="${url}" alt="${name}" loading="lazy">
        </a>`;
    }
    const size = formatBytes(att.size || 0);
    const badge = html(((String(att.name || "").split(".").pop() || "FILE") + "").toUpperCase().slice(0, 5));
    return `<a class="cb-attach cb-attach-file" href="${url}" target="_blank" rel="noopener noreferrer">
        <span class="cb-file-badge">${badge}</span>
        <span class="cb-file-name">${name}</span>
        ${size ? `<span class="cb-file-size">${html(size)}</span>` : ""}
      </a>`;
  }

  function messageRowHtml(msg) {
    if (!msg || typeof msg !== "object") return "";
    if (msg.status === "deleted") {
      return "";
    }

    if (msg.status === "recalled") {
      const text =
        msg.systemText ||
        `${msg.senderScreenName || "用户"} 撤回一个消息 ${msg.updatedAtText || msg.createdAtText || ""}`;
      return `<div class="cb-msg-system" data-cb-msg-id="${msg.id}">${html(text)}</div>`;
    }

    const replyToId = Number(msg.replyTo || 0) || 0;
    const reply = (() => {
      if (!msg.replySnippet || replyToId <= 0) return "";
      const sn = msg.replySnippet || {};
      const name = String(sn.senderScreenName || "").trim() || "用户";
      const st = String(sn.status || "");
      const atts = Array.isArray(sn.attachments) ? sn.attachments : [];

      const jumpIcon = `<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h14"></path><path d="m18 13-6-6-6 6"></path><path d="M12 7v14"></path></svg>`;

      let line = "";
      const canThumb = st !== "recalled" && st !== "deleted" && st !== "rejected";
      const attCount = Number(sn.attachmentsCount || atts.length || 0) || 0;
      const hasImage = atts.some((a) => String((a && a.kind) || "") === "image");
      const hasFile = atts.some((a) => String((a && a.kind) || "") !== "image");
      const firstImage = canThumb ? atts.find((a) => a && String(a.kind || "") === "image" && a.url) : null;
      const thumb = firstImage
        ? `<img class="cb-reply-thumb" src="${html(String(firstImage.url || ""))}" alt="${html(
            String(firstImage.name || "图片")
          )}" loading="lazy">`
        : "";

      if (st === "recalled") {
        line = "该消息已撤回";
      } else if (st === "deleted") {
        line = "该消息已删除";
      } else if (st === "rejected") {
        line = "该消息审核未通过";
      } else {
        const pieces = [];
        const text = String(sn.content || "").replace(/\s+/g, " ").trim();
        if (text) pieces.push(text);

        if (attCount > 0) {
          // If we can show an image thumbnail, don't repeat the "图片" label in text.
          const canHideSummary = !!thumb && hasImage && !hasFile;
          if (!canHideSummary) {
            const label = hasImage && !hasFile ? "图片" : "附件";
            const unit = label === "图片" ? "张" : "个";
            const attText = attCount === 1 ? label : `${label} ${attCount} ${unit}`;
            pieces.push(attText);
          }
        }

        line = pieces.join(" · ");
      }
      if (!line && !thumb) line = "（无内容）";

      return `<div class="cb-reply-box" data-cb-jump-msg="${replyToId}" title="点击跳转到原消息">
          <div class="cb-reply-head">
            <span class="cb-reply-name">${html(name)}</span>
            <span class="cb-reply-jump">${jumpIcon}</span>
          </div>
          <div class="cb-reply-body">
            ${thumb ? `<span class="cb-reply-media">${thumb}</span>` : ""}
            ${line ? `<span class="cb-reply-text">${html(line)}</span>` : ""}
          </div>
        </div>`;
    })();
    const attachmentsCount = (msg.attachments || []).length;
    const fancyGroup = `cb-${String(state.activeConversationId || "conv").replace(/[^a-zA-Z0-9_-]+/g, "_")}`;
    const attachments = attachmentsCount
      ? `<div class="cb-attachments">${msg.attachments
          .map((a) => attachmentHtml(a, fancyGroup))
          .filter(Boolean)
          .join("")}</div>`
      : "";
	    const actions = `
	      <div class="cb-bubble-actions">
	        <button type="button" data-cb-msg-act="reply" data-id="${msg.id}">回复</button>
	        ${msg.canEdit ? `<button type="button" data-cb-msg-act="edit" data-id="${msg.id}">编辑</button>` : ""}
	        ${msg.canRecall ? `<button type="button" data-cb-msg-act="recall" data-id="${msg.id}">撤回</button>` : ""}
	        ${msg.canDelete ? `<button type="button" data-cb-msg-act="delete" data-id="${msg.id}">删除</button>` : ""}
	      </div>`;

    const isOwn = !!msg.isOwn;
    const textTrim = String(msg.content || "").trim();
    const tiny = !msg.replySnippet && attachmentsCount === 0 && (textTrim === "" || /^[0-9]$/.test(textTrim));
    const attachmentOnly = !msg.replySnippet && attachmentsCount > 0 && textTrim === "";
    const bubbleCls = `cb-bubble${tiny ? " is-tiny" : ""}${attachmentOnly ? " is-attachments-only" : ""}`;
    const rowCls = `cb-msg-row${isOwn ? " is-own" : ""}`;
    const avatar = `<img class="cb-avatar" src="${html(msg.senderAvatar || "")}" alt="">`;
    const name = String(msg.senderScreenName || "") || (isOwn ? String(state.viewer.screenName || "") : "") || "用户";
    const timeHtml = `<span class="cb-time">${html(msg.createdAtText || "")}</span>`;
    const userHtml = `<span class="cb-user">${html(name)}</span>`;
    const meta = `<div class="cb-bubble-meta">${isOwn ? timeHtml + userHtml : userHtml + timeHtml}</div>`;
    const body = textTrim !== "" ? `<div class="cb-bubble-body">${msg.contentHtml || ""}</div>` : "";

    return `<div class="${rowCls}" data-cb-msg-id="${msg.id}">
        ${isOwn ? "" : avatar}
        <div class="cb-bubble-wrap">
          ${meta}
          <div class="${bubbleCls}">
            ${reply}
            ${body}
            ${attachments}
          </div>
          ${actions}
        </div>
        ${isOwn ? avatar : ""}
      </div>`;
  }

  function safeMessageRowHtml(msg) {
    try {
      return messageRowHtml(msg);
    } catch (e) {
      // Keep UI functional even if a single message has unexpected shape.
      try {
        console.warn("[ChatBox] render message failed", e, msg);
      } catch (_) {}
      return "";
    }
  }

  function isNearBottom() {
    return els.messages.scrollHeight - els.messages.scrollTop - els.messages.clientHeight < 24;
  }

  function appendMessagesDom(rows, stickToBottom) {
    if (!Array.isArray(rows) || !rows.length) return;

    // Remove "empty" placeholder if it exists.
    if (!els.messages.querySelector(".cb-msg-row, .cb-msg-system")) {
      els.messages.innerHTML = "";
    }

    rows.forEach((m) => {
      const id = msgId(m);
      if (id <= 0) return;
      if (els.messages.querySelector(`[data-cb-msg-id="${id}"]`)) return;
      const row = safeMessageRowHtml(m);
      if (!row) return;
      els.messages.insertAdjacentHTML("beforeend", row);
    });

    if (stickToBottom) {
      els.messages.scrollTop = els.messages.scrollHeight;
    }
  }

  function prependMessagesDom(rows) {
    if (!Array.isArray(rows) || !rows.length) return;

    // Remove "empty" placeholder if it exists.
    if (!els.messages.querySelector(".cb-msg-row, .cb-msg-system")) {
      els.messages.innerHTML = "";
    }

    const htmlStr = rows.map((m) => safeMessageRowHtml(m)).filter(Boolean).join("");
    if (!htmlStr) return;
    els.messages.insertAdjacentHTML("afterbegin", htmlStr);
  }

  function renderMessages(autoScroll) {
    const nearBottom = isNearBottom();
    const rows = state.messages || [];
    const rendered = rows.map((msg) => safeMessageRowHtml(msg)).filter(Boolean);

    els.messages.innerHTML = rendered.length
      ? rendered.join("")
      : '<div class="cb-item"><div class="cb-meta">暂无消息</div></div>';

    if (autoScroll || nearBottom) {
      els.messages.scrollTop = els.messages.scrollHeight;
    }
  }

  function applyMessageMutation(msg) {
    if (!msg || typeof msg !== "object") return;
    const id = msgId(msg);
    if (id <= 0) return;
    const status = String(msg.status || "active");

    const idx = (state.messages || []).findIndex((x) => msgId(x) === id);
    if (status === "deleted") {
      if (idx >= 0) {
        state.messages.splice(idx, 1);
      }
      state.messageIds.delete(id);
    } else {
      if (idx >= 0) {
        state.messages[idx] = msg;
      } else {
        state.messages.push(msg);
        state.messageIds.add(id);
      }
    }

    const old = els.messages.querySelector(`[data-cb-msg-id="${id}"]`);
    const rowHtml = safeMessageRowHtml(msg);
    if (!rowHtml) {
      if (old) old.remove();
      return;
    }
    if (old) {
      old.outerHTML = rowHtml;
      return;
    }
    appendMessagesDom([msg], false);
  }

  function scrollMessageIntoView(el) {
    if (!el || !els.messages) return;
    const container = els.messages;
    const cRect = container.getBoundingClientRect();
    const rect = el.getBoundingClientRect();
    const currentTop = container.scrollTop;
    const delta = rect.top - cRect.top;
    const targetTop = currentTop + delta - cRect.height / 2 + rect.height / 2;
    container.scrollTop = Math.max(0, targetTop);
  }

  function flashMessage(el) {
    if (!el) return;
    el.classList.add("is-jump-flash");
    window.setTimeout(() => {
      el.classList.remove("is-jump-flash");
    }, 1200);
  }

  async function jumpToMessageId(messageId) {
    const id = Number(messageId || 0) || 0;
    if (!id || !els.messages) return;

    let el = els.messages.querySelector(`[data-cb-msg-id="${id}"]`);
    let guard = 0;
    while (!el && state.historyHasMore && guard < 12) {
      const loaded = await loadOlderMessages();
      if (!loaded) break;
      el = els.messages.querySelector(`[data-cb-msg-id="${id}"]`);
      guard++;
    }
    if (!el) {
      alert("未找到原消息（可能已删除或不在可见范围内）");
      return;
    }
    scrollMessageIntoView(el);
    flashMessage(el);
  }

  function renderPendingFiles() {
    if (!state.pendingAttachments.length) {
      els.pendingFiles.innerHTML = "";
      return;
    }
    els.pendingFiles.innerHTML = state.pendingAttachments
      .map(
        (f, idx) =>
          `<span class="cb-file-pill">${html(f.name || "文件")}<button type="button" data-cb-remove-file="${idx}">×</button></span>`
      )
      .join("");
  }

	  function renderReplyTip() {
	    if (state.editingMessageId) {
	      const id = Number(state.editingMessageId || 0) || 0;
	      const msg = (state.messages || []).find((x) => Number(x.id) === id);
	      if (!msg) {
	        state.editingMessageId = 0;
	      } else {
	        els.replyTip.innerHTML = `编辑公告 #${html(String(id))} <button class="cb-btn" data-cb-cancel-edit style="height:24px">取消</button>`;
	        return;
	      }
	    }
	    if (!state.replyTo) {
	      els.replyTip.textContent = "";
	      return;
	    }
	    const msg = (state.messages || []).find((x) => Number(x.id) === Number(state.replyTo));
    if (!msg) {
      state.replyTo = 0;
      els.replyTip.textContent = "";
      return;
    }
    els.replyTip.innerHTML = `回复 ${html(msg.senderScreenName)} <button class="cb-btn" data-cb-cancel-reply style="height:24px">取消</button>`;
  }

	  function renderMain() {
	    setStatusText();
	    renderPendingFiles();
	    renderReplyTip();
	    if (!state.viewer.isLogin) {
      els.viewerName.textContent = "访客模式";
    } else {
      const name = String(state.viewer.screenName || "") || "用户";
      const label = `${name}${state.viewer.isAdmin ? " · 管理员" : ""}`;
      const uidText = String(state.viewer.uid || "");
      const uidHtml = uidText
        ? `<span class="cb-viewer-uid" title="UID" aria-label="UID"><svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 10h2"></path><path d="M16 14h2"></path><path d="M6.17 15a3 3 0 0 1 5.66 0"></path><circle cx="9" cy="11" r="2"></circle><rect x="2" y="5" width="20" height="14" rx="2"></rect></svg><span class="cb-viewer-uid-num">${html(uidText)}</span></span>`
        : "";
      els.viewerName.innerHTML = `<span class="cb-viewer-label">${html(label)}</span>${uidHtml}`;
    }

    let canWrite = true;
    let tip = "";
    if (!state.viewer.isLogin) {
      canWrite = false;
      tip = "当前为游客模式，无法发送消息。";
    } else if (state.activeConversationId && state.activeConversationId.startsWith("ch:")) {
      const convId = state.activeConversationId;
      const joined = (state.channels.joined || []).some((x) => x.conversationId === convId);
      const ch = [...(state.channels.joined || []), ...(state.channels.browse || [])].find((x) => x.conversationId === convId);
      const chType = ch ? String(ch.type || "") : "";
      if ((chType === "announcement" || chType === "admin") && !state.viewer.isAdmin) {
        canWrite = false;
        tip = "仅管理员可发言。";
      } else if (!state.viewer.isAdmin && !joined) {
        canWrite = false;
        tip = "未加入频道，加入后可发言。";
      }
    }

		    if (els.input) els.input.disabled = !canWrite;
		    if (els.send) els.send.disabled = !canWrite;
		    els.loginTip.textContent = tip;
		    els.loginTip.style.display = tip ? "block" : "none";

	    const editing = !!state.editingMessageId;
	    if (els.send) {
	      els.send.textContent = editing ? "保存" : "发送";
	    }
	    if (els.input) {
	      els.input.placeholder = editing
	        ? "编辑公告，Enter 保存，Shift+Enter 换行"
	        : "输入消息，Enter 发送，Shift+Enter 换行";
	    }
		    if (els.uploadBtn) els.uploadBtn.disabled = !canWrite;
		    if (els.fileInput) els.fileInput.disabled = !canWrite;
		    const isGroup = !!state.activeConversationId && String(state.activeConversationId).startsWith("grp:");
		    if (els.groupFilesBtn) {
		      els.groupFilesBtn.style.display = isGroup ? "" : "none";
		      els.groupFilesBtn.disabled = !state.viewer.isLogin || !isGroup;
		    }
		    if (els.group) {
		      const canCreateGroup = !!state.viewer.isLogin && !!state.viewer.isAdmin;
		      els.group.style.display = canCreateGroup ? "" : "none";
		      els.group.disabled = !canCreateGroup;
		    }

		    renderNewTip();
		    scheduleComposerOffsetSync();
		  }

  function setActiveConversation(convId, skipLoad) {
    // Invalidate any in-flight history loads for the previous conversation.
    state.historyReqToken = (Number(state.historyReqToken || 0) + 1) | 0;
	    state.activeConversationId = convId || "";
	    state.messages = [];
	    state.messageIds = new Set();
	    state.lastMessageId = 0;
	    state.lastUpdatedAt = 0;
	    state.newMsgCount = 0;
	    state.editingMessageId = 0;
	    state.historyPage = 1;
	    state.historyHasMore = false;
	    state.historyLoading = false;
    state.loadingConversation = !skipLoad && !!convId;
    renderSidebar();
    renderMain();
    renderMessages(true);
    if (!skipLoad && convId) {
      const expectedConv = state.activeConversationId;
      request("load_messages", { conversationId: convId, page: 1, afterMessageId: 0 })
        .then((res) => {
	          if (state.activeConversationId !== expectedConv) return;
	          state.loadingConversation = false;
	          if (!res || !res.ok) return;
	          state.messages = res.messages || [];
	          rebuildMessageIndex();
	          state.historyPage = 1;
	          state.historyHasMore = !!res.hasMore;
	          state.lastMessageId = Number(res.lastMessageId || 0);
	          state.lastUpdatedAt =
	            Number(res.lastUpdatedAt || res.serverNow || 0) || maxUpdatedAt(state.messages) || state.lastUpdatedAt || 0;
	          state.onlineCount = Number(res.onlineCount || 0);
	          renderMain();
	          renderMessages(true);
	          markRead();
	        })
        .catch(() => {
          if (state.activeConversationId === expectedConv) {
            state.loadingConversation = false;
          }
        });
    }
  }

  function markRead() {
    if (!uid() || !state.activeConversationId || !state.lastMessageId) return;
    request("mark_read", {
      conversationId: state.activeConversationId,
      messageId: state.lastMessageId,
    }).catch(() => {});
  }

  function prependOlderMessages(rows) {
    if (!Array.isArray(rows) || !rows.length) return [];
    const toPrepend = [];
    rows.forEach((m) => {
      const id = msgId(m);
      if (id <= 0) return;
      if (state.messageIds.has(id)) return;
      state.messageIds.add(id);
      toPrepend.push(m);
    });
    if (!toPrepend.length) return [];
    state.messages = toPrepend.concat(state.messages || []);
    return toPrepend;
  }

  function loadOlderMessages() {
    if (!state.activeConversationId) return Promise.resolve(false);
    if (state.historyLoading) return Promise.resolve(false);
    if (!state.historyHasMore) return Promise.resolve(false);
    if (!els.messages) return Promise.resolve(false);

    const convId = state.activeConversationId;
    const nextPage = Math.max(1, Number(state.historyPage || 1) + 1);
    state.historyLoading = true;
    const token = (state.historyReqToken = (Number(state.historyReqToken || 0) + 1) | 0);

    const beforeHeight = els.messages.scrollHeight;
    const beforeTop = els.messages.scrollTop;

    return request("load_messages", { conversationId: convId, page: nextPage, afterMessageId: 0 })
      .then((res) => {
        if (state.activeConversationId !== convId) return false;
        if (!res || !res.ok) return false;

        const added = prependOlderMessages(res.messages || []);
        state.historyPage = nextPage;
        state.historyHasMore = !!res.hasMore;

        if (added.length > 0) {
          prependMessagesDom(added);
          const afterHeight = els.messages.scrollHeight;
          els.messages.scrollTop = afterHeight - beforeHeight + beforeTop;
        }
        return added.length > 0;
      })
      .catch(() => false)
      .finally(() => {
        // Only clear loading if this is the latest history request token.
        if (state.historyReqToken === token) {
          state.historyLoading = false;
        }
      });
  }

  function showBrowserNotification(msg) {
    if (!state.features.enableBrowserNotice) return;
    if (!document.hidden) return;
    if (!("Notification" in window)) return;
    if (Notification.permission === "default") {
      Notification.requestPermission().catch(() => {});
      return;
    }
    if (Notification.permission !== "granted") return;

    const title = `${msg.senderScreenName || "新消息"} · ${conversationTitleById(state.activeConversationId)}`;
    const body = msg.content || "[附件消息]";
    const n = new Notification(title, { body: body.slice(0, 120) });
    n.onclick = () => {
      window.focus();
      state.open = true;
      els.panel.classList.add("is-open");
    };
  }

  function doPoll() {
    if (!state.activeConversationId) return;
    if (state.pollInFlight) return;
    if (state.loadingConversation) return;
    if (state.historyLoading) return;

    const convId = state.activeConversationId;
    state.pollInFlight = true;

	    request("poll", {
	      conversationId: convId,
	      afterMessageId: state.lastMessageId || 0,
	      afterUpdatedAt: state.lastUpdatedAt || 0,
	    })
	      .then((res) => {
	        if (state.activeConversationId !== convId) return;
	        if (!res || !res.ok) return;
	        const nextUpdatedAt = Number(res.lastUpdatedAt || res.serverNow || 0) || 0;
	        if (nextUpdatedAt > state.lastUpdatedAt) {
	          state.lastUpdatedAt = nextUpdatedAt;
	        }
	        state.unread = res.unread || {};
	        state.globalUnread = Number(res.globalUnread || 0);
	        state.mentionUnread = Number(res.mentionUnread || 0);
	        state.alertUnread = Number(res.alertUnread || 0);
	        state.onlineCount = Number(res.onlineCount || 0);
	        state.typingUsers = res.typingUsers || [];

	        // Update lightweight UI without re-rendering the entire message list.
	        setStatusText();
	        renderSidebar();

	        const incoming = Array.isArray(res.messages) ? res.messages : [];
	        const muts = Array.isArray(res.mutations) ? res.mutations : [];
	        muts.forEach((m) => applyMessageMutation(m));

	        if (incoming.length) {
	          const stickBottom = isNearBottom();
	          const added = upsertMessages(incoming);
	          if (added.length) {
	            added.forEach((m) => {
	              if (Number(m.senderId || 0) !== uid()) {
	                showBrowserNotification(m);
	              }
	            });

	            appendMessagesDom(added, stickBottom);
	            if (stickBottom) {
	              state.newMsgCount = 0;
	              renderNewTip();
	              markRead();
	            } else {
	              state.newMsgCount = (Number(state.newMsgCount || 0) || 0) + added.length;
	              renderNewTip();
	            }
	          }
	        }
	      })
      .catch(() => {})
      .finally(() => {
        state.pollInFlight = false;
      });
  }

	  function startPolling() {
	    if (state.pollTimer) {
	      window.clearInterval(state.pollTimer);
	    }
	    const interval = Math.max(2, Number(state.features.pollInterval || 4));
	    state.pollTimer = window.setInterval(doPoll, interval * 1000);
	  }

	  function saveEditedMessage() {
	    if (!state.viewer.isLogin) {
	      alert("请先登录后保存");
	      return;
	    }
	    if (!state.activeConversationId) {
	      alert("请先选择会话");
	      return;
	    }
	    const messageId = Number(state.editingMessageId || 0) || 0;
	    if (!messageId) {
	      state.editingMessageId = 0;
	      renderMain();
	      return;
	    }
	    const content = (els.input.value || "").trim();
	    if (!content && !(state.pendingAttachments || []).length) {
	      alert("消息内容不能为空");
	      return;
	    }
	    request("edit_message", {
	      conversationId: state.activeConversationId,
	      messageId,
	      content,
	      attachments: JSON.stringify(state.pendingAttachments || []),
	    })
	      .then((res) => {
	        if (!res || !res.ok) {
	          alert((res && res.message) || "保存失败");
	          return;
	        }
	        if (res && res.payload) {
	          applyMessageMutation(res.payload);
	        }
	        state.editingMessageId = 0;
	        els.input.value = "";
	        state.pendingAttachments = [];
	        renderMain();
	        setTyping(false);
	      })
	      .catch(() => {
	        alert("保存失败，请重试");
	      });
	  }

	  function sendMessage() {
	    if (state.editingMessageId) {
	      saveEditedMessage();
	      return;
	    }
	    if (!state.viewer.isLogin) {
	      alert("请先登录后发送消息");
	      return;
	    }
	    if (!state.activeConversationId) {
      alert("请先选择会话");
      return;
    }
    const content = (els.input.value || "").trim();
    if (!content && !state.pendingAttachments.length) {
      alert("消息内容不能为空");
      return;
    }
    request("send_message", {
      conversationId: state.activeConversationId,
      content,
      attachments: JSON.stringify(state.pendingAttachments || []),
      replyTo: state.replyTo || 0,
      source: "web",
    })
      .then((res) => {
        if (!res || !res.ok) {
          alert((res && res.message) || "发送失败");
          return;
        }
        const added = res.payload ? upsertMessages([res.payload]) : [];
        els.input.value = "";
        state.pendingAttachments = [];
        state.replyTo = 0;
        renderMain();
        appendMessagesDom(added, true);
        markRead();
        setTyping(false);
      })
      .catch(() => {
        alert("发送失败，请重试");
      });
  }

  function uploadFiles(files) {
    if (!files || !files.length) return;

    function insertComposerText(text) {
      if (!els.input) return;
      const el = els.input;
      const value = String(el.value || "");
      const start = typeof el.selectionStart === "number" ? el.selectionStart : value.length;
      const end = typeof el.selectionEnd === "number" ? el.selectionEnd : value.length;
      const left = value.slice(0, start);
      const right = value.slice(end);
      const prefix = left && !left.endsWith("\n") ? "\n" : "";
      const suffix = "\n";
      const insert = prefix + text + suffix;
      el.value = left + insert + right;
      const pos = (left + insert).length;
      el.selectionStart = el.selectionEnd = pos;
      el.focus();
    }

    function insertAttachmentMarkdown(att) {
      if (!att) return;
      const kind = String(att.kind || "");
      const url = String(att.url || "").trim();
      if (!url) return;
      const name =
        String(att.name || (kind === "image" ? "图片" : "文件"))
          .replace(/[\r\n\[\]]+/g, " ")
          .trim() || (kind === "image" ? "图片" : "文件");
      if (kind === "image") return;
      insertComposerText(`[${name}](${url})`);
    }

    const tasks = Array.from(files).map((file) => {
      const fd = new FormData();
      fd.append("file", file);
      return request("upload", fd, true)
        .then((res) => {
          if (res && res.ok && res.attachment) {
            state.pendingAttachments.push(res.attachment);
            renderPendingFiles();
            insertAttachmentMarkdown(res.attachment);
          } else if (res && res.message) {
            alert(res.message);
          }
        })
        .catch(() => {
          alert(`上传失败：${file.name}`);
        });
    });
    Promise.all(tasks).then(() => {
      els.fileInput.value = "";
    });
  }

  function setTyping(flag) {
    if (!uid() || !state.activeConversationId) return;
    if (flag === state.typingFlag) return;
    state.typingFlag = flag;
    request("typing", {
      conversationId: state.activeConversationId,
      typing: flag ? "1" : "0",
    }).catch(() => {});
  }

  function bindEvents() {
    els.toggle.addEventListener("click", () => {
      state.open = !state.open;
      if (state.open) {
        els.panel.classList.add("is-open");
        els.panel.classList.remove("is-side-open");
        markRead();
        scheduleComposerOffsetSync();
      } else {
        els.panel.classList.remove("is-open");
        els.panel.classList.remove("is-side-open");
      }
    });

    if (els.panelClose) {
      els.panelClose.addEventListener("click", () => {
        state.open = false;
        els.panel.classList.remove("is-open");
        els.panel.classList.remove("is-side-open");
      });
    }

    if (els.sideOpen) {
      els.sideOpen.addEventListener("click", () => {
        els.panel.classList.add("is-side-open");
      });
    }

    if (els.sideClose) {
      els.sideClose.addEventListener("click", () => {
        els.panel.classList.remove("is-side-open");
      });
    }

    if (els.sideMask) {
      els.sideMask.addEventListener("click", () => {
        els.panel.classList.remove("is-side-open");
      });
    }

    els.refresh.addEventListener("click", () => {
      els.refresh.classList.add("is-loading");
      els.refresh.disabled = true;
      const p = loadBootstrap(state.activeConversationId);
      if (p && typeof p.finally === "function") {
        p.finally(() => {
          els.refresh.classList.remove("is-loading");
          els.refresh.disabled = false;
        });
      } else {
        window.setTimeout(() => {
          els.refresh.classList.remove("is-loading");
          els.refresh.disabled = false;
        }, 1200);
      }
    });

	    els.sideList.addEventListener("click", (ev) => {
	      const target = ev.target;
	      if (!(target instanceof Element)) return;
	      const actEl = target.closest("[data-cb-act]");
	      const act = actEl ? actEl.getAttribute("data-cb-act") : "";
      if (act === "join") {
        const id = Number((actEl && actEl.getAttribute("data-id")) || 0);
        request("join_channel", { channelId: id }).then((res) => {
          if (!res || !res.ok) {
            alert((res && res.message) || "加入失败");
            return;
          }
          loadBootstrap(`ch:${id}`);
        });
        ev.stopPropagation();
        return;
      }
	      if (act === "leave") {
	        const id = Number((actEl && actEl.getAttribute("data-id")) || 0);
	        request("leave_channel", { channelId: id }).then(() => {
	          loadBootstrap("");
	        });
	        ev.stopPropagation();
	        return;
	      }
	      if (act === "group_settings") {
	        const conv = String((actEl && actEl.getAttribute("data-conv")) || "").trim();
	        if (conv) {
	          openGroupSettings(conv);
	        }
	        ev.stopPropagation();
	        return;
	      }
	      const box = target.closest("[data-cb-act='open']");
	      if (box) {
	        const conv = box.getAttribute("data-conv") || "";
	        if (conv) {
          setActiveConversation(conv, false);
          els.panel.classList.remove("is-side-open");
        }
      }
    });

	    els.replyTip.addEventListener("click", (ev) => {
	      const target = ev.target;
	      if (!(target instanceof HTMLElement)) return;
	      if (target.hasAttribute("data-cb-cancel-edit")) {
	        state.editingMessageId = 0;
	        state.pendingAttachments = [];
	        if (els.input) els.input.value = "";
	        renderMain();
	        return;
	      }
	      if (target.hasAttribute("data-cb-cancel-reply")) {
	        state.replyTo = 0;
	        renderReplyTip();
	      }
	    });

    els.messages.addEventListener("click", (ev) => {
      const target = ev.target;
      // SVG elements inside reply jump icon should be clickable too.
      if (!(target instanceof Element)) return;

      const avatar = target.closest(".cb-avatar");
      if (avatar && els.messages.contains(avatar)) {
        const row = avatar.closest("[data-cb-msg-id]");
        const mid = row ? Number(row.getAttribute("data-cb-msg-id") || 0) || 0 : 0;
        const msg = mid ? (state.messages || []).find((x) => msgId(x) === mid) : null;
        const peerUid = msg ? Number(msg.senderId || 0) || 0 : 0;
        if (peerUid > 0 && peerUid !== uid()) {
          startDmWith(peerUid);
          return;
        }
      }

      const jump = target.closest("[data-cb-jump-msg]");
      if (jump && els.messages.contains(jump)) {
        const mid = Number(jump.getAttribute("data-cb-jump-msg") || 0) || 0;
        if (mid > 0) {
          jumpToMessageId(mid);
        }
        return;
      }

	      const actEl = target.closest("[data-cb-msg-act]");
	      if (!actEl) return;
	      const act = actEl.getAttribute("data-cb-msg-act") || (actEl.dataset ? actEl.dataset.cbMsgAct : "");
	      if (!act) return;
	      const id = Number(actEl.getAttribute("data-id") || (actEl.dataset ? actEl.dataset.id : "") || 0);
	      if (!id) return;
	      if (act === "reply") {
	        state.editingMessageId = 0;
	        state.pendingAttachments = [];
	        state.replyTo = id;
	        renderMain();
	        els.input.focus();
	      } else if (act === "edit") {
	        const msg = (state.messages || []).find((x) => msgId(x) === id);
	        if (!msg || !msg.canEdit) return;
	        state.replyTo = 0;
	        state.pendingAttachments = Array.isArray(msg.attachments) ? msg.attachments.slice() : [];
	        state.editingMessageId = id;
	        renderMain();
	        els.input.value = String(msg.content || "");
	        try {
	          const pos = els.input.value.length;
	          els.input.selectionStart = els.input.selectionEnd = pos;
	        } catch (_) {}
	        els.input.focus();
	      } else if (act === "recall") {
	        request("recall_message", { conversationId: state.activeConversationId, messageId: id }).then((res) => {
	          if (!res || !res.ok) {
	            alert((res && res.message) || "撤回失败");
	            return;
          }
          if (res && res.payload) {
            applyMessageMutation(res.payload);
          } else {
            setActiveConversation(state.activeConversationId, false);
          }
        });
	      } else if (act === "delete") {
	        request("delete_message", { conversationId: state.activeConversationId, messageId: id }).then((res) => {
	          if (!res || !res.ok) {
	            alert((res && res.message) || "删除失败");
	            return;
	          }
          if (res && res.payload) {
            applyMessageMutation(res.payload);
          } else {
            setActiveConversation(state.activeConversationId, false);
          }
        });
      }
    });

    // Infinite scroll: load older messages when scrolled to the top.
    els.messages.addEventListener("scroll", () => {
      if (!state.activeConversationId) return;
      if (state.loadingConversation) return;
      if (!state.historyLoading && state.historyHasMore && els.messages.scrollTop <= 20) {
        loadOlderMessages();
      }
      if (state.newMsgCount > 0 && isNearBottom()) {
        state.newMsgCount = 0;
        renderNewTip();
        markRead();
      }
    });

    if (els.newTip) {
      els.newTip.addEventListener("click", () => {
        if (!els.messages) return;
        els.messages.scrollTop = els.messages.scrollHeight;
        state.newMsgCount = 0;
        renderNewTip();
        markRead();
      });
    }

    els.send.addEventListener("click", sendMessage);
    els.input.addEventListener("keydown", (ev) => {
      if (ev.key === "Enter" && !ev.shiftKey) {
        ev.preventDefault();
        sendMessage();
      }
    });
    els.input.addEventListener("input", () => {
      if (!uid()) return;
      setTyping(true);
      if (state.typingStopTimer) clearTimeout(state.typingStopTimer);
      state.typingStopTimer = setTimeout(() => setTyping(false), 1800);
    });

    els.uploadBtn.addEventListener("click", () => els.fileInput.click());
    els.fileInput.addEventListener("change", () => uploadFiles(els.fileInput.files));
    els.pendingFiles.addEventListener("click", (ev) => {
      const target = ev.target;
      if (!(target instanceof HTMLElement)) return;
      if (!target.hasAttribute("data-cb-remove-file")) return;
      const idx = Number(target.dataset.cbRemoveFile || -1);
      if (idx >= 0) {
        state.pendingAttachments.splice(idx, 1);
        renderPendingFiles();
      }
    });

    if (els.userUid) {
      els.userUid.addEventListener("keydown", (ev) => {
        if (ev.key !== "Enter") return;
        ev.preventDefault();
        els.startDm.click();
      });
    }
    function startDmWith(peerUid) {
      const pid = Number(peerUid || 0) || 0;
      if (!pid) {
        alert("请输入对方 UID");
        return;
      }
      if (!state.viewer.isLogin) {
        alert("请先登录");
        return;
      }
      if (pid === uid()) {
        alert("不能私信自己");
        return;
      }
      request("start_dm", { peerUid: pid }).then((res) => {
        if (!res || !res.ok) {
          alert((res && res.message) || "创建私信失败");
          return;
        }
        const convId = res.conversationId || "";
        loadBootstrap(convId);
      });
    }

    els.startDm.addEventListener("click", () => {
      const raw = String((els.userUid && els.userUid.value) || "").trim();
      const peerUid = raw && /^\d+$/.test(raw) ? Number(raw) : 0;
      startDmWith(peerUid);
    });

    function openModal(modalEl) {
      if (!modalEl) return;
      // Ensure only one modal is visible at a time.
      rootHost.querySelectorAll(".cb-modal.is-open").forEach((m) => {
        if (m !== modalEl) closeModal(m);
      });
      modalEl.classList.add("is-open");
      modalEl.setAttribute("aria-hidden", "false");
    }

    function closeModal(modalEl) {
      if (!modalEl) return;
      modalEl.classList.remove("is-open");
      modalEl.setAttribute("aria-hidden", "true");
    }

	    function setModalAlert(alertEl, text) {
	      if (!alertEl) return;
	      const t = String(text || "").trim();
	      if (!t) {
	        alertEl.textContent = "";
	        alertEl.style.display = "none";
	        return;
	      }
	      alertEl.textContent = t;
	      alertEl.style.display = "block";
	    }

	    let groupSettingsConvId = "";
	    let groupSettingsLoadToken = 0;
	    function renderGroupSettings(group) {
	      if (!group || typeof group !== "object") return;
	      const title = String(group.title || "").trim() || groupSettingsConvId || "群聊";
	      const members = Array.isArray(group.members) ? group.members : [];
	      const memberCount = Number(group.memberCount || members.length || 0) || 0;
	      const canManage = !!group.canManageMembers;
	      const canDissolve = !!group.canDissolve;

	      if (els.groupSettingsTitle) els.groupSettingsTitle.textContent = title;
	      if (els.groupSettingsMeta) els.groupSettingsMeta.textContent = `成员 ${memberCount} 人`;
	      if (els.groupSettingsAddRow) els.groupSettingsAddRow.style.display = canManage ? "" : "none";
	      // Non-admin: show leave; Admin: show dissolve/manage.
	      if (els.groupSettingsLeave) els.groupSettingsLeave.style.display = !canManage ? "" : "none";
	      if (els.groupSettingsDissolve) els.groupSettingsDissolve.style.display = canDissolve ? "" : "none";

	      if (!els.groupSettingsMembers) return;
	      if (!members.length) {
	        els.groupSettingsMembers.innerHTML = `<div class="cb-item"><div class="cb-meta">暂无成员</div></div>`;
	        return;
	      }

	      const viewerUid = uid();
	      els.groupSettingsMembers.innerHTML = members
	        .map((m) => {
	          const mid = Number((m && m.uid) || 0) || 0;
	          const name = String((m && m.screenName) || "").trim() || (mid ? `用户#${mid}` : "用户");
	          const avatar = String((m && m.avatar) || "").trim();
	          const isAdmin = !!(m && m.isAdmin);
	          const tag = isAdmin ? `<span class="cb-tag">管理员</span>` : "";
	          const removeBtn =
	            canManage && mid > 0 && mid !== viewerUid
	              ? `<button class="cb-btn danger" type="button" data-cb-group-member-remove="${mid}">移除</button>`
	              : "";
	          return `<div class="cb-member-row" data-uid="${mid}">
	            <div class="cb-member-main">
	              <img class="cb-member-avatar" src="${html(avatar)}" alt="">
	              <div class="cb-member-info">
	                <div class="cb-member-name">${html(name)}</div>
	                <div class="cb-member-sub">UID ${html(String(mid))}</div>
	              </div>
	            </div>
	            <div class="cb-member-tags">${tag}${removeBtn}</div>
	          </div>`;
	        })
	        .join("");
	    }

	    function refreshGroupSettings() {
	      const convId = String(groupSettingsConvId || "").trim();
	      if (!convId || !els.groupSettingsModal) return;
	      const token = ++groupSettingsLoadToken;
	      setModalAlert(els.groupSettingsAlert, "");
	      request("group_info", { conversationId: convId })
	        .then((res) => {
	          if (token !== groupSettingsLoadToken) return;
	          if (!res || !res.ok) {
	            setModalAlert(els.groupSettingsAlert, (res && res.message) || "加载失败");
	            return;
	          }
	          renderGroupSettings(res.group || {});
	        })
	        .catch(() => {
	          if (token !== groupSettingsLoadToken) return;
	          setModalAlert(els.groupSettingsAlert, "加载失败");
	        });
	    }

	    function openGroupSettings(convId) {
	      const id = String(convId || "").trim();
	      if (!id) return;
	      if (!els.groupSettingsModal) return;
	      groupSettingsConvId = id;
	      openModal(els.groupSettingsModal);
	      setModalAlert(els.groupSettingsAlert, "");
	      if (els.groupSettingsTitle) els.groupSettingsTitle.textContent = "加载中...";
	      if (els.groupSettingsMeta) els.groupSettingsMeta.textContent = "";
	      if (els.groupSettingsAddInput) els.groupSettingsAddInput.value = "";
	      if (els.groupSettingsAddRow) els.groupSettingsAddRow.style.display = "none";
	      if (els.groupSettingsLeave) els.groupSettingsLeave.style.display = "none";
	      if (els.groupSettingsDissolve) els.groupSettingsDissolve.style.display = "none";
	      if (els.groupSettingsMembers) {
	        els.groupSettingsMembers.innerHTML = `<div class="cb-item"><div class="cb-meta">加载中...</div></div>`;
	      }
	      refreshGroupSettings();
	    }

	    function addGroupMembersFromModal() {
	      const convId = String(groupSettingsConvId || "").trim();
	      if (!convId) return;
	      const members = String((els.groupSettingsAddInput && els.groupSettingsAddInput.value) || "").trim();
	      if (!members) {
	        setModalAlert(els.groupSettingsAlert, "请输入成员 UID（逗号分隔）");
	        return;
	      }
	      if (els.groupSettingsAddBtn) els.groupSettingsAddBtn.disabled = true;
	      setModalAlert(els.groupSettingsAlert, "");
	      request("group_add_members", { conversationId: convId, members })
	        .then((res) => {
	          if (!res || !res.ok) {
	            setModalAlert(els.groupSettingsAlert, (res && res.message) || "添加失败");
	            return;
	          }
	          if (els.groupSettingsAddInput) els.groupSettingsAddInput.value = "";
	          refreshGroupSettings();
	        })
	        .finally(() => {
	          if (els.groupSettingsAddBtn) els.groupSettingsAddBtn.disabled = false;
	        });
	    }

	    if (els.groupSettingsAddBtn) {
	      els.groupSettingsAddBtn.addEventListener("click", addGroupMembersFromModal);
	    }
	    if (els.groupSettingsAddInput) {
	      els.groupSettingsAddInput.addEventListener("keydown", (ev) => {
	        if (ev.key !== "Enter") return;
	        ev.preventDefault();
	        addGroupMembersFromModal();
	      });
	    }
	    if (els.groupSettingsMembers) {
	      els.groupSettingsMembers.addEventListener("click", (ev) => {
	        const target = ev.target;
	        if (!(target instanceof Element)) return;
	        const btn = target.closest("[data-cb-group-member-remove]");
	        if (!btn || !els.groupSettingsMembers.contains(btn)) return;
	        const mid = Number(btn.getAttribute("data-cb-group-member-remove") || 0) || 0;
	        if (!mid) return;
	        if (!confirm(`确认移除 UID ${mid}？`)) return;
	        const convId = String(groupSettingsConvId || "").trim();
	        if (!convId) return;
	        setModalAlert(els.groupSettingsAlert, "");
	        request("group_remove_member", { conversationId: convId, memberUid: mid }).then((res) => {
	          if (!res || !res.ok) {
	            setModalAlert(els.groupSettingsAlert, (res && res.message) || "移除失败");
	            return;
	          }
	          refreshGroupSettings();
	        });
	      });
	    }
	    if (els.groupSettingsLeave) {
	      els.groupSettingsLeave.addEventListener("click", () => {
	        const convId = String(groupSettingsConvId || "").trim();
	        if (!convId) return;
	        if (!confirm("确认退出群聊？")) return;
	        setModalAlert(els.groupSettingsAlert, "");
	        request("group_leave", { conversationId: convId }).then((res) => {
	          if (!res || !res.ok) {
	            setModalAlert(els.groupSettingsAlert, (res && res.message) || "退出失败");
	            return;
	          }
	          closeModal(els.groupSettingsModal);
	          loadBootstrap("");
	        });
	      });
	    }
	    if (els.groupSettingsDissolve) {
	      els.groupSettingsDissolve.addEventListener("click", () => {
	        const convId = String(groupSettingsConvId || "").trim();
	        if (!convId) return;
	        if (!confirm("确认解散群聊？")) return;
	        setModalAlert(els.groupSettingsAlert, "");
	        request("group_dissolve", { conversationId: convId }).then((res) => {
	          if (!res || !res.ok) {
	            setModalAlert(els.groupSettingsAlert, (res && res.message) || "解散失败");
	            return;
	          }
	          closeModal(els.groupSettingsModal);
	          loadBootstrap("");
	        });
	      });
	    }

	    function renderGroupFiles(items, tipText) {
	      if (!els.groupFilesList) return;
	      const tip = String(tipText || "").trim();
	      if (tip) {
	        els.groupFilesList.innerHTML = `<div class="cb-item"><div class="cb-meta">${html(tip)}</div></div>`;
	        return;
	      }
	      if (!Array.isArray(items) || !items.length) {
	        els.groupFilesList.innerHTML = `<div class="cb-item"><div class="cb-meta">暂无文件</div></div>`;
	        return;
	      }
	      els.groupFilesList.innerHTML = items
	        .map((x) => {
	          const url = String(x.url || "").trim();
	          const name = String(x.name || "").trim() || "文件";
	          const who = String(x.senderScreenName || "").trim() || "用户";
	          const time = String(x.createdAtText || "").trim();
	          const size = formatBytes(Number(x.size || 0) || 0);
	          const meta = [who, time, size].filter(Boolean).join(" · ");
	          const thumb =
	            String(x.kind || "") === "image" && url
	              ? `<img class="cb-group-file-thumb" src="${html(url)}" alt="${html(name)}" loading="lazy">`
	              : `<span class="cb-group-file-icon">FILE</span>`;
	          const dl = url
	            ? `<a class="cb-btn" href="${html(url)}" download="${html(name)}">下载</a>`
	            : "";
	          return `<div class="cb-group-file">
	            <div class="cb-group-file-main">
	              <div class="cb-group-file-left">
	                ${thumb}
	                <div class="cb-group-file-info">
	                  <div class="cb-group-file-name">${html(name)}</div>
	                  <div class="cb-group-file-meta">${html(meta)}</div>
	                </div>
	              </div>
	            </div>
	            <div class="cb-group-file-actions">${dl}</div>
	          </div>`;
	        })
	        .join("");
	    }

	    function openGroupFilesModal() {
	      if (!els.groupFilesModal) return;
	      const convId = String(state.activeConversationId || "");
	      if (!convId || !convId.startsWith("grp:")) return;
	      openModal(els.groupFilesModal);
	      setModalAlert(els.groupFilesAlert, "");
	      renderGroupFiles([], "加载中...");
	      request("group_files", { conversationId: convId, limit: 200 })
	        .then((res) => {
	          if (!res || !res.ok) {
	            setModalAlert(els.groupFilesAlert, (res && res.message) || "加载失败");
	            renderGroupFiles([], "");
	            return;
	          }
	          renderGroupFiles(res.items || [], "");
	        })
	        .catch(() => {
	          setModalAlert(els.groupFilesAlert, "加载失败");
	          renderGroupFiles([], "");
	        });
	    }

	    if (els.groupFilesBtn) {
	      els.groupFilesBtn.addEventListener("click", openGroupFilesModal);
	    }

	    // Close any ChatBox modal by clicking the mask/close button.
	    document.addEventListener("click", (ev) => {
	      const target = ev.target;
	      if (!(target instanceof Element)) return;
      const closeEl = target.closest("[data-cb-modal-close]");
      if (!closeEl) return;
      if (!rootHost.contains(closeEl)) return;
      const modal = closeEl.closest(".cb-modal");
      if (modal) closeModal(modal);
    });

    // ESC closes the currently opened modal (if any).
    document.addEventListener("keydown", (ev) => {
      if (ev.key !== "Escape") return;
      const modal = rootHost.querySelector(".cb-modal.is-open");
      if (modal) closeModal(modal);
    });

    function openSettings() {
      if (!els.settingsModal) return;
      openModal(els.settingsModal);
      if (els.settingsAvatarUrl) {
        els.settingsAvatarUrl.value = String((state.viewerSettings && state.viewerSettings.avatarUrl) || "");
      }
      if (els.settingsKeywords) {
        els.settingsKeywords.value = (state.keywordSubscriptions || []).join(", ");
      }
      const avatarNow = String(state.viewer.avatar || "");
      if (els.settingsAvatarPreview) {
        els.settingsAvatarPreview.src = avatarNow;
      }
      loadMyAttachments();
    }

    if (els.settings) {
      els.settings.addEventListener("click", openSettings);
    }

	    function openGroupModal() {
	      if (!els.groupModal) return;
	      if (!state.viewer.isLogin || !state.viewer.isAdmin) {
	        alert("仅管理员可建群");
	        return;
	      }
	      openModal(els.groupModal);
	      if (els.groupTitle) els.groupTitle.value = "";
	      if (els.groupMembers) els.groupMembers.value = "";
	      if (els.groupCreate) els.groupCreate.disabled = false;
	      setModalAlert(els.groupAlert, "");
	      window.setTimeout(() => {
	        if (els.groupTitle) els.groupTitle.focus();
	      }, 0);
	    }

	    function createGroupFromModal() {
	      if (!state.viewer.isLogin) {
	        setModalAlert(els.groupAlert, "请先登录后创建群聊");
	        return;
	      }
	      if (!state.viewer.isAdmin) {
	        setModalAlert(els.groupAlert, "仅管理员可建群");
	        return;
	      }
	      const title = String((els.groupTitle && els.groupTitle.value) || "").trim();
	      const members = String((els.groupMembers && els.groupMembers.value) || "").trim();
      if (!members) {
        setModalAlert(els.groupAlert, "请输入群成员 UID（至少 2 个其他用户）");
        return;
      }
      if (!els.groupCreate) return;
      els.groupCreate.disabled = true;
      setModalAlert(els.groupAlert, "");
      request("create_group", { title, members })
        .then((res) => {
          if (!res || !res.ok) {
            setModalAlert(els.groupAlert, (res && res.message) || "创建群聊失败");
            return;
          }
          closeModal(els.groupModal);
          loadBootstrap(res.conversationId || "");
        })
        .finally(() => {
          if (els.groupCreate) els.groupCreate.disabled = false;
        });
    }

    if (els.group) {
      els.group.addEventListener("click", openGroupModal);
    }
    if (els.groupCreate) {
      els.groupCreate.addEventListener("click", createGroupFromModal);
    }
    if (els.groupMembers) {
      els.groupMembers.addEventListener("keydown", (ev) => {
        if (ev.key !== "Enter") return;
        ev.preventDefault();
        createGroupFromModal();
      });
    }

    function renderSearchModalResults(hits, tipText) {
      if (!els.searchModalResults) return;
      const tip = String(tipText || "").trim();
      if (tip) {
        els.searchModalResults.innerHTML = `<div class="cb-item"><div class="cb-meta">${html(tip)}</div></div>`;
        return;
      }
      if (!Array.isArray(hits) || !hits.length) {
        els.searchModalResults.innerHTML = `<div class="cb-item"><div class="cb-meta">未找到相关消息</div></div>`;
        return;
      }
      els.searchModalResults.innerHTML = hits
        .map((x) => {
          const id = Number(x.id || 0) || 0;
          const who = html(x.senderScreenName || "用户");
          const time = html(x.createdAtText || "");
          const snippet = String(x.content || "").replace(/\s+/g, " ").trim().slice(0, 140);
          const body = snippet ? html(snippet) : "[附件消息]";
          return `<div class="cb-search-hit" data-id="${id}">
            <div class="cb-search-hit-head">
              <span class="cb-search-hit-user">${who}</span>
              <span class="cb-search-hit-time">${time}</span>
            </div>
            <div class="cb-search-hit-body">${body}</div>
          </div>`;
        })
        .join("");
    }

    function runSearch(keyword) {
      if (!els.searchModal) return;
      const k = String(keyword || "").trim();
      if (!state.activeConversationId) {
        renderSearchModalResults([], "请先选择会话后再搜索");
        return;
      }
      if (!k) {
        renderSearchModalResults([], "请输入关键词开始搜索");
        return;
      }
      renderSearchModalResults([], "搜索中...");
      request("search", { keyword: k, conversationId: state.activeConversationId, limit: 50 }).then((res) => {
        if (!res || !res.ok) {
          renderSearchModalResults([], (res && res.message) || "搜索失败");
          return;
        }
        renderSearchModalResults(res.hits || [], "");
      });
    }

    function openSearchModal(presetKeyword, autoRun) {
      if (!els.searchModal) return;
      openModal(els.searchModal);
      const kw = String(presetKeyword || "").trim();
      if (els.searchModalInput) {
        els.searchModalInput.value = kw;
        window.setTimeout(() => els.searchModalInput && els.searchModalInput.focus(), 0);
      }
      if (autoRun && kw) {
        runSearch(kw);
      } else {
        renderSearchModalResults([], "请输入关键词开始搜索");
      }
    }

    if (els.searchBtn) {
      els.searchBtn.addEventListener("click", () => {
        const kw = String((els.searchInput && els.searchInput.value) || "").trim();
        openSearchModal(kw, true);
      });
    }
    if (els.searchInput) {
      els.searchInput.addEventListener("keydown", (ev) => {
        if (ev.key !== "Enter") return;
        ev.preventDefault();
        const kw = String(els.searchInput.value || "").trim();
        openSearchModal(kw, true);
      });
    }
    if (els.searchModalBtn) {
      els.searchModalBtn.addEventListener("click", () => {
        runSearch(String((els.searchModalInput && els.searchModalInput.value) || ""));
      });
    }
    if (els.searchModalInput) {
      els.searchModalInput.addEventListener("keydown", (ev) => {
        if (ev.key !== "Enter") return;
        ev.preventDefault();
        runSearch(String((els.searchModalInput && els.searchModalInput.value) || ""));
      });
    }
    if (els.searchModalResults) {
      els.searchModalResults.addEventListener("click", (ev) => {
        const target = ev.target;
        if (!(target instanceof Element)) return;
        const hit = target.closest(".cb-search-hit");
        if (!hit || !els.searchModalResults.contains(hit)) return;
        const mid = Number(hit.getAttribute("data-id") || 0) || 0;
        if (!mid) return;
        closeModal(els.searchModal);
        jumpToMessageId(mid);
      });
    }
    if (els.settingsAvatarUrl) {
      els.settingsAvatarUrl.addEventListener("input", () => {
        const v = String(els.settingsAvatarUrl.value || "").trim();
        if (els.settingsAvatarPreview) {
          els.settingsAvatarPreview.src = v || String(state.viewer.avatar || "");
        }
      });
    }
    if (els.settingsSave) {
      els.settingsSave.addEventListener("click", () => {
        if (!state.viewer.isLogin) {
          alert("请先登录");
          return;
        }
        const avatarUrl = String((els.settingsAvatarUrl && els.settingsAvatarUrl.value) || "").trim();
        const keywords = String((els.settingsKeywords && els.settingsKeywords.value) || "");
        request("set_settings", { avatarUrl, keywords }).then((res) => {
          if (!res || !res.ok) {
            alert((res && res.message) || "保存失败");
            return;
          }
          state.viewerSettings = res.viewerSettings || state.viewerSettings;
          state.keywordSubscriptions = res.keywords || state.keywordSubscriptions;
          if (res.viewer) {
            state.viewer = Object.assign(state.viewer, res.viewer);
          }
          closeModal(els.settingsModal);
          loadBootstrap(state.activeConversationId || "");
        });
      });
    }

    if (els.attachList) {
      els.attachList.addEventListener("click", (ev) => {
        const target = ev.target;
        if (!(target instanceof Element)) return;
        const btn = target.closest("[data-cb-attach-del]");
        if (!btn || !els.attachList.contains(btn)) return;
        const path = String(btn.getAttribute("data-path") || "").trim();
        if (!path) return;
        request("delete_attachment", { path }).then((res) => {
          if (!res || !res.ok) {
            alert((res && res.message) || "删除失败");
            return;
          }
          loadMyAttachments();
        });
      });
    }

    if (els.attachClear) {
      els.attachClear.addEventListener("click", () => {
        if (!state.viewer.isLogin) {
          alert("请先登录");
          return;
        }
        if (!confirm("确认清空所有附件？")) {
          return;
        }
        request("clear_my_attachments", {}).then((res) => {
          if (!res || !res.ok) {
            alert((res && res.message) || "清空失败");
            return;
          }
          loadMyAttachments();
        });
      });
    }

    const emojis = [
      "😀",
      "😁",
      "😂",
      "🤣",
      "😃",
      "😄",
      "😅",
      "😆",
      "😉",
      "😊",
      "🙂",
      "🙃",
      "😋",
      "😛",
      "😜",
      "🤪",
      "😝",
      "🤗",
      "🤭",
      "🤫",
      "🤔",
      "🤨",
      "😐",
      "😑",
      "😶",
      "🙄",
      "😏",
      "😣",
      "😥",
      "😮",
      "😯",
      "😪",
      "😫",
      "😴",
      "😌",
      "🥲",
      "🥺",
      "😓",
      "😔",
      "😕",
      "😖",
      "😞",
      "😟",
      "😤",
      "😢",
      "😭",
      "😦",
      "😧",
      "😨",
      "😩",
      "🤯",
      "😬",
      "😰",
      "😱",
      "😳",
      "😵",
      "😡",
      "😠",
      "🤬",
      "😷",
      "🤒",
      "🤕",
      "🤢",
      "🤮",
      "🤧",
      "🥵",
      "🥶",
      "🥴",
      "😇",
      "🤠",
      "🥳",
      "🤡",
      "👻",
      "💀",
      "☠️",
      "🤖",
      "🎃",
      "😺",
      "😸",
      "😹",
      "😻",
      "😼",
      "😽",
      "🙀",
      "😿",
      "😾",
      "👍",
      "👎",
      "👌",
      "🤌",
      "🤏",
      "✌️",
      "🤞",
      "🤟",
      "🤘",
      "🤙",
      "👈",
      "👉",
      "👆",
      "👇",
      "☝️",
      "👋",
      "🤚",
      "🖐️",
      "✋",
      "🖖",
      "🙌",
      "🤝",
      "🙏",
      "✍️",
      "💪",
      "🦾",
      "🦵",
      "🦿",
      "❤️",
      "🧡",
      "💛",
      "💚",
      "💙",
      "💜",
      "🤎",
      "🖤",
      "🤍",
      "💔",
      "❣️",
      "💕",
      "💞",
      "💓",
      "💗",
      "💖",
      "💘",
      "💝",
      "💟",
      "🔥",
      "💡",
      "⭐",
      "🌟",
      "✨",
      "🎉",
      "🎊",
      "🎁",
      "🎈",
      "🧨",
      "🎆",
      "🎇",
      "🚀",
      "🛰️",
      "📚",
      "📖",
      "📝",
      "✏️",
      "📌",
      "📎",
      "🔗",
      "🔒",
      "🔓",
      "🔑",
      "🛠️",
      "🔧",
      "🔨",
      "🧰",
      "🧲",
      "📷",
      "📸",
      "🎥",
      "🎬",
      "📺",
      "💻",
      "🖥️",
      "⌨️",
      "🖱️",
      "📱",
      "🔋",
      "🔌",
      "✅",
      "❌",
      "⚠️",
      "ℹ️",
      "❓",
      "❗️",
      "💯",
      "🆗",
      "🆒",
      "🆕",
      "🆙",
      "🆓",
      "🔔",
      "🔕",
      "🔊",
      "🔇",
      "🎵",
      "🎶",
      "🐶",
      "🐱",
      "🐭",
      "🐹",
      "🐰",
      "🦊",
      "🐻",
      "🐼",
      "🐨",
      "🐯",
      "🦁",
      "🐮",
      "🐷",
      "🐸",
      "🐵",
      "🐔",
      "🐧",
      "🦄",
      "🐝",
      "🦋",
      "🐢",
      "🐙",
      "🦀",
      "🐠",
      "🐳",
      "☕",
      "🍵",
      "🍺",
      "🍻",
      "🍔",
      "🍟",
      "🍕",
      "🌭",
      "🍿",
      "🍣",
      "🍜",
      "🍰",
      "🍪",
      "🍫",
      "🍩",
      "🍎",
      "🍉",
      "🍓",
      "🍇",
      "🍑",
      "🍍",
      "🌈",
      "☀️",
      "🌤️",
      "⛅️",
      "🌥️",
      "🌧️",
      "⛈️",
      "❄️",
      "☁️",
      "🌙",
      "🌍",
      "🌱",
      "🌿",
      "🍀",
      "🌸",
      "🌼",
      "🌻",
      "🌹",
      "🌺",
      "🌷",
      "🌵",
    ];
    els.emojiPanel.innerHTML = emojis
      .map((e) => `<button type="button" data-cb-emoji="${html(e)}">${html(e)}</button>`)
      .join("");
    els.emojiBtn.addEventListener("click", () => {
      if (!state.features.enableEmoji) return;
      scheduleComposerOffsetSync();
      els.emojiPanel.classList.toggle("is-open");
    });
    els.emojiPanel.addEventListener("click", (ev) => {
      const target = ev.target;
      if (!(target instanceof HTMLElement)) return;
      const emoji = target.dataset.cbEmoji;
      if (!emoji) return;
      const pos = els.input.selectionStart || els.input.value.length;
      const left = els.input.value.slice(0, pos);
      const right = els.input.value.slice(pos);
      els.input.value = left + emoji + right;
      els.input.focus();
      els.input.selectionStart = els.input.selectionEnd = pos + emoji.length;
    });

    document.addEventListener("click", (ev) => {
      if (!(ev.target instanceof Node)) return;
      // Note: click target might be an SVG/path inside the button, so use `contains()`.
      if (!els.emojiPanel.contains(ev.target) && !(els.emojiBtn && els.emojiBtn.contains(ev.target))) {
        els.emojiPanel.classList.remove("is-open");
      }
    });

    window.addEventListener("resize", scheduleComposerOffsetSync);
  }

  function loadBootstrap(preferredConversation) {
    return request("bootstrap", { postCid, postTitle })
      .then((res) => {
        if (!res || !res.ok) return;
        state.viewer = res.viewer || state.viewer;
        state.viewerSettings = res.viewerSettings || state.viewerSettings;
        state.features = Object.assign(state.features, res.features || {});
        state.channels = res.channels || { joined: [], browse: [] };
        state.sessions = res.sessions || [];
        state.unread = res.unread || {};
        state.globalUnread = Number(res.globalUnread || 0);
        state.mentionUnread = Number(res.mentionUnread || 0);
        state.alertUnread = Number(res.alertUnread || 0);
        state.keywordSubscriptions = res.keywordSubscriptions || [];
        state.onlineCount = Number(res.onlineCount || 0);
        state.typingUsers = res.typingUsers || [];

        renderSidebar();

        const serverActive = res.activeConversationId || "";
        const active = preferredConversation || serverActive;

        if (preferredConversation && preferredConversation !== serverActive) {
          setActiveConversation(preferredConversation, false);
          return;
        }
 
	        state.activeConversationId = active;
	        state.messages = Array.isArray(res.messages) ? res.messages : [];
	        rebuildMessageIndex();
	        state.historyPage = 1;
	        state.historyHasMore = !!res.hasMore;
	        state.historyLoading = false;
	        state.lastMessageId = Number(res.lastMessageId || 0);
	        state.lastUpdatedAt =
	          Number(res.lastUpdatedAt || res.serverNow || 0) || maxUpdatedAt(state.messages) || state.lastUpdatedAt || 0;
	        renderMain();
	        renderMessages(true);
	        markRead();
	      })
      .catch(() => {});
  }

  mountUI();
  initFancybox();
  bindEvents();
  loadBootstrap("");
  startPolling();
})();

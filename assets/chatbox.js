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
    lastMessageId: 0,
    unread: {},
    globalUnread: 0,
    mentionUnread: 0,
    alertUnread: 0,
    onlineCount: 0,
    typingUsers: [],
    userPicker: [],
    keywordSubscriptions: [],
    pendingAttachments: [],
    replyTo: 0,
    pollTimer: 0,
    typingStopTimer: 0,
    typingFlag: false,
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
            <div class="cb-title">ChatBox</div>
            <div class="cb-sub" data-cb-viewer-name>加载中...</div>
            <div class="cb-side-tools">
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
            </div>
            <div class="cb-side-tools" style="margin-top:8px">
              <select class="cb-select" data-cb-user-select style="min-width:130px"></select>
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
        <div class="cb-main">
          <div class="cb-main-head">
            <div>
              <div class="cb-main-title" data-cb-conv-title>未选择会话</div>
              <div class="cb-main-sub" data-cb-conv-sub>在线 0 人</div>
            </div>
            <div class="cb-search">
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
              <input type="file" data-cb-file-input hidden multiple>
              <input class="cb-input" data-cb-keyword-input placeholder="关键词订阅（逗号分隔）">
              <button class="cb-icon-btn" type="button" data-cb-keyword-save title="保存订阅" aria-label="保存订阅">
                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M15.2 3a2 2 0 0 1 1.4.6l3.8 3.8a2 2 0 0 1 .6 1.4V19a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"></path>
                  <path d="M17 21v-7a1 1 0 0 0-1-1H8a1 1 0 0 0-1 1v7"></path>
                  <path d="M7 3v4a1 1 0 0 0 1 1h7"></path>
                </svg>
              </button>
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
    `;
    rootHost.appendChild(box);

    els.toggle = box.querySelector(".cb-toggle");
    els.unreadDot = box.querySelector("[data-cb-unread-dot]");
    els.panel = box.querySelector("[data-cb-panel]");
    els.viewerName = box.querySelector("[data-cb-viewer-name]");
    els.joinedList = box.querySelector("[data-cb-joined-list]");
    els.browseList = box.querySelector("[data-cb-browse-list]");
    els.sessionList = box.querySelector("[data-cb-session-list]");
    els.sideList = box.querySelector("[data-cb-side-list]");
    els.refresh = box.querySelector("[data-cb-refresh]");
    els.group = box.querySelector("[data-cb-group]");
    els.userSelect = box.querySelector("[data-cb-user-select]");
    els.startDm = box.querySelector("[data-cb-start-dm]");
    els.convTitle = box.querySelector("[data-cb-conv-title]");
    els.convSub = box.querySelector("[data-cb-conv-sub]");
    els.messages = box.querySelector("[data-cb-messages]");
    els.searchInput = box.querySelector("[data-cb-search-input]");
    els.searchBtn = box.querySelector("[data-cb-search-btn]");
    els.emojiBtn = box.querySelector("[data-cb-emoji-btn]");
    els.emojiPanel = box.querySelector("[data-cb-emoji]");
    els.uploadBtn = box.querySelector("[data-cb-upload-btn]");
    els.fileInput = box.querySelector("[data-cb-file-input]");
    els.keywordInput = box.querySelector("[data-cb-keyword-input]");
    els.keywordSave = box.querySelector("[data-cb-keyword-save]");
    els.input = box.querySelector("[data-cb-input]");
    els.send = box.querySelector("[data-cb-send]");
    els.pendingFiles = box.querySelector("[data-cb-pending-files]");
    els.replyTip = box.querySelector("[data-cb-reply-tip]");
    els.typing = box.querySelector("[data-cb-typing]");
    els.loginTip = box.querySelector("[data-cb-login-tip]");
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
      return;
    }
    els.convTitle.textContent = conversationTitleById(state.activeConversationId);
    const typingText = state.typingUsers.length
      ? `${state.typingUsers.map((x) => x.screenName).join("、")} 正在输入...`
      : "";
    els.convSub.innerHTML = onlineHtml(state.onlineCount);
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
            ? `<button class="cb-btn" data-cb-act="join" data-id="${item.id}">加入</button>`
            : !item.isDefault && type === "joined"
            ? `<button class="cb-btn danger" data-cb-act="leave" data-id="${item.id}">退出</button>`
            : "";
        return `<div class="cb-item${active}" data-cb-act="open" data-conv="${html(convId)}">
            <div>
              <div class="cb-name">${html(item.name || item.title || convId)}</div>
              <div class="cb-meta">${descHtml}</div>
            </div>
            <div style="display:flex;align-items:center;gap:6px">${right}${btn}</div>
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

  function renderUserPicker() {
    const options = ['<option value="">选择用户</option>'];
    (state.userPicker || []).forEach((u) => {
      options.push(`<option value="${u.uid}">${html(u.screenName)}${u.isAdmin ? " (Admin)" : ""}</option>`);
    });
    els.userSelect.innerHTML = options.join("");
  }

  function attachmentHtml(att) {
    const name = html(att.name || "文件");
    if (att.kind === "image") {
      return `<a class="cb-attach" href="${html(att.url)}" target="_blank" rel="noopener">🖼 ${name}</a>`;
    }
    return `<a class="cb-attach" href="${html(att.url)}" target="_blank" rel="noopener">📎 ${name}</a>`;
  }

  function renderMessages(autoScroll) {
    const nearBottom =
      els.messages.scrollHeight - els.messages.scrollTop - els.messages.clientHeight < 80;
    const rows = state.messages || [];
    const rendered = rows
      .map((msg) => {
        if (msg.status === "deleted") {
          return "";
        }

        if (msg.status === "recalled") {
          const text = msg.systemText || `${msg.senderScreenName || "用户"} 撤回一个消息 ${msg.updatedAtText || msg.createdAtText || ""}`;
          return `<div class="cb-msg-system" data-cb-msg-id="${msg.id}">${html(text)}</div>`;
        }

        const reply = msg.replySnippet
          ? `<div class="cb-reply-box">回复 ${html(msg.replySnippet.senderScreenName)}：${html(
              msg.replySnippet.content || ""
            )}</div>`
          : "";
        const attachmentsCount = (msg.attachments || []).length;
        const attachments = attachmentsCount
          ? `<div class="cb-attachments">${msg.attachments.map(attachmentHtml).join("")}</div>`
          : "";
        const actions = `
          <div class="cb-bubble-actions">
            <button type="button" data-cb-msg-act="reply" data-id="${msg.id}">回复</button>
            ${msg.canManage ? `<button type="button" data-cb-msg-act="recall" data-id="${msg.id}">撤回</button>` : ""}
            ${msg.canManage ? `<button type="button" data-cb-msg-act="delete" data-id="${msg.id}">删除</button>` : ""}
          </div>`;

        const isOwn = !!msg.isOwn;
        const textTrim = String(msg.content || "").trim();
        const tiny = !msg.replySnippet && attachmentsCount === 0 && (textTrim === "" || /^[0-9]$/.test(textTrim));
        const bubbleCls = `cb-bubble${tiny ? " is-tiny" : ""}`;
        const rowCls = `cb-msg-row${isOwn ? " is-own" : ""}`;
        const avatar = `<img class="cb-avatar" src="${html(msg.senderAvatar || "")}" alt="">`;
        const name = String(msg.senderScreenName || "") || (isOwn ? String(state.viewer.screenName || "") : "") || "用户";
        const meta = `<div class="cb-bubble-meta"><span class="cb-time">${html(
          msg.createdAtText || ""
        )}</span><span class="cb-user">${html(name)}</span></div>`;

        return `<div class="${rowCls}" data-cb-msg-id="${msg.id}">
            ${isOwn ? "" : avatar}
            <div class="cb-bubble-wrap">
              ${meta}
              <div class="${bubbleCls}">
                ${reply}
                <div class="cb-bubble-body">${msg.contentHtml || ""}</div>
                ${attachments}
              </div>
              ${actions}
            </div>
            ${isOwn ? avatar : ""}
          </div>`;
      })
      .filter(Boolean);

    els.messages.innerHTML = rendered.length
      ? rendered.join("")
      : '<div class="cb-item"><div class="cb-meta">暂无消息</div></div>';

    if (autoScroll || nearBottom) {
      els.messages.scrollTop = els.messages.scrollHeight;
    }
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
    renderMessages(false);
    renderPendingFiles();
    renderReplyTip();
    els.viewerName.textContent = state.viewer.isLogin
      ? `${state.viewer.screenName}${state.viewer.isAdmin ? " · 管理员" : ""}`
      : "访客模式";
    els.keywordInput.value = (state.keywordSubscriptions || []).join(", ");
    els.loginTip.style.display = state.viewer.isLogin ? "none" : "block";
  }

  function setActiveConversation(convId, skipLoad) {
    state.activeConversationId = convId || "";
    state.messages = [];
    state.lastMessageId = 0;
    renderSidebar();
    renderMain();
    if (!skipLoad && convId) {
      request("load_messages", { conversationId: convId, page: 1, afterMessageId: 0 })
        .then((res) => {
          if (!res || !res.ok) return;
          state.messages = res.messages || [];
          state.lastMessageId = Number(res.lastMessageId || 0);
          state.onlineCount = Number(res.onlineCount || 0);
          renderMain();
          markRead();
        })
        .catch(() => {});
    }
  }

  function markRead() {
    if (!uid() || !state.activeConversationId || !state.lastMessageId) return;
    request("mark_read", {
      conversationId: state.activeConversationId,
      messageId: state.lastMessageId,
    }).catch(() => {});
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
    request("poll", {
      conversationId: state.activeConversationId,
      afterMessageId: state.lastMessageId || 0,
    })
      .then((res) => {
        if (!res || !res.ok) return;
        state.unread = res.unread || {};
        state.globalUnread = Number(res.globalUnread || 0);
        state.mentionUnread = Number(res.mentionUnread || 0);
        state.alertUnread = Number(res.alertUnread || 0);
        state.onlineCount = Number(res.onlineCount || 0);
        state.typingUsers = res.typingUsers || [];
        const incoming = res.messages || [];
        if (incoming.length) {
          incoming.forEach((m) => {
            state.messages.push(m);
            if (Number(m.id || 0) > state.lastMessageId) {
              state.lastMessageId = Number(m.id || 0);
            }
            if (Number(m.senderId || 0) !== uid()) {
              showBrowserNotification(m);
            }
          });
          renderMessages(true);
          markRead();
        } else {
          renderMain();
        }
        renderSidebar();
      })
      .catch(() => {});
  }

  function startPolling() {
    if (state.pollTimer) {
      window.clearInterval(state.pollTimer);
    }
    const interval = Math.max(2, Number(state.features.pollInterval || 4));
    state.pollTimer = window.setInterval(doPoll, interval * 1000);
  }

  function sendMessage() {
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
        if (res.payload) {
          state.messages.push(res.payload);
          state.lastMessageId = Math.max(state.lastMessageId, Number(res.payload.id || 0));
        }
        els.input.value = "";
        state.pendingAttachments = [];
        state.replyTo = 0;
        renderMain();
        renderMessages(true);
        setTyping(false);
      })
      .catch(() => {
        alert("发送失败，请重试");
      });
  }

  function uploadFiles(files) {
    if (!files || !files.length) return;
    const tasks = Array.from(files).map((file) => {
      const fd = new FormData();
      fd.append("file", file);
      return request("upload", fd, true)
        .then((res) => {
          if (res && res.ok && res.attachment) {
            state.pendingAttachments.push(res.attachment);
            renderPendingFiles();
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
        markRead();
      } else {
        els.panel.classList.remove("is-open");
      }
    });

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
      if (!(target instanceof HTMLElement)) return;
      const act = target.dataset.cbAct;
      if (act === "join") {
        const id = Number(target.dataset.id || 0);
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
        const id = Number(target.dataset.id || 0);
        request("leave_channel", { channelId: id }).then(() => {
          loadBootstrap("");
        });
        ev.stopPropagation();
        return;
      }
      const box = target.closest("[data-cb-act='open']");
      if (box) {
        const conv = box.getAttribute("data-conv") || "";
        if (conv) setActiveConversation(conv, false);
      }
    });

    els.replyTip.addEventListener("click", (ev) => {
      const target = ev.target;
      if (!(target instanceof HTMLElement)) return;
      if (!target.hasAttribute("data-cb-cancel-reply")) return;
      state.replyTo = 0;
      renderReplyTip();
    });

    els.messages.addEventListener("click", (ev) => {
      const target = ev.target;
      if (!(target instanceof HTMLElement)) return;
      const act = target.dataset.cbMsgAct;
      if (!act) return;
      const id = Number(target.dataset.id || 0);
      if (!id) return;
      if (act === "reply") {
        state.replyTo = id;
        renderReplyTip();
        els.input.focus();
      } else if (act === "recall") {
        request("recall_message", { conversationId: state.activeConversationId, messageId: id }).then((res) => {
          if (!res || !res.ok) {
            alert((res && res.message) || "撤回失败");
            return;
          }
          setActiveConversation(state.activeConversationId, false);
        });
      } else if (act === "delete") {
        request("delete_message", { conversationId: state.activeConversationId, messageId: id }).then((res) => {
          if (!res || !res.ok) {
            alert((res && res.message) || "删除失败");
            return;
          }
          setActiveConversation(state.activeConversationId, false);
        });
      }
    });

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

    els.userSelect.addEventListener("change", () => {
      const val = Number(els.userSelect.value || 0);
      if (val > 0 && state.viewer.isLogin) {
        // no-op
      }
    });
    els.startDm.addEventListener("click", () => {
      const peerUid = Number(els.userSelect.value || 0);
      if (!peerUid) {
        alert("请先选择私信对象");
        return;
      }
      request("start_dm", { peerUid }).then((res) => {
        if (!res || !res.ok) {
          alert((res && res.message) || "创建私信失败");
          return;
        }
        const convId = res.conversationId || "";
        loadBootstrap(convId);
      });
    });

    els.group.addEventListener("click", () => {
      if (!state.viewer.isLogin) {
        alert("请先登录");
        return;
      }
      const title = prompt("群聊名称（可留空）", "");
      const members = prompt("群成员 UID（逗号分隔，至少包含 2 个其他用户）", "");
      if (members === null) return;
      request("create_group", { title: title || "", members: members || "" }).then((res) => {
        if (!res || !res.ok) {
          alert((res && res.message) || "创建群聊失败");
          return;
        }
        loadBootstrap(res.conversationId || "");
      });
    });

    els.searchBtn.addEventListener("click", () => {
      const keyword = (els.searchInput.value || "").trim();
      if (!keyword) return;
      request("search", { keyword, conversationId: state.activeConversationId, limit: 20 }).then((res) => {
        if (!res || !res.ok) {
          alert((res && res.message) || "搜索失败");
          return;
        }
        const hits = res.hits || [];
        if (!hits.length) {
          alert("未找到相关消息");
          return;
        }
        const lines = hits
          .slice(0, 10)
          .map((x) => `[${x.createdAtText}] ${x.senderScreenName}: ${(x.content || "").slice(0, 40)}`)
          .join("\n");
        alert(`搜索结果（前10条）\n${lines}`);
      });
    });

    els.keywordSave.addEventListener("click", () => {
      if (!state.viewer.isLogin) {
        alert("请先登录");
        return;
      }
      request("set_keyword_subscriptions", { keywords: els.keywordInput.value || "" }).then((res) => {
        if (!res || !res.ok) {
          alert((res && res.message) || "保存失败");
          return;
        }
        state.keywordSubscriptions = res.keywords || [];
      });
    });

    const emojis = ["😀", "😁", "😂", "🤣", "😊", "😍", "😘", "😎", "🤔", "😴", "😭", "😡", "👍", "👏", "🙏", "🎉", "❤️", "🔥", "⭐", "💡", "🐶", "🐱", "🍻", "☕", "🚀", "🎧", "📚", "✅", "❌", "⚠️", "🎁", "🌈"];
    els.emojiPanel.innerHTML = emojis
      .map((e) => `<button type="button" data-cb-emoji="${html(e)}">${html(e)}</button>`)
      .join("");
    els.emojiBtn.addEventListener("click", () => {
      if (!state.features.enableEmoji) return;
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
      if (!els.emojiPanel.contains(ev.target) && ev.target !== els.emojiBtn) {
        els.emojiPanel.classList.remove("is-open");
      }
    });
  }

  function loadBootstrap(preferredConversation) {
    return request("bootstrap", { postCid, postTitle })
      .then((res) => {
        if (!res || !res.ok) return;
        state.viewer = res.viewer || state.viewer;
        state.features = Object.assign(state.features, res.features || {});
        state.channels = res.channels || { joined: [], browse: [] };
        state.sessions = res.sessions || [];
        state.unread = res.unread || {};
        state.globalUnread = Number(res.globalUnread || 0);
        state.mentionUnread = Number(res.mentionUnread || 0);
        state.alertUnread = Number(res.alertUnread || 0);
        state.userPicker = res.userPicker || [];
        state.keywordSubscriptions = res.keywordSubscriptions || [];
        state.onlineCount = Number(res.onlineCount || 0);
        state.typingUsers = res.typingUsers || [];

        renderSidebar();
        renderUserPicker();

        const serverActive = res.activeConversationId || "";
        const active = preferredConversation || serverActive;

        if (preferredConversation && preferredConversation !== serverActive) {
          state.activeConversationId = preferredConversation;
          state.messages = [];
          state.lastMessageId = 0;
          renderMain();
          setActiveConversation(preferredConversation, false);
          return;
        }

        state.activeConversationId = active;
        state.messages = Array.isArray(res.messages) ? res.messages : [];
        state.lastMessageId = Number(res.lastMessageId || 0);
        renderMain();
        renderMessages(true);
        markRead();
      })
      .catch(() => {});
  }

  mountUI();
  bindEvents();
  loadBootstrap("");
  startPolling();
})();

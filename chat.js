/* ══════════════════════════════════════════
  GetBack CHAT box — chat.js
   ══════════════════════════════════════════ */
'use strict';

// ── DOM ──────────────────────────────────────────────────────────────────────
const messagesEl      = document.getElementById('messages');
const messagesWrap    = document.getElementById('messages-wrap');
const input           = document.getElementById('msg-input');
const sendBtn         = document.getElementById('btn-send');
const charCounter     = document.getElementById('char-counter');
const typingIndicator = document.getElementById('typing-indicator');

// ── State ────────────────────────────────────────────────────────────────────
let lastTimestamp = 0;
let pollTimer     = null;
let typingTimer   = null;
let isTyping      = false;
let unreadCount   = 0;
let isFocused     = document.hasFocus();
let otherIsOnline = false;
const allMessages = [];  // local cache

const API = (action, extra = '') =>
    `api.php?action=${action}&with=${OTHER}${extra}`;

// ── Helpers ──────────────────────────────────────────────────────────────────

function formatTime(epoch) {
    return new Date(epoch * 1000).toLocaleTimeString([], {
        hour: '2-digit', minute: '2-digit'
    });
}

function formatDateLabel(epoch) {
    const d   = new Date(epoch * 1000);
    const now = new Date();
    if (now.toDateString() === d.toDateString()) return 'Today';
    const yesterday = new Date(now);
    yesterday.setDate(now.getDate() - 1);
    if (yesterday.toDateString() === d.toDateString()) return 'Yesterday';
    return d.toLocaleDateString([], { weekday: 'long', month: 'short', day: 'numeric' });
}

function esc(str) {
    return String(str)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;')
        .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function scrollToBottom(force = false) {
    const atBottom =
        messagesWrap.scrollHeight - messagesWrap.scrollTop - messagesWrap.clientHeight < 80;
    if (atBottom || force) messagesWrap.scrollTop = messagesWrap.scrollHeight;
}

// ── Online status display ─────────────────────────────────────────────────────

function updateOnlineStatus(online) {
    otherIsOnline = online;
    // Only update if not currently showing typing
    const current = typingIndicator.dataset.showing;
    if (current !== 'typing') {
        setStatusDisplay(online ? 'online' : 'offline');
    }
}

document.querySelectorAll('.conversation-item').forEach(item => {
    item.addEventListener('click', () => {
        closeSidebar();
    });
});

function setStatusDisplay(state) {
    typingIndicator.dataset.showing = state;
    if (state === 'typing') {
        typingIndicator.innerHTML = `
            <span class="typing-dots">
                <span></span><span></span><span></span>
            </span> ${esc(OTHER_DISPLAY)} is typing`;
    } else if (state === 'online') {
        typingIndicator.innerHTML = `<span class="status-dot online"></span> Online`;
    } else {
        typingIndicator.innerHTML = `<span class="status-dot offline"></span> Offline`;
    }
}

// ── Read receipt label ────────────────────────────────────────────────────────
// ✓  = sent (delivered to server)
// ✓✓ = read by the other user (is_read = 1 in DB)

function receiptHTML(isRead) {
    return `<span class="read-receipt ${isRead ? 'read' : ''}">${isRead ? '✓✓' : '✓'}</span>`;
}

// ── Render a single bubble ────────────────────────────────────────────────────

function renderMessage(msg, prevMsg) {
    const isMe        = Number(msg.from) === Number(ME);
    const consecutive = prevMsg &&
                        Number(prevMsg.from) === Number(msg.from) &&
                        (msg.timestamp - prevMsg.timestamp) < 120;

    const avatarColor  = isMe ? ME_COLOR  : OTHER_COLOR;
    const avatarLetter = isMe ? ME_AVATAR : OTHER_AVATAR;

    const el = document.createElement('div');
    el.className = `message ${isMe ? 'from-me' : 'from-other'}${consecutive ? ' consecutive' : ''}`;
    el.dataset.id = msg.id;

    el.innerHTML = `
        <div class="msg-avatar avatar"
             style="--avatar-color:${avatarColor};width:28px;height:28px;font-size:11px;">
            ${esc(avatarLetter)}
        </div>
        <div class="msg-content">
            <div class="bubble">${esc(msg.text)}</div>
            <div class="msg-meta">
                ${isMe ? receiptHTML(Number(msg.read) === 1) : ''}
                <span>${formatTime(msg.timestamp)}</span>
            </div>
        </div>`;
    return el;
}

// ── Full rebuild (used on initial load) ──────────────────────────────────────

function renderAll() {
    messagesEl.innerHTML = '';
    if (!allMessages.length) {
        messagesEl.innerHTML = `
            <div class="empty-state">
                <div class="empty-icon">💬</div>
                <p>No messages yet. Say hi to ${esc(OTHER_DISPLAY)}!</p>
            </div>`;
        return;
    }
    let prev = null, prevLabel = null;
    for (const msg of allMessages) {
        const label = formatDateLabel(msg.timestamp);
        if (label !== prevLabel) {
            const d = document.createElement('div');
            d.className = 'date-divider';
            d.textContent = label;
            messagesEl.appendChild(d);
            prevLabel = label;
            prev = null;
        }
        messagesEl.appendChild(renderMessage(msg, prev));
        prev = msg;
    }
}

// ── Append new messages ──────────────────────────────────────────────────────

function appendMessages(newMessages) {
    if (!newMessages.length) return;

    const empty = messagesEl.querySelector('.empty-state');
    if (empty) empty.remove();

    for (const msg of newMessages) {
        if (allMessages.find(m => m.id === msg.id)) continue; // deduplicate

        allMessages.push(msg);
        const prev = allMessages.length > 1 ? allMessages[allMessages.length - 2] : null;

        // Date divider
        const label = formatDateLabel(msg.timestamp);
        const lastDiv = [...messagesEl.querySelectorAll('.date-divider')].at(-1);
        if (!lastDiv || lastDiv.textContent !== label) {
            const d = document.createElement('div');
            d.className = 'date-divider';
            d.textContent = label;
            messagesEl.appendChild(d);
        }

        messagesEl.appendChild(renderMessage(msg, prev));

        // Sidebar preview
        const previewEl = document.querySelector(`.conv-preview-${OTHER}`);
        if (previewEl) {
            const text = Number(msg.from) === Number(ME) ? `You: ${msg.text}` : msg.text;
            previewEl.textContent = text.length > 28 ? text.slice(0, 28) + '…' : text;
        }

        // Unread badge when window unfocused
        if (!isFocused && Number(msg.from) !== Number(ME)) {
            unreadCount++;
            const badge = document.querySelector(`.conv-badge-${OTHER}`);
            if (badge) { badge.textContent = unreadCount; badge.style.display = 'flex'; }
            document.title = `(${unreadCount}) GetBack `;
        }
    }
}

// ── Apply read status updates from server ─────────────────────────────────────
// Called on every poll — updates ✓ → ✓✓ for messages the other user has read

function applyReadStatuses(statuses) {
    if (!statuses || !statuses.length) return;
    for (const s of statuses) {
        const cached = allMessages.find(m => m.id === s.id);
        if (!cached) continue;
        const wasRead = Number(cached.read) === 1;
        const nowRead = Number(s.read) === 1;
        if (!wasRead && nowRead) {
            cached.read = 1;
            const el = messagesEl.querySelector(`[data-id="${s.id}"] .read-receipt`);
            if (el) {
                el.textContent = '✓✓';
                el.classList.add('read');
            }
        }
    }
}

// ── Load history ─────────────────────────────────────────────────────────────

async function loadHistory() {
    try {
        const res  = await fetch(API('history'));
        const data = await res.json();
        appendMessages(data.messages || []);
        if (data.messages?.length)
            lastTimestamp = data.messages.at(-1).timestamp;
        renderAll();
        scrollToBottom(true);
        updateOnlineStatus(data.otherOnline ?? false);
    } catch (e) { console.error('History load failed', e); }
}

// ── Poll ─────────────────────────────────────────────────────────────────────

async function poll() {
    try {
        const res  = await fetch(API('poll', `&since=${lastTimestamp}`));
        const data = await res.json();

        // New messages
        if (data.messages?.length) {
            const atBottom =
                messagesWrap.scrollHeight - messagesWrap.scrollTop -
                messagesWrap.clientHeight < 80;
            appendMessages(data.messages);
            lastTimestamp = data.messages.at(-1).timestamp;
            if (atBottom) scrollToBottom(false);
        }

        // Update read receipts (✓ → ✓✓) based on what server says
        applyReadStatuses(data.readStatuses);

        // Online / offline status
        updateOnlineStatus(data.otherOnline ?? false);

        // Typing indicator
        if (data.otherTyping) {
            setStatusDisplay('typing');
            // Auto-revert to online/offline after 4s if no further typing event
            clearTimeout(window._typingRevertTimer);
            window._typingRevertTimer = setTimeout(() => {
                setStatusDisplay(otherIsOnline ? 'online' : 'offline');
            }, 4000);
        }

    } catch (e) { console.error('Poll failed', e); }
    finally     { pollTimer = setTimeout(poll, 2000); }
}

// ── Send ─────────────────────────────────────────────────────────────────────

async function sendMessage() {
    const text = input.value.trim();
    if (!text) return;

    input.value = '';
    autoResize();
    updateCharCounter();
    sendBtn.disabled = true;

    try {
        const res  = await fetch(API('send'), {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    JSON.stringify({ text }),
        });
        const data = await res.json();
        if (data.ok && data.message) {
            appendMessages([data.message]);
            lastTimestamp = data.message.timestamp;
            scrollToBottom(true);
        }
    } catch (e) {
        console.error('Send failed', e);
        input.value = text;
    } finally {
        sendBtn.disabled = false;
        input.focus();
    }
}

// ── Clear ────────────────────────────────────────────────────────────────────

async function clearChat() {
    if (!confirm('Clear all messages in this conversation?')) return;
    await fetch(API('clear'));
    allMessages.length = 0;
    lastTimestamp = 0;
    renderAll();
}

// ── Typing notification ───────────────────────────────────────────────────────

function notifyTyping() {
    if (!isTyping) {
        isTyping = true;
        fetch(API('typing')).catch(() => {});
    }
    clearTimeout(typingTimer);
    typingTimer = setTimeout(() => { isTyping = false; }, 3000);
}

// ── Auto-resize textarea ──────────────────────────────────────────────────────

function autoResize() {
    input.style.height = 'auto';
    input.style.height = Math.min(input.scrollHeight, 120) + 'px';
}

function updateCharCounter() {
    const remaining = 2000 - input.value.length;
    charCounter.textContent = remaining;
    charCounter.classList.toggle('warning', remaining < 100);
    sendBtn.disabled = !input.value.trim();
}

// ── Events ────────────────────────────────────────────────────────────────────

input.addEventListener('input', () => {
    autoResize();
    updateCharCounter();
    notifyTyping();
});

input.addEventListener('keydown', e => {
    if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        sendMessage();
    }
});

function toggleSidebar() {
    document.querySelector('.sidebar').classList.toggle('open');
    document.querySelector('.sidebar-overlay').classList.toggle('active');
}

function closeSidebar() {
    document.querySelector('.sidebar').classList.remove('open');
    document.querySelector('.sidebar-overlay').classList.remove('active');
}

sendBtn.addEventListener('click', sendMessage);

window.addEventListener('focus', () => {
    isFocused   = true;
    unreadCount = 0;
    const badge = document.querySelector(`.conv-badge-${OTHER}`);
    if (badge) badge.style.display = 'none';
    document.title = 'GetBack';
});

window.addEventListener('blur', () => { isFocused = false; });

// ── Init ─────────────────────────────────────────────────────────────────────
sendBtn.disabled = true;
setStatusDisplay('offline'); // default until first poll confirms online
loadHistory().then(() => poll());


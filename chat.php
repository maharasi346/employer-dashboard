<?php
require_once 'auth_guard.php';
require_once 'db.php';
require_once 'chat_schema.php';

if (empty($_SESSION['chat_schema_ready'])) {
    ensureChatTables($pdo);
    $_SESSION['chat_schema_ready'] = true;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

$role = (string) ($_SESSION['role'] ?? '');
$isEmbedded = (string) ($_GET['embed'] ?? '') === '1';
$isPinned = (string) ($_GET['pinned'] ?? '') === '1';
$theme = (string) ($_GET['theme'] ?? '');
$themeClass = $role === 'admin' || $theme === 'admin' ? 'chat-admin-theme' : 'chat-employee-theme';
$backUrl = $role === 'admin' ? 'admin_dashboard.php' : 'employee_dashboard.php';
$initialChatType = (string) ($_GET['chat_type'] ?? 'group') === 'personal' ? 'personal' : 'group';
$initialProjectId = max(0, (int) ($_GET['project_id'] ?? 0));
$initialEmployeeId = max(0, (int) ($_GET['employee_id'] ?? 0));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Team Chat</title>
    <link rel="stylesheet" href="chat_app.css?v=<?= e((string) filemtime(__DIR__ . '/chat_app.css')); ?>">
    <script src="https://unpkg.com/lucide@latest"></script>
    <script src="http://localhost:3001/socket.io/socket.io.js"></script>
</head>
<body class="chat-shell <?= $isEmbedded ? 'chat-embedded' : ''; ?> <?= $isPinned ? 'chat-pinned' : ''; ?> <?= e($themeClass); ?>">
    <div class="chat-app" data-chat-app>
        <aside class="chat-sidebar">
            <div class="chat-sidebar-head">
                <div class="chat-profile-head">
                    <span class="chat-profile-avatar" data-chat-profile-avatar>A</span>
                    <span class="chat-profile-copy">
                        <strong data-chat-profile-name>Admin</strong>
                        <small class="chat-connection-status"><span class="chat-presence-dot" data-chat-presence></span><span data-chat-connection>Connecting...</span></small>
                    </span>
                </div>
                <div class="chat-sidebar-actions">
                    <?php if ($role === 'admin'): ?>
                        <button type="button" id="chat-new-button" class="chat-icon-button" title="New chat" aria-label="New chat">
                            <i data-lucide="plus" class="h-5 w-5"></i>
                        </button>
                    <?php endif; ?>
                    <?php if ($isEmbedded && !$isPinned): ?>
                        <button type="button" class="chat-icon-button" data-embed-close title="Close" aria-label="Close">
                            <i data-lucide="x" class="h-5 w-5"></i>
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <div class="chat-search">
                <i data-lucide="search" class="h-4 w-4"></i>
                <input id="chat-search-input" type="search" placeholder="Search chats">
            </div>

            <div class="chat-list-section">
                <h2>Recent chats</h2>
                <div id="chat-personal-list" class="chat-list"></div>
                <div id="chat-group-list" class="chat-list"></div>
            </div>
        </aside>

        <main class="chat-main">
            <header class="chat-room-head">
                <button type="button" id="chat-back-button" class="chat-icon-button chat-back-button" title="Back to chats" aria-label="Back to chats">
                    <i data-lucide="arrow-left" class="h-5 w-5"></i>
                </button>
                <div>
                    <h2 id="chat-room-title">Select a chat</h2>
                    <p id="chat-room-meta">Project groups and admin DMs appear here.</p>
                </div>
                <div class="chat-room-actions">
                    <button id="chat-clear-button" class="chat-icon-button hidden" title="Delete chat history" aria-label="Delete chat history">
                        <i data-lucide="trash-2" class="h-5 w-5"></i>
                    </button>
                    <button id="chat-members-button" class="chat-icon-button hidden" title="Members" aria-label="Members">
                        <i data-lucide="users" class="h-5 w-5"></i>
                    </button>
                </div>
            </header>

            <div class="chat-message-search">
                <i data-lucide="search" class="h-4 w-4"></i>
                <input id="chat-message-search-input" type="search" placeholder="Search messages">
            </div>

            <section id="chat-messages" class="chat-messages" aria-live="polite">
                <div class="chat-empty-state">
                    <i data-lucide="message-square-text" class="h-10 w-10"></i>
                    <span>Pick a conversation to start.</span>
                </div>
            </section>

            <div id="chat-typing" class="chat-typing"></div>

            <form id="chat-compose" class="chat-compose">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']); ?>">
                <button type="button" id="chat-voice-button" class="chat-icon-button" title="Record voice message" aria-label="Record voice message">
                    <i data-lucide="mic" class="h-5 w-5"></i>
                </button>
                <input id="chat-file-input" type="file" name="file" class="hidden">
                <button type="button" id="chat-file-button" class="chat-icon-button" title="Attach file" aria-label="Attach file">
                    <i data-lucide="paperclip" class="h-5 w-5"></i>
                </button>
                <div class="chat-compose-field">
                    <div id="chat-reply-preview" class="chat-reply-preview hidden"></div>
                    <div id="chat-voice-recorder" class="chat-voice-recorder hidden">
                        <button type="button" class="chat-voice-delete" data-voice-delete title="Delete voice recording" aria-label="Delete voice recording">
                            <i data-lucide="trash-2" class="h-4 w-4"></i>
                        </button>
                        <span class="chat-voice-dot"></span>
                        <time id="chat-voice-timer">0:00</time>
                        <span class="chat-voice-wave" aria-hidden="true">
                            <span></span><span></span><span></span><span></span><span></span><span></span>
                        </span>
                        <button type="button" class="chat-voice-stop" data-voice-stop title="Stop recording" aria-label="Stop recording">
                            <i data-lucide="square" class="h-4 w-4"></i>
                        </button>
                    </div>
                    <textarea id="chat-message-body" name="body" rows="1" placeholder="Message"></textarea>
                    <div id="chat-file-preview" class="chat-file-preview hidden"></div>
                </div>
                <button class="chat-send-button" type="submit" title="Send" aria-label="Send">
                    <i data-lucide="send" class="h-5 w-5"></i>
                </button>
            </form>
        </main>

        <aside id="chat-member-panel" class="chat-member-panel hidden">
            <div class="chat-member-panel-head">
                <div>
                    <h2>Group info</h2>
                    <p id="chat-member-summary">Members</p>
                </div>
                <button class="chat-icon-button" data-close-members title="Close" aria-label="Close">
                    <i data-lucide="x" class="h-5 w-5"></i>
                </button>
            </div>
            <div id="chat-member-list"></div>
        </aside>
    </div>

    <div id="chat-delete-modal" class="chat-delete-modal hidden" role="dialog" aria-modal="true" aria-labelledby="chat-delete-title">
        <div class="chat-delete-card">
            <header>
                <h2 id="chat-delete-title">Delete message?</h2>
                <button type="button" class="chat-icon-button" data-delete-cancel title="Close" aria-label="Close">
                    <i data-lucide="x" class="h-5 w-5"></i>
                </button>
            </header>
            <p data-delete-copy>This message will be removed from your chat.</p>
            <footer>
                <button type="button" class="chat-delete-secondary" data-delete-cancel>Cancel</button>
                <button type="button" class="chat-delete-primary" data-delete-confirm>Delete</button>
            </footer>
        </div>
    </div>

    <div id="chat-clear-modal" class="chat-delete-modal hidden" role="dialog" aria-modal="true" aria-labelledby="chat-clear-title">
        <div class="chat-delete-card chat-clear-card">
            <header>
                <h2 id="chat-clear-title">Delete chat history?</h2>
                <button type="button" class="chat-icon-button" data-clear-cancel title="Close" aria-label="Close">
                    <i data-lucide="x" class="h-5 w-5"></i>
                </button>
            </header>
            <p>Are you sure you want to delete this chat history?</p>
            <footer class="chat-clear-actions">
                <button type="button" class="chat-delete-secondary" data-clear-cancel>Cancel</button>
                <button type="button" class="chat-delete-primary" data-clear-scope="me">Delete</button>
            </footer>
        </div>
    </div>

    <?php if ($role === 'admin'): ?>
        <div id="chat-new-modal" class="chat-new-modal hidden" role="dialog" aria-modal="true" aria-labelledby="chat-new-title">
            <div class="chat-new-card">
                <header>
                    <div>
                        <h2 id="chat-new-title">Start Chat</h2>
                        <p>Choose an employee for a personal chat.</p>
                    </div>
                    <button type="button" class="chat-icon-button" data-close-new-chat aria-label="Close">
                        <i data-lucide="x" class="h-5 w-5"></i>
                    </button>
                </header>
                <div class="chat-new-search">
                    <i data-lucide="search" class="h-4 w-4"></i>
                    <input id="chat-employee-search" type="search" placeholder="Search employees">
                </div>
                <div id="chat-employee-list" class="chat-employee-list"></div>
            </div>
        </div>
    <?php endif; ?>

    <script>
        const chatState = {
            user: null,
            groups: [],
            personal: [],
            active: null,
            socket: null,
            typingTimer: null,
            replyTo: null,
            activeMeta: '',
            currentMessages: [],
            hiddenMessageKeys: new Set(),
            deletedMessageKeys: new Set(),
            openMessageMenuKey: null,
            pendingDelete: null,
            mediaRecorder: null,
            voiceChunks: [],
            voiceStream: null,
            voiceStartedAt: 0,
            voiceTimer: null,
            discardVoice: false,
            pendingVoiceSend: false,
            voicePreviewUrl: '',
            attachmentPreviewUrl: '',
        };

        const qs = selector => document.querySelector(selector);
        const groupList = qs('#chat-group-list');
        const personalList = qs('#chat-personal-list');
        const messagesEl = qs('#chat-messages');
        const compose = qs('#chat-compose');
        const bodyInput = qs('#chat-message-body');
        const fileInput = qs('#chat-file-input');
        const filePreview = qs('#chat-file-preview');
        const voiceButton = qs('#chat-voice-button');
        const voiceRecorder = qs('#chat-voice-recorder');
        const voiceTimerEl = qs('#chat-voice-timer');
        const sendButton = qs('.chat-send-button');
        const replyPreview = qs('#chat-reply-preview');
        const connectionEl = qs('[data-chat-connection]');
        const presenceEl = qs('[data-chat-presence]');
        const profileNameEl = qs('[data-chat-profile-name]');
        const profileAvatarEl = qs('[data-chat-profile-avatar]');
        const csrfToken = document.querySelector('input[name="csrf_token"]')?.value || '';
        const embeddedCloseButton = qs('[data-embed-close]');
        const employeeList = qs('#chat-employee-list');
        const employeeSearch = qs('#chat-employee-search');
        const newChatModal = qs('#chat-new-modal');
        const deleteModal = qs('#chat-delete-modal');
        const deleteModalCopy = qs('[data-delete-copy]');
        const deleteConfirmButton = qs('[data-delete-confirm]');
        const clearModal = qs('#chat-clear-modal');
        const clearModalCopy = qs('#chat-clear-modal p');
        const initialChat = {
            type: <?= json_encode($initialChatType); ?>,
            projectId: <?= json_encode($initialProjectId); ?>,
            employeeId: <?= json_encode($initialEmployeeId); ?>,
        };

        function escapeHtml(value) {
            return String(value ?? '').replace(/[&<>"']/g, char => ({
                '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
            }[char]));
        }

        async function api(action, options = {}) {
            const headers = { ...(options.headers || {}), 'X-CSRF-Token': csrfToken };
            const actionText = String(action);
            const queryIndex = actionText.indexOf('&');
            const actionName = queryIndex === -1 ? actionText : actionText.slice(0, queryIndex);
            const query = queryIndex === -1 ? '' : actionText.slice(queryIndex + 1);
            const url = `chat_api.php?action=${encodeURIComponent(actionName)}${query ? `&${query}` : ''}`;
            const response = await fetch(url, {
                credentials: 'same-origin',
                ...options,
                headers,
            });
            const payload = await response.json();
            if (!payload.ok) throw new Error(payload.message || 'Chat request failed.');
            return payload;
        }

        function roomName(type, id) {
            return `${type}:${id}`;
        }

        function formatChatTime(value) {
            if (!value) return '';
            const date = new Date(String(value).replace(' ', 'T'));
            if (Number.isNaN(date.getTime())) return String(value).slice(0, 16);
            const now = new Date();
            const startOfToday = new Date(now.getFullYear(), now.getMonth(), now.getDate());
            const startOfDate = new Date(date.getFullYear(), date.getMonth(), date.getDate());
            const dayDiff = Math.round((startOfToday - startOfDate) / 86400000);
            if (dayDiff === 0) {
                return date.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }).toLowerCase();
            }
            if (dayDiff === 1) {
                return 'Yesterday';
            }
            if (dayDiff > 1 && dayDiff < 7) {
                return date.toLocaleDateString([], { weekday: 'short' });
            }
            return date.toLocaleDateString([], { month: 'short', day: 'numeric' });
        }

        function messageKey(messageId, active = chatState.active) {
            if (!active) return String(messageId);
            return `${active.type}:${active.id}:${messageId}`;
        }

        function chatPreview(value, fallback) {
            const text = String(value || fallback || 'No messages yet').replace(/\s+/g, ' ').trim();
            return text.length > 48 ? `${text.slice(0, 48)}...` : text;
        }

        function unreadLabel(count) {
            if (count <= 0) return '';
            return count > 99 ? '99+ msgs' : `${count} msg${count === 1 ? '' : 's'}`;
        }

        function initialsFromName(name) {
            return String(name || 'U')
                .trim()
                .split(/\s+/)
                .map(part => part[0] || '')
                .slice(0, 2)
                .join('')
                .toUpperCase() || 'U';
        }

        function renderProfileHeader() {
            if (!chatState.user) return;
            const name = chatState.user.name || (chatState.user.role === 'admin' ? 'Admin' : 'User');
            if (profileNameEl) profileNameEl.textContent = name;
            if (!profileAvatarEl) return;
            if (chatState.user.profile_photo) {
                profileAvatarEl.innerHTML = `<img src="${escapeHtml(chatState.user.profile_photo)}" alt="">`;
            } else {
                profileAvatarEl.textContent = initialsFromName(name);
            }
        }

        function highlightMatch(value, term) {
            const text = String(value ?? '');
            const safe = escapeHtml(text);
            const needle = String(term || '').trim();
            if (!needle) return safe;
            const escapedNeedle = needle.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            return safe.replace(new RegExp(`(${escapedNeedle})`, 'ig'), '<mark>$1</mark>');
        }

        function unreadTotal() {
            return [...chatState.groups, ...chatState.personal]
                .reduce((total, item) => total + Number(item.unread_count || 0), 0);
        }

        function notifyParentUnread() {
            window.parent?.postMessage({ type: 'chat-unread-count', unread: unreadTotal() }, window.location.origin);
        }

        function visibleScrollTarget() {
            const newModalOpen = newChatModal && !newChatModal.classList.contains('hidden');
            if (newModalOpen && employeeList) return employeeList;
            if (document.body.classList.contains('has-active-chat')) {
                return messagesEl?.scrollHeight > messagesEl?.clientHeight ? messagesEl : qs('.chat-main');
            }
            return qs('.chat-list-section');
        }

        function forceScrollTarget(scrollEl, amount) {
            if (!scrollEl) return false;
            const maxScrollTop = scrollEl.scrollHeight - scrollEl.clientHeight;
            if (maxScrollTop <= 0) return false;
            const nextTop = Math.max(0, Math.min(maxScrollTop, scrollEl.scrollTop + amount));
            if (nextTop === scrollEl.scrollTop) return false;
            scrollEl.scrollTop = nextTop;
            return true;
        }

        function wireForcedScroll() {
            document.addEventListener('wheel', event => {
                const directTarget = event.target.closest('.chat-employee-list, .chat-messages, .chat-main, .chat-list-section');
                const scrollEl = directTarget || visibleScrollTarget();
                if (forceScrollTarget(scrollEl, event.deltaY)) {
                    event.preventDefault();
                }
            }, { passive: false, capture: true });

            document.addEventListener('keydown', event => {
                const keys = ['ArrowDown', 'ArrowUp', 'PageDown', 'PageUp', 'Home', 'End'];
                if (!keys.includes(event.key)) return;
                if (event.target.matches('input, textarea, select')) return;
                const scrollEl = visibleScrollTarget();
                if (!scrollEl) return;
                const pageStep = Math.max(120, scrollEl.clientHeight * .75);
                const amount = {
                    ArrowDown: 48,
                    ArrowUp: -48,
                    PageDown: pageStep,
                    PageUp: -pageStep,
                    Home: -scrollEl.scrollHeight,
                    End: scrollEl.scrollHeight,
                }[event.key];
                if (forceScrollTarget(scrollEl, amount)) {
                    event.preventDefault();
                }
            });
        }


        function renderChatRow(item, term = '') {
            const isGroup = item.kind === 'group';
            const active = chatState.active?.type === item.kind && chatState.active.id === Number(item.id);
            const title = isGroup ? item.group_name : item.name;
            const meta = isGroup ? 'Project group' : (item.employee_code || 'Personal chat');
            const preview = chatPreview(item.last_message_preview, 'No messages yet');
            const unread = Number(item.unread_count || 0);
            const unreadText = unreadLabel(unread);
            const avatar = isGroup
                ? '<span class="chat-list-avatar is-group"><i data-lucide="users-round" class="h-4 w-4"></i></span>'
                : `<span class="chat-list-avatar">${item.avatar ? `<img src="${escapeHtml(item.avatar)}" alt="">` : escapeHtml((title || 'U').slice(0, 1).toUpperCase())}</span>`;
            return `
                <button class="chat-list-item ${active ? 'is-active' : ''}" data-open-chat="${item.kind}" data-id="${item.id}">
                    ${avatar}
                    <span class="chat-list-copy">
                        <span class="chat-list-topline">
                            <strong>${highlightMatch(title, term)}</strong>
                            <time>${escapeHtml(formatChatTime(item.last_message_at))}</time>
                        </span>
                        <span class="chat-list-bottomline">
                            <small>${highlightMatch(preview, term)}</small>
                            ${unreadText ? `<span class="chat-unread">${escapeHtml(unreadText)}</span>` : ''}
                        </span>
                    </span>
                </button>
            `;
        }

        function renderLists() {
            const term = qs('#chat-search-input').value.trim().toLowerCase();
            const personalRows = chatState.personal.map(chat => ({ ...chat, kind: 'personal' }));
            const groupRows = chatState.groups.map(group => ({ ...group, kind: 'group' }));
            const rows = [...personalRows, ...groupRows]
                .filter(item => {
                    const label = item.kind === 'group' ? item.group_name : item.name;
                    const preview = item.last_message_preview || item.employee_code || item.project_status || '';
                    return `${label} ${preview}`.toLowerCase().includes(term);
                })
                .sort((a, b) => new Date(b.last_message_at || 0) - new Date(a.last_message_at || 0));

            personalList.innerHTML = rows.map(item => renderChatRow(item, term)).join('') || '<p class="chat-muted">No chats yet.</p>';
            groupList.innerHTML = '';
            notifyParentUnread();

            window.lucide?.createIcons();
        }

        function renderEmployees() {
            if (!employeeList) return;
            const term = (employeeSearch?.value || '').trim().toLowerCase();
            const existingEmployeeIds = new Set(chatState.personal.map(chat => String(chat.employee_id || '')));
            const rows = (chatState.employees || [])
                .filter(employee => `${employee.name} ${employee.user_id}`.toLowerCase().includes(term))
                .sort((a, b) => String(a.name).localeCompare(String(b.name)));
            employeeList.innerHTML = rows.map(employee => {
                const alreadyOpen = existingEmployeeIds.has(String(employee.id));
                return `
                    <button type="button" class="chat-employee-item" data-start-employee="${employee.id}">
                        <span class="chat-list-avatar">${employee.avatar ? `<img src="${escapeHtml(employee.avatar)}" alt="">` : escapeHtml((employee.name || 'E').slice(0, 1).toUpperCase())}</span>
                        <span>
                            <strong>${escapeHtml(employee.name)}</strong>
                            <small>${escapeHtml(alreadyOpen ? 'Open existing chat' : employee.user_id)}</small>
                        </span>
                    </button>
                `;
            }).join('') || '<p class="chat-muted">No employees found.</p>';
            window.lucide?.createIcons();
        }

        function closeMessageMenus() {
            if (!chatState.openMessageMenuKey) return;
            chatState.openMessageMenuKey = null;
            document.querySelectorAll('.chat-message-menu.is-open').forEach(menu => {
                menu.classList.remove('is-open');
                menu.querySelector('[data-message-menu]')?.setAttribute('aria-expanded', 'false');
                menu.closest('.chat-message')?.classList.remove('has-open-menu');
            });
        }

        function renderMessages(messages, options = {}) {
            if (!chatState.active) return;
            const shouldScroll = options.scroll !== false;
            chatState.currentMessages = Array.isArray(messages) ? messages : [];
            const visibleMessages = chatState.currentMessages.filter(message => !chatState.hiddenMessageKeys.has(messageKey(message.id)));
            messagesEl.innerHTML = visibleMessages.map(message => {
                const mine = Number(message.sender_id) === Number(chatState.user.id);
                const key = messageKey(message.id);
                const deleted = chatState.deletedMessageKeys.has(key);
                const fileIsImage = String(message.file_mime || '').startsWith('image/');
                const fileIsAudio = String(message.file_mime || '').startsWith('audio/');
                const audioFile = !deleted && fileIsAudio && message.file_path
                    ? `<div class="chat-voice-message">
                            <button type="button" class="chat-voice-play" data-audio-play aria-label="Play voice message">
                                <i data-lucide="play" class="h-4 w-4"></i>
                            </button>
                            <span class="chat-voice-mini-wave" aria-hidden="true"><span></span><span></span><span></span><span></span><span></span></span>
                            <span class="chat-voice-label">Voice message</span>
                            <audio src="${escapeHtml(message.file_path)}" preload="metadata"></audio>
                        </div>`
                    : '';
                const file = !deleted && message.file_path && !fileIsAudio
                    ? `<a class="chat-file-link ${fileIsImage ? 'is-image' : ''}" href="${escapeHtml(message.file_path)}" target="_blank" rel="noopener">
                            ${fileIsImage ? `<img src="${escapeHtml(message.file_path)}" alt="${escapeHtml(message.file_name || 'Image attachment')}" onerror="this.remove(); this.parentElement?.classList.remove('is-image');">` : ''}
                            ${!fileIsImage ? '<i data-lucide="file" class="h-4 w-4"></i>' : ''}
                            <span>${escapeHtml(message.file_name || (fileIsImage ? 'Image attachment' : 'Attachment'))}</span>
                        </a>`
                    : '';
                const body = deleted
                    ? '<p class="chat-deleted-text"><i data-lucide="ban" class="h-4 w-4"></i><span>This message was deleted</span></p>'
                    : (message.body ? `<p>${escapeHtml(message.body)}</p>` : '');
                const pinned = Number(message.is_pinned) === 1 ? '<span class="chat-pin"><i data-lucide="pin" class="h-3 w-3"></i>Pinned</span>' : '';
                const seen = message.seen_at ? '<span class="chat-seen">Seen</span>' : '';
                const sender = !mine && chatState.active.type === 'group' ? `<strong>${escapeHtml(message.sender_name)}</strong>` : '';
                const canDeleteEveryone = chatState.user.role === 'admin' || mine;
                const menuOpen = chatState.openMessageMenuKey === key;
                return `
                    <article class="chat-message ${mine ? 'is-mine' : ''} ${deleted ? 'is-deleted' : ''} ${menuOpen ? 'has-open-menu' : ''}" data-message-id="${message.id}">
                        <div class="chat-bubble">
                            <div class="chat-message-menu ${menuOpen ? 'is-open' : ''}">
                                <button type="button" class="chat-message-menu-button" data-message-menu="${message.id}" aria-label="Message options" aria-expanded="${menuOpen ? 'true' : 'false'}">
                                    <i data-lucide="chevron-down" class="h-4 w-4"></i>
                                </button>
                                <div class="chat-message-dropdown" role="menu">
                                    <button type="button" role="menuitem" data-delete-message="${message.id}" data-scope="me">Delete for Me</button>
                                    ${canDeleteEveryone ? `<button type="button" role="menuitem" data-delete-message="${message.id}" data-scope="everyone">Delete for Everyone</button>` : ''}
                                </div>
                            </div>
                            <div class="chat-message-meta">
                                ${sender}
                                ${pinned}
                            </div>
                            ${body}
                            ${audioFile}
                            ${file}
                            <div class="chat-message-tools">
                                ${chatState.user.role === 'admin' ? `<button type="button" data-pin="${message.id}" data-pinned="${Number(message.is_pinned) === 1 ? '0' : '1'}">${Number(message.is_pinned) === 1 ? 'Unpin' : 'Pin'}</button>` : ''}
                            </div>
                            <div class="chat-message-footer">
                                <time>${escapeHtml(formatChatTime(message.created_at))}</time>
                                ${mine ? `<span class="chat-checks ${message.seen_at ? 'is-seen' : ''}">${message.seen_at ? '&#10003;&#10003;' : '&#10003;'}</span>` : seen}
                            </div>
                        </div>
                    </article>
                `;
            }).join('') || '<div class="chat-empty-state"><span>No messages yet.</span></div>';
            if (shouldScroll) messagesEl.scrollTop = messagesEl.scrollHeight;
            window.lucide?.createIcons();

            const last = visibleMessages[visibleMessages.length - 1];
            if (last) markSeen(last.id);
        }

        function openDeleteConfirm(messageId, scope) {
            chatState.pendingDelete = {
                messageId: Number(messageId),
                scope,
                key: messageKey(messageId),
            };
            if (deleteModalCopy) {
                deleteModalCopy.textContent = scope === 'everyone'
                    ? 'This message will be replaced with a deleted-message notice for everyone in this chat UI.'
                    : 'This message will be removed from your current chat view.';
            }
            deleteConfirmButton.textContent = scope === 'everyone' ? 'Delete for Everyone' : 'Delete for Me';
            deleteModal?.classList.remove('hidden');
            window.requestAnimationFrame(() => deleteModal?.classList.add('is-open'));
            closeMessageMenus();
        }

        function closeDeleteConfirm() {
            deleteModal?.classList.remove('is-open');
            window.setTimeout(() => deleteModal?.classList.add('hidden'), 180);
            chatState.pendingDelete = null;
        }

        function openClearConfirm() {
            if (clearModalCopy) {
                clearModalCopy.textContent = 'Are you sure you want to delete this chat history?';
            }
            clearModal?.classList.remove('hidden');
            window.requestAnimationFrame(() => clearModal?.classList.add('is-open'));
        }

        function setVoiceRecording(isRecording) {
            compose?.classList.toggle('is-recording', isRecording);
            bodyInput?.setAttribute('aria-hidden', isRecording ? 'true' : 'false');
            bodyInput?.toggleAttribute('disabled', isRecording);
            voiceButton?.classList.toggle('is-recording', isRecording);
            voiceRecorder?.classList.toggle('hidden', !isRecording);
            bodyInput?.classList.toggle('hidden', isRecording);
            voiceButton?.setAttribute('title', isRecording ? 'Stop recording' : 'Record voice message');
            voiceButton?.setAttribute('aria-label', isRecording ? 'Stop recording' : 'Record voice message');
            sendButton?.setAttribute('title', isRecording ? 'Send voice message' : 'Send');
            sendButton?.setAttribute('aria-label', isRecording ? 'Send voice message' : 'Send');
            const icon = voiceButton?.querySelector('i');
            if (icon) icon.setAttribute('data-lucide', isRecording ? 'square' : 'mic');
            window.lucide?.createIcons();
        }

        function formatVoiceTime(seconds) {
            const safeSeconds = Math.max(0, Number(seconds) || 0);
            return `${Math.floor(safeSeconds / 60)}:${String(safeSeconds % 60).padStart(2, '0')}`;
        }

        function startVoiceTimer() {
            clearInterval(chatState.voiceTimer);
            chatState.voiceStartedAt = Date.now();
            if (voiceTimerEl) voiceTimerEl.textContent = '0:00';
            chatState.voiceTimer = setInterval(() => {
                if (!voiceTimerEl) return;
                voiceTimerEl.textContent = formatVoiceTime(Math.floor((Date.now() - chatState.voiceStartedAt) / 1000));
            }, 250);
        }

        function stopVoiceTimer() {
            clearInterval(chatState.voiceTimer);
            chatState.voiceTimer = null;
        }

        function setRecordedVoiceFile(blob) {
            const extension = blob.type.includes('mp4') ? 'm4a' : 'webm';
            const file = new File([blob], `voice-message-${Date.now()}.${extension}`, { type: blob.type || 'audio/webm' });
            const transfer = new DataTransfer();
            transfer.items.add(file);
            fileInput.files = transfer.files;
            if (chatState.voicePreviewUrl) URL.revokeObjectURL(chatState.voicePreviewUrl);
            chatState.voicePreviewUrl = URL.createObjectURL(blob);
            if (chatState.attachmentPreviewUrl) URL.revokeObjectURL(chatState.attachmentPreviewUrl);
            chatState.attachmentPreviewUrl = '';
            filePreview.classList.remove('is-image-ready');
            filePreview.classList.add('is-voice-ready');
            filePreview.innerHTML = `
                <button type="button" class="chat-voice-ready-delete" data-voice-ready-delete title="Delete voice recording" aria-label="Delete voice recording">
                    <i data-lucide="trash-2" class="h-4 w-4"></i>
                </button>
                <span class="chat-voice-ready-icon"><i data-lucide="mic" class="h-4 w-4"></i></span>
                <button type="button" class="chat-voice-replay" data-voice-replay>
                    <i data-lucide="play" class="h-4 w-4"></i>
                    <span>Replay</span>
                </button>
                <audio src="${escapeHtml(chatState.voicePreviewUrl)}" data-voice-preview-audio></audio>
                <span class="chat-voice-ready-wave" aria-hidden="true"><span></span><span></span><span></span><span></span></span>
            `;
            filePreview.classList.remove('hidden');
            filePreview.querySelector('[data-voice-preview-audio]')?.load();
            window.lucide?.createIcons();
        }

        function clearPendingAttachment() {
            const previewAudio = filePreview.querySelector('[data-voice-preview-audio]');
            previewAudio?.pause();
            fileInput.value = '';
            chatState.pendingVoiceSend = false;
            filePreview.classList.add('hidden');
            filePreview.classList.remove('is-voice-ready', 'is-image-ready', 'is-replay-blocked');
            filePreview.innerHTML = '';
            if (chatState.voicePreviewUrl) URL.revokeObjectURL(chatState.voicePreviewUrl);
            chatState.voicePreviewUrl = '';
            if (chatState.attachmentPreviewUrl) URL.revokeObjectURL(chatState.attachmentPreviewUrl);
            chatState.attachmentPreviewUrl = '';
        }

        function stopVoiceRecording(discard = false) {
            chatState.discardVoice = discard;
            if (chatState.mediaRecorder?.state === 'recording') {
                chatState.mediaRecorder.stop();
                return;
            }
            if (discard) {
                chatState.pendingVoiceSend = false;
                chatState.voiceStream?.getTracks().forEach(track => track.stop());
                chatState.voiceStream = null;
                chatState.voiceChunks = [];
                stopVoiceTimer();
                setVoiceRecording(false);
                filePreview.classList.add('hidden');
            }
        }

        async function toggleVoiceRecording() {
            if (chatState.mediaRecorder?.state === 'recording') {
                stopVoiceRecording(false);
                return;
            }
            if (!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) {
                filePreview.textContent = 'Voice recording is not supported in this browser.';
                filePreview.classList.remove('hidden');
                return;
            }
            try {
                chatState.voiceChunks = [];
                chatState.voiceStream = await navigator.mediaDevices.getUserMedia({ audio: true });
                chatState.mediaRecorder = new MediaRecorder(chatState.voiceStream);
                chatState.mediaRecorder.addEventListener('dataavailable', event => {
                    if (event.data?.size) chatState.voiceChunks.push(event.data);
                });
                chatState.mediaRecorder.addEventListener('stop', () => {
                    const blob = new Blob(chatState.voiceChunks, { type: chatState.mediaRecorder.mimeType || 'audio/webm' });
                    chatState.voiceStream?.getTracks().forEach(track => track.stop());
                    chatState.voiceStream = null;
                    chatState.mediaRecorder = null;
                    stopVoiceTimer();
                    setVoiceRecording(false);
                    if (chatState.discardVoice) {
                        chatState.discardVoice = false;
                        chatState.pendingVoiceSend = false;
                        chatState.voiceChunks = [];
                        if (chatState.voicePreviewUrl) URL.revokeObjectURL(chatState.voicePreviewUrl);
                        chatState.voicePreviewUrl = '';
                        filePreview.classList.remove('is-voice-ready');
                        filePreview.innerHTML = '';
                        filePreview.classList.add('hidden');
                        return;
                    }
                    if (blob.size > 0) {
                        setRecordedVoiceFile(blob);
                    } else {
                        chatState.pendingVoiceSend = false;
                    }
                    if (chatState.pendingVoiceSend) {
                        chatState.pendingVoiceSend = false;
                        window.requestAnimationFrame(() => compose?.requestSubmit());
                    }
                });
                chatState.mediaRecorder.start();
                filePreview.classList.add('hidden');
                setVoiceRecording(true);
                startVoiceTimer();
            } catch (error) {
                setVoiceRecording(false);
                stopVoiceTimer();
                filePreview.textContent = 'Microphone permission is required for voice messages.';
                filePreview.classList.remove('hidden');
            }
        }

        function closeClearConfirm() {
            clearModal?.classList.remove('is-open');
            window.setTimeout(() => clearModal?.classList.add('hidden'), 180);
        }

        async function clearChatHistory(scope) {
            if (!chatState.active) return;
            try {
                const form = new FormData();
                form.append('type', chatState.active.type);
                form.append('id', String(chatState.active.id));
                form.append('scope', scope);
                await api('clear_chat', { method: 'POST', body: form });
                chatState.socket?.emit('message:new', { room: roomName(chatState.active.type, chatState.active.id) });
                closeClearConfirm();
                openChat(chatState.active.type, chatState.active.id);
                await bootstrap();
            } catch (error) {
                if (clearModalCopy) clearModalCopy.textContent = error.message || 'Unable to delete this chat right now.';
            }
        }

        async function applyPendingDelete() {
            if (!chatState.pendingDelete) return;
            const { messageId, scope, key } = chatState.pendingDelete;
            try {
                const form = new FormData();
                form.append('type', chatState.active.type);
                form.append('message_id', String(messageId));
                form.append('scope', scope);
                const payload = await api('delete_message', { method: 'POST', body: form });
                const messageEl = messagesEl.querySelector(`[data-message-id="${messageId}"]`);
                if (scope === 'everyone') {
                    chatState.deletedMessageKeys.add(key);
                    messageEl?.classList.add('is-replacing');
                } else {
                    chatState.hiddenMessageKeys.add(key);
                    messageEl?.classList.add('is-deleting');
                }
                closeDeleteConfirm();
                chatState.socket?.emit('message:new', { room: payload.room || roomName(chatState.active.type, chatState.active.id) });
                const refreshed = await api(`messages&type=${chatState.active.type}&id=${chatState.active.id}`);
                renderMessages(refreshed.messages, { scroll: false });
                await bootstrap();
            } catch (error) {
                if (deleteModalCopy) deleteModalCopy.textContent = error.message || 'Unable to delete this message right now.';
            }
        }

        async function openChat(type, id) {
            const source = type === 'group' ? chatState.groups : chatState.personal;
            const row = source.find(item => Number(item.id) === Number(id));
            chatState.active = { type, id: Number(id), title: type === 'group' ? row?.group_name : row?.name };
            document.body.classList.add('has-active-chat');
            qs('#chat-room-title').textContent = chatState.active.title || 'Chat';
            chatState.activeMeta = type === 'group' ? 'Project group' : 'Personal chat with admin';
            qs('#chat-room-meta').textContent = chatState.activeMeta;
            qs('#chat-members-button').classList.toggle('hidden', !(type === 'group' && chatState.user.role === 'admin'));
            qs('#chat-clear-button')?.classList.remove('hidden');
            renderLists();
            const payload = await api(`messages&type=${type}&id=${id}`);
            renderMessages(payload.messages);
            chatState.socket?.emit('room:join', { room: roomName(type, id) });
        }

        async function markSeen(lastMessageId) {
            if (!chatState.active) return;
            const form = new FormData();
            form.append('type', chatState.active.type);
            form.append('id', String(chatState.active.id));
            form.append('last_message_id', String(lastMessageId));
            await api('seen', { method: 'POST', body: form }).catch(() => {});
            const source = chatState.active.type === 'group' ? chatState.groups : chatState.personal;
            const item = source.find(row => Number(row.id) === Number(chatState.active.id));
            if (item) item.unread_count = 0;
            renderLists();
            chatState.socket?.emit('message:seen', { room: roomName(chatState.active.type, chatState.active.id), lastMessageId });
        }

        async function sendMessage(event) {
            event.preventDefault();
            if (!chatState.active) return;
            if (chatState.mediaRecorder?.state === 'recording') {
                chatState.pendingVoiceSend = true;
                stopVoiceRecording(false);
                return;
            }
            const form = new FormData(compose);
            form.append('type', chatState.active.type);
            form.append('id', String(chatState.active.id));
            if (chatState.replyTo) form.append('parent_message_id', String(chatState.replyTo));
            if (fileInput.files[0]) form.set('file', fileInput.files[0]);
            const payload = await api('send', { method: 'POST', body: form });
            bodyInput.value = '';
            fileInput.value = '';
            filePreview.classList.add('hidden');
            filePreview.classList.remove('is-voice-ready');
            filePreview.classList.remove('is-image-ready');
            filePreview.innerHTML = '';
            if (chatState.voicePreviewUrl) URL.revokeObjectURL(chatState.voicePreviewUrl);
            chatState.voicePreviewUrl = '';
            if (chatState.attachmentPreviewUrl) URL.revokeObjectURL(chatState.attachmentPreviewUrl);
            chatState.attachmentPreviewUrl = '';
            stopVoiceRecording(true);
            replyPreview.classList.add('hidden');
            chatState.replyTo = null;
            chatState.socket?.emit('message:new', { room: roomName(chatState.active.type, chatState.active.id), message: payload.message });
            const refreshed = await api(`messages&type=${chatState.active.type}&id=${chatState.active.id}`);
            renderMessages(refreshed.messages);
            await bootstrap();
        }

        async function bootstrap() {
            const payload = await api('bootstrap');
            Object.assign(chatState, {
                user: payload.user,
                groups: payload.groups,
                personal: payload.personal_chats,
                employees: payload.employees || [],
            });
            renderProfileHeader();
            renderEmployees();
            renderLists();
            notifyParentUnread();
            await connectSocket();
        }

        async function openInitialChat() {
            if (initialChat.type === 'personal' && initialChat.employeeId > 0) {
                const personalChat = chatState.personal.find(chat => Number(chat.employee_id) === Number(initialChat.employeeId));
                if (personalChat) {
                    await openChat('personal', personalChat.id);
                }
                return;
            }

            if (initialChat.projectId > 0) {
                const groupChat = chatState.groups.find(group => Number(group.project_id) === Number(initialChat.projectId));
                if (groupChat) {
                    await openChat('group', groupChat.id);
                }
            }
        }

        async function connectSocket() {
            if (chatState.socket) {
                chatState.groups.forEach(group => chatState.socket.emit('room:join', { room: roomName('group', group.id) }));
                chatState.personal.forEach(chat => chatState.socket.emit('room:join', { room: roomName('personal', chat.id) }));
                return;
            }

            try {
                const { token } = await api('realtime_token', { method: 'POST' });
                chatState.socket = window.io?.('http://localhost:3001', { auth: { token } });
                if (!chatState.socket) throw new Error('Socket.io client unavailable');
                chatState.socket.on('connect', () => {
                    connectionEl.textContent = 'Online';
                    presenceEl?.classList.add('is-online');
                });
                chatState.socket.on('disconnect', () => {
                    connectionEl.textContent = 'Offline';
                    presenceEl?.classList.remove('is-online');
                });
                chatState.socket.on('message:new', async payload => {
                    if (chatState.active && payload.room === roomName(chatState.active.type, chatState.active.id)) {
                        const refreshed = await api(`messages&type=${chatState.active.type}&id=${chatState.active.id}`);
                        renderMessages(refreshed.messages);
                        await bootstrap();
                    } else {
                        await bootstrap();
                    }
                });
                chatState.socket.on('typing', payload => {
                    if (!chatState.active || payload.room !== roomName(chatState.active.type, chatState.active.id) || payload.userId === chatState.user.id) return;
                    qs('#chat-room-meta').textContent = `${payload.name} is typing...`;
                    qs('#chat-room-meta').classList.add('is-typing');
                    clearTimeout(chatState.typingTimer);
                    chatState.typingTimer = setTimeout(() => {
                        qs('#chat-room-meta').textContent = chatState.activeMeta || '';
                        qs('#chat-room-meta').classList.remove('is-typing');
                    }, 1400);
                });
                chatState.groups.forEach(group => chatState.socket.emit('room:join', { room: roomName('group', group.id) }));
                chatState.personal.forEach(chat => chatState.socket.emit('room:join', { room: roomName('personal', chat.id) }));
            } catch (error) {
                connectionEl.textContent = 'Realtime unavailable';
            }
        }

        document.addEventListener('click', async event => {
            const audioButton = event.target.closest('[data-audio-play]');
            if (audioButton) {
                const audioWrap = audioButton.closest('.chat-voice-message');
                const audio = audioWrap?.querySelector('audio');
                const icon = audioButton.querySelector('i');
                if (!audio) return;
                document.querySelectorAll('.chat-voice-message audio').forEach(otherAudio => {
                    if (otherAudio !== audio) {
                        otherAudio.pause();
                        otherAudio.closest('.chat-voice-message')?.classList.remove('is-playing');
                    }
                });
                if (audio.paused) {
                    await audio.play().catch(() => {});
                    audioWrap?.classList.add('is-playing');
                    if (icon) icon.setAttribute('data-lucide', 'pause');
                    audio.onended = () => {
                        audioWrap?.classList.remove('is-playing');
                        if (icon) {
                            icon.setAttribute('data-lucide', 'play');
                            window.lucide?.createIcons();
                        }
                    };
                } else {
                    audio.pause();
                    audioWrap?.classList.remove('is-playing');
                    if (icon) icon.setAttribute('data-lucide', 'play');
                }
                window.lucide?.createIcons();
                return;
            }

            const openButton = event.target.closest('[data-open-chat]');
            if (openButton) {
                openChat(openButton.dataset.openChat, openButton.dataset.id).catch(error => alert(error.message));
            }

            const menuButton = event.target.closest('[data-message-menu]');
            if (menuButton && chatState.active) {
                const key = messageKey(menuButton.dataset.messageMenu);
                if (chatState.openMessageMenuKey === key) {
                    closeMessageMenus();
                    return;
                }
                closeMessageMenus();
                chatState.openMessageMenuKey = key;
                const menu = menuButton.closest('.chat-message-menu');
                menuButton.closest('.chat-message')?.classList.add('has-open-menu');
                menu?.classList.add('is-open');
                menuButton.setAttribute('aria-expanded', 'true');
                return;
            }

            const pinButton = event.target.closest('[data-pin]');
            if (pinButton && chatState.active) {
                const form = new FormData();
                form.append('type', chatState.active.type);
                form.append('message_id', pinButton.dataset.pin);
                form.append('pinned', pinButton.dataset.pinned);
                await api('pin', { method: 'POST', body: form });
                openChat(chatState.active.type, chatState.active.id);
            }

            const deleteButton = event.target.closest('[data-delete-message]');
            if (deleteButton && chatState.active) {
                const scope = deleteButton.dataset.scope || 'me';
                openDeleteConfirm(deleteButton.dataset.deleteMessage, scope);
                return;
            }

            if (!event.target.closest('.chat-message-menu')) {
                closeMessageMenus();
            }
        });

        deleteConfirmButton?.addEventListener('click', applyPendingDelete);
        document.querySelectorAll('[data-delete-cancel]').forEach(button => {
            button.addEventListener('click', closeDeleteConfirm);
        });
        deleteModal?.addEventListener('click', event => {
            if (event.target === deleteModal) closeDeleteConfirm();
        });
        document.querySelectorAll('[data-clear-cancel]').forEach(button => {
            button.addEventListener('click', closeClearConfirm);
        });
        clearModal?.addEventListener('click', event => {
            if (event.target === clearModal) closeClearConfirm();
        });
        document.querySelectorAll('[data-clear-scope]').forEach(button => {
            button.addEventListener('click', () => {
                clearChatHistory(button.dataset.clearScope || 'me');
            });
        });

        qs('#chat-search-input').addEventListener('input', renderLists);
        qs('#chat-back-button')?.addEventListener('click', () => {
            document.body.classList.remove('has-active-chat');
            qs('#chat-member-panel')?.classList.add('hidden');
            qs('#chat-clear-button')?.classList.add('hidden');
        });
        qs('#chat-clear-button')?.addEventListener('click', async () => {
            if (!chatState.active) return;
            openClearConfirm();
        });
        qs('#chat-message-search-input').addEventListener('input', async event => {
            if (!chatState.active) return;
            const q = encodeURIComponent(event.target.value.trim());
            const payload = await api(`messages&type=${chatState.active.type}&id=${chatState.active.id}&q=${q}`);
            renderMessages(payload.messages);
        });
        qs('#chat-file-button').addEventListener('click', () => fileInput.click());
        voiceButton?.addEventListener('click', toggleVoiceRecording);
        qs('[data-voice-stop]')?.addEventListener('click', () => stopVoiceRecording(false));
        qs('[data-voice-delete]')?.addEventListener('click', () => stopVoiceRecording(true));
        filePreview.addEventListener('click', event => {
            const attachmentRemoveButton = event.target.closest('[data-attachment-remove]');
            if (attachmentRemoveButton) {
                clearPendingAttachment();
                return;
            }
            const deleteButton = event.target.closest('[data-voice-ready-delete]');
            if (deleteButton) {
                clearPendingAttachment();
                return;
            }
            const replayButton = event.target.closest('[data-voice-replay]');
            if (!replayButton) return;
            const audio = filePreview.querySelector('[data-voice-preview-audio]');
            if (!audio) return;
            const icon = replayButton.querySelector('i');
            if (!audio.paused) {
                audio.pause();
                audio.currentTime = 0;
                if (icon) icon.setAttribute('data-lucide', 'play');
                replayButton.querySelector('span').textContent = 'Replay';
                window.lucide?.createIcons();
                return;
            }
            audio.currentTime = 0;
            audio.play().then(() => {
                if (icon) icon.setAttribute('data-lucide', 'pause');
                replayButton.querySelector('span').textContent = 'Pause';
                window.lucide?.createIcons();
            }).catch(error => {
                filePreview.classList.add('is-replay-blocked');
                replayButton.querySelector('span').textContent = 'Tap again';
            });
            audio.onended = () => {
                if (icon) icon.setAttribute('data-lucide', 'play');
                replayButton.querySelector('span').textContent = 'Replay';
                window.lucide?.createIcons();
            };
        });
        fileInput.addEventListener('change', () => {
            if (!fileInput.files[0]) return;
            if (chatState.attachmentPreviewUrl) URL.revokeObjectURL(chatState.attachmentPreviewUrl);
            chatState.attachmentPreviewUrl = '';
            filePreview.classList.remove('is-voice-ready');
            filePreview.classList.remove('is-image-ready');
            filePreview.innerHTML = '';
            const file = fileInput.files[0];
            if (file.type.startsWith('image/')) {
                chatState.attachmentPreviewUrl = URL.createObjectURL(file);
                filePreview.classList.add('is-image-ready');
                filePreview.innerHTML = `
                    <button type="button" class="chat-attachment-remove" data-attachment-remove title="Remove attachment" aria-label="Remove attachment">
                        <i data-lucide="x" class="h-4 w-4"></i>
                    </button>
                    <img src="${escapeHtml(chatState.attachmentPreviewUrl)}" alt="">
                `;
            } else {
                filePreview.innerHTML = `
                    <span class="chat-attachment-name">${escapeHtml(file.name)}</span>
                    <button type="button" class="chat-attachment-remove" data-attachment-remove title="Remove attachment" aria-label="Remove attachment">
                        <i data-lucide="x" class="h-4 w-4"></i>
                    </button>
                `;
            }
            filePreview.classList.remove('hidden');
            window.lucide?.createIcons();
        });
        bodyInput.addEventListener('input', () => {
            if (chatState.active) {
                chatState.socket?.emit('typing', { room: roomName(chatState.active.type, chatState.active.id) });
            }
        });
        compose.addEventListener('submit', event => sendMessage(event).catch(error => alert(error.message)));
        qs('#chat-new-button')?.addEventListener('click', () => {
            renderEmployees();
            newChatModal?.classList.remove('hidden');
            employeeSearch?.focus();
        });
        qs('[data-close-new-chat]')?.addEventListener('click', () => newChatModal?.classList.add('hidden'));
        newChatModal?.addEventListener('click', event => {
            if (event.target === newChatModal) newChatModal.classList.add('hidden');
        });
        employeeSearch?.addEventListener('input', renderEmployees);
        employeeList?.addEventListener('click', async event => {
            const employeeButton = event.target.closest('[data-start-employee]');
            if (!employeeButton) return;
            const form = new FormData();
            form.append('employee_id', employeeButton.dataset.startEmployee);
            const payload = await api('create_personal', { method: 'POST', body: form });
            await bootstrap();
            openChat('personal', payload.chat_id);
            newChatModal?.classList.add('hidden');
        });
        qs('#chat-members-button').addEventListener('click', async () => {
            if (!chatState.active || chatState.active.type !== 'group') return;
            const payload = await api(`members&group_id=${chatState.active.id}`);
            const projectName = payload.members[0]?.project_name || chatState.active.title || 'Project group';
            qs('#chat-member-summary').textContent = `${projectName} - ${payload.members.length} members`;
            qs('#chat-member-list').innerHTML = payload.members.map(member => `
                <div class="chat-member-row">
                    <span class="chat-member-avatar">${member.avatar ? `<img src="${escapeHtml(member.avatar)}" alt="">` : escapeHtml(initialsFromName(member.name))}</span>
                    <span class="chat-member-copy">
                        <strong>${escapeHtml(member.name)}</strong>
                        <small>${escapeHtml(member.project_role || (member.member_role === 'admin' ? 'Admin' : 'Member'))}${member.status === 'removed' ? ' - removed' : ''}</small>
                    </span>
                </div>
            `).join('');
            qs('#chat-member-panel').classList.remove('hidden');
        });
        qs('[data-close-members]').addEventListener('click', () => qs('#chat-member-panel').classList.add('hidden'));
        embeddedCloseButton?.addEventListener('click', () => {
            window.parent?.postMessage({ type: 'admin-chat-close' }, window.location.origin);
        });

        wireForcedScroll();
        bootstrap().then(openInitialChat).catch(error => {
            connectionEl.textContent = 'Chat failed';
            alert(error.message);
        });
        window.lucide?.createIcons();
    </script>
</body>
</html>

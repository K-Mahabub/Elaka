/* Elaka chat (private and group): sends messages without reloading and polls for new ones every few seconds. */
(function () {
    'use strict';

    const box = document.getElementById('chat-messages');
    if (!box) return;

    const form = document.getElementById('chat-form');
    const input = form ? form.querySelector('textarea') : null;
    const errorEl = document.getElementById('chat-error');
    const seenEl = document.getElementById('chat-seen');
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const withId = box.dataset.with;
    const groupId = box.dataset.group;
    const target = groupId ? ['group', groupId] : ['with', withId];
    let seenBy = null; // groups: { id: my last message id, names: [...] }
    if (groupId && seenEl) {
        const mine = box.querySelectorAll('.msg.mine');
        seenBy = { id: mine.length ? +mine[mine.length - 1].dataset.id : 0, names: JSON.parse(seenEl.dataset.seenBy || '[]') };
    }
    let lastId = +box.dataset.last || 0;
    let seenId = +box.dataset.seen || 0;
    let firstId = +box.dataset.first || 0;
    const canReact = box.dataset.canReact === '1';
    const EMOJI = { like: '👍', love: '❤️', haha: '😆', wow: '😮', sad: '😢', angry: '😡' };
    let picker = null;
    let busy = false;

    const scrollDown = () => { box.scrollTop = box.scrollHeight; };
    const nearBottom = () => box.scrollHeight - box.scrollTop - box.clientHeight < 120;

    function lastDay() {
        const days = box.querySelectorAll('.chat-day');
        return days.length ? days[days.length - 1].dataset.day : null;
    }

    function append(m) {
        if (m.id <= lastId || box.querySelector('.msg[data-id="' + m.id + '"]')) return;
        const hint = box.querySelector('.chat-hint');
        if (hint) hint.remove();
        if (m.day !== lastDay()) {
            const d = document.createElement('div');
            d.className = 'chat-day';
            d.dataset.day = m.day;
            d.textContent = m.day;
            box.appendChild(d);
        }
        if (m.system) {
            const line = document.createElement('div');
            line.className = 'msg msg-system';
            line.dataset.id = m.id;
            const span = document.createElement('span');
            span.textContent = m.body;
            line.appendChild(span);
            box.appendChild(line);
            lastId = m.id;
            if (!firstId) firstId = m.id;
            return;
        }
        // Group chats: name above the first of someone's messages in a row.
        const prev = box.lastElementChild;
        if (groupId && !m.mine && !(prev && prev.classList.contains('msg') && +prev.dataset.sender === m.sender_id)) {
            const who = document.createElement('div');
            who.className = 'msg-sender';
            who.textContent = m.sender || 'Former member';
            box.appendChild(who);
        }
        const row = document.createElement('div');
        row.className = 'msg' + (m.mine ? ' mine' : '');
        row.dataset.id = m.id;
        row.dataset.sender = m.sender_id ?? '';
        const body = document.createElement('div');
        body.className = 'msg-body';
        const bubble = document.createElement('div');
        bubble.className = 'msg-bubble';
        bubble.title = m.time;
        bubble.textContent = m.body; // white-space: pre-wrap keeps line breaks
        const reacts = document.createElement('div');
        reacts.className = 'msg-reacts';
        body.append(bubble, reacts);
        row.appendChild(body);
        if (canReact) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'msg-react-btn';
            btn.title = 'React';
            btn.setAttribute('aria-label', 'React');
            btn.textContent = '☺';
            row.appendChild(btn);
        }
        box.appendChild(row);
        lastId = m.id;
        if (!firstId) firstId = m.id;
    }

    /* ---------- reactions ---------- */

    function renderReactions(map) {
        box.querySelectorAll('.msg').forEach((row) => {
            const holder = row.querySelector('.msg-reacts');
            if (!holder) return;
            const list = map[row.dataset.id] || [];
            holder.textContent = '';
            list.forEach((r) => {
                const chip = document.createElement('span');
                chip.className = 'msg-react' + (r.mine ? ' mine' : '');
                chip.title = r.emoji;
                chip.textContent = r.char;
                if (r.count > 1) {
                    const b = document.createElement('b');
                    b.textContent = r.count;
                    chip.appendChild(b);
                }
                holder.appendChild(chip);
            });
        });
    }

    function closePicker() {
        if (picker) picker.remove();
        picker = null;
    }

    async function react(msgId, emoji) {
        closePicker();
        const fd = new FormData();
        fd.append('action', 'react');
        fd.append(target[0], target[1]);
        fd.append('after', lastId);
        fd.append('first', firstId);
        fd.append('msg_id', msgId);
        fd.append('emoji', emoji);
        try {
            const res = await fetch('messages_api.php', {
                method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf },
            });
            const data = await res.json();
            if (data.error) showError(data.error);
            handle(data);
        } catch (e) {
            showError('Could not react. Check your connection.');
        }
    }

    function openPicker(row) {
        closePicker();
        picker = document.createElement('div');
        picker.className = 'react-picker';
        Object.entries(EMOJI).forEach(([name, ch]) => {
            const b = document.createElement('button');
            b.type = 'button';
            b.title = name;
            b.textContent = ch;
            b.addEventListener('click', () => react(row.dataset.id, name));
            picker.appendChild(b);
        });
        row.appendChild(picker);
    }

    box.addEventListener('click', (ev) => {
        const btn = ev.target.closest('.msg-react-btn');
        if (btn) {
            const row = btn.closest('.msg');
            if (picker && picker.parentNode === row) closePicker(); else openPicker(row);
            return;
        }
        // Tapping your own reaction chip removes it.
        const chip = ev.target.closest('.msg-react.mine');
        if (chip && canReact) {
            react(chip.closest('.msg').dataset.id, chip.title);
            return;
        }
        if (!ev.target.closest('.react-picker')) closePicker();
    });
    // Double-click / double-tap a message to ❤️ it.
    box.addEventListener('dblclick', (ev) => {
        const bubble = ev.target.closest('.msg-bubble');
        if (bubble && canReact) react(bubble.closest('.msg').dataset.id, 'love');
    });
    document.addEventListener('keydown', (ev) => { if (ev.key === 'Escape') closePicker(); });

    function updateSeen() {
        if (!seenEl) return;
        const rows = box.querySelectorAll('.msg:not(.msg-system)');
        const last = rows[rows.length - 1];
        const mineLast = last && last.classList.contains('mine');
        if (groupId) {
            const names = seenBy && mineLast && +last.dataset.id <= seenBy.id ? seenBy.names : [];
            seenEl.textContent = names.length ? 'Seen by ' + (names.length > 3 ? names.slice(0, 3).join(', ') + ' +' + (names.length - 3) : names.join(', ')) : '';
            seenEl.hidden = !names.length;
            return;
        }
        seenEl.hidden = !(mineLast && +last.dataset.id <= seenId);
    }

    // Groups: show / update / remove the "call in progress — Join" banner.
    function updateCallBanner(call) {
        let banner = document.querySelector('.call-banner');
        if (!call) { if (banner) banner.remove(); return; }
        if (!banner) {
            banner = document.createElement('a');
            banner.className = 'call-banner';
            const text = document.createElement('span');
            const join = document.createElement('span');
            join.className = 'btn btn-sm btn-green';
            join.textContent = 'Join';
            banner.append(text, join);
            box.parentNode.insertBefore(banner, box);
        }
        banner.href = 'call.php?id=' + call.id;
        banner.querySelector('span').textContent = (call.kind === 'video' ? '🎥 Video' : '📞 Audio') + ' call in progress · '
            + call.people + (call.people === 1 ? ' person' : ' people');
    }

    function updateBadge(unread) {
        const badge = document.querySelector('[data-chat-badge]');
        if (!badge) return;
        badge.textContent = unread > 99 ? '99+' : unread;
        badge.hidden = !unread;
    }

    function showError(msg) {
        if (!errorEl) return;
        errorEl.textContent = msg || '';
        errorEl.hidden = !msg;
    }

    function handle(data) {
        const stick = nearBottom();
        (data.messages || []).forEach(append);
        if (typeof data.seen === 'number') seenId = data.seen;
        if (data.seen_by) seenBy = data.seen_by;
        if (groupId && 'call' in data) updateCallBanner(data.call);
        updateSeen();
        if (typeof data.unread === 'number') updateBadge(data.unread);
        if (data.reactions) renderReactions(data.reactions);
        if (stick || (data.messages || []).some((m) => m.mine)) scrollDown();
    }

    async function poll() {
        if (busy || document.hidden) return;
        busy = true;
        try {
            const res = await fetch('messages_api.php?' + target[0] + '=' + target[1] + '&after=' + lastId + '&first=' + firstId, { credentials: 'same-origin' });
            if (res.status === 403) { location.href = 'messages.php'; return; } // removed from the group
            if (res.ok) handle(await res.json());
        } catch (e) { /* offline: try again next tick */ }
        busy = false;
    }

    if (form && input) {
        form.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const body = input.value.trim();
            if (!body) return;
            const fd = new FormData();
            fd.append(target[0], target[1]);
            fd.append('after', lastId);
            fd.append('first', firstId);
            fd.append('body', body);
            input.value = '';
            input.style.height = '';
            showError('');
            try {
                const res = await fetch('messages_api.php', {
                    method: 'POST', body: fd, credentials: 'same-origin',
                    headers: { 'X-CSRF-Token': csrf },
                });
                const data = await res.json().catch(() => ({ error: 'Could not send. Refresh the page and try again.' }));
                if (data.error) {
                    showError(data.error);
                    input.value = body;
                }
                handle(data);
            } catch (e) {
                showError('Could not send. Check your connection.');
                input.value = body;
            }
            input.focus();
        });

        // Enter sends, Shift+Enter adds a new line; the box grows with its text.
        input.addEventListener('keydown', (ev) => {
            if (ev.key === 'Enter' && !ev.shiftKey && !ev.isComposing) {
                ev.preventDefault();
                form.requestSubmit();
            }
        });
        input.addEventListener('input', () => {
            input.style.height = '';
            input.style.height = Math.min(input.scrollHeight, 140) + 'px';
        });
        input.focus();
    }

    updateSeen();
    scrollDown();
    setInterval(poll, 3000);
    document.addEventListener('visibilitychange', poll);
})();

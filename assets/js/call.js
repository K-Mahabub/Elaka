/*
 * Elaka calls: WebRTC audio/video for 2–8 people. Every joined person keeps one connection to every other
 * ("mesh"). Signalling (offer / answer / ICE) goes through call_api.php, polled every second.
 * Rule that avoids both sides offering at once: whoever joined LATER sends the offer.
 */
(function () {
    'use strict';

    const screen = document.getElementById('call-screen');
    if (!screen) return;

    const cfg = JSON.parse(screen.dataset.call);
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const meId = cfg.me.id;
    const $ = (id) => document.getElementById(id);
    const grid = $('call-grid');
    const statusEl = $('call-status');
    const titleEl = $('call-title');
    const hintEl = $('call-hint');
    const muteBtn = $('call-mute');
    const camBtn = $('call-cam');
    const addBtn = $('call-add');
    const hangBtn = $('call-hangup');
    const invitePanel = $('call-invite');
    const inviteList = $('call-invite-list');
    const inviteMsg = $('call-invite-msg');
    const myTile = grid.querySelector('.call-tile.me');

    const NO_RELAY = 'Calls between different networks (mobile data, university Wi-Fi) need the Elaka relay server. '
        + 'Ask the site admin to start turn/turn_server.py and set it up in config.php (turn).';

    let callId = cfg.id;
    let stream = null;
    let lastSignal = 0;
    let pollTimer = null;
    let polling = false;
    let finished = false;
    let connectedAt = 0;
    let clockTimer = null;
    let myJoinedAt = null;
    let everConnected = false;
    let sendChain = Promise.resolve();
    const peers = new Map(); // userId -> { pc, pendingIce, joinedAt, state, slowTimer }
    const tiles = new Map(); // userId -> tile element (connected people and people being rung)

    const setStatus = (t) => { statusEl.textContent = t; };
    const setHint = (t) => { hintEl.textContent = t || ''; hintEl.hidden = !t; };

    function post(action, data) {
        const fd = new FormData();
        fd.append('action', action);
        fd.append('csrf', csrf);
        Object.entries(data || {}).forEach(([k, v]) => {
            if (Array.isArray(v)) v.forEach((x) => fd.append(k + '[]', x)); else fd.append(k, v);
        });
        return fetch('call_api.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then((r) => r.json().catch(() => ({ error: 'Server error.' })));
    }

    // Signals are sent one at a time so each person receives them in order (offer before its ICE candidates).
    function sendSignal(to, type, payload) {
        sendChain = sendChain.then(() => post('signal', { id: callId, to, type, payload: JSON.stringify(payload) })).catch(() => {});
    }

    /* ---------- tiles ---------- */

    function avatarEl(name) {
        let h = 0;
        for (const ch of name) h = (h * 31 + ch.codePointAt(0)) % 360;
        const s = document.createElement('span');
        s.className = 'avatar avatar-lg';
        s.style.setProperty('--hue', h);
        s.textContent = (name.trim()[0] || '?').toUpperCase();
        return s;
    }

    function tileFor(person) {
        let tile = tiles.get(person.id);
        if (!tile) {
            tile = document.createElement('div');
            tile.className = 'call-tile';
            tile.dataset.user = person.id;
            const video = document.createElement('video');
            video.autoplay = true;
            video.playsInline = true;
            const av = document.createElement('span');
            av.className = 'call-tile-avatar';
            av.appendChild(avatarEl(person.name));
            const name = document.createElement('span');
            name.className = 'call-tile-name';
            name.textContent = person.name;
            const state = document.createElement('span');
            state.className = 'call-tile-state';
            tile.append(video, av, name, state);
            grid.appendChild(tile);
            tiles.set(person.id, tile);
            layout();
        }
        return tile;
    }

    function tileState(id, text) {
        const t = tiles.get(id);
        if (t) t.querySelector('.call-tile-state').textContent = text || '';
    }

    function removeTile(id) {
        const t = tiles.get(id);
        if (t) t.remove();
        tiles.delete(id);
        layout();
    }

    function layout() {
        grid.dataset.count = String(grid.children.length);
    }

    /* ---------- peer connections ---------- */

    function closePeer(id) {
        const p = peers.get(id);
        if (!p) return;
        clearTimeout(p.slowTimer);
        p.pc.close();
        peers.delete(id);
    }

    function makePeer(person) {
        closePeer(person.id);
        const pc = new RTCPeerConnection({ iceServers: cfg.ice });
        const p = { pc, pendingIce: [], joinedAt: person.joined_at, state: 'new', slowTimer: null };
        peers.set(person.id, p);
        stream.getTracks().forEach((t) => pc.addTrack(t, stream));
        const tile = tileFor(person);
        tileState(person.id, 'Connecting…');

        pc.onicecandidate = (ev) => { if (ev.candidate) sendSignal(person.id, 'ice', ev.candidate.toJSON()); };
        pc.ontrack = (ev) => {
            const video = tile.querySelector('video');
            if (video.srcObject !== ev.streams[0]) video.srcObject = ev.streams[0];
            if (ev.track.kind === 'video') {
                const show = () => tile.classList.toggle('has-video', !ev.track.muted);
                ev.track.onmute = show;
                ev.track.onunmute = show;
                show();
            }
        };
        pc.onconnectionstatechange = () => {
            if (peers.get(person.id) !== p) return; // an old connection that was replaced
            p.state = pc.connectionState;
            console.info('[call] connection to', person.name + ':', pc.connectionState);
            if (pc.connectionState === 'connected') {
                clearTimeout(p.slowTimer);
                tileState(person.id, '');
                everConnected = true;
                if (!connectedAt) startClock();
                if (![...peers.values()].some((x) => x.state !== 'connected')) setHint('');
            } else if (pc.connectionState === 'failed') {
                tileState(person.id, 'Could not connect');
                if (!cfg.turn) setHint(NO_RELAY);
            } else if (pc.connectionState === 'disconnected') {
                tileState(person.id, 'Reconnecting…');
            }
        };
        // Direct connections come up within seconds; if not, explain (the relay is what's missing).
        p.slowTimer = setTimeout(() => {
            if (p.state !== 'connected' && peers.get(person.id) === p) {
                tileState(person.id, 'Still connecting…');
                if (!cfg.turn) setHint(NO_RELAY);
            }
        }, 12000);
        return p;
    }

    async function sendOffer(person) {
        const p = makePeer(person);
        const offer = await p.pc.createOffer();
        await p.pc.setLocalDescription(offer);
        sendSignal(person.id, 'offer', { type: offer.type, sdp: offer.sdp });
    }

    async function addIce(p, c) {
        if (!p.pc.remoteDescription) { p.pendingIce.push(c); return; }
        try { await p.pc.addIceCandidate(c); } catch (e) { /* ignore bad candidates */ }
    }

    async function handleSignal(s, peopleById) {
        const data = JSON.parse(s.payload);
        const person = peopleById.get(s.from);
        if (!person || person.status !== 'joined') return;
        let p = peers.get(s.from);
        if (s.type === 'offer') {
            // A fresh offer (they joined, or re-joined): start a clean connection for it.
            p = makePeer(person);
            await p.pc.setRemoteDescription(data);
            const answer = await p.pc.createAnswer();
            await p.pc.setLocalDescription(answer);
            sendSignal(s.from, 'answer', { type: answer.type, sdp: answer.sdp });
        } else if (s.type === 'answer' && p && !p.pc.remoteDescription) {
            await p.pc.setRemoteDescription(data);
        } else if (s.type === 'ice' && p) {
            await addIce(p, data);
            return;
        } else {
            return;
        }
        while (p.pendingIce.length) await addIce(p, p.pendingIce.shift());
    }

    // Order people by when they joined (then id); the later one offers.
    const joinKey = (joinedAt, id) => (joinedAt || '9999') + '#' + String(id).padStart(10, '0');

    function syncPeople(people) {
        const byId = new Map(people.map((x) => [x.id, x]));
        const me = byId.get(meId);
        myJoinedAt = me ? me.joined_at : myJoinedAt;

        for (const person of people) {
            if (person.id === meId) continue;
            if (person.status === 'ringing') {
                if (!peers.has(person.id)) {
                    tileFor(person);
                    tileState(person.id, 'Ringing…');
                }
                continue;
            }
            const p = peers.get(person.id);
            if (p && p.joinedAt !== person.joined_at) closePeer(person.id); // they left and came back
            if (!peers.has(person.id) && joinKey(myJoinedAt, meId) > joinKey(person.joined_at, person.id)) {
                sendOffer(person); // I joined after them: I call them
            } else if (!peers.has(person.id)) {
                tileFor(person);
                tileState(person.id, 'Connecting…'); // their offer is on its way
            }
        }
        // Anyone who left or stopped ringing disappears.
        for (const id of [...tiles.keys()]) {
            if (!byId.has(id)) {
                closePeer(id);
                removeTile(id);
            }
        }
        return byId;
    }

    /* ---------- status / clock ---------- */

    function startClock() {
        connectedAt = Date.now();
        screen.classList.add('connected');
        clockTimer = setInterval(updateStatus, 1000);
        updateStatus();
    }

    function updateStatus() {
        const states = [...tiles.values()].map((t) => t.querySelector('.call-tile-state').textContent);
        const ringing = states.filter((s) => s === 'Ringing…').length;
        if (!connectedAt) {
            setStatus(states.length && ringing === states.length ? 'Ringing…' : 'Connecting…');
            return;
        }
        const s = Math.floor((Date.now() - connectedAt) / 1000);
        const inCall = states.length - ringing + 1;
        setStatus(Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0') + (inCall > 2 ? ' · ' + inCall + ' people' : ''));
    }

    function finish(message, notifyServer) {
        if (finished) return;
        finished = true;
        clearInterval(pollTimer);
        clearInterval(clockTimer);
        if (notifyServer && callId) post('leave', { id: callId });
        for (const id of [...peers.keys()]) closePeer(id);
        if (stream) stream.getTracks().forEach((t) => t.stop());
        screen.classList.remove('connected');
        setStatus(message);
        hangBtn.disabled = true;
        addBtn.disabled = true;
        setTimeout(() => { location.href = cfg.back; }, hintEl.hidden ? 2000 : 8000);
    }

    /* ---------- polling ---------- */

    async function poll() {
        if (polling || finished) return;
        polling = true;
        try {
            const res = await fetch('call_api.php?action=poll&id=' + callId + '&after=' + lastSignal, { credentials: 'same-origin' });
            const data = await res.json();
            if (data.error) { finish('Call ended', false); return; }
            if (data.status === 'ended') {
                finish(everConnected ? 'Call ended' : 'No answer', false);
                return;
            }
            if (data.my_status !== 'joined') {
                // The server thought this page had gone (e.g. the tab was asleep): join again, fresh.
                const r = await post('join', { id: callId });
                if (r.error) { finish(r.error, false); return; }
                for (const id of [...peers.keys()]) closePeer(id);
                lastSignal = 0;
                return;
            }
            if (data.title) titleEl.textContent = data.title;
            const byId = syncPeople(data.people || []);
            for (const s of data.signals || []) {
                lastSignal = Math.max(lastSignal, s.id);
                try { await handleSignal(s, byId); } catch (e) { console.warn('[call] signal failed', e); }
            }
            updateStatus();
        } catch (e) {
            /* network hiccup: the next poll retries */
        } finally {
            polling = false;
        }
    }

    async function getMedia() {
        const wantVideo = cfg.kind === 'video';
        try {
            return await navigator.mediaDevices.getUserMedia({ audio: true, video: wantVideo });
        } catch (e) {
            if (wantVideo) {
                try { return await navigator.mediaDevices.getUserMedia({ audio: true }); } catch (e2) { /* fall through */ }
            }
            throw e;
        }
    }

    async function begin() {
        if (!window.RTCPeerConnection || !navigator.mediaDevices) {
            setStatus(window.isSecureContext ? 'This browser does not support calls.' : 'Calls need a secure (https://) connection.');
            if (callId) post('decline', { id: callId });
            return;
        }
        try {
            stream = await getMedia();
        } catch (e) {
            if (callId) post('decline', { id: callId });
            finish('Allow microphone' + (cfg.kind === 'video' ? ' / camera' : '') + ' access to make calls', false);
            return;
        }
        myTile.querySelector('video').srcObject = stream;
        myTile.classList.toggle('has-video', stream.getVideoTracks().length > 0);
        if (!stream.getVideoTracks().length && camBtn) camBtn.hidden = true;

        const res = callId
            ? await post('join', { id: callId })
            : await post('start', { kind: cfg.kind, with: cfg.with || '', group: cfg.group || '' });
        if (res.error) { finish(res.error, false); return; }
        callId = callId || res.id;
        history.replaceState(null, '', 'call.php?id=' + callId);
        poll();
        pollTimer = setInterval(poll, 1000);
    }

    /* ---------- add people ---------- */

    async function loadInvitable() {
        inviteList.textContent = 'Loading…';
        const res = await fetch('call_api.php?action=invitable&id=' + callId, { credentials: 'same-origin' })
            .then((r) => r.json()).catch(() => ({}));
        inviteList.textContent = '';
        const people = res.people || [];
        if (!people.length) {
            inviteList.textContent = cfg.group ? 'Everyone in the group is here.' : 'No friends to add yet.';
            return;
        }
        people.forEach((p) => {
            const row = document.createElement('div');
            row.className = 'call-invite-row';
            const name = document.createElement('span');
            name.className = 'call-invite-name';
            name.textContent = p.name;
            row.append(avatarEl(p.name), name);
            if (p.status) {
                const st = document.createElement('span');
                st.className = 'muted small';
                st.textContent = p.status === 'joined' ? 'In call' : 'Ringing…';
                row.appendChild(st);
            } else {
                const b = document.createElement('button');
                b.type = 'button';
                b.className = 'btn btn-sm btn-primary';
                b.textContent = 'Add';
                b.addEventListener('click', async () => {
                    b.disabled = true;
                    const r = await post('invite', { id: callId, users: [p.id] });
                    inviteMsg.textContent = r.error || r.message || '';
                    if (r.error) b.disabled = false; else b.textContent = 'Ringing…';
                    poll();
                });
                row.appendChild(b);
            }
            inviteList.appendChild(row);
        });
    }

    addBtn.addEventListener('click', () => {
        if (!callId) return;
        invitePanel.hidden = !invitePanel.hidden;
        if (!invitePanel.hidden) loadInvitable();
    });
    $('call-invite-close').addEventListener('click', () => { invitePanel.hidden = true; });

    /* ---------- controls ---------- */

    muteBtn.addEventListener('click', () => {
        if (!stream) return;
        const on = muteBtn.getAttribute('aria-pressed') !== 'true';
        stream.getAudioTracks().forEach((t) => { t.enabled = !on; });
        muteBtn.setAttribute('aria-pressed', String(on));
        muteBtn.title = on ? 'Unmute microphone' : 'Mute microphone';
        myTile.classList.toggle('muted', on);
    });
    if (camBtn) camBtn.addEventListener('click', () => {
        if (!stream) return;
        const off = camBtn.getAttribute('aria-pressed') !== 'true';
        stream.getVideoTracks().forEach((t) => { t.enabled = !off; });
        camBtn.setAttribute('aria-pressed', String(off));
        camBtn.title = off ? 'Turn camera on' : 'Turn camera off';
        myTile.classList.toggle('has-video', !off);
    });
    hangBtn.addEventListener('click', () => finish('You left the call', true));

    // Closing the tab leaves the call too.
    window.addEventListener('pagehide', () => {
        if (finished || !callId) return;
        const fd = new FormData();
        fd.append('action', 'leave');
        fd.append('id', callId);
        fd.append('csrf', csrf);
        navigator.sendBeacon('call_api.php', fd);
    });

    begin();
})();

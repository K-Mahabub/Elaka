/* Elaka calls: WebRTC audio/video between two friends, signalling through call_api.php polling. */
(function () {
    'use strict';

    const screen = document.getElementById('call-screen');
    if (!screen) return;

    const cfg = JSON.parse(screen.dataset.call);
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const statusEl = document.getElementById('call-status');
    const remoteVideo = document.getElementById('call-remote');
    const localVideo = document.getElementById('call-local');
    const muteBtn = document.getElementById('call-mute');
    const camBtn = document.getElementById('call-cam');
    const hangBtn = document.getElementById('call-hangup');
    const hintEl = document.getElementById('call-hint');
    const NO_RELAY = 'Calls between different networks (mobile data, university Wi-Fi) need the Elaka relay server. '
        + 'Ask the site admin to start turn/turn_server.py and set it up in config.php (turn).';

    let callId = cfg.id;
    let pc = null;
    let stream = null;
    let lastSignal = 0;
    let pollTimer = null;
    let offered = false;
    let finished = false;
    let connectedAt = 0;
    let clockTimer = null;
    let failTimer = null;
    let slowTimer = null;
    const seenTypes = new Set(); // candidate types we gathered (host / srflx / relay), for diagnostics
    const pendingIce = [];
    let sendChain = Promise.resolve();

    const setStatus = (t) => { statusEl.textContent = t; };
    const setHint = (t) => { hintEl.textContent = t || ''; hintEl.hidden = !t; };

    function post(action, data) {
        const fd = new FormData();
        fd.append('action', action);
        fd.append('csrf', csrf);
        Object.entries(data || {}).forEach(([k, v]) => fd.append(k, v));
        return fetch('call_api.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then((r) => r.json().catch(() => ({ error: 'Server error.' })));
    }

    // Signals must arrive in order (offer before its ICE candidates), so they are sent one at a time.
    function sendSignal(type, payload) {
        sendChain = sendChain.then(() => post('signal', { id: callId, type, payload: JSON.stringify(payload) })).catch(() => {});
        return sendChain;
    }

    function finish(message, notifyServer) {
        if (finished) return;
        finished = true;
        clearInterval(pollTimer);
        clearInterval(clockTimer);
        clearTimeout(failTimer);
        clearTimeout(slowTimer);
        if (notifyServer && callId) post('end', { id: callId });
        if (pc) pc.close();
        if (stream) stream.getTracks().forEach((t) => t.stop());
        screen.classList.remove('connected');
        setStatus(message);
        hangBtn.disabled = true;
        setTimeout(() => { location.href = cfg.back; }, hintEl.hidden ? 2000 : 8000);
    }

    function startClock() {
        connectedAt = Date.now();
        clearTimeout(slowTimer);
        setHint('');
        screen.classList.add('connected');
        clockTimer = setInterval(() => {
            const s = Math.floor((Date.now() - connectedAt) / 1000);
            setStatus(Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0'));
        }, 1000);
    }

    async function getMedia() {
        const wantVideo = cfg.kind === 'video';
        try {
            return await navigator.mediaDevices.getUserMedia({ audio: true, video: wantVideo });
        } catch (e) {
            if (wantVideo) {
                // No camera (or it was refused): carry on with voice only.
                try { return await navigator.mediaDevices.getUserMedia({ audio: true }); } catch (e2) { /* fall through */ }
            }
            throw e;
        }
    }

    function makePeer() {
        pc = new RTCPeerConnection({ iceServers: cfg.ice });
        stream.getTracks().forEach((t) => pc.addTrack(t, stream));
        pc.onicecandidate = (ev) => {
            if (!ev.candidate) {
                console.info('[call] gathered candidate types:', [...seenTypes].join(', ') || 'none');
                return;
            }
            if (ev.candidate.type) seenTypes.add(ev.candidate.type);
            sendSignal('ice', ev.candidate.toJSON());
        };
        pc.oniceconnectionstatechange = () => console.info('[call] ICE state:', pc.iceConnectionState);
        pc.ontrack = (ev) => {
            if (remoteVideo.srcObject !== ev.streams[0]) remoteVideo.srcObject = ev.streams[0];
            if (ev.track.kind === 'video') screen.classList.add('has-remote-video');
        };
        pc.onconnectionstatechange = () => {
            const st = pc.connectionState;
            if (st === 'connected') {
                clearTimeout(failTimer);
                if (!connectedAt) startClock();
            } else if (st === 'disconnected') {
                setStatus('Reconnecting…');
                clearTimeout(failTimer);
                failTimer = setTimeout(() => finish('Connection lost', true), 12000);
            } else if (st === 'failed') {
                setHint(cfg.turn ? 'The relay server could not be reached either. Check your connection and try again.' : NO_RELAY);
                finish('Could not connect', true);
            }
        };
    }

    // Direct connections usually come up within a few seconds; if not, say why and give up after 30 s.
    function watchSlow() {
        clearTimeout(slowTimer);
        slowTimer = setTimeout(() => {
            if (connectedAt || finished) return;
            setStatus('Still connecting…');
            if (!cfg.turn) setHint(NO_RELAY);
            slowTimer = setTimeout(() => {
                if (connectedAt || finished) return;
                setHint(cfg.turn ? 'The connection could not be set up. Check your internet and try again.' : NO_RELAY);
                finish('Could not connect', true);
            }, 20000);
        }, 10000);
    }

    async function addIce(c) {
        if (!pc.remoteDescription) { pendingIce.push(c); return; }
        try { await pc.addIceCandidate(c); } catch (e) { /* ignore bad candidates */ }
    }

    async function handleSignal(s) {
        const data = JSON.parse(s.payload);
        if (s.type === 'offer' && cfg.role === 'callee') {
            await pc.setRemoteDescription(data);
            const answer = await pc.createAnswer();
            await pc.setLocalDescription(answer);
            sendSignal('answer', { type: answer.type, sdp: answer.sdp });
        } else if (s.type === 'answer' && cfg.role === 'caller') {
            await pc.setRemoteDescription(data);
        } else if (s.type === 'ice') {
            await addIce(data);
            return;
        } else {
            return;
        }
        while (pendingIce.length) await addIce(pendingIce.shift());
    }

    let polling = false;
    async function poll() {
        if (polling || finished) return;
        polling = true;
        try {
            const res = await fetch('call_api.php?action=poll&id=' + callId + '&after=' + lastSignal, { credentials: 'same-origin' });
            const data = await res.json();
            if (data.error) { finish('Call ended', false); return; }
            if (data.status === 'declined') { finish(cfg.name + ' declined the call', false); return; }
            if (data.status === 'missed') { finish('No answer', false); return; }
            if (data.status === 'ended') { finish('Call ended', false); return; }
            if (data.status === 'active' && cfg.role === 'caller' && !offered) {
                offered = true;
                setStatus('Connecting…');
                watchSlow();
                const offer = await pc.createOffer();
                await pc.setLocalDescription(offer);
                sendSignal('offer', { type: offer.type, sdp: offer.sdp });
            }
            for (const s of data.signals || []) {
                lastSignal = Math.max(lastSignal, s.id);
                await handleSignal(s);
            }
        } catch (e) { /* network hiccup: next poll retries */ }
        polling = false;
    }

    async function begin() {
        if (!window.RTCPeerConnection || !navigator.mediaDevices) {
            setStatus(window.isSecureContext
                ? 'This browser does not support calls.'
                : 'Calls need a secure (https://) connection.');
            if (callId) post('end', { id: callId });
            return;
        }
        try {
            stream = await getMedia();
        } catch (e) {
            finish('Allow microphone' + (cfg.kind === 'video' ? ' / camera' : '') + ' access to make calls', true);
            return;
        }
        localVideo.srcObject = stream;
        if (!stream.getVideoTracks().length) {
            screen.classList.remove('is-video');
            if (camBtn) camBtn.hidden = true;
        }
        if (cfg.role === 'callee') {
            await post('accept', { id: callId }); // no-op if it was accepted from the popup
        }
        if (!callId) {
            const res = await post('start', { with: cfg.with, kind: cfg.kind });
            if (res.error) { finish(res.error, false); return; }
            callId = res.id;
            history.replaceState(null, '', 'call.php?id=' + callId);
            setStatus('Ringing…');
        }
        makePeer();
        if (cfg.role === 'callee') watchSlow();
        poll();
        pollTimer = setInterval(poll, 1000);
    }

    muteBtn.addEventListener('click', () => {
        if (!stream) return;
        const on = muteBtn.getAttribute('aria-pressed') !== 'true';
        stream.getAudioTracks().forEach((t) => { t.enabled = !on; });
        muteBtn.setAttribute('aria-pressed', String(on));
        muteBtn.title = on ? 'Unmute microphone' : 'Mute microphone';
    });
    if (camBtn) camBtn.addEventListener('click', () => {
        if (!stream) return;
        const off = camBtn.getAttribute('aria-pressed') !== 'true';
        stream.getVideoTracks().forEach((t) => { t.enabled = !off; });
        camBtn.setAttribute('aria-pressed', String(off));
        camBtn.title = off ? 'Turn camera on' : 'Turn camera off';
    });
    hangBtn.addEventListener('click', () => finish('Call ended', true));

    // Closing the tab hangs up too.
    window.addEventListener('pagehide', () => {
        if (finished || !callId) return;
        const fd = new FormData();
        fd.append('action', 'end');
        fd.append('id', callId);
        fd.append('csrf', csrf);
        navigator.sendBeacon('call_api.php', fd);
    });

    begin();
})();

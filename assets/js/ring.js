/* Elaka incoming-call ringer: checks every few seconds whether a friend is calling and shows Accept / Decline. */
(function () {
    'use strict';

    const csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content;
    if (!csrf) return;

    let shownId = null;
    let box = null;
    let audioCtx = null;
    let ringTimer = null;
    let busy = false;
    const baseTitle = document.title;

    function post(action, id) {
        const fd = new FormData();
        fd.append('action', action);
        fd.append('id', id);
        fd.append('csrf', csrf);
        return fetch('call_api.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then((r) => r.json().catch(() => ({})));
    }

    // Two short tones every two seconds (browsers may stay silent until the page has been clicked once).
    function ringOnce() {
        try {
            audioCtx = audioCtx || new (window.AudioContext || window.webkitAudioContext)();
            [0, 0.25].forEach((delay) => {
                const osc = audioCtx.createOscillator();
                const gain = audioCtx.createGain();
                osc.frequency.value = 480;
                gain.gain.value = 0.08;
                osc.connect(gain).connect(audioCtx.destination);
                const t = audioCtx.currentTime + delay;
                osc.start(t);
                osc.stop(t + 0.18);
            });
        } catch (e) { /* no audio */ }
    }

    function stopRinging() {
        clearInterval(ringTimer);
        ringTimer = null;
        document.title = baseTitle;
        if (box) box.remove();
        box = null;
        shownId = null;
    }

    function show(call) {
        if (shownId === call.id) return;
        stopRinging();
        shownId = call.id;
        box = document.createElement('div');
        box.className = 'ring-popup';
        box.setAttribute('role', 'alertdialog');
        box.innerHTML =
            '<div class="ring-text"><strong></strong><span class="muted small"></span></div>' +
            '<div class="ring-actions">' +
            '<button type="button" class="call-btn call-hangup" data-decline title="Decline">✕</button>' +
            '<button type="button" class="call-btn call-accept" data-accept title="Accept">✓</button>' +
            '</div>';
        box.querySelector('strong').textContent = call.caller;
        const what = call.kind === 'video' ? 'video call' : 'audio call';
        box.querySelector('span').textContent = call.group
            ? 'is calling ' + call.group + ' · ' + what + (call.joined > 1 ? ' · ' + call.joined + ' in call' : '')
            : (call.joined > 1 ? 'is adding you to a ' + what + ' · ' + call.joined + ' in call' : 'is calling you · ' + what);
        box.querySelector('[data-accept]').addEventListener('click', async () => {
            stopRinging();
            location.href = 'call.php?id=' + call.id; // the call page joins (answers) it
        });
        box.querySelector('[data-decline]').addEventListener('click', () => {
            post('decline', call.id);
            stopRinging();
        });
        document.body.appendChild(box);
        ringOnce();
        ringTimer = setInterval(() => {
            ringOnce();
            document.title = document.title === baseTitle ? '📞 ' + call.caller + ' is calling' : baseTitle;
        }, 2000);
    }

    async function check() {
        if (busy) return;
        busy = true;
        try {
            const res = await fetch('call_api.php?action=incoming', { credentials: 'same-origin' });
            const data = await res.json();
            if (data.call) show(data.call);
            else if (shownId) stopRinging();
        } catch (e) { /* try again next time */ }
        busy = false;
    }

    check();
    setInterval(check, 3000);
})();

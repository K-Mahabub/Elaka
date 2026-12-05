<?php
declare(strict_types=1);

/**
 * One-to-one voice / video calls between friends.
 * Media flows browser-to-browser with WebRTC; this file only handles call state and
 * "signalling" (offer / answer / ICE candidates), which the browsers exchange by polling.
 */

const CALL_RING_SECONDS = 45;  // unanswered after this long → missed

/**
 * ICE servers for RTCPeerConnection: public STUN, plus any TURN relays from config.php
 * (a fixed list and/or a provider's credentials URL, fetched at most once an hour per session).
 */
function call_ice_servers(): array
{
    $servers = [['urls' => 'stun:stun.l.google.com:19302']];
    $fixed = config('ice_servers');
    if (is_array($fixed) && $fixed) {
        $servers = $fixed;
    }
    $url = (string)config('ice_servers_url', '');
    if ($url !== '') {
        $cache = $_SESSION['ice_cache'] ?? null;
        if (!$cache || $cache['url'] !== $url || $cache['at'] < time() - 3600) {
            $json = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 4], 'https' => ['timeout' => 4]]));
            $list = is_string($json) ? json_decode($json, true) : null;
            $list = $list['iceServers'] ?? $list; // some providers wrap the list
            $cache = ['url' => $url, 'at' => time(), 'list' => is_array($list) && array_is_list($list) ? $list : []];
            if ($cache['list']) {
                $_SESSION['ice_cache'] = $cache; // only cache successes, so a failed fetch is retried
            }
        }
        $servers = array_merge($servers, $cache['list']);
    }
    return $servers;
}

/** True when a TURN relay is configured (shown as a hint on the call screen when it isn't). */
function call_has_turn(array $servers): bool
{
    foreach ($servers as $s) {
        foreach ((array)($s['urls'] ?? $s['url'] ?? []) as $u) {
            if (str_starts_with((string)$u, 'turn')) {
                return true;
            }
        }
    }
    return false;
}

/** Close calls that rang out or whose browsers went away. */
function expire_calls(): void
{
    ensure_chat_tables();
    $rang = q(
        "SELECT * FROM calls WHERE status = 'ringing' AND created_at < NOW() - INTERVAL " . CALL_RING_SECONDS . ' SECOND'
    )->fetchAll();
    foreach ($rang as $c) {
        finish_call($c, 'missed');
    }
    $stale = q(
        "SELECT c.* FROM calls c WHERE c.status = 'active' AND COALESCE(
             (SELECT MAX(s.created_at) FROM call_signals s WHERE s.call_id = c.id), c.answered_at
         ) < NOW() - INTERVAL 2 HOUR"
    )->fetchAll();
    foreach ($stale as $c) {
        finish_call($c, 'ended');
    }
}

function call_row(int $callId): ?array
{
    ensure_chat_tables();
    $row = q('SELECT * FROM calls WHERE id = ?', [$callId])->fetch();
    return $row ?: null;
}

/** The call if $meId is one of its two people, else null. */
function my_call(int $callId, int $meId): ?array
{
    $c = call_row($callId);
    return $c && ((int)$c['caller_id'] === $meId || (int)$c['callee_id'] === $meId) ? $c : null;
}

/** A ringing or active call this user is part of, if any. */
function open_call_for(int $userId): ?array
{
    $row = q(
        "SELECT * FROM calls WHERE status IN ('ringing','active') AND (caller_id = ? OR callee_id = ?) ORDER BY id DESC LIMIT 1",
        [$userId, $userId]
    )->fetch();
    return $row ?: null;
}

/** Start a call. Returns [ok, call-id-or-error]. */
function start_call(array $me, int $otherId, string $kind): array
{
    expire_calls();
    $meId = (int)$me['id'];
    $kind = $kind === 'video' ? 'video' : 'audio';
    $other = q('SELECT id, name, is_banned FROM users WHERE id = ?', [$otherId])->fetch();
    if (!$other || $otherId === $meId || $other['is_banned']) {
        return [false, 'That person could not be found.'];
    }
    if (friendship_status($meId, $otherId) !== 'friends') {
        return [false, 'You can only call your friends.'];
    }
    $mine = open_call_for($meId);
    if ($mine) {
        // Calling the same friend again (e.g. after a reload) re-uses the call you started.
        if ((int)$mine['caller_id'] === $meId && (int)$mine['callee_id'] === $otherId && $mine['status'] === 'ringing') {
            return [true, (int)$mine['id']];
        }
        return [false, 'You are already in a call.'];
    }
    if (open_call_for($otherId)) {
        return [false, $other['name'] . ' is on another call right now.'];
    }
    q('INSERT INTO calls (caller_id, callee_id, kind) VALUES (?, ?, ?)', [$meId, $otherId, $kind]);
    $id = (int)db()->lastInsertId();
    return [true, $id];
}

/** A call ringing for this user, with the caller's name, or null. */
function incoming_call(int $meId): ?array
{
    expire_calls();
    $row = q(
        "SELECT c.id, c.kind, c.caller_id, u.name AS caller_name FROM calls c JOIN users u ON u.id = c.caller_id
         WHERE c.callee_id = ? AND c.status = 'ringing' ORDER BY c.id DESC LIMIT 1",
        [$meId]
    )->fetch();
    return $row ?: null;
}

function answer_call(int $callId, int $meId): bool
{
    expire_calls();
    $c = my_call($callId, $meId);
    if ($c && $c['status'] === 'active' && (int)$c['callee_id'] === $meId) {
        return true; // already accepted (from the ring popup)
    }
    return q(
        "UPDATE calls SET status = 'active', answered_at = NOW() WHERE id = ? AND callee_id = ? AND status = 'ringing'",
        [$callId, $meId]
    )->rowCount() === 1;
}

/** Hang up / decline / cancel, whoever does it. */
function hang_up_call(int $callId, int $meId): void
{
    $c = my_call($callId, $meId);
    if (!$c || !in_array($c['status'], ['ringing', 'active'], true)) {
        return;
    }
    if ($c['status'] === 'active') {
        finish_call($c, 'ended');
    } elseif ((int)$c['callee_id'] === $meId) {
        finish_call($c, 'declined');
    } else {
        finish_call($c, 'missed'); // caller gave up before an answer
    }
}

/** Set the final status once and leave a line in the chat history. */
function finish_call(array $c, string $status): void
{
    $done = q(
        "UPDATE calls SET status = ?, ended_at = NOW() WHERE id = ? AND status IN ('ringing','active')",
        [$status, $c['id']]
    )->rowCount();
    if (!$done) {
        return; // someone else already closed it
    }
    q('DELETE FROM call_signals WHERE call_id = ?', [$c['id']]);

    $label = $c['kind'] === 'video' ? 'video call' : 'audio call';
    if ($status === 'ended' && $c['answered_at']) {
        $secs = max(0, time() - strtotime($c['answered_at']));
        $text = '📞 ' . ucfirst($label) . ' · ' . ($secs >= 60 ? floor($secs / 60) . ' min ' . ($secs % 60) . ' s' : $secs . ' s');
    } elseif ($status === 'declined') {
        $text = '📞 ' . ucfirst($label) . ' declined';
    } else {
        $text = '📞 Missed ' . $label;
        $caller = q('SELECT name FROM users WHERE id = ?', [$c['caller_id']])->fetchColumn();
        notify((int)$c['callee_id'], null, 'call', 'You missed ' . ($c['kind'] === 'video' ? 'a ' : 'an ') . $label . ' from ' . $caller . '.');
    }
    q('INSERT INTO messages (sender_id, recipient_id, body) VALUES (?, ?, ?)', [$c['caller_id'], $c['callee_id'], $text]);
}

function add_call_signal(int $callId, int $meId, string $type, string $payload): bool
{
    $c = my_call($callId, $meId);
    if (!$c || !in_array($c['status'], ['ringing', 'active'], true)) {
        return false;
    }
    if (!in_array($type, ['offer', 'answer', 'ice'], true) || strlen($payload) > 200000) {
        return false;
    }
    q('INSERT INTO call_signals (call_id, from_id, type, payload) VALUES (?, ?, ?, ?)', [$callId, $meId, $type, $payload]);
    return true;
}

/** Signals the other person sent after $afterId, oldest first. */
function fetch_call_signals(int $callId, int $meId, int $afterId): array
{
    return q(
        'SELECT id, type, payload FROM call_signals WHERE call_id = ? AND from_id <> ? AND id > ? ORDER BY id',
        [$callId, $meId, $afterId]
    )->fetchAll();
}

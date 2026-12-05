<?php
declare(strict_types=1);

/**
 * Voice / video calls: 1-to-1, group calls, and people added to a running call.
 * A call is a room with members (ringing / joined / left / declined / missed). Media flows browser-to-browser
 * with WebRTC, every joined person connected to every other ("mesh"), through our TURN relay when needed.
 * This file only keeps call state and passes signalling messages (offer / answer / ICE) between two members.
 */

const CALL_RING_SECONDS = 45; // unanswered after this long → missed
const CALL_GONE_SECONDS = 30; // a joined person whose page stopped polling this long ago → left
const CALL_MAX_PEOPLE   = 8;  // mesh calls get too heavy for phones beyond this

/**
 * ICE servers for RTCPeerConnection. With our own relay configured (config.php → 'turn'), the browser
 * gets STUN + TURN on that machine only, with short-lived credentials signed by the shared secret
 * (username = "expiry:userId", password = base64(HMAC-SHA1(secret, username))), which turn_server.py checks.
 * Without it, a public STUN server is used, which is enough on a single network.
 */
function call_ice_servers(int $userId = 0): array
{
    $t = config('turn') ?: [];
    $host = trim((string)($t['host'] ?? ''));
    $secret = (string)($t['secret'] ?? '');
    if ($host === '' || $secret === '') {
        return [['urls' => 'stun:stun.l.google.com:19302']];
    }
    $hostPort = (str_contains($host, ':') && !str_starts_with($host, '[') ? '[' . $host . ']' : $host) . ':' . (int)($t['port'] ?? 3478);
    $username = (time() + (int)($t['ttl'] ?? 43200)) . ':' . $userId;
    return [
        ['urls' => 'stun:' . $hostPort],
        [
            'urls'       => ['turn:' . $hostPort . '?transport=udp', 'turn:' . $hostPort . '?transport=tcp'],
            'username'   => $username,
            'credential' => base64_encode(hash_hmac('sha1', $username, $secret, true)),
        ],
    ];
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

function call_row(int $callId): ?array
{
    ensure_chat_tables();
    $row = q('SELECT * FROM calls WHERE id = ?', [$callId])->fetch();
    return $row ?: null;
}

/** My membership row in a call, or null. */
function call_member(int $callId, int $userId): ?array
{
    $row = q('SELECT * FROM call_members WHERE call_id = ? AND user_id = ?', [$callId, $userId])->fetch();
    return $row ?: null;
}

/** The active call this user is joined to, if any. */
function active_call_of(int $userId): ?array
{
    $row = q(
        "SELECT c.* FROM calls c JOIN call_members m ON m.call_id = c.id
         WHERE m.user_id = ? AND m.status = 'joined' AND c.status = 'active' ORDER BY c.id DESC LIMIT 1",
        [$userId]
    )->fetch();
    return $row ?: null;
}

/** Active call of a group, if one is running. */
function group_active_call(int $groupId): ?array
{
    $row = q("SELECT * FROM calls WHERE group_id = ? AND status = 'active' ORDER BY id DESC LIMIT 1", [$groupId])->fetch();
    return $row ?: null;
}

function call_counts(int $callId): array
{
    $r = q(
        "SELECT SUM(status = 'joined') AS joined, SUM(status = 'ringing') AS ringing FROM call_members WHERE call_id = ?",
        [$callId]
    )->fetch();
    return [(int)$r['joined'], (int)$r['ringing']];
}

/** Ring-outs, vanished browsers, and calls nobody is left in. Cheap enough to run on every poll. */
function expire_calls(): void
{
    ensure_chat_tables();
    $missed = q(
        "SELECT m.call_id, m.user_id, c.kind, c.group_id, u.name AS inviter
         FROM call_members m JOIN calls c ON c.id = m.call_id LEFT JOIN users u ON u.id = m.invited_by
         WHERE m.status = 'ringing' AND c.status = 'active' AND m.invited_at < NOW() - INTERVAL " . CALL_RING_SECONDS . ' SECOND'
    )->fetchAll();
    foreach ($missed as $m) {
        $done = q("UPDATE call_members SET status = 'missed' WHERE call_id = ? AND user_id = ? AND status = 'ringing'", [$m['call_id'], $m['user_id']])->rowCount();
        if ($done) {
            notify((int)$m['user_id'], null, 'call', 'You missed ' . ($m['kind'] === 'video' ? 'a video' : 'an audio') . ' call from ' . ($m['inviter'] ?? 'a friend') . '.');
        }
    }
    $gone = q(
        "SELECT m.call_id, m.user_id FROM call_members m JOIN calls c ON c.id = m.call_id
         WHERE m.status = 'joined' AND c.status = 'active' AND m.last_seen_at < NOW() - INTERVAL " . CALL_GONE_SECONDS . ' SECOND'
    )->fetchAll();
    foreach ($gone as $g) {
        member_left((int)$g['call_id'], (int)$g['user_id']);
    }
    $touched = array_unique(array_merge(array_column($missed, 'call_id'), array_column($gone, 'call_id')));
    foreach ($touched as $callId) {
        end_call_if_over((int)$callId);
    }
}

function member_left(int $callId, int $userId): void
{
    q("UPDATE call_members SET status = 'left', left_at = NOW() WHERE call_id = ? AND user_id = ? AND status = 'joined'", [$callId, $userId]);
    q('DELETE FROM call_signals WHERE call_id = ? AND (from_id = ? OR to_id = ?)', [$callId, $userId, $userId]);
}

/** End the call when fewer than two people can still be in it. */
function end_call_if_over(int $callId): void
{
    [$joined, $ringing] = call_counts($callId);
    if ($joined === 0 || ($joined === 1 && $ringing === 0)) {
        end_call($callId);
    }
}

/** Close the call once, and leave a line in the chat it belongs to. */
function end_call(int $callId): void
{
    $done = q("UPDATE calls SET status = 'ended', ended_at = NOW() WHERE id = ? AND status = 'active'", [$callId])->rowCount();
    if (!$done) {
        return;
    }
    $c = call_row($callId);
    q("UPDATE call_members SET status = 'missed' WHERE call_id = ? AND status = 'ringing'", [$callId]);
    q("UPDATE call_members SET status = 'left', left_at = NOW() WHERE call_id = ? AND status = 'joined'", [$callId]);
    q('DELETE FROM call_signals WHERE call_id = ?', [$callId]);

    $members = q('SELECT * FROM call_members WHERE call_id = ?', [$callId])->fetchAll();
    $talked = array_filter($members, fn($m) => $m['joined_at'] !== null);
    $label = $c['kind'] === 'video' ? 'video call' : 'audio call';
    if (count($talked) >= 2) {
        $answers = array_filter(array_column($talked, 'joined_at'), fn($t) => $t !== null);
        sort($answers);
        $secs = max(0, time() - strtotime($answers[1])); // from when the 2nd person joined
        $text = '📞 ' . ucfirst($label) . ' · ' . ($secs >= 60 ? floor($secs / 60) . ' min ' . ($secs % 60) . ' s' : $secs . ' s')
            . (count($talked) > 2 ? ' · ' . count($talked) . ' people' : '');
    } else {
        $declined = array_filter($members, fn($m) => $m['status'] === 'declined');
        $text = '📞 ' . (count($members) === 2 && $declined ? ucfirst($label) . ' declined' : 'Missed ' . $label);
    }
    if ($c['group_id']) {
        group_system_message((int)$c['group_id'], $text);
        return;
    }
    // Not a group: log it in each private chat the call was made through (inviter → invitee).
    foreach ($members as $m) {
        if ($m['invited_by'] !== null) {
            q('INSERT INTO messages (sender_id, recipient_id, body) VALUES (?, ?, ?)', [$m['invited_by'], $m['user_id'], $text]);
        }
    }
}

/** Ring people: insert or re-ring (for people who left / declined / missed earlier). */
function ring_members(int $callId, int $inviterId, array $userIds): void
{
    foreach ($userIds as $id) {
        q(
            "INSERT INTO call_members (call_id, user_id, status, invited_by, invited_at) VALUES (?, ?, 'ringing', ?, NOW())
             ON DUPLICATE KEY UPDATE status = IF(status = 'joined', 'joined', 'ringing'),
                                     invited_by = IF(status = 'joined', invited_by, VALUES(invited_by)),
                                     invited_at = IF(status = 'joined', invited_at, NOW())",
            [$callId, $id, $inviterId]
        );
    }
}

/**
 * Start a call to some friends, or to a group (joining its call if one is already running).
 * Returns [ok, call-id-or-error].
 */
function start_call(array $me, string $kind, array $userIds = [], int $groupId = 0): array
{
    expire_calls();
    $meId = (int)$me['id'];
    $kind = $kind === 'video' ? 'video' : 'audio';

    if ($groupId) {
        if (!group_for($groupId, $meId)) {
            return [false, 'You are not in this group.'];
        }
        $running = group_active_call($groupId);
        if ($running) {
            return [true, (int)$running['id']]; // the page will join it
        }
        $targets = array_values(array_diff(group_member_ids($groupId), [$meId]));
        if (!$targets) {
            return [false, 'There is nobody else in this group to call.'];
        }
    } else {
        $targets = only_my_friends($meId, $userIds);
        if (!$targets) {
            return [false, 'You can only call your friends.'];
        }
        if (count($targets) + 1 > CALL_MAX_PEOPLE) {
            return [false, 'A call can have at most ' . CALL_MAX_PEOPLE . ' people.'];
        }
    }

    $mine = active_call_of($meId);
    if ($mine) {
        // Calling the same person again (e.g. after a reload) re-uses the call you started.
        $others = q('SELECT user_id FROM call_members WHERE call_id = ? AND user_id <> ?', [$mine['id'], $meId])->fetchAll(PDO::FETCH_COLUMN);
        if ((int)$mine['started_by'] === $meId && !$groupId && !$mine['group_id'] && array_map('intval', $others) == $targets) {
            return [true, (int)$mine['id']];
        }
        return [false, 'You are already in a call. Hang up first.'];
    }
    // People already talking elsewhere aren't rung (a 1-to-1 call to them is refused).
    $free = array_values(array_filter($targets, fn($id) => !active_call_of($id)));
    if (!$free) {
        $name = q('SELECT name FROM users WHERE id = ?', [$targets[0]])->fetchColumn();
        return [false, count($targets) === 1 ? $name . ' is on another call right now.' : 'Everyone is on another call right now.'];
    }

    q('INSERT INTO calls (group_id, kind, started_by) VALUES (?, ?, ?)', [$groupId ?: null, $kind, $meId]);
    $callId = (int)db()->lastInsertId();
    q("INSERT INTO call_members (call_id, user_id, status, joined_at, last_seen_at) VALUES (?, ?, 'joined', NOW(), NOW())", [$callId, $meId]);
    ring_members($callId, $meId, $free);
    return [true, $callId];
}

/** Add people to a call I'm in: my friends, or members of the call's group. Returns [ok, message]. */
function invite_to_call(array $me, int $callId, array $userIds): array
{
    expire_calls();
    $meId = (int)$me['id'];
    $c = call_row($callId);
    $mine = call_member($callId, $meId);
    if (!$c || $c['status'] !== 'active' || !$mine || $mine['status'] !== 'joined') {
        return [false, 'You are not in this call.'];
    }
    $allowed = $c['group_id'] ? array_values(array_diff(group_member_ids((int)$c['group_id']), [$meId])) : only_my_friends($meId, $userIds);
    $ids = array_values(array_intersect(array_map('intval', $userIds), $allowed));
    $current = q("SELECT user_id FROM call_members WHERE call_id = ? AND status IN ('joined','ringing')", [$callId])->fetchAll(PDO::FETCH_COLUMN);
    $ids = array_values(array_diff($ids, array_map('intval', $current)));
    if (!$ids) {
        return [false, 'Pick someone who is not in the call yet.'];
    }
    if (count($current) + count($ids) > CALL_MAX_PEOPLE) {
        return [false, 'A call can have at most ' . CALL_MAX_PEOPLE . ' people.'];
    }
    $busy = array_filter($ids, fn($id) => active_call_of($id));
    $ids = array_values(array_diff($ids, $busy));
    if (!$ids) {
        return [false, 'They are on another call right now.'];
    }
    ring_members($callId, $meId, $ids);
    return [true, count($ids) === 1 ? 'Calling…' : 'Calling ' . count($ids) . ' people…'];
}

/** People I could add to this call (with their current status in it, if any). */
function call_invitable(int $callId, int $meId): array
{
    $c = call_row($callId);
    if (!$c) {
        return [];
    }
    $people = $c['group_id'] ? group_members((int)$c['group_id']) : friends_of($meId);
    $status = q('SELECT user_id, status FROM call_members WHERE call_id = ?', [$callId])->fetchAll(PDO::FETCH_KEY_PAIR);
    $out = [];
    foreach ($people as $p) {
        $id = (int)$p['id'];
        if ($id === $meId) {
            continue;
        }
        $st = $status[$id] ?? null;
        $out[] = ['id' => $id, 'name' => $p['name'], 'status' => in_array($st, ['joined', 'ringing'], true) ? $st : null];
    }
    return $out;
}

/** Join (answer) a call. Returns [ok, error-or-null]. */
function join_call(int $callId, int $meId): array
{
    expire_calls();
    $c = call_row($callId);
    $mine = call_member($callId, $meId);
    if (!$c || $c['status'] !== 'active') {
        return [false, 'This call has ended.'];
    }
    if (!$mine && !($c['group_id'] && group_for((int)$c['group_id'], $meId))) {
        return [false, 'You are not invited to this call.'];
    }
    if ($mine && $mine['status'] === 'joined') {
        q('UPDATE call_members SET last_seen_at = NOW() WHERE call_id = ? AND user_id = ?', [$callId, $meId]);
        return [true, null];
    }
    [$joined] = call_counts($callId);
    if ($joined >= CALL_MAX_PEOPLE) {
        return [false, 'This call is full (' . CALL_MAX_PEOPLE . ' people).'];
    }
    // One call at a time: leave any other call first.
    $other = active_call_of($meId);
    if ($other && (int)$other['id'] !== $callId) {
        leave_call((int)$other['id'], $meId);
    }
    q('DELETE FROM call_signals WHERE call_id = ? AND (from_id = ? OR to_id = ?)', [$callId, $meId, $meId]); // nothing stale from an earlier visit
    q(
        "INSERT INTO call_members (call_id, user_id, status, joined_at, last_seen_at) VALUES (?, ?, 'joined', NOW(), NOW())
         ON DUPLICATE KEY UPDATE status = 'joined', joined_at = NOW(), left_at = NULL, last_seen_at = NOW()",
        [$callId, $meId]
    );
    return [true, null];
}

function decline_call(int $callId, int $meId): void
{
    q("UPDATE call_members SET status = 'declined' WHERE call_id = ? AND user_id = ? AND status = 'ringing'", [$callId, $meId]);
    end_call_if_over($callId);
}

function leave_call(int $callId, int $meId): void
{
    $mine = call_member($callId, $meId);
    if ($mine && $mine['status'] === 'ringing') {
        decline_call($callId, $meId);
        return;
    }
    member_left($callId, $meId);
    end_call_if_over($callId);
}

/** A call ringing for me: the newest one, with who's calling and the group name. */
function incoming_call(int $meId): ?array
{
    expire_calls();
    $row = q(
        "SELECT c.id, c.kind, c.group_id, g.name AS group_name, u.name AS inviter_name, m.invited_by,
                (SELECT COUNT(*) FROM call_members j WHERE j.call_id = c.id AND j.status = 'joined') AS joined
         FROM call_members m JOIN calls c ON c.id = m.call_id
         LEFT JOIN users u ON u.id = m.invited_by LEFT JOIN chat_groups g ON g.id = c.group_id
         WHERE m.user_id = ? AND m.status = 'ringing' AND c.status = 'active'
         ORDER BY m.invited_at DESC LIMIT 1",
        [$meId]
    )->fetch();
    return $row ?: null;
}

/** Everyone currently in (or being rung for) the call, in join order. */
function call_people(int $callId): array
{
    return q(
        "SELECT m.user_id AS id, u.name, m.status, m.joined_at FROM call_members m JOIN users u ON u.id = m.user_id
         WHERE m.call_id = ? AND m.status IN ('joined','ringing') ORDER BY m.joined_at IS NULL, m.joined_at, m.user_id",
        [$callId]
    )->fetchAll();
}

/** Poll: keeps me alive in the call and returns its state. */
function call_heartbeat(int $callId, int $meId): void
{
    q("UPDATE call_members SET last_seen_at = NOW() WHERE call_id = ? AND user_id = ? AND status = 'joined'", [$callId, $meId]);
}

function add_call_signal(int $callId, int $fromId, int $toId, string $type, string $payload): bool
{
    $from = call_member($callId, $fromId);
    $to = call_member($callId, $toId);
    if (!$from || $from['status'] !== 'joined' || !$to || $to['status'] !== 'joined' || $fromId === $toId) {
        return false;
    }
    if (!in_array($type, ['offer', 'answer', 'ice'], true) || strlen($payload) > 200000) {
        return false;
    }
    q('INSERT INTO call_signals (call_id, from_id, to_id, type, payload) VALUES (?, ?, ?, ?, ?)', [$callId, $fromId, $toId, $type, $payload]);
    return true;
}

/** Signals addressed to me after $afterId, oldest first. */
function fetch_call_signals(int $callId, int $meId, int $afterId): array
{
    return q(
        'SELECT id, from_id, type, payload FROM call_signals WHERE call_id = ? AND to_id = ? AND id > ? ORDER BY id',
        [$callId, $meId, $afterId]
    )->fetchAll();
}

/** A short title for a call: the group name, or the other people's names. */
function call_title(array $c, int $meId): string
{
    if ($c['group_id']) {
        return (string)q('SELECT name FROM chat_groups WHERE id = ?', [$c['group_id']])->fetchColumn();
    }
    $names = q(
        "SELECT u.name FROM call_members m JOIN users u ON u.id = m.user_id
         WHERE m.call_id = ? AND m.user_id <> ? ORDER BY m.joined_at IS NULL, m.joined_at, u.name",
        [$c['id'], $meId]
    )->fetchAll(PDO::FETCH_COLUMN);
    return implode(', ', $names) ?: 'Call';
}

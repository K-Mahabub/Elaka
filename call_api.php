<?php
/**
 * JSON endpoint for voice / video calls (1-to-1, group, and people added mid-call).
 *   GET  action=incoming                       a call ringing for me (polled on every page)
 *   GET  action=poll&id=N&after=S              keeps me in the call; people + signals addressed to me after S
 *   GET  action=invitable&id=N                 people I could add to the call
 *   POST action=start   kind=audio|video  with=ID | group=ID
 *   POST action=join    id=N                   answer / join
 *   POST action=decline id=N
 *   POST action=leave   id=N                   hang up (declines if it is still ringing for me)
 *   POST action=invite  id=N  users[]=ID…
 *   POST action=signal  id=N  to=ID  type=offer|answer|ice  payload=JSON
 */
define('SKIP_MAINTENANCE', true);
require __DIR__ . '/includes/bootstrap.php';

$me = current_user();
if (!$me) {
    json_response(['error' => 'Please log in again.'], 401);
}
$meId = (int)$me['id'];
$action = (string)($_REQUEST['action'] ?? '');
$callId = (int)($_REQUEST['id'] ?? 0);

if (!is_post()) {
    if ($action === 'incoming') {
        $c = incoming_call($meId);
        json_response(['call' => $c ? [
            'id'      => (int)$c['id'],
            'kind'    => $c['kind'],
            'caller'  => $c['inviter_name'] ?? 'Someone',
            'group'   => $c['group_name'],
            'joined'  => (int)$c['joined'],
        ] : null]);
    }
    $c = call_row($callId);
    $mine = $c ? call_member($callId, $meId) : null;
    if (!$c || (!$mine && !($c['group_id'] && group_for((int)$c['group_id'], $meId)))) {
        json_response(['error' => 'Call not found.'], 404);
    }
    if ($action === 'poll') {
        call_heartbeat($callId, $meId);
        expire_calls();
        $c = call_row($callId);
        $mine = call_member($callId, $meId);
        $signals = ($mine && $mine['status'] === 'joined') ? fetch_call_signals($callId, $meId, max(0, (int)($_GET['after'] ?? 0))) : [];
        json_response([
            'status'    => $c['status'],
            'my_status' => $mine['status'] ?? null,
            'title'     => call_title($c, $meId),
            'people'    => array_map(fn($p) => [
                'id' => (int)$p['id'], 'name' => $p['name'], 'status' => $p['status'], 'joined_at' => $p['joined_at'],
            ], call_people($callId)),
            'signals'   => array_map(fn($s) => [
                'id' => (int)$s['id'], 'from' => (int)$s['from_id'], 'type' => $s['type'], 'payload' => $s['payload'],
            ], $signals),
        ]);
    }
    if ($action === 'invitable') {
        json_response(['people' => call_invitable($callId, $meId), 'max' => CALL_MAX_PEOPLE]);
    }
    json_response(['error' => 'Unknown action.'], 400);
}

verify_csrf();
switch ($action) {
    case 'start':
        $with = (int)($_POST['with'] ?? 0);
        [$ok, $result] = start_call($me, (string)($_POST['kind'] ?? 'audio'), $with ? [$with] : [], (int)($_POST['group'] ?? 0));
        if (!$ok) {
            json_response(['error' => $result], 422);
        }
        [$ok, $err] = join_call($result, $meId); // no-op for a call I just started; joins a running group call
        $ok ? json_response(['id' => $result]) : json_response(['error' => $err], 409);

    case 'join':
        [$ok, $err] = join_call($callId, $meId);
        $ok ? json_response(['ok' => true]) : json_response(['error' => $err], 409);

    case 'decline':
        decline_call($callId, $meId);
        json_response(['ok' => true]);

    case 'leave':
        leave_call($callId, $meId);
        json_response(['ok' => true]);

    case 'invite':
        [$ok, $msg] = invite_to_call($me, $callId, (array)($_POST['users'] ?? []));
        $ok ? json_response(['ok' => true, 'message' => $msg]) : json_response(['error' => $msg], 422);

    case 'signal':
        add_call_signal($callId, $meId, (int)($_POST['to'] ?? 0), (string)($_POST['type'] ?? ''), (string)($_POST['payload'] ?? ''))
            ? json_response(['ok' => true])
            : json_response(['error' => 'That person is no longer in the call.'], 409);
}
json_response(['error' => 'Unknown action.'], 400);

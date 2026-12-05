<?php
/**
 * JSON endpoint for voice / video calls.
 *   GET  action=incoming                     a call ringing for me (polled on every page)
 *   GET  action=poll&id=N&after=S            call status + signals from the other side after S
 *   POST action=start   with=ID kind=audio|video
 *   POST action=accept  id=N
 *   POST action=end     id=N                 hang up / decline / cancel
 *   POST action=signal  id=N type=offer|answer|ice payload=JSON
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

// Read-only polling.
if (!is_post()) {
    if ($action === 'incoming') {
        $c = incoming_call($meId);
        json_response(['call' => $c ? [
            'id' => (int)$c['id'], 'kind' => $c['kind'], 'caller' => $c['caller_name'], 'caller_id' => (int)$c['caller_id'],
        ] : null]);
    }
    if ($action === 'poll') {
        expire_calls();
        $c = my_call($callId, $meId);
        if (!$c) {
            json_response(['error' => 'Call not found.'], 404);
        }
        $signals = fetch_call_signals($callId, $meId, max(0, (int)($_GET['after'] ?? 0)));
        json_response([
            'status'  => $c['status'],
            'signals' => array_map(fn($s) => ['id' => (int)$s['id'], 'type' => $s['type'], 'payload' => $s['payload']], $signals),
        ]);
    }
    json_response(['error' => 'Unknown action.'], 400);
}

verify_csrf();
switch ($action) {
    case 'start':
        [$ok, $result] = start_call($me, (int)($_POST['with'] ?? 0), (string)($_POST['kind'] ?? 'audio'));
        $ok ? json_response(['id' => $result]) : json_response(['error' => $result], 422);

    case 'accept':
        answer_call($callId, $meId)
            ? json_response(['ok' => true])
            : json_response(['error' => 'This call is no longer ringing.'], 409);

    case 'end':
        hang_up_call($callId, $meId);
        json_response(['ok' => true]);

    case 'signal':
        add_call_signal($callId, $meId, (string)($_POST['type'] ?? ''), (string)($_POST['payload'] ?? ''))
            ? json_response(['ok' => true])
            : json_response(['error' => 'The call has ended.'], 409);
}
json_response(['error' => 'Unknown action.'], 400);

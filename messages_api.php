<?php
/**
 * JSON endpoint for the chat page. Every call names the conversation with with=ID (a friend) or group=ID.
 *   GET  after=N&first=F                 new messages since N (marks them read), reactions from F on, seen info
 *   POST body=…                          send a message, then the same as GET
 *   POST action=react msg_id emoji       toggle my reaction on a message, then the same as GET
 */
define('SKIP_MAINTENANCE', true);
require __DIR__ . '/includes/bootstrap.php';

$me = current_user();
if (!$me) {
    json_response(['error' => 'Please log in again.'], 401);
}
$meId = (int)$me['id'];
$otherId = (int)($_REQUEST['with'] ?? 0);
$groupId = (int)($_REQUEST['group'] ?? 0);
$after = max(0, (int)($_REQUEST['after'] ?? 0));
$first = max(0, (int)($_REQUEST['first'] ?? 0));

if ($groupId && !group_for($groupId, $meId)) {
    json_response(['error' => 'You are not in this group any more.', 'gone' => true], 403);
}

$error = null;
if (is_post()) {
    verify_csrf();
    $isReact = ($_POST['action'] ?? '') === 'react';
    $msgId = (int)($_POST['msg_id'] ?? 0);
    $emoji = (string)($_POST['emoji'] ?? '');
    $body = (string)($_POST['body'] ?? '');
    if ($groupId) {
        [$ok, $result] = $isReact ? react_to_group_message($me, $msgId, $emoji) : send_group_message($me, $groupId, $body);
    } else {
        [$ok, $result] = $isReact ? react_to_message($me, $msgId, $emoji) : send_message($me, $otherId, $body);
    }
    if (!$ok) {
        $error = $result;
    }
}

$out = ['error' => $error, 'messages' => [], 'reactions' => (object)[], 'seen' => 0, 'seen_by' => null];
if ($groupId) {
    $messages = fetch_group_messages($groupId, $after);
    mark_group_read($groupId, $meId);
    $myLast = (int)q('SELECT COALESCE(MAX(id), 0) FROM group_messages WHERE group_id = ? AND sender_id = ?', [$groupId, $meId])->fetchColumn();
    $call = group_active_call($groupId);
    $out['messages'] = array_map(fn($m) => message_json($m, $meId), $messages);
    $out['reactions'] = (object)group_thread_reactions($groupId, $meId, $first);
    $out['seen_by'] = ['id' => $myLast, 'names' => group_seen_by($groupId, $meId, $myLast)];
    $out['call'] = $call ? ['id' => (int)$call['id'], 'kind' => $call['kind'], 'people' => call_counts((int)$call['id'])[0]] : null;
} elseif ($otherId) {
    $messages = fetch_messages($meId, $otherId, $after);
    mark_messages_read($meId, $otherId);
    $out['messages'] = array_map(fn($m) => message_json($m, $meId), $messages);
    $out['reactions'] = (object)thread_reactions($meId, $otherId, $first);
    $out['seen'] = last_seen_message_id($meId, $otherId);
}
$out['unread'] = unread_message_count($meId);
json_response($out, $error ? 422 : 200);

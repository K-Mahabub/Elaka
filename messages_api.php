<?php
/**
 * JSON endpoint for the chat page.
 *   GET  ?with=ID&after=N          new messages in the conversation since message N (marks them read)
 *   POST with=ID, body, after=N    send a message, then return everything since N
 *   POST action=react, msg_id, emoji   toggle my reaction on a message
 */
define('SKIP_MAINTENANCE', true);
require __DIR__ . '/includes/bootstrap.php';

$me = current_user();
if (!$me) {
    json_response(['error' => 'Please log in again.'], 401);
}
$meId = (int)$me['id'];
$otherId = (int)($_REQUEST['with'] ?? 0);
$after = max(0, (int)($_REQUEST['after'] ?? 0));

$error = null;
if (is_post()) {
    verify_csrf();
    if (($_POST['action'] ?? '') === 'react') {
        [$ok, $result] = react_to_message($me, (int)($_POST['msg_id'] ?? 0), (string)($_POST['emoji'] ?? ''));
    } else {
        [$ok, $result] = send_message($me, $otherId, (string)($_POST['body'] ?? ''));
    }
    if (!$ok) {
        $error = $result;
    }
}

$messages = $otherId ? fetch_messages($meId, $otherId, $after) : [];
if ($otherId) {
    mark_messages_read($meId, $otherId);
}

json_response([
    'error'    => $error,
    'messages' => array_map(fn($m) => message_json($m, $meId), $messages),
    'seen'     => $otherId ? last_seen_message_id($meId, $otherId) : 0,
    // All reactions from the first message on screen, so additions and removals both sync.
    'reactions' => $otherId ? (object)thread_reactions($meId, $otherId, max(0, (int)($_REQUEST['first'] ?? 0))) : (object)[],
    'unread'   => unread_message_count($meId),
], $error ? 422 : 200);

<?php
declare(strict_types=1);

/**
 * Friend requests (Facebook-style).
 * A pair of users has at most one row in `friendships`, in either direction.
 */

/** The friendship row between two users, or null. */
function friendship_row(int $a, int $b): ?array
{
    $row = q(
        'SELECT * FROM friendships
         WHERE (requester_id = ? AND addressee_id = ?) OR (requester_id = ? AND addressee_id = ?) LIMIT 1',
        [$a, $b, $b, $a]
    )->fetch();
    return $row ?: null;
}

/**
 * Relationship of $other as seen by $me:
 * 'self', 'none', 'friends', 'sent' (I asked them), 'received' (they asked me).
 */
function friendship_status(int $me, int $other): string
{
    if ($me === $other) {
        return 'self';
    }
    $row = friendship_row($me, $other);
    if (!$row) {
        return 'none';
    }
    if ($row['status'] === 'accepted') {
        return 'friends';
    }
    return (int)$row['requester_id'] === $me ? 'sent' : 'received';
}

/** Statuses for many users at once: [user_id => status]. */
function friendship_statuses(int $me, array $userIds): array
{
    $out = array_fill_keys(array_map('intval', $userIds), 'none');
    unset($out[$me]);
    if (!$out) {
        return $out;
    }
    $rows = q(
        'SELECT requester_id, addressee_id, status FROM friendships WHERE requester_id = ? OR addressee_id = ?',
        [$me, $me]
    )->fetchAll();
    foreach ($rows as $r) {
        $other = (int)$r['requester_id'] === $me ? (int)$r['addressee_id'] : (int)$r['requester_id'];
        if (isset($out[$other])) {
            $out[$other] = $r['status'] === 'accepted' ? 'friends' : ((int)$r['requester_id'] === $me ? 'sent' : 'received');
        }
    }
    return $out;
}

/**
 * Perform a friend action. Returns a message for the user.
 * Actions: send, cancel, accept, decline, unfriend.
 */
function friend_action(array $me, int $otherId, string $action): array
{
    $meId = (int)$me['id'];
    $other = q('SELECT id, name, is_banned FROM users WHERE id = ?', [$otherId])->fetch();
    if (!$other || $otherId === $meId) {
        return ['error', 'That person could not be found.'];
    }
    $row = friendship_row($meId, $otherId);
    $status = friendship_status($meId, $otherId);

    switch ($action) {
        case 'send':
            if ($other['is_banned']) {
                return ['error', 'You cannot send a request to this account.'];
            }
            if ($status === 'received') {
                // They already asked me: sending back means accepting.
                return friend_action($me, $otherId, 'accept');
            }
            if ($status !== 'none') {
                return ['info', $status === 'friends' ? 'You are already friends.' : 'Request already sent.'];
            }
            $recent = (int)q(
                'SELECT COUNT(*) FROM friendships WHERE requester_id = ? AND created_at > NOW() - INTERVAL 1 HOUR',
                [$meId]
            )->fetchColumn();
            if ($recent >= 50) {
                return ['error', 'You have sent a lot of requests. Please try again later.'];
            }
            q('INSERT INTO friendships (requester_id, addressee_id) VALUES (?, ?)', [$meId, $otherId]);
            notify($otherId, null, 'friend_request', $me['name'] . ' sent you a friend request.');
            return ['success', 'Friend request sent to ' . $other['name'] . '.'];

        case 'cancel':
            if ($status !== 'sent') {
                return ['info', 'There is no pending request to cancel.'];
            }
            q('DELETE FROM friendships WHERE id = ?', [$row['id']]);
            return ['success', 'Friend request cancelled.'];

        case 'accept':
            if ($status !== 'received') {
                return ['info', 'There is no request to accept.'];
            }
            q("UPDATE friendships SET status = 'accepted', accepted_at = NOW() WHERE id = ?", [$row['id']]);
            notify($otherId, null, 'friend_accept', $me['name'] . ' accepted your friend request.');
            return ['success', 'You and ' . $other['name'] . ' are now friends.'];

        case 'decline':
            if ($status !== 'received') {
                return ['info', 'There is no request to decline.'];
            }
            q('DELETE FROM friendships WHERE id = ?', [$row['id']]);
            return ['success', 'Request declined.'];

        case 'unfriend':
            if ($status !== 'friends') {
                return ['info', 'You are not friends.'];
            }
            q('DELETE FROM friendships WHERE id = ?', [$row['id']]);
            return ['success', 'You removed ' . $other['name'] . ' from your friends.'];
    }
    return ['error', 'Unknown action.'];
}

function friend_count(int $userId): int
{
    return (int)q(
        "SELECT COUNT(*) FROM friendships WHERE status = 'accepted' AND (requester_id = ? OR addressee_id = ?)",
        [$userId, $userId]
    )->fetchColumn();
}

function pending_request_count(int $userId): int
{
    return (int)q("SELECT COUNT(*) FROM friendships WHERE status = 'pending' AND addressee_id = ?", [$userId])->fetchColumn();
}

/** Accepted friends of a user (non-banned), newest first. */
function friends_of(int $userId, int $limit = 200): array
{
    return q(
        "SELECT u.id, u.name, u.role, u.created_at, f.accepted_at
         FROM friendships f
         JOIN users u ON u.id = IF(f.requester_id = ?, f.addressee_id, f.requester_id)
         WHERE f.status = 'accepted' AND (f.requester_id = ? OR f.addressee_id = ?) AND u.is_banned = 0
         ORDER BY f.accepted_at DESC LIMIT " . max(1, $limit),
        [$userId, $userId, $userId]
    )->fetchAll();
}

/** Number of friends two users have in common. */
function mutual_friend_count(int $a, int $b): int
{
    $sql = "SELECT IF(requester_id = ?, addressee_id, requester_id) AS fid FROM friendships
            WHERE status = 'accepted' AND (requester_id = ? OR addressee_id = ?)";
    $fa = q($sql, [$a, $a, $a])->fetchAll(PDO::FETCH_COLUMN);
    $fb = q($sql, [$b, $b, $b])->fetchAll(PDO::FETCH_COLUMN);
    return count(array_intersect($fa, $fb));
}

/**
 * Buttons for a person card / profile, depending on the relationship.
 * $return is the local page to come back to after the action.
 */
function friend_buttons(int $otherId, string $status, string $return, bool $small = true): string
{
    $sz = $small ? ' btn-sm' : '';
    $form = function (string $action, string $label, string $cls, string $confirm = '') use ($otherId, $return, $sz): string {
        return '<form method="post" action="friends.php" class="inline"' . ($confirm ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . csrf_field()
            . '<input type="hidden" name="action" value="' . e($action) . '">'
            . '<input type="hidden" name="user_id" value="' . $otherId . '">'
            . '<input type="hidden" name="return" value="' . e($return) . '">'
            . '<button class="btn' . $sz . ' ' . $cls . '" type="submit">' . $label . '</button></form>';
    };
    switch ($status) {
        case 'none':
            return $form('send', icon('person_add') . ' Add friend', 'btn-primary');
        case 'sent':
            return $form('cancel', 'Cancel request', '');
        case 'received':
            return $form('accept', 'Confirm', 'btn-primary') . ' ' . $form('decline', 'Delete', '');
        case 'friends':
            return '<a class="btn' . $sz . ' btn-primary" href="messages.php?with=' . $otherId . '">' . icon('chat') . ' Message</a> '
                . '<span class="friend-chip">' . icon('friends') . ' Friends</span> ' . $form('unfriend', 'Unfriend', '', 'Remove this person from your friends?');
    }
    return '';
}

<?php
declare(strict_types=1);

/**
 * Group chats. A group has a name and members; the creator is its admin.
 * Members can add their own friends; the admin can rename the group and remove people; anyone can leave.
 */

const GROUP_MAX_MEMBERS = 50;
const GROUP_NAME_MAX = 80;

/** The group with my membership role, or null if it doesn't exist or I'm not in it. */
function group_for(int $groupId, int $meId): ?array
{
    ensure_chat_tables();
    $row = q(
        'SELECT g.*, gm.role AS my_role, gm.last_read_id AS my_last_read
         FROM chat_groups g JOIN chat_group_members gm ON gm.group_id = g.id AND gm.user_id = ?
         WHERE g.id = ?',
        [$meId, $groupId]
    )->fetch();
    return $row ?: null;
}

/** Members (non-banned), admin first, then by join time. */
function group_members(int $groupId): array
{
    return q(
        "SELECT u.id, u.name, gm.role, gm.last_read_id FROM chat_group_members gm JOIN users u ON u.id = gm.user_id
         WHERE gm.group_id = ? AND u.is_banned = 0 ORDER BY gm.role = 'admin' DESC, gm.joined_at, u.name",
        [$groupId]
    )->fetchAll();
}

function group_member_ids(int $groupId): array
{
    return array_map('intval', q('SELECT user_id FROM chat_group_members WHERE group_id = ?', [$groupId])->fetchAll(PDO::FETCH_COLUMN));
}

/** My friends who are not in the group yet (people I may add). */
function group_addable_friends(int $groupId, int $meId): array
{
    $in = array_flip(group_member_ids($groupId));
    return array_values(array_filter(friends_of($meId), fn($f) => !isset($in[(int)$f['id']])));
}

function clean_group_name(string $name): string
{
    return mb_substr(trim(preg_replace('/\s+/', ' ', $name)), 0, GROUP_NAME_MAX);
}

/** A grey line in the group chat ("Rahim added Nusrat", call logs). The person who caused it has "read" it. */
function group_system_message(int $groupId, string $text, int $actorId = 0): void
{
    q('INSERT INTO group_messages (group_id, sender_id, body) VALUES (?, NULL, ?)', [$groupId, $text]);
    if ($actorId) {
        mark_group_read($groupId, $actorId, (int)db()->lastInsertId());
    }
}

/** Keep only ids that are my (non-banned) friends. */
function only_my_friends(int $meId, array $userIds): array
{
    $friendIds = array_map(fn($f) => (int)$f['id'], friends_of($meId, 5000));
    return array_values(array_intersect(array_unique(array_map('intval', $userIds)), $friendIds));
}

/** Create a group with me as admin. Returns [ok, group-id-or-error]. */
function create_group(array $me, string $name, array $friendIds): array
{
    ensure_chat_tables();
    $meId = (int)$me['id'];
    $name = clean_group_name($name);
    $ids = only_my_friends($meId, $friendIds);
    if ($name === '') {
        return [false, 'Give the group a name.'];
    }
    if (!$ids) {
        return [false, 'Pick at least one friend to add.'];
    }
    if (count($ids) + 1 > GROUP_MAX_MEMBERS) {
        return [false, 'A group can have at most ' . GROUP_MAX_MEMBERS . ' members.'];
    }
    $recent = (int)q('SELECT COUNT(*) FROM chat_groups WHERE created_by = ? AND created_at > NOW() - INTERVAL 1 HOUR', [$meId])->fetchColumn();
    if ($recent >= 10) {
        return [false, 'You have created a lot of groups. Please try again later.'];
    }
    db()->beginTransaction();
    q('INSERT INTO chat_groups (name, created_by) VALUES (?, ?)', [$name, $meId]);
    $groupId = (int)db()->lastInsertId();
    q("INSERT INTO chat_group_members (group_id, user_id, role) VALUES (?, ?, 'admin')", [$groupId, $meId]);
    foreach ($ids as $id) {
        q('INSERT INTO chat_group_members (group_id, user_id) VALUES (?, ?)', [$groupId, $id]);
    }
    group_system_message($groupId, $me['name'] . ' created the group "' . $name . '".', $meId);
    db()->commit();
    foreach ($ids as $id) {
        notify($id, null, 'group', $me['name'] . ' added you to the group "' . $name . '".');
    }
    return [true, $groupId];
}

/** Add some of my friends to a group I'm in. Returns [ok, message]. */
function add_group_members(array $me, int $groupId, array $friendIds): array
{
    $meId = (int)$me['id'];
    $group = group_for($groupId, $meId);
    if (!$group) {
        return [false, 'That group could not be found.'];
    }
    $existing = array_flip(group_member_ids($groupId));
    $ids = array_values(array_filter(only_my_friends($meId, $friendIds), fn($id) => !isset($existing[$id])));
    if (!$ids) {
        return [false, 'Pick at least one friend who is not in the group yet.'];
    }
    if (count($existing) + count($ids) > GROUP_MAX_MEMBERS) {
        return [false, 'A group can have at most ' . GROUP_MAX_MEMBERS . ' members.'];
    }
    $names = [];
    // New members start "read" up to now, so only the "X added you" line shows as unread.
    $lastId = (int)q('SELECT COALESCE(MAX(id), 0) FROM group_messages WHERE group_id = ?', [$groupId])->fetchColumn();
    foreach ($ids as $id) {
        q('INSERT IGNORE INTO chat_group_members (group_id, user_id, last_read_id) VALUES (?, ?, ?)', [$groupId, $id, $lastId]);
        $names[] = q('SELECT name FROM users WHERE id = ?', [$id])->fetchColumn();
        notify($id, null, 'group', $me['name'] . ' added you to the group "' . $group['name'] . '".');
    }
    group_system_message($groupId, $me['name'] . ' added ' . implode(', ', $names) . '.', $meId);
    return [true, count($ids) === 1 ? $names[0] . ' was added.' : count($ids) . ' people were added.'];
}

/** Admin removes a member. */
function remove_group_member(array $me, int $groupId, int $userId): array
{
    $meId = (int)$me['id'];
    $group = group_for($groupId, $meId);
    if (!$group || $group['my_role'] !== 'admin') {
        return [false, 'Only the group admin can remove people.'];
    }
    if ($userId === $meId) {
        return [false, 'Use "Leave group" to leave.'];
    }
    $name = q('SELECT u.name FROM chat_group_members gm JOIN users u ON u.id = gm.user_id WHERE gm.group_id = ? AND gm.user_id = ?', [$groupId, $userId])->fetchColumn();
    if ($name === false) {
        return [false, 'That person is not in the group.'];
    }
    q('DELETE FROM chat_group_members WHERE group_id = ? AND user_id = ?', [$groupId, $userId]);
    group_system_message($groupId, $me['name'] . ' removed ' . $name . '.', $meId);
    return [true, $name . ' was removed from the group.'];
}

/** Leave a group. The admin's role passes to the longest-standing member; the last one out deletes it. */
function leave_group(array $me, int $groupId): array
{
    $meId = (int)$me['id'];
    $group = group_for($groupId, $meId);
    if (!$group) {
        return [false, 'That group could not be found.'];
    }
    q('DELETE FROM chat_group_members WHERE group_id = ? AND user_id = ?', [$groupId, $meId]);
    $next = q('SELECT user_id FROM chat_group_members WHERE group_id = ? ORDER BY joined_at, user_id LIMIT 1', [$groupId])->fetchColumn();
    if ($next === false) {
        q('DELETE FROM chat_groups WHERE id = ?', [$groupId]);
        return [true, 'You left and the group was deleted.'];
    }
    if ($group['my_role'] === 'admin') {
        q("UPDATE chat_group_members SET role = 'admin' WHERE group_id = ? AND user_id = ?", [$groupId, $next]);
    }
    group_system_message($groupId, $me['name'] . ' left the group.');
    return [true, 'You left "' . $group['name'] . '".'];
}

function rename_group(array $me, int $groupId, string $name): array
{
    $group = group_for($groupId, (int)$me['id']);
    $name = clean_group_name($name);
    if (!$group || $group['my_role'] !== 'admin') {
        return [false, 'Only the group admin can rename the group.'];
    }
    if ($name === '') {
        return [false, 'Give the group a name.'];
    }
    if ($name !== $group['name']) {
        q('UPDATE chat_groups SET name = ? WHERE id = ?', [$name, $groupId]);
        group_system_message($groupId, $me['name'] . ' renamed the group to "' . $name . '".', (int)$me['id']);
    }
    return [true, 'Group renamed.'];
}

/** Groups I'm in, with the latest message and my unread count. */
function group_conversation_list(int $meId): array
{
    ensure_chat_tables();
    return q(
        'SELECT g.id, g.name, m.body AS last_body, m.sender_id AS last_sender, su.name AS last_sender_name,
                COALESCE(m.created_at, g.created_at) AS last_at, COALESCE(m.id, 0) AS last_id,
                (SELECT COUNT(*) FROM group_messages x WHERE x.group_id = g.id AND x.id > gm.last_read_id
                    AND (x.sender_id IS NULL OR x.sender_id <> ?)) AS unread,
                (SELECT GROUP_CONCAT(u.name ORDER BY u.id SEPARATOR "|") FROM chat_group_members gm2
                    JOIN users u ON u.id = gm2.user_id WHERE gm2.group_id = g.id AND gm2.user_id <> ?) AS member_names
         FROM chat_group_members gm
         JOIN chat_groups g ON g.id = gm.group_id
         LEFT JOIN group_messages m ON m.id = (SELECT MAX(id) FROM group_messages WHERE group_id = g.id)
         LEFT JOIN users su ON su.id = m.sender_id
         WHERE gm.user_id = ?',
        [$meId, $meId, $meId]
    )->fetchAll();
}

function send_group_message(array $me, int $groupId, string $body): array
{
    $meId = (int)$me['id'];
    $body = trim(str_replace("\r\n", "\n", $body));
    if ($body === '') {
        return [false, 'Type a message first.'];
    }
    if (mb_strlen($body) > MESSAGE_MAX_LEN) {
        return [false, 'Messages can be at most ' . MESSAGE_MAX_LEN . ' characters.'];
    }
    if (!group_for($groupId, $meId)) {
        return [false, 'You are not in this group.'];
    }
    $recent = (int)q(
        'SELECT (SELECT COUNT(*) FROM messages WHERE sender_id = ? AND created_at > NOW() - INTERVAL 1 MINUTE)
              + (SELECT COUNT(*) FROM group_messages WHERE sender_id = ? AND created_at > NOW() - INTERVAL 1 MINUTE)',
        [$meId, $meId]
    )->fetchColumn();
    if ($recent >= MESSAGE_RATE_PER_MIN) {
        return [false, 'You are sending messages too quickly. Wait a moment.'];
    }
    q('INSERT INTO group_messages (group_id, sender_id, body) VALUES (?, ?, ?)', [$groupId, $meId, $body]);
    $id = (int)db()->lastInsertId();
    mark_group_read($groupId, $meId, $id);
    return [true, $id];
}

/** Group messages with id > $afterId (oldest first), at most $limit of the newest, with sender names. */
function fetch_group_messages(int $groupId, int $afterId = 0, int $limit = 200): array
{
    $rows = q(
        'SELECT m.id, m.sender_id, m.body, m.created_at, u.name AS sender_name
         FROM group_messages m LEFT JOIN users u ON u.id = m.sender_id
         WHERE m.group_id = ? AND m.id > ? ORDER BY m.id DESC LIMIT ' . max(1, $limit),
        [$groupId, $afterId]
    )->fetchAll();
    return array_reverse($rows);
}

/** Mark the group read up to $upToId (default: its newest message). */
function mark_group_read(int $groupId, int $meId, int $upToId = 0): void
{
    if (!$upToId) {
        $upToId = (int)q('SELECT COALESCE(MAX(id), 0) FROM group_messages WHERE group_id = ?', [$groupId])->fetchColumn();
    }
    q('UPDATE chat_group_members SET last_read_id = GREATEST(last_read_id, ?) WHERE group_id = ? AND user_id = ?', [$upToId, $groupId, $meId]);
}

/** Names of the other members who have read message $messageId. */
function group_seen_by(int $groupId, int $meId, int $messageId): array
{
    if (!$messageId) {
        return [];
    }
    return q(
        'SELECT u.name FROM chat_group_members gm JOIN users u ON u.id = gm.user_id
         WHERE gm.group_id = ? AND gm.user_id <> ? AND gm.last_read_id >= ? ORDER BY u.name',
        [$groupId, $meId, $messageId]
    )->fetchAll(PDO::FETCH_COLUMN);
}

function react_to_group_message(array $me, int $messageId, string $emoji): array
{
    $meId = (int)$me['id'];
    if (!isset(MESSAGE_REACTIONS[$emoji])) {
        return [false, 'Unknown reaction.'];
    }
    $groupId = (int)q('SELECT group_id FROM group_messages WHERE id = ?', [$messageId])->fetchColumn();
    if (!$groupId || !group_for($groupId, $meId)) {
        return [false, 'That message could not be found.'];
    }
    $current = q('SELECT emoji FROM group_message_reactions WHERE message_id = ? AND user_id = ?', [$messageId, $meId])->fetchColumn();
    if ($current === $emoji) {
        q('DELETE FROM group_message_reactions WHERE message_id = ? AND user_id = ?', [$messageId, $meId]);
    } else {
        q(
            'INSERT INTO group_message_reactions (message_id, user_id, emoji) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE emoji = VALUES(emoji), created_at = NOW()',
            [$messageId, $meId, $emoji]
        );
    }
    return [true, null];
}

/** Same shape as thread_reactions(), for a group. */
function group_thread_reactions(int $groupId, int $meId, int $fromId = 0): array
{
    $rows = q(
        'SELECT r.message_id, r.emoji, COUNT(*) AS n, MAX(r.user_id = ?) AS mine
         FROM group_message_reactions r JOIN group_messages m ON m.id = r.message_id
         WHERE m.group_id = ? AND m.id >= ?
         GROUP BY r.message_id, r.emoji ORDER BY r.message_id, MIN(r.created_at)',
        [$meId, $groupId, $fromId]
    )->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $out[(int)$r['message_id']][] = [
            'emoji' => $r['emoji'],
            'char'  => MESSAGE_REACTIONS[$r['emoji']] ?? '',
            'count' => (int)$r['n'],
            'mine'  => (bool)$r['mine'],
        ];
    }
    return $out;
}

/** Up to two overlapping avatars for a group. */
function group_avatar(string $groupName, ?string $memberNames, string $size = 'md'): string
{
    $names = array_values(array_filter(explode('|', (string)$memberNames)));
    if (count($names) < 2) {
        return avatar($groupName, $size);
    }
    return '<span class="group-avatar group-avatar-' . e($size) . '">' . avatar($names[0], 'sm') . avatar($names[1], 'sm') . '</span>';
}

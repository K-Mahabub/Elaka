<?php
declare(strict_types=1);

/**
 * Private one-to-one chat between friends.
 * Only accepted friends can message each other; old messages stay readable after unfriending.
 */

const MESSAGE_MAX_LEN      = 2000;
const MESSAGE_RATE_PER_MIN = 30;

const MESSAGE_REACTIONS = ['like' => '👍', 'love' => '❤️', 'haha' => '😆', 'wow' => '😮', 'sad' => '😢', 'angry' => '😡'];

/**
 * Databases installed before chat existed lack its tables.
 * Create any missing ones from schema.sql once per session so nobody has to re-run install.php.
 */
function ensure_chat_tables(): void
{
    if (!empty($_SESSION['chat_tables_v3'])) {
        return;
    }
    // Early test builds had 1-to-1 call tables of a different shape (never deployed): replace them.
    if (q("SHOW TABLES LIKE 'calls'")->fetchColumn()
        && !q("SHOW COLUMNS FROM calls LIKE 'started_by'")->fetchColumn()) {
        db()->exec('DROP TABLE IF EXISTS call_signals');
        db()->exec('DROP TABLE IF EXISTS calls');
    }
    $schema = null;
    $tables = ['messages', 'message_reactions', 'chat_groups', 'chat_group_members', 'group_messages',
               'group_message_reactions', 'calls', 'call_members', 'call_signals']; // parents before children
    foreach ($tables as $table) {
        if (q('SHOW TABLES LIKE ' . db()->quote($table))->fetchColumn()) {
            continue;
        }
        $schema ??= (string)file_get_contents(APP_ROOT . '/schema.sql');
        if (preg_match('/CREATE TABLE IF NOT EXISTS ' . $table . ' \(.*?\) ENGINE=[^;]+/s', $schema, $m)) {
            db()->exec($m[0]);
        }
    }
    $_SESSION['chat_tables_v3'] = true;
}

/** Number of unread messages for a user, private and group (for the top-bar badge). */
function unread_message_count(int $userId): int
{
    ensure_chat_tables();
    $private = (int)q('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL', [$userId])->fetchColumn();
    $group = (int)q(
        'SELECT COUNT(*) FROM chat_group_members gm JOIN group_messages m ON m.group_id = gm.group_id
         WHERE gm.user_id = ? AND m.id > gm.last_read_id AND (m.sender_id IS NULL OR m.sender_id <> ?)',
        [$userId, $userId]
    )->fetchColumn();
    return $private + $group;
}

/**
 * Conversation list: every friend plus anyone you have chatted with,
 * with the latest message and the unread count, most recent first.
 */
function conversation_list(int $meId): array
{
    ensure_chat_tables();
    $rows = q(
        "SELECT u.id, u.name,
                m.body AS last_body, m.sender_id AS last_sender, m.created_at AS last_at,
                (SELECT COUNT(*) FROM messages x WHERE x.sender_id = u.id AND x.recipient_id = :me1 AND x.read_at IS NULL) AS unread
         FROM users u
         LEFT JOIN messages m ON m.id = (
             SELECT MAX(id) FROM messages
             WHERE (sender_id = :me2 AND recipient_id = u.id) OR (sender_id = u.id AND recipient_id = :me3)
         )
         WHERE u.id <> :me4 AND u.is_banned = 0 AND (
             m.id IS NOT NULL OR EXISTS (
                 SELECT 1 FROM friendships f WHERE f.status = 'accepted'
                 AND ((f.requester_id = :me5 AND f.addressee_id = u.id) OR (f.addressee_id = :me6 AND f.requester_id = u.id))
             )
         )
         ORDER BY m.id IS NULL, m.id DESC, u.name",
        ['me1' => $meId, 'me2' => $meId, 'me3' => $meId, 'me4' => $meId, 'me5' => $meId, 'me6' => $meId]
    )->fetchAll();
    return $rows;
}

/** Messages between two users with id > $afterId (oldest first), at most $limit of the newest. */
function fetch_messages(int $meId, int $otherId, int $afterId = 0, int $limit = 200): array
{
    ensure_chat_tables();
    $rows = q(
        'SELECT id, sender_id, body, created_at, read_at FROM messages
         WHERE id > ? AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?))
         ORDER BY id DESC LIMIT ' . max(1, $limit),
        [$afterId, $meId, $otherId, $otherId, $meId]
    )->fetchAll();
    return array_reverse($rows);
}

/** Mark everything $otherId sent to $meId as read. */
function mark_messages_read(int $meId, int $otherId): void
{
    q('UPDATE messages SET read_at = NOW() WHERE recipient_id = ? AND sender_id = ? AND read_at IS NULL', [$meId, $otherId]);
}

/** Id of the newest message I sent to $otherId that they have read (for the "Seen" marker). */
function last_seen_message_id(int $meId, int $otherId): int
{
    return (int)q(
        'SELECT COALESCE(MAX(id), 0) FROM messages WHERE sender_id = ? AND recipient_id = ? AND read_at IS NOT NULL',
        [$meId, $otherId]
    )->fetchColumn();
}

/**
 * Send a message. Returns [ok, error-message-or-new-id].
 */
function send_message(array $me, int $otherId, string $body): array
{
    ensure_chat_tables();
    $meId = (int)$me['id'];
    $body = trim(str_replace("\r\n", "\n", $body));
    if ($body === '') {
        return [false, 'Type a message first.'];
    }
    if (mb_strlen($body) > MESSAGE_MAX_LEN) {
        return [false, 'Messages can be at most ' . MESSAGE_MAX_LEN . ' characters.'];
    }
    $other = q('SELECT id, is_banned FROM users WHERE id = ?', [$otherId])->fetch();
    if (!$other || $otherId === $meId || $other['is_banned']) {
        return [false, 'That person could not be found.'];
    }
    if (friendship_status($meId, $otherId) !== 'friends') {
        return [false, 'You can only message your friends.'];
    }
    $recent = (int)q(
        'SELECT COUNT(*) FROM messages WHERE sender_id = ? AND created_at > NOW() - INTERVAL 1 MINUTE',
        [$meId]
    )->fetchColumn();
    if ($recent >= MESSAGE_RATE_PER_MIN) {
        return [false, 'You are sending messages too quickly. Wait a moment.'];
    }
    q('INSERT INTO messages (sender_id, recipient_id, body) VALUES (?, ?, ?)', [$meId, $otherId, $body]);
    return [true, (int)db()->lastInsertId()];
}

/** Shape a message row for the JSON API / page. */
function message_json(array $m, int $meId): array
{
    return [
        'id'     => (int)$m['id'],
        'mine'   => $m['sender_id'] !== null && (int)$m['sender_id'] === $meId,
        'system' => $m['sender_id'] === null, // group lines like "Rahim added Nusrat"
        'sender' => $m['sender_name'] ?? null, // group chats only
        'sender_id' => $m['sender_id'] === null ? null : (int)$m['sender_id'],
        'body'   => $m['body'],
        'time'   => date('g:i A', strtotime($m['created_at'])),
        'day'    => date('j M Y', strtotime($m['created_at'])),
    ];
}

/**
 * React to a message in one of my conversations. Same emoji again removes it, another emoji replaces it.
 * Returns [ok, error-message-or-null].
 */
function react_to_message(array $me, int $messageId, string $emoji): array
{
    ensure_chat_tables();
    $meId = (int)$me['id'];
    if (!isset(MESSAGE_REACTIONS[$emoji])) {
        return [false, 'Unknown reaction.'];
    }
    $msg = q('SELECT id, sender_id, recipient_id FROM messages WHERE id = ?', [$messageId])->fetch();
    if (!$msg || ((int)$msg['sender_id'] !== $meId && (int)$msg['recipient_id'] !== $meId)) {
        return [false, 'That message could not be found.'];
    }
    $otherId = (int)$msg['sender_id'] === $meId ? (int)$msg['recipient_id'] : (int)$msg['sender_id'];
    if (friendship_status($meId, $otherId) !== 'friends') {
        return [false, 'You can only react in chats with your friends.'];
    }
    $current = q('SELECT emoji FROM message_reactions WHERE message_id = ? AND user_id = ?', [$messageId, $meId])->fetchColumn();
    if ($current === $emoji) {
        q('DELETE FROM message_reactions WHERE message_id = ? AND user_id = ?', [$messageId, $meId]);
    } else {
        q(
            'INSERT INTO message_reactions (message_id, user_id, emoji) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE emoji = VALUES(emoji), created_at = NOW()',
            [$messageId, $meId, $emoji]
        );
    }
    return [true, null];
}

/**
 * Reactions in a conversation for messages with id >= $fromId:
 * [message_id => [['emoji' => 'love', 'char' => '❤️', 'count' => 2, 'mine' => true], ...]].
 */
function thread_reactions(int $meId, int $otherId, int $fromId = 0): array
{
    ensure_chat_tables();
    $rows = q(
        'SELECT r.message_id, r.emoji, COUNT(*) AS n, MAX(r.user_id = ?) AS mine
         FROM message_reactions r JOIN messages m ON m.id = r.message_id
         WHERE m.id >= ? AND ((m.sender_id = ? AND m.recipient_id = ?) OR (m.sender_id = ? AND m.recipient_id = ?))
         GROUP BY r.message_id, r.emoji ORDER BY r.message_id, MIN(r.created_at)',
        [$meId, $fromId, $meId, $otherId, $otherId, $meId]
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

/** HTML for a message's reaction chips (same markup chat.js builds). */
function reaction_chips_html(array $list): string
{
    $html = '';
    foreach ($list as $r) {
        $html .= '<span class="msg-react' . ($r['mine'] ? ' mine' : '') . '" title="' . e($r['emoji']) . '">'
            . e($r['char']) . ($r['count'] > 1 ? '<b>' . $r['count'] . '</b>' : '') . '</span>';
    }
    return $html;
}

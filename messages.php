<?php
/**
 * Chats: private conversations with friends and group chats.
 *   messages.php?with=ID       chat with a friend
 *   messages.php?group=ID      group chat
 *   messages.php?new_group=1   create a group
 */
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();
$meId = (int)$me['id'];

$withId = (int)($_GET['with'] ?? $_POST['with'] ?? 0);
$groupId = (int)($_GET['group'] ?? $_POST['group'] ?? 0);
$newGroup = !$withId && !$groupId && !empty($_GET['new_group']);

// Fallback for browsers without JavaScript: a normal form post.
if (is_post()) {
    verify_csrf();
    [$ok, $result] = $groupId ? send_group_message($me, $groupId, input('body')) : send_message($me, $withId, input('body'));
    if (!$ok) {
        flash('error', $result);
    }
    redirect($groupId ? 'messages.php?group=' . $groupId : 'messages.php?with=' . $withId);
}

$other = null;
$group = null;
$canSend = false;
$messages = [];
$reactions = [];
$seenId = 0;
$seenBy = [];

if ($withId) {
    $other = q('SELECT id, name, is_banned FROM users WHERE id = ? AND id <> ?', [$withId, $meId])->fetch();
    if (!$other || $other['is_banned']) {
        flash('error', 'That conversation could not be found.');
        redirect('messages.php');
    }
    $canSend = friendship_status($meId, $withId) === 'friends';
    $messages = fetch_messages($meId, $withId);
    if (!$messages && !$canSend) {
        flash('info', 'You can only message your friends. Send ' . $other['name'] . ' a friend request first.');
        redirect('user.php?id=' . $withId);
    }
    mark_messages_read($meId, $withId);
    $seenId = last_seen_message_id($meId, $withId);
} elseif ($groupId) {
    $group = group_for($groupId, $meId);
    if (!$group) {
        flash('error', 'That group could not be found.');
        redirect('messages.php');
    }
    $canSend = true;
    $messages = fetch_group_messages($groupId);
    mark_group_read($groupId, $meId);
    $members = group_members($groupId);
    $addable = group_addable_friends($groupId, $meId);
    $isAdmin = $group['my_role'] === 'admin';
    $groupCall = group_active_call($groupId);
    $groupCallPeople = $groupCall ? call_counts((int)$groupCall['id'])[0] : 0;
    $myLast = 0;
    foreach ($messages as $m) {
        if ((int)$m['sender_id'] === $meId) {
            $myLast = (int)$m['id'];
        }
    }
    $seenBy = group_seen_by($groupId, $meId, $myLast);
}
$firstId = $messages ? (int)$messages[0]['id'] : 0;
$lastId = $messages ? (int)end($messages)['id'] : 0;
if ($other) {
    $reactions = thread_reactions($meId, $withId, $firstId);
} elseif ($group) {
    $reactions = group_thread_reactions($groupId, $meId, $firstId);
}

// Left column: friends and groups together, most recent activity first (loaded after marking read).
$items = [];
foreach (conversation_list($meId) as $c) {
    $items[] = [
        'href' => 'messages.php?with=' . (int)$c['id'], 'active' => (int)$c['id'] === $withId,
        'name' => $c['name'], 'avatar' => avatar($c['name'], 'md'), 'unread' => (int)$c['unread'],
        'preview' => $c['last_body'] === null ? 'Say hi to your friend'
            : ((int)$c['last_sender'] === $meId ? 'You: ' : '') . excerpt($c['last_body'], 40),
        'at' => $c['last_at'],
    ];
}
foreach (group_conversation_list($meId) as $g) {
    $who = $g['last_sender'] === null ? '' : ((int)$g['last_sender'] === $meId ? 'You: ' : explode(' ', (string)$g['last_sender_name'])[0] . ': ');
    $items[] = [
        'href' => 'messages.php?group=' . (int)$g['id'], 'active' => (int)$g['id'] === $groupId,
        'name' => $g['name'], 'avatar' => group_avatar($g['name'], $g['member_names']), 'unread' => (int)$g['unread'],
        'preview' => $g['last_body'] === null ? 'New group' : $who . excerpt($g['last_body'], 40),
        'at' => $g['last_at'],
    ];
}
usort($items, fn($a, $b) => [$b['at'] !== null, $b['at']] <=> [$a['at'] !== null, $a['at']] ?: strcasecmp($a['name'], $b['name']));

$threadName = $other['name'] ?? $group['name'] ?? null;
$pageTitle = $threadName ? $threadName . ' · Chats' : ($newGroup ? 'New group · Chats' : 'Chats');
$extraScripts = ['assets/js/chat.js?v=3'];
require __DIR__ . '/includes/header.php';
?>
<div class="chat-layout<?= $other || $group || $newGroup ? ' has-thread' : '' ?>">
    <aside class="card chat-list">
        <div class="row-between chat-list-head">
            <h1>Chats</h1>
            <a class="circle-btn" href="messages.php?new_group=1" title="New group"><?= icon('plus') ?></a>
        </div>
        <?php if (!$items): ?>
            <p class="muted small">No friends to chat with yet. <a href="people.php">Find people</a> and add them as friends.</p>
        <?php endif; ?>
        <?php foreach ($items as $c): ?>
            <a class="chat-item<?= $c['active'] ? ' active' : '' ?><?= $c['unread'] && !$c['active'] ? ' unread' : '' ?>" href="<?= e($c['href']) ?>">
                <?= $c['avatar'] ?>
                <span class="chat-item-text">
                    <strong><?= e($c['name']) ?></strong>
                    <span class="muted small"><?= e($c['preview']) ?><?= $c['at'] ? ' · ' . e(time_ago($c['at'])) : '' ?></span>
                </span>
                <?php if ($c['unread'] && !$c['active']): ?><span class="badge"><?= $c['unread'] ?></span><?php endif; ?>
            </a>
        <?php endforeach; ?>
    </aside>

    <section class="card chat-thread">
        <?php if ($newGroup): ?>
            <?php $friends = friends_of($meId); ?>
            <header class="chat-head">
                <a class="circle-btn chat-back" href="messages.php" title="Back to chats"><?= icon('back') ?></a>
                <strong>New group</strong>
            </header>
            <form class="form group-form" method="post" action="group_actions.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create">
                <label>Group name
                    <input type="text" name="name" maxlength="<?= GROUP_NAME_MAX ?>" placeholder="e.g. Study group" required autofocus>
                </label>
                <fieldset class="pick-people">
                    <legend>Add friends</legend>
                    <?php if (!$friends): ?>
                        <p class="muted small">You need friends to make a group. <a href="people.php">Find people</a>.</p>
                    <?php endif; ?>
                    <?php foreach ($friends as $f): ?>
                        <label class="pick-person">
                            <input type="checkbox" name="members[]" value="<?= (int)$f['id'] ?>">
                            <?= avatar($f['name'], 'sm') ?> <span><?= e($f['name']) ?></span>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <button class="btn btn-primary" type="submit"<?= $friends ? '' : ' disabled' ?>>Create group</button>
            </form>

        <?php elseif (!$other && !$group): ?>
            <div class="chat-empty muted">
                <?= icon('chat') ?>
                <p>Select a chat, or <a href="messages.php?new_group=1">create a group</a>.</p>
            </div>

        <?php else: ?>
            <header class="chat-head">
                <a class="circle-btn chat-back" href="messages.php" title="Back to chats"><?= icon('back') ?></a>
                <?php if ($other): ?>
                    <a class="chat-head-user" href="user.php?id=<?= (int)$other['id'] ?>">
                        <?= avatar($other['name']) ?>
                        <strong><?= e($other['name']) ?></strong>
                    </a>
                <?php else: ?>
                    <span class="chat-head-user">
                        <?= group_avatar($group['name'], implode('|', array_column(array_filter($members, fn($m) => (int)$m['id'] !== $meId), 'name')), 'sm') ?>
                        <span><strong><?= e($group['name']) ?></strong><br><span class="muted small"><?= count($members) ?> members</span></span>
                    </span>
                <?php endif; ?>
                <?php if ($canSend): ?>
                    <span class="chat-head-actions">
                        <?php $target = $other ? 'with=' . (int)$other['id'] : 'group=' . $groupId; ?>
                        <a class="circle-btn" href="call.php?<?= $target ?>&amp;kind=audio" title="Audio call"><?= icon('phone') ?></a>
                        <a class="circle-btn" href="call.php?<?= $target ?>&amp;kind=video" title="Video call"><?= icon('video') ?></a>
                        <?php if ($group): ?>
                            <details class="group-menu">
                                <summary class="circle-btn" title="Group info"><?= icon('friends') ?></summary>
                                <div class="group-panel">
                                    <h3>Members (<?= count($members) ?>)</h3>
                                    <ul class="group-members">
                                        <?php foreach ($members as $m): ?>
                                            <li>
                                                <?= avatar($m['name'], 'sm') ?>
                                                <span><?= e($m['name']) ?><?= (int)$m['id'] === $meId ? ' (you)' : '' ?>
                                                    <?php if ($m['role'] === 'admin'): ?><small class="muted"> · admin</small><?php endif; ?></span>
                                                <?php if ($isAdmin && (int)$m['id'] !== $meId): ?>
                                                    <form method="post" action="group_actions.php" data-confirm="Remove <?= e($m['name']) ?> from the group?">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="remove">
                                                        <input type="hidden" name="group_id" value="<?= $groupId ?>">
                                                        <input type="hidden" name="user_id" value="<?= (int)$m['id'] ?>">
                                                        <button class="btn btn-sm" type="submit">Remove</button>
                                                    </form>
                                                <?php endif; ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>

                                    <?php if ($addable): ?>
                                        <form method="post" action="group_actions.php" class="group-add">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="add">
                                            <input type="hidden" name="group_id" value="<?= $groupId ?>">
                                            <h3>Add friends</h3>
                                            <div class="pick-people">
                                                <?php foreach ($addable as $f): ?>
                                                    <label class="pick-person">
                                                        <input type="checkbox" name="members[]" value="<?= (int)$f['id'] ?>">
                                                        <?= avatar($f['name'], 'sm') ?> <span><?= e($f['name']) ?></span>
                                                    </label>
                                                <?php endforeach; ?>
                                            </div>
                                            <button class="btn btn-sm btn-primary" type="submit">Add to group</button>
                                        </form>
                                    <?php endif; ?>

                                    <?php if ($isAdmin): ?>
                                        <form method="post" action="group_actions.php" class="group-rename">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="rename">
                                            <input type="hidden" name="group_id" value="<?= $groupId ?>">
                                            <h3>Group name</h3>
                                            <input type="text" name="name" value="<?= e($group['name']) ?>" maxlength="<?= GROUP_NAME_MAX ?>" required>
                                            <button class="btn btn-sm" type="submit">Rename</button>
                                        </form>
                                    <?php endif; ?>

                                    <form method="post" action="group_actions.php" data-confirm="Leave &quot;<?= e($group['name']) ?>&quot;?">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="leave">
                                        <input type="hidden" name="group_id" value="<?= $groupId ?>">
                                        <button class="btn btn-sm btn-danger btn-block" type="submit">Leave group</button>
                                    </form>
                                </div>
                            </details>
                        <?php endif; ?>
                    </span>
                <?php endif; ?>
            </header>

            <?php if ($group && $groupCall): ?>
                <a class="call-banner" href="call.php?id=<?= (int)$groupCall['id'] ?>">
                    <?= icon($groupCall['kind'] === 'video' ? 'video' : 'phone') ?>
                    <span><strong><?= $groupCall['kind'] === 'video' ? 'Video' : 'Audio' ?> call in progress</strong>
                        · <?= $groupCallPeople ?> <?= $groupCallPeople === 1 ? 'person' : 'people' ?></span>
                    <span class="btn btn-sm btn-green">Join</span>
                </a>
            <?php endif; ?>

            <div class="chat-messages" id="chat-messages"
                 <?= $other ? 'data-with="' . (int)$other['id'] . '"' : 'data-group="' . $groupId . '"' ?>
                 data-first="<?= $firstId ?>" data-can-react="<?= $canSend ? 1 : 0 ?>" data-last="<?= $lastId ?>"
                 data-seen="<?= $seenId ?>" data-me="<?= $meId ?>">
                <?php if (!$messages && $other): ?>
                    <p class="chat-hint muted small">You and <?= e($other['name']) ?> are friends. Say hello!</p>
                <?php endif; ?>
                <?php $prevDay = null; $prevSender = null; foreach ($messages as $m): $j = message_json($m, $meId); ?>
                    <?php if ($j['day'] !== $prevDay): $prevDay = $j['day']; $prevSender = null; ?>
                        <div class="chat-day" data-day="<?= e($j['day']) ?>"><?= e($j['day']) ?></div>
                    <?php endif; ?>
                    <?php if ($j['system']): $prevSender = null; ?>
                        <div class="msg msg-system" data-id="<?= $j['id'] ?>"><span><?= e($j['body']) ?></span></div>
                        <?php continue; ?>
                    <?php endif; ?>
                    <?php if ($group && !$j['mine'] && $prevSender !== (int)$m['sender_id']): ?>
                        <div class="msg-sender"><?= e($j['sender'] ?? 'Former member') ?></div>
                    <?php endif; $prevSender = (int)$m['sender_id']; ?>
                    <div class="msg<?= $j['mine'] ? ' mine' : '' ?>" data-id="<?= $j['id'] ?>" data-sender="<?= (int)$m['sender_id'] ?>">
                        <div class="msg-body">
                            <div class="msg-bubble" title="<?= e($j['time']) ?>"><?= e($j['body']) ?></div>
                            <div class="msg-reacts"><?= reaction_chips_html($reactions[$j['id']] ?? []) ?></div>
                        </div>
                        <?php if ($canSend): ?><button class="msg-react-btn" type="button" title="React" aria-label="React">☺</button><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="chat-seen muted small" id="chat-seen" data-seen-by="<?= e(json_encode($seenBy)) ?>" hidden>Seen</div>

            <?php if ($canSend): ?>
                <form class="chat-form" id="chat-form" method="post" action="messages.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="<?= $other ? 'with' : 'group' ?>" value="<?= $other ? (int)$other['id'] : $groupId ?>">
                    <textarea name="body" rows="1" maxlength="<?= MESSAGE_MAX_LEN ?>" placeholder="Aa" required
                              aria-label="Message <?= e($threadName) ?>"></textarea>
                    <button class="btn btn-primary" type="submit" title="Send"><?= icon('send') ?></button>
                </form>
                <p class="chat-error small" id="chat-error" hidden></p>
            <?php else: ?>
                <p class="chat-locked muted small">You are no longer friends with <?= e($other['name']) ?>, so you can't reply.</p>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>

<?php
/** Chat with your friends: conversation list on the left, the open conversation on the right. */
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();
$meId = (int)$me['id'];

$withId = (int)($_GET['with'] ?? $_POST['with'] ?? 0);

// Fallback for browsers without JavaScript: a normal form post.
if (is_post()) {
    verify_csrf();
    [$ok, $result] = send_message($me, $withId, input('body'));
    if (!$ok) {
        flash('error', $result);
    }
    redirect('messages.php?with=' . $withId);
}

$conversations = conversation_list($meId);

$other = null;
$canSend = false;
$messages = [];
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
    // The list was loaded before marking read: clear this conversation's badge.
    foreach ($conversations as &$c) {
        if ((int)$c['id'] === $withId) {
            $c['unread'] = 0;
        }
    }
    unset($c);
}
$seenId = $other ? last_seen_message_id($meId, $withId) : 0;
$firstId = $messages ? (int)$messages[0]['id'] : 0;
$reactions = $other ? thread_reactions($meId, $withId, $firstId) : [];
$lastId = $messages ? (int)end($messages)['id'] : 0;

$pageTitle = $other ? $other['name'] . ' · Chats' : 'Chats';
$extraScripts = ['assets/js/chat.js?v=2'];
require __DIR__ . '/includes/header.php';
?>
<div class="chat-layout<?= $other ? ' has-thread' : '' ?>">
    <aside class="card chat-list">
        <h1>Chats</h1>
        <?php if (!$conversations): ?>
            <p class="muted small">No friends to chat with yet. <a href="people.php">Find people</a> and add them as friends.</p>
        <?php endif; ?>
        <?php foreach ($conversations as $c): ?>
            <a class="chat-item<?= (int)$c['id'] === $withId ? ' active' : '' ?><?= (int)$c['unread'] ? ' unread' : '' ?>"
               href="messages.php?with=<?= (int)$c['id'] ?>" data-chat-item="<?= (int)$c['id'] ?>">
                <?= avatar($c['name'], 'md') ?>
                <span class="chat-item-text">
                    <strong><?= e($c['name']) ?></strong>
                    <span class="muted small">
                        <?php if ($c['last_body'] !== null): ?>
                            <?= (int)$c['last_sender'] === $meId ? 'You: ' : '' ?><?= e(excerpt($c['last_body'], 40)) ?> · <?= e(time_ago($c['last_at'])) ?>
                        <?php else: ?>
                            Say hi to your friend
                        <?php endif; ?>
                    </span>
                </span>
                <?php if ((int)$c['unread']): ?><span class="badge"><?= (int)$c['unread'] ?></span><?php endif; ?>
            </a>
        <?php endforeach; ?>
    </aside>

    <section class="card chat-thread">
        <?php if (!$other): ?>
            <div class="chat-empty muted">
                <?= icon('chat') ?>
                <p>Select a friend to start chatting.</p>
            </div>
        <?php else: ?>
            <header class="chat-head">
                <a class="circle-btn chat-back" href="messages.php" title="Back to chats"><?= icon('back') ?></a>
                <a class="chat-head-user" href="user.php?id=<?= (int)$other['id'] ?>">
                    <?= avatar($other['name']) ?>
                    <strong><?= e($other['name']) ?></strong>
                </a>
                <?php if ($canSend): ?>
                    <span class="chat-head-actions">
                        <a class="circle-btn" href="call.php?with=<?= (int)$other['id'] ?>&amp;kind=audio" title="Audio call"><?= icon('phone') ?></a>
                        <a class="circle-btn" href="call.php?with=<?= (int)$other['id'] ?>&amp;kind=video" title="Video call"><?= icon('video') ?></a>
                    </span>
                <?php endif; ?>
            </header>

            <div class="chat-messages" id="chat-messages"
                 data-with="<?= (int)$other['id'] ?>" data-first="<?= $firstId ?>" data-can-react="<?= $canSend ? 1 : 0 ?>" data-last="<?= $lastId ?>" data-seen="<?= $seenId ?>">
                <?php if (!$messages): ?>
                    <p class="chat-hint muted small">You and <?= e($other['name']) ?> are friends. Say hello!</p>
                <?php endif; ?>
                <?php $prevDay = null; foreach ($messages as $m): $j = message_json($m, $meId); ?>
                    <?php if ($j['day'] !== $prevDay): $prevDay = $j['day']; ?>
                        <div class="chat-day" data-day="<?= e($j['day']) ?>"><?= e($j['day']) ?></div>
                    <?php endif; ?>
                    <div class="msg<?= $j['mine'] ? ' mine' : '' ?>" data-id="<?= $j['id'] ?>">
                        <div class="msg-body">
                            <div class="msg-bubble" title="<?= e($j['time']) ?>"><?= e($j['body']) ?></div>
                            <div class="msg-reacts"><?= reaction_chips_html($reactions[$j['id']] ?? []) ?></div>
                        </div>
                        <?php if ($canSend): ?><button class="msg-react-btn" type="button" title="React" aria-label="React">☺</button><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="chat-seen muted small" id="chat-seen" hidden>Seen</div>

            <?php if ($canSend): ?>
                <form class="chat-form" id="chat-form" method="post" action="messages.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="with" value="<?= (int)$other['id'] ?>">
                    <textarea name="body" rows="1" maxlength="<?= MESSAGE_MAX_LEN ?>" placeholder="Aa" required
                              aria-label="Message <?= e($other['name']) ?>"></textarea>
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

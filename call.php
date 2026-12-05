<?php
/**
 * Voice / video call screen, for 2 or more people.
 *   call.php?with=ID&kind=audio|video    call a friend
 *   call.php?group=ID&kind=audio|video   call a group (or join its running call)
 *   call.php?id=N                         join a call you were rung for / come back to your call
 */
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();
$meId = (int)$me['id'];

$callId = (int)($_GET['id'] ?? 0);
$withId = (int)($_GET['with'] ?? 0);
$groupId = (int)($_GET['group'] ?? 0);
$kind = ($_GET['kind'] ?? '') === 'video' ? 'video' : 'audio';

if ($callId) {
    $call = call_row($callId);
    $mine = $call ? call_member($callId, $meId) : null;
    $back = $call && $call['group_id'] ? 'messages.php?group=' . (int)$call['group_id'] : 'messages.php';
    if (!$call || $call['status'] !== 'active' || (!$mine && !($call['group_id'] && group_for((int)$call['group_id'], $meId)))) {
        flash('info', 'That call has ended.');
        redirect($back);
    }
    $kind = $call['kind'];
    $groupId = (int)$call['group_id'];
    $title = call_title($call, $meId);
} elseif ($groupId) {
    $group = group_for($groupId, $meId);
    if (!$group) {
        flash('error', 'That group could not be found.');
        redirect('messages.php');
    }
    $running = group_active_call($groupId);
    if ($running) {
        redirect('call.php?id=' . (int)$running['id']); // join the call that's already going
    }
    $title = $group['name'];
    $back = 'messages.php?group=' . $groupId;
} else {
    if (friendship_status($meId, $withId) !== 'friends') {
        flash('error', 'You can only call your friends.');
        redirect('messages.php');
    }
    $title = (string)q('SELECT name FROM users WHERE id = ?', [$withId])->fetchColumn();
    $back = 'messages.php?with=' . $withId;
}

$callConfig = [
    'id'    => $callId ?: null,
    'with'  => $withId ?: null,
    'group' => $groupId ?: null,
    'kind'  => $kind,
    'me'    => ['id' => $meId, 'name' => $me['name']],
    'title' => $title,
    'ice'   => $ice = call_ice_servers($meId),
    'turn'  => call_has_turn($ice),
    'back'  => $back,
    'max'   => CALL_MAX_PEOPLE,
];

$pageTitle = ($kind === 'video' ? 'Video call' : 'Call') . ' · ' . $title;
$inCall = true; // footer: don't load the incoming-call ringer here
$extraScripts = ['assets/js/call.js?v=4'];
require __DIR__ . '/includes/header.php';
?>
<section class="call-screen<?= $kind === 'video' ? ' is-video' : '' ?>" id="call-screen" data-call="<?= e(json_encode($callConfig)) ?>">
    <header class="call-top">
        <strong id="call-title"><?= e($title) ?></strong>
        <span class="call-status" id="call-status"><?= $callId ? 'Joining…' : 'Calling…' ?></span>
    </header>

    <div class="call-grid" id="call-grid" data-count="1">
        <div class="call-tile me" data-user="<?= $meId ?>">
            <video autoplay playsinline muted></video>
            <span class="call-tile-avatar"><?= avatar($me['name'], 'lg') ?></span>
            <span class="call-tile-name">You</span>
        </div>
    </div>

    <p class="call-hint" id="call-hint" hidden></p>

    <aside class="call-invite" id="call-invite" hidden>
        <div class="row-between">
            <strong>Add people</strong>
            <button class="circle-btn" type="button" id="call-invite-close" title="Close">✕</button>
        </div>
        <p class="muted small" id="call-invite-msg">Up to <?= CALL_MAX_PEOPLE ?> people can be in a call.</p>
        <div id="call-invite-list" class="call-invite-list"></div>
    </aside>

    <div class="call-controls">
        <button class="call-btn" type="button" id="call-mute" title="Mute microphone" aria-pressed="false"><?= icon('mic') ?></button>
        <?php if ($kind === 'video'): ?>
            <button class="call-btn" type="button" id="call-cam" title="Turn camera off" aria-pressed="false"><?= icon('video') ?></button>
        <?php endif; ?>
        <button class="call-btn" type="button" id="call-add" title="Add people"><?= icon('person_add') ?></button>
        <button class="call-btn call-hangup" type="button" id="call-hangup" title="Leave call"><?= icon('hangup') ?></button>
    </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>

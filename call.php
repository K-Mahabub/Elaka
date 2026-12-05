<?php
/**
 * Voice / video call screen.
 *   call.php?with=ID&kind=audio|video   start a call to a friend
 *   call.php?id=N                        join a call you accepted (or rejoin your own)
 */
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();
$meId = (int)$me['id'];

$callId = (int)($_GET['id'] ?? 0);
if ($callId) {
    $call = my_call($callId, $meId);
    if (!$call || !in_array($call['status'], ['ringing', 'active'], true)) {
        flash('info', 'That call has ended.');
        redirect($call ? 'messages.php?with=' . ((int)$call['caller_id'] === $meId ? (int)$call['callee_id'] : (int)$call['caller_id']) : 'messages.php');
    }
    $role = (int)$call['caller_id'] === $meId ? 'caller' : 'callee';
    $otherId = $role === 'caller' ? (int)$call['callee_id'] : (int)$call['caller_id'];
    $kind = $call['kind'];
} else {
    $role = 'caller';
    $otherId = (int)($_GET['with'] ?? 0);
    $kind = ($_GET['kind'] ?? '') === 'video' ? 'video' : 'audio';
    if (friendship_status($meId, $otherId) !== 'friends') {
        flash('error', 'You can only call your friends.');
        redirect('messages.php');
    }
}
$other = q('SELECT id, name FROM users WHERE id = ?', [$otherId])->fetch();
if (!$other) {
    redirect('messages.php');
}

$callConfig = [
    'role'  => $role,
    'id'    => $callId ?: null,
    'with'  => $otherId,
    'kind'  => $kind,
    'name'  => $other['name'],
    'ice'   => $ice = call_ice_servers($meId),
    'turn'  => call_has_turn($ice),
    'back'  => 'messages.php?with=' . $otherId,
];

$pageTitle = ($kind === 'video' ? 'Video call' : 'Call') . ' · ' . $other['name'];
$inCall = true; // footer: don't load the incoming-call ringer here
$extraScripts = ['assets/js/call.js?v=3'];
require __DIR__ . '/includes/header.php';
?>
<section class="call-screen<?= $kind === 'video' ? ' is-video' : '' ?>" id="call-screen" data-call="<?= e(json_encode($callConfig)) ?>">
    <video class="call-remote" id="call-remote" autoplay playsinline></video>
    <video class="call-local" id="call-local" autoplay playsinline muted></video>

    <div class="call-info">
        <?= avatar($other['name'], 'lg') ?>
        <h1><?= e($other['name']) ?></h1>
        <p class="call-status" id="call-status"><?= $role === 'caller' ? 'Calling…' : 'Connecting…' ?></p>
        <p class="call-hint" id="call-hint" hidden></p>
    </div>

    <div class="call-controls">
        <button class="call-btn" type="button" id="call-mute" title="Mute microphone" aria-pressed="false"><?= icon('mic') ?></button>
        <?php if ($kind === 'video'): ?>
            <button class="call-btn" type="button" id="call-cam" title="Turn camera off" aria-pressed="false"><?= icon('video') ?></button>
        <?php endif; ?>
        <button class="call-btn call-hangup" type="button" id="call-hangup" title="End call"><?= icon('hangup') ?></button>
    </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>

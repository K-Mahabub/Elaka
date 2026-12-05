<?php
/**
 * Outage incident actions: confirm / dispute, post an update, follow, and the trusted / moderator tools
 * (verify, status, restoration estimate, remove). Deleting or flagging individual reports and updates reuses actions.php.
 */
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();

if (!is_post()) {
    redirect('outages.php');
}
verify_csrf();

$id = (int)input('id');
$inc = get_outage_incident($id);
if (!$inc) {
    flash('error', 'That outage no longer exists.');
    redirect('outages.php');
}
$back = safe_return(input('return') ?: null, outage_url($id));
[$allowed] = outage_access($inc);
if (!$allowed) {
    flash('error', 'You can only interact with outages in your area.');
    redirect('outages.php');
}

$uid = (int)$me['id'];
$isMod = outage_can_resolve($me);
$canVerify = outage_can_verify($me);
$open = !$inc['is_removed'] && $inc['status'] !== 'restored';

switch (input('action')) {
    case 'vote':
        $vote = input('vote');
        if (!$open) {
            flash('error', 'This outage is closed. Report a new one if the problem is back.');
            break;
        }
        if (outage_has_reported($id, $uid)) {
            flash('info', 'You reported this outage, so it already counts as your confirmation.');
            break;
        }
        if ($vote === 'clear') {
            q('DELETE FROM outage_votes WHERE incident_id = ? AND user_id = ?', [$id, $uid]);
            flash('success', 'Your vote was removed.');
            break;
        }
        if (!in_array($vote, ['confirm', 'dispute'], true)) {
            break;
        }
        q(
            'INSERT INTO outage_votes (incident_id, user_id, vote) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE vote = VALUES(vote), created_at = NOW()',
            [$id, $uid, $vote]
        );
        if ($vote === 'confirm') {
            outage_subscribe($id, $uid);
        }
        $auto = outage_apply_auto_status($id);
        flash('success', ($vote === 'confirm' ? 'Thanks for confirming. You will be notified about updates.' : 'Thanks. Your dispute was recorded.')
            . ($auto === 'confirmed' ? ' The outage is now confirmed.' : ''));
        break;

    case 'update':
        $kind = input('kind');
        $kinds = outage_update_kinds();
        $body = input('body');
        if (!$open) {
            flash('error', 'This outage is closed. Report a new one if the problem is back.');
            break;
        }
        if (!isset($kinds[$kind])) {
            $kind = 'info';
        }
        if ($body === '') {
            $body = (string)$kinds[$kind]['default'];
        }
        $error = null;
        if (honeypot_tripped()) {
            $error = 'Update rejected.';
        } elseif (mb_strlen($body) < 3 || mb_strlen($body) > 1000) {
            $error = 'Write an update of 3–1000 characters.';
        } elseif (count_links($body) > config('max_links_per_post')) {
            $error = 'Too many links in this update.';
        } elseif (!$isMod && rate_limited('comments', $uid, (int)config('rate_limit_comments'))) {
            $error = 'You are posting too quickly. Please slow down.';
        } elseif (!$inc['primary_post_id']) {
            $error = 'Updates are unavailable for this outage.';
        }
        if ($error) {
            flash('error', $error);
            redirect($back . '#update-form');
        }

        $anon = input('is_anonymous') ? 1 : 0;
        $pdo = db();
        $pdo->beginTransaction();
        try {
            q('INSERT INTO comments (post_id, user_id, body, is_anonymous) VALUES (?, ?, ?, ?)', [$inc['primary_post_id'], $uid, $body, $anon]);
            $cid = (int)$pdo->lastInsertId();
            $uRow = outage_add_timeline($id, $kind, $uid, ['comment_id' => $cid]);
            outage_subscribe($id, $uid);
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }

        // A trusted local / moderator reporting a repair crew moves the incident to Repairing.
        if ($kind === 'crew' && $canVerify && in_array($inc['status'], ['reported', 'confirmed'], true)) {
            outage_set_status($inc, 'repairing', $uid, 'Repair crew reported on site.');
        } else {
            $who = $anon ? 'A neighbour' : $me['name'];
            outage_notify_subscribers($inc, $kinds[$kind]['icon'] . " $who on " . outage_label($inc) . ': ' . excerpt($body, 120), $uid);
        }
        $auto = outage_apply_auto_status($id);
        flash('success', 'Update posted.' . ($auto === 'restored' ? ' Enough neighbours say it is back: the outage is marked restored.' : ''));
        redirect($back . '#u' . $uRow);

    case 'follow':
        outage_subscribe($id, $uid);
        flash('success', 'You will be notified about status changes and restoration estimates.');
        break;

    case 'unfollow':
        q('DELETE FROM outage_subscriptions WHERE incident_id = ? AND user_id = ?', [$id, $uid]);
        flash('success', 'You will no longer be notified about this outage.');
        break;

    case 'verify':
        if (!$canVerify) {
            flash('error', 'Only trusted locals and moderators can verify outages.');
            break;
        }
        if ($inc['is_removed']) {
            break;
        }
        outage_verify($inc, $me);
        flash('success', 'Outage verified.');
        break;

    case 'set_status':
        $status = input('status');
        if (!isset(outage_statuses()[$status]) || $inc['is_removed']) {
            break;
        }
        // Trusted locals may move an outage between Reported / Confirmed / Repairing;
        // marking it restored or reopening a restored one is for moderators.
        $needsMod = $status === 'restored' || $inc['status'] === 'restored';
        if (($needsMod && !$isMod) || (!$needsMod && !$canVerify)) {
            flash('error', $needsMod ? 'Only moderators can resolve or reopen outages.' : 'Only trusted locals and moderators can change the status.');
            break;
        }
        $note = mb_substr(input('note'), 0, 200);
        outage_set_status($inc, $status, $uid, $note);
        flash('success', 'Status set to ' . outage_statuses()[$status]['label'] . '.');
        break;

    case 'set_eta':
        if (!$canVerify || !$open) {
            flash('error', 'Only trusted locals and moderators can set a restoration estimate on open outages.');
            break;
        }
        $raw = input('eta');
        $ts = $raw === '' ? null : (strtotime($raw) ?: false);
        if ($ts === false || ($ts !== null && ($ts < time() - 600 || $ts > time() + 30 * 86400))) {
            flash('error', 'Enter a time within the next 30 days, or leave it empty to clear the estimate.');
            break;
        }
        outage_set_eta($inc, $ts, $uid);
        flash('success', $ts ? 'Estimated restoration set.' : 'Estimate cleared.');
        break;

    case 'remove':
    case 'unremove':
        if (!$isMod) {
            break;
        }
        $remove = input('action') === 'remove';
        q('UPDATE outage_incidents SET is_removed = ? WHERE id = ?', [$remove ? 1 : 0, $id]);
        // Hide / restore the report posts too, and close their open flags like moderation.php does.
        q(
            "UPDATE posts p JOIN outage_reports orp ON orp.post_id = p.id SET p.status = ? WHERE orp.incident_id = ? AND p.status = ?",
            $remove ? ['removed', $id, 'active'] : ['active', $id, 'removed']
        );
        if ($remove) {
            q(
                "UPDATE reports r JOIN outage_reports orp ON orp.post_id = r.post_id
                 SET r.status = 'resolved', r.resolved_by = ? WHERE orp.incident_id = ? AND r.status = 'open' AND r.comment_id IS NULL",
                [$uid, $id]
            );
        }
        flash('success', $remove ? 'Outage and its reports removed.' : 'Outage restored.');
        break;

    default:
        flash('error', 'Unknown action.');
}

redirect($back);

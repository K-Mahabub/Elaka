<?php
/** A single outage incident: status, affected area map, confirm / dispute, timeline, reports and manager tools. */
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();

$id = (int)($_GET['id'] ?? 0);
$inc = get_outage_incident($id);
if (!$inc) {
    http_response_code(404);
    flash('error', 'That outage no longer exists.');
    redirect('outages.php');
}

[$allowed, $reason] = outage_access($inc);
if (!$allowed) {
    $pageTitle = 'Outage unavailable';
    require __DIR__ . '/includes/header.php';
    $distance = outage_distance($inc);
    $messages = [
        'removed'      => ['🚫', 'This outage is no longer available', 'It was removed or is under review by moderators.'],
        'no_location'  => ['📡', 'Share your location to view this outage', 'Outages are visible to people near the affected area.'],
        'out_of_range' => ['📍', 'You are outside this outage\'s area', 'You are about ' . format_distance((float)$distance) . ' away.'],
    ][$reason] ?? ['🚫', 'Unavailable', ''];
    ?>
    <section class="card hero">
        <div class="hero-icon"><?= $messages[0] ?></div>
        <h1><?= e($messages[1]) ?></h1>
        <p><?= e($messages[2]) ?></p>
        <p><a class="btn btn-primary" href="<?= $reason === 'no_location' ? 'location.php' : 'outages.php' ?>"><?= $reason === 'no_location' ? 'Set my location' : 'Back to outages' ?></a></p>
    </section>
    <?php
    require __DIR__ . '/includes/footer.php';
    exit;
}

$uid = (int)$me['id'];
$isMod = outage_can_resolve($me);
$canVerify = outage_can_verify($me);
$util = outage_utility($inc['utility']);
$open = !$inc['is_removed'] && $inc['status'] !== 'restored';
$reported = outage_has_reported($id, $uid);
$following = outage_is_subscribed($id, $uid);
$reports = outage_reports($id, $isMod);
$photos = outage_photos_by_post(array_column($reports, 'id'));
$timeline = outage_timeline($id, $isMod);
$distance = outage_distance($inc);
$claims = $open ? outage_restore_claims($id) : 0;
$disputed = $open && outage_is_disputed($inc);
$self = outage_url($id);
$title = $util['noun'] . ($inc['area_name'] ? ' · ' . $inc['area_name'] : '');

[$clat, $clng] = outage_map_point($inc);
$loc = user_location();
$mapCfg = [
    'center' => [$clat, $clng], 'zoom' => 15,
    'areas' => [['center' => [$clat, $clng], 'radius' => (int)$inc['affected_radius_m'], 'color' => $util['color'], 'dashed' => !$open, 'title' => 'Estimated affected area']],
    'fitAreas' => true,
    'markers' => [['lat' => $clat, 'lng' => $clng, 'icon' => $util['icon'], 'cls' => 'outage-pin outage-pin-' . $inc['status'], 'title' => $title]],
    'me' => $loc ? [$loc['lat'], $loc['lng']] : null,
];
if ($isMod) { // moderators see the individual (exact) report points
    foreach ($reports as $r) {
        $mapCfg['markers'][] = ['lat' => (float)$r['lat'], 'lng' => (float)$r['lng'], 'icon' => '📣', 'cls' => 'outage-pin-report', 'title' => 'Report #' . (int)$r['id'] . ' (' . $r['status'] . ')'];
    }
}

$steps = ['reported', 'confirmed', 'repairing', 'restored'];
$stepIndex = array_search($inc['status'], $steps, true);

$pageTitle = $title;
$needsMap = true;
$extraScripts = ['assets/js/pets.js?v=1']; // photo gallery helper
require __DIR__ . '/includes/header.php';
?>
<p><a href="outages.php" class="back-link"><?= icon('back') ?> Utility outages</a></p>

<?php if ($inc['is_removed']): ?>
    <div class="flash flash-warning">This outage was <strong>removed</strong> by a moderator and is not visible to the community.</div>
<?php elseif ($inc['status'] === 'restored'): ?>
    <div class="flash flash-success">💡 Restored <?= $inc['restored_at'] ? e(time_ago($inc['restored_at'])) : '' ?> after <?= e(outage_elapsed($inc)) ?>.
        Still out where you are? <a href="outage_report.php?utility=<?= e($inc['utility']) ?>">Report it again</a>.</div>
<?php endif; ?>
<?php if ($disputed): ?>
    <div class="flash flash-warning">⚠ Several neighbours dispute this outage. Moderators have been asked to review it.</div>
<?php endif; ?>

<div class="post-layout outage-page">
    <div>
        <article class="card outage-full outage-<?= e($inc['utility']) ?>">
            <div class="outage-badges">
                <?= outage_utility_badge($inc['utility']) ?>
                <?= outage_status_badge($inc['status']) ?>
                <?php if ($inc['is_verified']): ?><span class="verified" title="Verified">✔ Verified<?= $inc['verifier_name'] ? ' by ' . e($inc['verifier_name']) : '' ?></span><?php endif; ?>
            </div>
            <h1 class="post-title"><?= $util['icon'] ?> <?= e($title) ?></h1>

            <ol class="outage-steps" aria-label="Status">
                <?php foreach ($steps as $i => $st): $s = outage_statuses()[$st]; ?>
                    <li class="<?= $i < $stepIndex ? 'done' : ($i === $stepIndex ? 'current' : '') ?>"><span><?= $s['icon'] ?></span> <?= e($s['label']) ?></li>
                <?php endforeach; ?>
            </ol>

            <dl class="facts">
                <dt>🕒 Started</dt><dd><?= e(format_datetime($inc['started_at'])) ?> <span class="muted">(<?= e(time_ago($inc['started_at'])) ?>)</span></dd>
                <dt>⏱ <?= $open ? 'Out for' : 'Lasted' ?></dt><dd><?= e(outage_elapsed($inc)) ?></dd>
                <?php if ($inc['estimated_restore_at'] && $open): ?>
                    <dt>🔧 Estimated back</dt><dd><strong><?= e(format_datetime($inc['estimated_restore_at'])) ?></strong>
                        <span class="muted">(<?= e(strtotime($inc['estimated_restore_at']) > time() ? time_until($inc['estimated_restore_at']) : 'overdue') ?>)</span></dd>
                <?php elseif ($open): ?>
                    <dt>🔧 Estimated back</dt><dd class="muted">No estimate yet</dd>
                <?php endif; ?>
                <?php if ($inc['restored_at']): ?><dt>💡 Restored</dt><dd><?= e(format_datetime($inc['restored_at'])) ?><?= $inc['resolver_name'] ? ' · by ' . e($inc['resolver_name']) : '' ?></dd><?php endif; ?>
                <dt>📍 Area</dt><dd><?= e($inc['area_name'] ?: 'Unnamed area') ?> · about <?= e(format_radius((int)$inc['affected_radius_m'])) ?> around the estimated centre
                    <?php if ($distance !== null): ?><span class="muted">· <?= e(format_distance($distance)) ?> from you</span><?php endif; ?></dd>
                <dt>👥 Support</dt><dd>📣 <?= (int)$inc['report_count'] ?> report<?= (int)$inc['report_count'] === 1 ? '' : 's' ?>
                    · 👍 <?= (int)$inc['confirm_count'] ?> confirmed · 👎 <?= (int)$inc['dispute_count'] ?> disputed
                    <?php if ($claims): ?> · ✅ <?= $claims ?> say it is back<?php endif; ?></dd>
            </dl>

            <div class="post-actions outage-actions">
                <?php if ($open && !$reported): ?>
                    <?php foreach (['confirm' => ['👍 Affects me too', 'btn-primary'], 'dispute' => ['👎 Not out here', '']] as $v => [$label, $cls]): ?>
                        <form method="post" action="outage_actions.php" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="vote">
                            <input type="hidden" name="id" value="<?= $id ?>">
                            <input type="hidden" name="vote" value="<?= $inc['my_vote'] === $v ? 'clear' : $v ?>">
                            <button class="btn btn-sm <?= $inc['my_vote'] === $v ? 'btn-success' : $cls ?>" type="submit" title="<?= $inc['my_vote'] === $v ? 'Click to undo' : '' ?>">
                                <?= $inc['my_vote'] === $v ? '✓ ' : '' ?><?= $label ?></button>
                        </form>
                    <?php endforeach; ?>
                <?php elseif ($reported): ?>
                    <span class="sub-tag">You reported this</span>
                <?php endif; ?>
                <form method="post" action="outage_actions.php" class="inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="<?= $following ? 'unfollow' : 'follow' ?>">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <button class="btn btn-sm" type="submit"><?= $following ? '🔕 Unfollow' : '🔔 Follow updates' ?></button>
                </form>
                <?php if ($open): ?><a class="btn btn-sm" href="#update-form">✍ Post an update</a><?php endif; ?>
            </div>
        </article>

        <?php if ($canVerify): ?>
            <section class="card outage-manage">
                <h2><?= $isMod ? 'Moderator tools' : 'Trusted local tools' ?></h2>
                <div class="outage-manage-row">
                    <?php if (!$inc['is_verified'] && !$inc['is_removed']): ?>
                        <form method="post" action="outage_actions.php" class="inline">
                            <?= csrf_field() ?><input type="hidden" name="action" value="verify"><input type="hidden" name="id" value="<?= $id ?>">
                            <button class="btn btn-sm btn-success" type="submit">✔ Verify outage</button>
                        </form>
                    <?php endif; ?>
                    <?php foreach (outage_statuses() as $st => $s):
                        if ($st === $inc['status'] || $inc['is_removed']) continue;
                        if (($st === 'restored' || $inc['status'] === 'restored') && !$isMod) continue; ?>
                        <form method="post" action="outage_actions.php" class="inline"<?= $st === 'restored' ? ' data-confirm="Mark this outage as restored? Followers will be notified."' : '' ?>>
                            <?= csrf_field() ?><input type="hidden" name="action" value="set_status"><input type="hidden" name="id" value="<?= $id ?>">
                            <input type="hidden" name="status" value="<?= e($st) ?>">
                            <button class="btn btn-sm<?= $st === 'restored' ? ' btn-primary' : '' ?>" type="submit"><?= $inc['status'] === 'restored' ? 'Reopen as ' : 'Set ' ?><?= $s['icon'] ?> <?= e($s['label']) ?></button>
                        </form>
                    <?php endforeach; ?>
                </div>
                <?php if ($open): ?>
                    <form method="post" action="outage_actions.php" class="form outage-eta-form">
                        <?= csrf_field() ?><input type="hidden" name="action" value="set_eta"><input type="hidden" name="id" value="<?= $id ?>">
                        <label>Estimated restoration
                            <input type="datetime-local" name="eta" value="<?= $inc['estimated_restore_at'] ? e(datetime_local(strtotime($inc['estimated_restore_at']))) : '' ?>" min="<?= e(datetime_local()) ?>">
                        </label>
                        <button class="btn btn-sm" type="submit">Save estimate</button>
                        <small class="muted">Leave empty to clear. Followers are notified.</small>
                    </form>
                <?php endif; ?>
                <?php if ($isMod): ?>
                    <form method="post" action="outage_actions.php" class="inline" data-confirm="<?= $inc['is_removed'] ? 'Restore this outage and its reports?' : 'Remove this outage and hide all of its reports?' ?>">
                        <?= csrf_field() ?><input type="hidden" name="action" value="<?= $inc['is_removed'] ? 'unremove' : 'remove' ?>"><input type="hidden" name="id" value="<?= $id ?>">
                        <button class="btn btn-sm <?= $inc['is_removed'] ? 'btn-success' : 'btn-danger' ?>" type="submit"><?= $inc['is_removed'] ? 'Restore outage' : 'Remove outage' ?></button>
                    </form>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <section class="card outage-timeline" id="updates">
            <h2>Updates</h2>
            <?php if ($open && $inc['primary_post_id']): ?>
                <form method="post" action="outage_actions.php" class="form outage-update-form" id="update-form">
                    <?= csrf_field() ?>
                    <?= honeypot_field() ?>
                    <input type="hidden" name="action" value="update">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <div class="chips">
                        <?php foreach (outage_update_kinds() as $k => $kd): ?>
                            <label class="chip-radio"><input type="radio" name="kind" value="<?= e($k) ?>" <?= $k === 'info' ? 'checked' : '' ?>>
                                <span><?= $kd['icon'] ?> <?= e($kd['label']) ?></span></label>
                        <?php endforeach; ?>
                    </div>
                    <textarea name="body" rows="2" maxlength="1000" placeholder="What's the situation where you are? (optional for quick updates)"></textarea>
                    <div class="form-actions">
                        <label class="check"><input type="checkbox" name="is_anonymous" value="1"> <span>Hide my name</span></label>
                        <button class="btn btn-primary btn-sm" type="submit">Post update</button>
                    </div>
                </form>
            <?php endif; ?>

            <?php if (!$timeline): ?><p class="muted">No updates yet.</p><?php endif; ?>
            <ul class="outage-feed">
                <?php foreach ($timeline as $t):
                    $removed = $t['comment_id'] && $t['comment_status'] !== 'active';
                    $who = $t['comment_id'] ? author_label($t) : ($t['author_name'] ? $t['author_name'] : 'Elaka');
                    $kd = outage_update_kinds()[$t['kind']] ?? null; ?>
                    <li class="outage-feed-item outage-feed-<?= e($t['kind']) ?><?= $removed ? ' removed' : '' ?>" id="u<?= (int)$t['id'] ?>">
                        <?php if ($kd): ?>
                            <span class="outage-feed-ic"><?= $kd['icon'] ?></span>
                            <div>
                                <div class="comment-head"><strong><?= e($who) ?></strong>
                                    <?php if (!$t['is_anonymous'] && $t['author_role'] && $t['author_role'] !== 'user'): ?><span class="role-tag role-<?= e($t['author_role']) ?>"><?= e(ROLE_LABELS[$t['author_role']]) ?></span><?php endif; ?>
                                    <span class="muted small"><?= e($kd['label']) ?> · <?= e(time_ago($t['created_at'])) ?><?= $removed ? ' · removed' : '' ?></span></div>
                                <div class="comment-body"><?= render_text($t['body']) ?></div>
                                <div class="comment-tools">
                                    <?php if ((int)$t['user_id'] === $uid || $isMod): ?>
                                        <?php if (!$removed): ?>
                                            <form method="post" action="actions.php" class="inline" data-confirm="Delete this update?">
                                                <?= csrf_field() ?><input type="hidden" name="action" value="delete_comment"><input type="hidden" name="comment_id" value="<?= (int)$t['comment_id'] ?>">
                                                <button class="linklike" type="submit">Delete</button>
                                            </form>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <form method="post" action="actions.php" class="inline" data-confirm="Report this update to moderators?">
                                            <?= csrf_field() ?><input type="hidden" name="action" value="report"><input type="hidden" name="comment_id" value="<?= (int)$t['comment_id'] ?>">
                                            <input type="hidden" name="reason" value="misinformation">
                                            <button class="linklike" type="submit">Report</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php else: ?>
                            <?php
                            $sys = match ($t['kind']) {
                                'reported' => ['📣', 'New report' . ($t['note'] ? ' from ' . $t['note'] : '')],
                                'status'   => [outage_statuses()[$t['status_to']]['icon'] ?? '🔄', 'Status: ' . (outage_statuses()[$t['status_to']]['label'] ?? $t['status_to'])],
                                'reopened' => ['⚠', 'Reopened as ' . (outage_statuses()[$t['status_to']]['label'] ?? $t['status_to'])],
                                'eta'      => ['🕒', $t['eta'] ? 'Estimated restoration: ' . format_datetime($t['eta']) : 'Restoration estimate withdrawn'],
                                'verified' => ['✔', 'Verified'],
                                default    => ['•', $t['kind']],
                            };
                            // Reporters are never named in the timeline; staff actions show who acted.
                            $actor = $t['kind'] !== 'reported' && $t['author_name'] ? ' by ' . $t['author_name'] : ($t['kind'] === 'reported' ? '' : ' automatically');
                            ?>
                            <span class="outage-feed-ic"><?= $sys[0] ?></span>
                            <div class="outage-feed-sys">
                                <strong><?= e($sys[1]) ?></strong><span class="muted small"><?= e($actor) ?> · <?= e(time_ago($t['created_at'])) ?></span>
                                <?php if ($t['note'] && $t['kind'] !== 'reported'): ?><div class="small muted"><?= e($t['note']) ?></div><?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>

        <section class="card outage-reports" id="reports">
            <h2>Reports (<?= count(array_filter($reports, fn($r) => $r['status'] === 'active')) ?>)</h2>
            <?php if (!$reports): ?><p class="muted">The individual reports have expired. The summary above is kept for the outage history.</p><?php endif; ?>
            <?php foreach ($reports as $r): $rPhotos = $photos[(int)$r['id']] ?? []; ?>
                <div class="outage-report<?= $r['status'] !== 'active' ? ' removed' : '' ?>" id="r<?= (int)$r['id'] ?>">
                    <?= avatar($r['author_name'], 'sm', (bool)$r['is_anonymous']) ?>
                    <div class="outage-report-main">
                        <div class="comment-head">
                            <strong><?= e(author_label($r)) ?></strong>
                            <?php if ((int)$r['user_id'] === $uid): ?><span class="role-tag">You</span><?php endif; ?>
                            <span class="muted small">reported <?= e(time_ago($r['created_at'])) ?> · out since <?= e(format_datetime($r['started_at'])) ?><?= $r['status'] !== 'active' ? ' · ' . e($r['status']) : '' ?></span>
                        </div>
                        <?php if ($r['location_text']): ?><div class="small">📍 <?= e($r['location_text']) ?></div><?php endif; ?>
                        <div class="comment-body"><?= render_text($r['body']) ?></div>
                        <?php if ($rPhotos): ?>
                            <div class="outage-photos">
                                <?php foreach ($rPhotos as $ph): ?>
                                    <a href="<?= e(image_url($ph)) ?>" target="_blank" rel="noopener"><img src="<?= e(image_url($ph)) ?>" alt="Outage photo" loading="lazy"></a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <div class="comment-tools">
                            <?php if ((int)$r['user_id'] === $uid || $isMod): ?>
                                <form method="post" action="actions.php" class="inline" data-confirm="<?= (int)$r['user_id'] === $uid ? 'Delete your report permanently?' : 'Remove this report?' ?>">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="delete_post"><input type="hidden" name="post_id" value="<?= (int)$r['id'] ?>">
                                    <button class="linklike" type="submit"><?= (int)$r['user_id'] === $uid ? 'Delete my report' : 'Remove' ?></button>
                                </form>
                            <?php endif; ?>
                            <?php if ((int)$r['user_id'] !== $uid): ?>
                                <details class="report-box inline">
                                    <summary class="linklike">Flag</summary>
                                    <form method="post" action="actions.php" class="form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="report">
                                        <input type="hidden" name="post_id" value="<?= (int)$r['id'] ?>">
                                        <select name="reason" required>
                                            <?php foreach (report_reasons() as $k => $l): ?><option value="<?= e($k) ?>" <?= $k === 'misinformation' ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
                                        </select>
                                        <textarea name="details" rows="2" maxlength="500" placeholder="Anything moderators should know? (optional)"></textarea>
                                        <button class="btn btn-sm btn-danger" type="submit">Send report</button>
                                    </form>
                                </details>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>
    </div>

    <aside>
        <div class="sticky">
            <div class="card map-card">
                <div class="map map-sm" data-map='<?= e(json_encode($mapCfg)) ?>'></div>
                <p class="small muted">The shaded circle is the estimated affected area based on <?= (int)$inc['report_count'] ?> report<?= (int)$inc['report_count'] === 1 ? '' : 's' ?>.
                    <?= $isMod ? '📣 = exact report points (moderators only).' : 'Locations are approximate to protect reporters.' ?></p>
            </div>
            <div class="card small">
                <h3>Is it out for you too?</h3>
                <p class="muted">Confirming helps neighbours and moderators see how big the outage is. When it comes back, post “It is back for me”. After <?= (int)outage_cfg('restore_claims') ?> such updates it is marked restored.</p>
                <?php if (!$open): ?><p><a class="btn btn-sm btn-danger" href="outage_report.php?utility=<?= e($inc['utility']) ?>">📣 Report a new outage</a></p><?php endif; ?>
            </div>
        </div>
    </aside>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>

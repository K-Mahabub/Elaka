<?php
/** @var array $inc  row from fetch_nearby_outages() */
$ocUtil = outage_utility($inc['utility']);
$ocUrl = outage_url((int)$inc['id']);
$ocDone = $inc['status'] === 'restored';
?>
<article class="card outage-card outage-<?= e($inc['utility']) ?><?= $ocDone ? ' is-restored' : '' ?>" id="o<?= (int)$inc['id'] ?>">
    <a class="outage-thumb" href="<?= e($ocUrl) ?>">
        <?php if (!empty($inc['photo'])): ?>
            <img src="<?= e(image_url($inc['photo'])) ?>" alt="" loading="lazy">
        <?php else: ?>
            <span class="outage-thumb-emoji" aria-hidden="true"><?= $ocUtil['icon'] ?></span>
        <?php endif; ?>
    </a>
    <div class="outage-card-body">
        <div class="outage-badges">
            <?= outage_utility_badge($inc['utility']) ?>
            <?= outage_status_badge($inc['status']) ?>
            <?php if ($inc['is_verified']): ?><span class="verified" title="Verified by a trusted local or moderator">✔ Verified</span><?php endif; ?>
            <?php if (!$ocDone && outage_is_disputed($inc)): ?><span class="sub-tag">⚠ Disputed</span><?php endif; ?>
        </div>
        <h3 class="post-title"><a href="<?= e($ocUrl) ?>"><?= e($ocUtil['noun']) ?><?= $inc['area_name'] ? ' · ' . e($inc['area_name']) : '' ?></a></h3>
        <p class="post-sub">
            <?= $ocDone ? 'Lasted' : 'Out for' ?> <strong><?= e(outage_elapsed($inc)) ?></strong>
            · started <?= e(time_ago($inc['started_at'])) ?>
            <?php if (isset($inc['distance'])): ?> · <?= e(format_distance((float)$inc['distance'])) ?> away<?php endif; ?>
            · ~<?= e(format_radius((int)$inc['affected_radius_m'])) ?> area
        </p>
        <p class="outage-counts small">
            <span title="Reports">📣 <?= (int)$inc['report_count'] ?></span>
            <span title="Confirmations">👍 <?= (int)$inc['confirm_count'] ?></span>
            <span title="Disputes">👎 <?= (int)$inc['dispute_count'] ?></span>
            <?php if (!$ocDone && $inc['estimated_restore_at']): ?>
                <span class="outage-eta" title="Estimated restoration">🕒 ETA <?= e(strtotime($inc['estimated_restore_at']) > time() ? time_until($inc['estimated_restore_at']) : 'overdue') ?></span>
            <?php endif; ?>
            <?php if ($ocDone && $inc['restored_at']): ?><span>💡 restored <?= e(time_ago($inc['restored_at'])) ?></span><?php endif; ?>
            <?php if (!empty($inc['my_vote'])): ?><span class="muted">· you <?= $inc['my_vote'] === 'confirm' ? 'confirmed' : 'disputed' ?></span><?php endif; ?>
        </p>
    </div>
</article>

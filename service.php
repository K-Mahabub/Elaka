<?php
/** One service provider: full details, contact buttons, map, and owner / admin actions. */
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();

$svc = get_service((int)($_GET['id'] ?? 0));
if (!$svc || !service_can_view($svc, $me)) {
    http_response_code(404);
    flash('error', 'That service listing does not exist or is not approved yet.');
    redirect('services.php');
}

$id = (int)$svc['id'];
$cat = service_category($svc['category']);
$isOwner = (int)$svc['user_id'] === (int)$me['id'];
$canReview = service_can_review($me);
$loc = user_location();
$distance = $loc ? haversine($loc['lat'], $loc['lng'], (float)$svc['lat'], (float)$svc['lng']) : null;
$self = service_url($id);

$pageTitle = $svc['name'];
$needsMap = true;
require __DIR__ . '/includes/header.php';
?>
<p><a href="<?= $isOwner && $svc['status'] !== 'approved' ? 'services.php?mine=1' : 'services.php' ?>" class="back-link"><?= icon('back') ?> Service directory</a></p>

<?php if ($svc['status'] === 'pending'): ?>
    <div class="flash flash-info">This listing is <strong>waiting for admin review</strong> and is not visible in the directory yet.</div>
<?php elseif ($svc['status'] === 'rejected'): ?>
    <div class="flash flash-warning">This listing was <strong>not approved</strong><?= $svc['review_note'] ? ': ' . e($svc['review_note']) : '.' ?>
        <?php if ($isOwner): ?> You can <a href="service_submit.php?edit=<?= $id ?>">edit and resubmit it</a>.<?php endif; ?></div>
<?php endif; ?>

<div class="post-layout">
    <article class="card post-full sv-full">
        <div class="sv-card-head">
            <span class="sv-ic sv-ic-lg" aria-hidden="true"><?= $cat['icon'] ?></span>
            <div class="sv-card-title">
                <div class="mk-badges">
                    <?= service_category_badge($svc['category']) ?>
                    <?php if ($isOwner || $canReview): ?><?= service_status_badge($svc['status']) ?><?php endif; ?>
                </div>
                <h1 class="post-title sv-name"><?= e($svc['name']) ?></h1>
            </div>
        </div>

        <dl class="facts">
            <dt>🧰 Service</dt><dd><?= e($cat['label']) ?></dd>
            <dt>📞 Phone</dt><dd><a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $svc['phone'])) ?>"><?= e($svc['phone']) ?></a><?= $svc['whatsapp'] ? ' · WhatsApp' : '' ?></dd>
            <?php if ($svc['email']): ?><dt>📧 Email</dt><dd><a href="mailto:<?= e($svc['email']) ?>"><?= e($svc['email']) ?></a></dd><?php endif; ?>
            <dt>📍 Address</dt><dd><?= e($svc['address']) ?><?= $distance !== null ? ' · ' . e(format_distance($distance)) . ' from you' : '' ?></dd>
            <?php if ($svc['hours']): ?><dt>🕒 Hours</dt><dd><?= e($svc['hours']) ?></dd><?php endif; ?>
            <dt>🗓 Listed</dt><dd><?= e(date('j M Y', strtotime($svc['created_at']))) ?><?php if ($svc['status'] === 'approved' && $svc['reviewed_at']): ?> · ✔ approved <?= e(time_ago($svc['reviewed_at'])) ?><?php endif; ?></dd>
        </dl>

        <h2 class="mk-section-title">Details</h2>
        <div class="post-body"><?= $svc['details'] ? render_text($svc['details']) : '<span class="muted">No extra details given.</span>' ?></div>
    </article>

    <aside>
        <?php if ($canReview): ?>
            <section class="card mk-manage">
                <h2>Admin review</h2>
                <p class="small muted">Submitted by <a href="user.php?id=<?= (int)$svc['user_id'] ?>"><?= e($svc['submitter_name']) ?></a> · <?= e(time_ago($svc['created_at'])) ?>
                    <?php if ($svc['reviewer_name']): ?><br>Last reviewed by <?= e($svc['reviewer_name']) ?> · <?= e(time_ago($svc['reviewed_at'])) ?><?php endif; ?></p>
                <form method="post" action="service_actions.php" class="sv-review-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <input type="hidden" name="return" value="<?= e($self) ?>">
                    <input type="text" name="note" maxlength="255" placeholder="Note to the submitter (optional)" aria-label="Review note">
                    <div class="mk-status-actions">
                        <?php if ($svc['status'] !== 'approved'): ?>
                            <button class="btn btn-sm btn-success" type="submit" name="action" value="approve">✔ Approve</button>
                        <?php endif; ?>
                        <?php if ($svc['status'] !== 'rejected'): ?>
                            <button class="btn btn-sm btn-danger" type="submit" name="action" value="reject"><?= $svc['status'] === 'approved' ? 'Unpublish' : '✖ Reject' ?></button>
                        <?php endif; ?>
                    </div>
                </form>
            </section>
        <?php endif; ?>

        <?php if ($isOwner): ?>
            <section class="card mk-manage">
                <h2>Manage your listing</h2>
                <p class="small muted"><?= e(service_statuses()[$svc['status']]['hint']) ?>. Edits are re-checked by an admin before they go live.</p>
                <div class="mk-status-actions">
                    <a class="btn btn-sm" href="service_submit.php?edit=<?= $id ?>">✏️ Edit</a>
                    <form method="post" action="service_actions.php" class="inline" data-confirm="Delete this service listing permanently?">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= $id ?>">
                        <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                    </form>
                </div>
            </section>
        <?php endif; ?>

        <section class="card mk-seller">
            <h2>Contact</h2>
            <div class="mk-contact">
                <?php foreach (service_contact_links($svc) as [$kind, $label, $href]): ?>
                    <a class="btn mk-contact-<?= e($kind) ?>" href="<?= e($href) ?>"<?= $kind === 'whatsapp' ? ' target="_blank" rel="noopener noreferrer"' : '' ?>><?= e($label) ?></a>
                <?php endforeach; ?>
            </div>
        </section>

        <div class="card map-card">
            <div class="map map-sm" data-map='<?= e(json_encode([
                'center' => [(float)$svc['lat'], (float)$svc['lng']],
                'zoom' => 15,
                'markers' => [['lat' => (float)$svc['lat'], 'lng' => (float)$svc['lng'], 'icon' => $cat['icon'], 'title' => $svc['name']]],
                'me' => $loc ? [$loc['lat'], $loc['lng']] : null,
            ])) ?>'></div>
            <p class="small muted">📍 <?= e($svc['address']) ?></p>
        </div>
    </aside>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>

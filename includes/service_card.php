<?php
/** @var array $svc  row from fetch_nearby_services() / fetch_my_services() */
/** @var bool $svShowStatus  show the review status (the submitter's own list) */
$svCat = service_category($svc['category']);
$svTel = preg_replace('/[^0-9+]/', '', (string)$svc['phone']);
?>
<article class="card sv-card" id="s<?= (int)$svc['id'] ?>">
    <div class="sv-card-head">
        <span class="sv-ic" aria-hidden="true"><?= $svCat['icon'] ?></span>
        <div class="sv-card-title">
            <h3><a href="<?= e(service_url((int)$svc['id'])) ?>"><?= e($svc['name']) ?></a></h3>
            <div class="mk-badges">
                <?= service_category_badge($svc['category']) ?>
                <?php if (!empty($svShowStatus)): ?><?= service_status_badge($svc['status']) ?><?php endif; ?>
            </div>
        </div>
    </div>
    <ul class="sv-facts">
        <li><span aria-hidden="true">📞</span> <a href="tel:<?= e($svTel) ?>"><?= e($svc['phone']) ?></a><?= $svc['whatsapp'] ? ' <small class="muted">· WhatsApp</small>' : '' ?></li>
        <li><span aria-hidden="true">📍</span> <?= e($svc['address']) ?><?php if (isset($svc['distance'])): ?> <small class="muted">· <?= e(format_distance((float)$svc['distance'])) ?></small><?php endif; ?></li>
        <?php if ($svc['hours']): ?><li><span aria-hidden="true">🕒</span> <?= e($svc['hours']) ?></li><?php endif; ?>
    </ul>
    <?php if ($svc['details']): ?><p class="sv-details"><?= e(excerpt($svc['details'], 160)) ?></p><?php endif; ?>
    <?php if (!empty($svShowStatus) && $svc['status'] === 'rejected' && $svc['review_note']): ?>
        <p class="small mk-warn">Admin note: <?= e($svc['review_note']) ?></p>
    <?php endif; ?>
    <a class="btn btn-sm sv-more" href="<?= e(service_url((int)$svc['id'])) ?>">View details</a>
</article>

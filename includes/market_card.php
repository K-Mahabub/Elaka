<?php
/** @var array $item  row from fetch_nearby_listings() / fetch_my_listings() */
$mcUrl = market_url((int)$item['id']);
$mcCat = market_category($item['item_category']);
$mcDone = $item['sale_status'] === 'sold';
?>
<article class="card mk-card<?= $mcDone ? ' is-sold' : '' ?>" id="m<?= (int)$item['id'] ?>">
    <a class="mk-thumb" href="<?= e($mcUrl) ?>">
        <?php if ($item['photo']): ?>
            <img src="<?= e(image_url($item['photo'])) ?>" alt="" loading="lazy">
        <?php else: ?>
            <span class="mk-thumb-emoji" aria-hidden="true"><?= $mcCat['icon'] ?></span>
        <?php endif; ?>
        <?php if ($item['sale_status'] !== 'available'): ?>
            <span class="mk-ribbon mk-ribbon-<?= e($item['sale_status']) ?>"><?= e(market_statuses()[$item['sale_status']]['label']) ?></span>
        <?php endif; ?>
    </a>
    <div class="mk-card-body">
        <div class="mk-price"><?= e(market_price_label($item)) ?>
            <?php if ($item['negotiable'] && $item['price'] !== null && (float)$item['price'] > 0): ?><small class="muted">· negotiable</small><?php endif; ?>
        </div>
        <h3 class="mk-title"><a href="<?= e($mcUrl) ?>"><?= e($item['title']) ?></a></h3>
        <div class="mk-badges">
            <?php if ($item['subtype'] !== 'sell'): ?><?= market_type_badge($item['subtype']) ?><?php endif; ?>
            <span class="sub-tag"><?= $mcCat['icon'] ?> <?= e($mcCat['label']) ?></span>
            <?php if ($item['item_condition']): ?><span class="sub-tag"><?= e(market_conditions()[$item['item_condition']]) ?></span><?php endif; ?>
        </div>
        <p class="mk-sub">
            <?php if ($item['location_text']): ?><?= e(excerpt($item['location_text'], 32)) ?> · <?php endif; ?>
            <?php if (isset($item['distance'])): ?><?= e(format_distance((float)$item['distance'])) ?> · <?php endif; ?>
            <?= e(time_ago($item['created_at'])) ?>
            <?php if ((int)$item['comment_count'] > 0): ?> · 💬 <?= (int)$item['comment_count'] ?><?php endif; ?>
        </p>
        <?php if (!empty($mcShowOwner)): ?>
            <p class="mk-sub">
                <?php if ($item['status'] === 'hidden'): ?><span class="mk-warn">Hidden after reports, awaiting review</span> · <?php endif; ?>
                <?= $item['expires_at'] ? '⏳ Expires ' . e(time_until($item['expires_at'])) : 'No expiry' ?>
            </p>
        <?php endif; ?>
    </div>
</article>

<?php
/** @var array $pet  row from fetch_nearby_pets() */
$pcType = pet_type($pet['pet_type']);
$pcUrl = pet_url((int)$pet['id']);
$pcClosed = in_array($pet['pet_status'], ['reunited', 'closed'], true);
?>
<article class="card pet-card pet-<?= e($pet['subtype']) ?><?= $pcClosed ? ' is-closed' : '' ?>" id="pet<?= (int)$pet['id'] ?>">
    <a class="pet-thumb" href="<?= e($pcUrl) ?>">
        <?php if ($pet['photo']): ?>
            <img src="<?= e(image_url($pet['photo'])) ?>" alt="" loading="lazy">
        <?php else: ?>
            <span class="pet-thumb-emoji" aria-hidden="true"><?= $pcType['icon'] ?></span>
        <?php endif; ?>
    </a>
    <div class="pet-card-body">
        <div class="pet-badges">
            <?= pet_kind_badge($pet['subtype']) ?>
            <?= pet_status_badge($pet['pet_status']) ?>
            <?php if ((int)$pet['sighting_count'] > 0): ?>
                <span class="sub-tag">👀 <?= (int)$pet['sighting_count'] ?> sighting<?= (int)$pet['sighting_count'] === 1 ? '' : 's' ?></span>
            <?php endif; ?>
        </div>
        <h3 class="post-title"><a href="<?= e($pcUrl) ?>"><?= $pcType['icon'] ?> <?= e($pet['pet_name'] ?: ($pet['subtype'] === 'found' ? 'Unknown ' . strtolower($pcType['label']) : $pcType['label'])) ?></a></h3>
        <p class="pet-facts"><?= e(implode(' · ', array_filter([$pcType['label'], $pet['breed'], $pet['color'], $pet['sex'] !== 'unknown' ? pet_sexes()[$pet['sex']] : null]))) ?></p>
        <p class="post-sub">
            <?= $pet['subtype'] === 'lost' ? 'Last seen' : 'Found' ?> <?= e(time_ago($pet['seen_at'])) ?>
            <?php if ($pet['location_text']): ?> · <?= e(excerpt($pet['location_text'], 40)) ?><?php endif; ?>
            <?php if (isset($pet['distance'])): ?> · <?= e(format_distance((float)$pet['distance'])) ?><?php endif; ?>
        </p>
        <?php if ($pet['body']): ?><p class="post-excerpt small"><?= e(excerpt($pet['body'], 120)) ?></p><?php endif; ?>
    </div>
</article>

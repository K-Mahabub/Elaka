<?php
/** @var array $post */
$pcCat = category($post['category']);
$pcSub = $post['subtype'] ? ($pcCat['subtypes'][$post['subtype']] ?? null) : null;
$pcUrl = 'post.php?id=' . (int)$post['id'];
$pcReturn = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php') . '?' . ($_SERVER['QUERY_STRING'] ?? '') . '#p' . (int)$post['id'];
$pcLiked = $post['my_reaction'] !== null;
?>
<article class="card post-card cat-<?= e($post['category']) ?>" id="p<?= (int)$post['id'] ?>">
    <header class="post-head">
        <?= avatar($post['author_name'], '', (bool)$post['is_anonymous']) ?>
        <div class="post-who">
            <div class="post-author">
                <?php if ($post['is_anonymous']): ?>
                    <strong><?= e(author_label($post)) ?></strong>
                <?php else: ?>
                    <strong><a href="<?= (int)$post['user_id'] === user_id() ? 'profile.php' : 'user.php?id=' . (int)$post['user_id'] ?>"><?= e(author_label($post)) ?></a></strong>
                <?php endif; ?>
                <?php if (!$post['is_anonymous'] && in_array($post['author_role'], ['trusted', 'moderator', 'admin'], true)): ?>
                    <span class="role-tag role-<?= e($post['author_role']) ?>"><?= e(ROLE_LABELS[$post['author_role']]) ?></span>
                <?php endif; ?>
                <?php if ($post['is_verified']): ?><span class="verified" title="Verified local information">✔</span><?php endif; ?>
            </div>
            <div class="post-sub">
                <a href="<?= e($pcUrl) ?>"><?= e(time_ago($post['created_at'])) ?></a>
                <?php if (isset($post['distance'])): ?> · <?= e(format_distance((float)$post['distance'])) ?><?php endif; ?>
                <?php if ($post['expires_at']): ?> · ⏳ <?= e(time_until($post['expires_at'])) ?><?php endif; ?>
                · <span title="Visible to people nearby"><?= icon('globe') ?></span>
            </div>
        </div>
        <span class="cat-tag cat-<?= e($post['category']) ?>"><?= $pcCat['icon'] ?> <?= e($pcSub ?? $pcCat['label']) ?></span>
    </header>

    <div class="post-content">
        <h3 class="post-title"><a href="<?= e($pcUrl) ?>"><?= e($post['title']) ?></a></h3>

        <?php if ($post['category'] === 'event' && $post['event_start']): ?>
            <p class="post-fact">🗓 <?= e(format_datetime($post['event_start'])) ?><?= $post['location_text'] ? ' · ' . e($post['location_text']) : '' ?></p>
        <?php elseif ($post['category'] === 'marketplace' && $post['price'] !== null): ?>
            <p class="post-fact price">৳ <?= e(number_format((float)$post['price'], 2)) ?></p>
        <?php elseif ($post['category'] === 'service' && $post['location_text']): ?>
            <p class="post-fact">🏠 <?= e($post['location_text']) ?><?= $post['business_hours'] ? ' · 🕒 ' . e($post['business_hours']) : '' ?></p>
        <?php endif; ?>

        <?php if ($post['body']): ?><p class="post-excerpt"><?= e(excerpt($post['body'])) ?></p><?php endif; ?>
    </div>

    <?php if ($post['image']): ?>
        <a class="post-media" href="<?= e($pcUrl) ?>"><img src="<?= e(image_url($post['image'])) ?>" alt="" loading="lazy"></a>
    <?php endif; ?>

    <?php if ($post['reaction_count'] || $post['comment_count']): ?>
        <div class="post-counts">
            <?php if ($post['reaction_count']): ?>
                <span class="count-reacts"><span class="react-bubble">👍</span> <?= (int)$post['reaction_count'] ?></span>
            <?php endif; ?>
            <span class="spacer"></span>
            <?php if ($post['comment_count']): ?>
                <a href="<?= e($pcUrl) ?>#comments"><?= (int)$post['comment_count'] ?> comment<?= (int)$post['comment_count'] === 1 ? '' : 's' ?></a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="post-bar">
        <form method="post" action="actions.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="react">
            <input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>">
            <input type="hidden" name="type" value="<?= e($post['my_reaction'] ?? 'like') ?>">
            <input type="hidden" name="return" value="<?= e($pcReturn) ?>">
            <button class="bar-btn<?= $pcLiked ? ' on' : '' ?>" type="submit">
                <?php if ($pcLiked && $post['my_reaction'] !== 'like'): ?>
                    <?= reaction_types()[$post['my_reaction']]['icon'] ?> <?= e(reaction_types()[$post['my_reaction']]['label']) ?>
                <?php else: ?>
                    <?= icon('like') ?> Like
                <?php endif; ?>
            </button>
        </form>
        <a class="bar-btn" href="<?= e($pcUrl) ?>#comments"><?= icon('comment') ?> Comment</a>
        <a class="bar-btn" href="<?= e($pcUrl) ?>"><?= icon('pin') ?> View</a>
    </div>
</article>

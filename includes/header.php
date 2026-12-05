<?php
/** @var string $pageTitle */
/** @var bool $needsMap */
/** @var bool $wideLayout  full-width three-column pages (the feed) */
/** @var bool $bareLayout  no top bar (login / register) */
$me = current_user();
$loc = user_location();
$unread = $me ? unread_notification_count() : 0;
$friendReqs = $me ? pending_request_count((int)$me['id']) : 0;
$unreadMsgs = $me ? unread_message_count((int)$me['id']) : 0;
$current = basename($_SERVER['SCRIPT_NAME'] ?? '');
$nav = fn(string ...$files) => in_array($current, $files, true) ? ' active' : '';
$bareLayout = !empty($bareLayout) || !$me;
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <script>
        // Apply the saved light/dark choice before the page paints (avoids a flash of the wrong theme).
        (function () {
            var t = null;
            try { t = localStorage.getItem('theme'); } catch (e) {}
            if (t !== 'light' && t !== 'dark') {
                t = window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
            }
            document.documentElement.setAttribute('data-theme', t);
        })();
    </script>
    <title><?= e(($pageTitle ?? '') ? $pageTitle . ' · ' . config('app_name') : config('app_name')) ?></title>
    <?php if (!empty($needsMap) && (string)config('google_maps_key', '') === ''): ?>
        <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
              integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
    <?php endif; ?>
    <link rel="icon" type="image/png" href="logo.png">
    <link rel="apple-touch-icon" href="logo.png">
    <link rel="stylesheet" href="assets/css/style.css?v=11">
</head>
<body class="<?= $bareLayout ? 'bare' : 'app' ?>">
<?php $themeToggle = '<span class="icon-moon">' . icon('moon') . '</span><span class="icon-sun">' . icon('sun') . '</span>'; ?>
<?php if ($bareLayout): ?>
<button class="circle-btn theme-toggle theme-float" type="button" data-theme-toggle title="Switch light / dark mode" aria-label="Switch light / dark mode"><?= $themeToggle ?></button>
<?php else: ?>
<header class="topbar">
    <div class="topbar-left">
        <a class="logo" href="index.php" title="<?= e(config('app_name')) ?>"><img src="logo.png" alt="<?= e(config('app_name')) ?>"></a>
        <form class="top-search" action="index.php" method="get" role="search">
            <?= icon('search') ?>
            <input type="search" name="q" placeholder="Search <?= e(config('app_name')) ?>" value="<?= e($current === 'index.php' ? ($_GET['q'] ?? '') : '') ?>" aria-label="Search nearby posts">
        </form>
    </div>

    <nav class="topbar-center" aria-label="Main">
        <a class="tab-icon<?= $nav('index.php', 'post.php') ?>" href="index.php" title="Nearby feed"><?= icon('home') ?></a>
        <a class="tab-icon<?= $nav('people.php', 'user.php') ?>" href="people.php" title="People &amp; friends">
            <?= icon('friends') ?><?php if ($friendReqs): ?><span class="badge tab-badge"><?= $friendReqs > 99 ? '99+' : $friendReqs ?></span><?php endif; ?>
        </a>
        <a class="tab-icon<?= $nav('marketplace.php', 'market_item.php', 'market_sell.php') ?>" href="marketplace.php" title="Marketplace"><?= icon('shop') ?></a>
        <a class="tab-icon<?= $nav('pets.php', 'pet.php', 'pet_create.php') ?>" href="pets.php" title="Lost pet board"><?= icon('paw') ?></a>
        <a class="tab-icon<?= $nav('outages.php', 'outage.php', 'outage_report.php') ?>" href="outages.php" title="Utility outages"><?= icon('bolt') ?></a>
        <a class="tab-icon<?= $nav('location.php') ?>" href="location.php" title="My location"><?= icon('pin') ?></a>
        <a class="tab-icon<?= $nav('areas.php') ?>" href="areas.php" title="Watch areas"><?= icon('radar') ?></a>
        <?php if (has_role('moderator')): ?>
            <a class="tab-icon<?= $nav('moderation.php') ?>" href="moderation.php" title="Moderation"><?= icon('shield') ?></a>
        <?php endif; ?>
    </nav>

    <div class="topbar-right">
        <a class="loc-chip<?= $loc && $loc['stale'] ? ' stale' : '' ?>" href="location.php"
           title="<?= $loc ? 'Change location or radius' : 'Set your location' ?>">
            <?php if ($loc): ?>
                <span class="dot"></span><?= e(format_radius($loc['radius'])) ?><?= $loc['stale'] ? ' · refresh' : '' ?>
            <?php else: ?>
                Set location
            <?php endif; ?>
        </a>
        <button class="circle-btn theme-toggle" type="button" data-theme-toggle title="Switch light / dark mode" aria-label="Switch light / dark mode"><?= $themeToggle ?></button>
        <a class="circle-btn<?= $nav('post_create.php') ?>" href="post_create.php" title="Create post"><?= icon('plus') ?></a>
        <a class="circle-btn<?= $nav('messages.php') ?>" href="messages.php" title="Chats">
            <?= icon('chat') ?><span class="badge" data-chat-badge<?= $unreadMsgs ? '' : ' hidden' ?>><?= $unreadMsgs > 99 ? '99+' : $unreadMsgs ?></span>
        </a>
        <a class="circle-btn<?= $nav('notifications.php') ?>" href="notifications.php" title="Notifications">
            <?= icon('bell') ?><?php if ($unread): ?><span class="badge"><?= $unread > 99 ? '99+' : $unread ?></span><?php endif; ?>
        </a>
        <details class="account-menu">
            <summary title="Account"><?= avatar($me['name']) ?></summary>
            <div class="menu-panel">
                <a class="menu-profile" href="profile.php">
                    <?= avatar($me['name'], 'md') ?>
                    <span><strong><?= e($me['name']) ?></strong><small class="muted">See your profile</small></span>
                </a>
                <hr>
                <a class="menu-item" href="people.php"><span class="menu-ic"><?= icon('friends') ?></span> People &amp; friends</a>
                <a class="menu-item" href="messages.php"><span class="menu-ic"><?= icon('chat') ?></span> Chats</a>
                <a class="menu-item" href="marketplace.php"><span class="menu-ic"><?= icon('shop') ?></span> Marketplace</a>
                <a class="menu-item" href="marketplace.php?mine=1"><span class="menu-ic"><?= icon('shop') ?></span> My listings</a>
                <a class="menu-item" href="pets.php"><span class="menu-ic"><?= icon('paw') ?></span> Lost pet board</a>
                <a class="menu-item" href="outages.php"><span class="menu-ic"><?= icon('bolt') ?></span> Utility outages</a>
                <a class="menu-item" href="location.php"><span class="menu-ic"><?= icon('pin') ?></span> Location &amp; radius</a>
                <a class="menu-item" href="areas.php"><span class="menu-ic"><?= icon('radar') ?></span> Watch areas</a>
                <?php if (has_role('moderator')): ?>
                    <a class="menu-item" href="moderation.php"><span class="menu-ic"><?= icon('shield') ?></span> Moderation</a>
                <?php endif; ?>
                <form method="post" action="logout.php">
                    <?= csrf_field() ?>
                    <button class="menu-item" type="submit"><span class="menu-ic"><?= icon('logout') ?></span> Log out</button>
                </form>
            </div>
        </details>
    </div>
</header>
<?php endif; ?>
<main class="<?= $bareLayout ? 'bare-main' : (!empty($wideLayout) ? 'container-wide' : 'container') ?>">
    <?php foreach (take_flashes() as $f): ?>
        <div class="flash flash-<?= e($f['type']) ?>"><?= e($f['message']) ?></div>
    <?php endforeach; ?>

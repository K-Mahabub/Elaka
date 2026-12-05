<?php
/** Local Service Directory: find approved service providers nearby, or see your own submissions. */
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();

// Radius switch from the toolbar (same session setting as the main feed).
if (isset($_GET['radius']) && valid_viewer_radius((int)$_GET['radius'])) {
    $_SESSION['radius'] = (int)$_GET['radius'];
}
$loc = user_location();

$flt = [
    'q'    => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100),
    'cat'  => isset(service_categories()[$_GET['cat'] ?? '']) ? $_GET['cat'] : '',
    'sort' => in_array($_GET['sort'] ?? '', ['near', 'new', 'name'], true) ? $_GET['sort'] : 'near',
    'view' => ($_GET['view'] ?? '') === 'map' ? 'map' : 'list',
];
$mine = !empty($_GET['mine']);

$items = [];
if ($mine) {
    $items = fetch_my_services((int)$me['id']);
} elseif ($loc) {
    $items = fetch_nearby_services($loc['lat'], $loc['lng'], $loc['radius'], $flt);
}

function service_list_url(array $override): string
{
    $params = [];
    foreach (['q', 'cat', 'sort', 'view'] as $k) {
        $params[$k] = $_GET[$k] ?? '';
    }
    $params = array_filter(array_merge($params, $override), fn($v) => $v !== '' && $v !== null);
    return 'services.php' . ($params ? '?' . http_build_query($params) : '');
}

$pageTitle = $mine ? 'My service listings' : 'Service directory';
$needsMap = $loc && !$mine && $flt['view'] === 'map';
require __DIR__ . '/includes/header.php';
?>
<section class="page-head row mk-head">
    <div>
        <h1>🧰 <?= $mine ? 'My service listings' : 'Local service directory' ?></h1>
        <p class="muted"><?= $mine
            ? 'Listings you have submitted. New and edited listings are checked by an admin before they appear in the directory.'
            : 'Find trusted electricians, plumbers, tutors, repair workers and more near you.' ?></p>
    </div>
    <div class="mk-head-actions">
        <?php if ($mine): ?>
            <a class="btn" href="services.php">Browse directory</a>
        <?php else: ?>
            <a class="btn" href="services.php?mine=1">My listings</a>
        <?php endif; ?>
        <?php if (service_can_review($me)): ?>
            <a class="btn" href="moderation.php?tab=services">Review queue<?php $pc = service_pending_count(); if ($pc): ?> <span class="badge"><?= $pc ?></span><?php endif; ?></a>
        <?php endif; ?>
        <a class="btn btn-primary" href="service_submit.php"><?= icon('plus') ?> Add a service</a>
    </div>
</section>

<?php if ($mine): ?>
    <?php if (!$items): ?>
        <div class="card empty">
            <p>🧰 You have not submitted any services yet.</p>
            <p><a class="btn btn-primary" href="service_submit.php">Add your service</a></p>
        </div>
    <?php else: ?>
        <div class="sv-grid">
            <?php $svShowStatus = true; foreach ($items as $svc): ?>
                <?php require __DIR__ . '/includes/service_card.php'; ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

<?php elseif (!$loc): ?>
    <section class="card hero">
        <div class="hero-icon">📍</div>
        <h1>Share your location to find services nearby</h1>
        <p>The directory lists approved providers within your chosen radius.</p>
        <button class="btn btn-primary btn-lg" type="button" data-locate>📡 Use my current location</button>
        <?php if (config('allow_manual_location')): ?><p><a href="location.php">or pick a place on the map</a></p><?php endif; ?>
        <p class="muted small" data-locate-status></p>
    </section>

<?php else: ?>
    <nav class="tabs mk-cats" aria-label="Service categories">
        <a href="<?= e(service_list_url(['cat' => ''])) ?>" class="<?= $flt['cat'] === '' ? 'active' : '' ?>">All services</a>
        <?php foreach (service_categories() as $k => $c): ?>
            <a href="<?= e(service_list_url(['cat' => $k])) ?>" class="<?= $flt['cat'] === $k ? 'active' : '' ?>"><?= $c['icon'] ?> <?= e($c['label']) ?></a>
        <?php endforeach; ?>
    </nav>

    <form class="card toolbar mk-filters" method="get">
        <?php if ($flt['cat']): ?><input type="hidden" name="cat" value="<?= e($flt['cat']) ?>"><?php endif; ?>
        <?php if ($flt['view'] === 'map'): ?><input type="hidden" name="view" value="map"><?php endif; ?>
        <input type="search" name="q" value="<?= e($flt['q']) ?>" placeholder="Search name, skill or area, e.g. wiring, maths, fridge…" aria-label="Search services">
        <select name="sort" aria-label="Sort" onchange="this.form.submit()">
            <option value="near" <?= $flt['sort'] === 'near' ? 'selected' : '' ?>>Nearest first</option>
            <option value="new" <?= $flt['sort'] === 'new' ? 'selected' : '' ?>>Newest first</option>
            <option value="name" <?= $flt['sort'] === 'name' ? 'selected' : '' ?>>Name A–Z</option>
        </select>
        <select name="radius" aria-label="Radius" onchange="this.form.submit()">
            <?php
            $radiusChoices = config('radius_options');
            if (!in_array($loc['radius'], $radiusChoices, true)) {
                $radiusChoices[] = $loc['radius'];
                sort($radiusChoices);
            }
            foreach ($radiusChoices as $r): ?>
                <option value="<?= $r ?>" <?= $loc['radius'] === $r ? 'selected' : '' ?>>Within <?= e(format_radius($r)) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn btn-primary" type="submit"><?= icon('search') ?> Search</button>
    </form>

    <?php if ($loc['stale']): ?>
        <div class="flash flash-warning">Your location was set a while ago.
            <button class="linklike" type="button" data-locate>Refresh it</button> to see accurate results.</div>
    <?php endif; ?>

    <div class="mk-resultbar">
        <span class="muted"><?= count($items) ?> provider<?= count($items) === 1 ? '' : 's' ?> within <?= e(format_radius($loc['radius'])) ?><?= $flt['cat'] ? ' · ' . e(service_category($flt['cat'])['label']) : '' ?><?= $flt['q'] !== '' ? ' · “' . e($flt['q']) . '”' : '' ?></span>
        <span class="spacer"></span>
        <nav class="tabs mk-view" aria-label="View">
            <a href="<?= e(service_list_url(['view' => ''])) ?>" class="<?= $flt['view'] === 'list' ? 'active' : '' ?>">☰ List</a>
            <a href="<?= e(service_list_url(['view' => 'map'])) ?>" class="<?= $flt['view'] === 'map' ? 'active' : '' ?>">🗺 Map</a>
        </nav>
    </div>

    <?php if ($flt['view'] === 'map'): ?>
        <div class="card map-card">
            <div class="map map-lg" data-map='<?= e(json_encode([
                'center' => [$loc['lat'], $loc['lng']],
                'circle' => ['center' => [$loc['lat'], $loc['lng']], 'radius' => $loc['radius'], 'color' => '#1877f2'],
                'markers' => array_map(fn($s) => [
                    'lat' => fuzz_coord((float)$s['lat']), 'lng' => fuzz_coord((float)$s['lng']),
                    'icon' => service_category($s['category'])['icon'],
                    'title' => $s['name'] . ' · ' . service_category($s['category'])['label'],
                    'url' => service_url((int)$s['id']),
                ], $items),
                'me' => [$loc['lat'], $loc['lng']],
            ])) ?>'></div>
            <p class="small muted">Pins are approximate (about 100 m). See each listing for the full address.</p>
        </div>
    <?php endif; ?>

    <?php if (!$items): ?>
        <div class="card empty">
            <p>🔎 No <?= $flt['cat'] ? e(strtolower(service_category($flt['cat'])['label'])) . 's' : 'service providers' ?> found within <?= e(format_radius($loc['radius'])) ?>.</p>
            <p><a class="btn btn-primary" href="service_submit.php<?= $flt['cat'] ? '?cat=' . e($flt['cat']) : '' ?>">Add a provider you know</a>
                <?php if ($loc['radius'] < max(config('radius_options'))): ?>
                    or <a href="<?= e(service_list_url(['radius' => max(config('radius_options'))])) ?>">widen your radius</a>
                <?php endif; ?>
            </p>
        </div>
    <?php else: ?>
        <div class="sv-grid">
            <?php foreach ($items as $svc): ?>
                <?php require __DIR__ . '/includes/service_card.php'; ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="card small mk-tips">
        <h3>Hiring safely</h3>
        <ul>
            <li>Every listing is checked by an admin before it appears, but always agree on the price before work starts.</li>
            <li>Ask for an estimate in writing for bigger jobs and pay after the work is done.</li>
            <li>Know a good electrician, plumber or tutor? <a href="service_submit.php">Add them to the directory</a>.</li>
        </ul>
    </div>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>

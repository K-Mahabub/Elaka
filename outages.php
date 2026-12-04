<?php
/** Utility Outage Tracker: nearby incidents (list / map), outage history and statistics. */
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();

// Radius switch from the toolbar (same session setting as the main feed).
if (isset($_GET['radius']) && valid_viewer_radius((int)$_GET['radius'])) {
    $_SESSION['radius'] = (int)$_GET['radius'];
}
$loc = user_location();

$tab = in_array($_GET['tab'] ?? '', ['active', 'history', 'stats'], true) ? $_GET['tab'] : 'active';
$periods = [7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days', 365 => 'Last year'];
$flt = [
    'utility' => isset(outage_utilities()[$_GET['utility'] ?? '']) ? $_GET['utility'] : '',
    'status'  => in_array($_GET['status'] ?? '', ['reported', 'confirmed', 'repairing'], true) ? $_GET['status'] : '',
    'q'       => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100),
    'sort'    => in_array($_GET['sort'] ?? '', ['new', 'near', 'reports', 'duration'], true) ? $_GET['sort'] : 'new',
    'days'    => isset($periods[(int)($_GET['days'] ?? 0)]) ? (int)$_GET['days'] : 30,
    'view'    => ($_GET['view'] ?? '') === 'map' ? 'map' : 'list',
];

function outages_url(array $override): string
{
    $keep = ['tab', 'utility', 'status', 'q', 'sort', 'days', 'view'];
    $params = [];
    foreach ($keep as $k) {
        $params[$k] = $_GET[$k] ?? '';
    }
    $params = array_filter(array_merge($params, $override), fn($v) => $v !== '' && $v !== null);
    if (($params['tab'] ?? '') === 'active') {
        unset($params['tab']);
    }
    return 'outages.php' . ($params ? '?' . http_build_query($params) : '');
}

$incidents = [];
$stats = null;
if ($loc) {
    if ($tab === 'stats') {
        $stats = outage_stats($loc['lat'], $loc['lng'], $loc['radius'], $flt['days']);
    } else {
        $incidents = fetch_nearby_outages($loc['lat'], $loc['lng'], $loc['radius'], [
            'utility' => $flt['utility'],
            'status'  => $tab === 'history' ? 'history' : ($flt['status'] ?: 'open'),
            'q'       => $flt['q'],
            'days'    => $tab === 'history' ? $flt['days'] : null,
            'sort'    => $flt['sort'],
        ]);
    }
}

// Map: each incident as its estimated (approximate) affected area plus a pin.
$areas = [];
$markers = [];
foreach ($incidents as $inc) {
    $u = outage_utility($inc['utility']);
    [$lat, $lng] = outage_map_point($inc);
    $title = $u['icon'] . ' ' . $u['noun'] . ($inc['area_name'] ? ' · ' . $inc['area_name'] : '') . ' · ' . outage_statuses()[$inc['status']]['label'];
    $areas[] = ['center' => [$lat, $lng], 'radius' => (int)$inc['affected_radius_m'], 'color' => $u['color'],
        'title' => $title, 'url' => outage_url((int)$inc['id']), 'dashed' => $inc['status'] === 'restored', 'fill' => $inc['status'] === 'restored' ? 0.06 : 0.2];
    $markers[] = ['lat' => $lat, 'lng' => $lng, 'icon' => $u['icon'], 'cls' => 'outage-pin outage-pin-' . $inc['status'],
        'title' => $title, 'url' => outage_url((int)$inc['id'])];
}
$mapCfg = $loc ? [
    'center' => [$loc['lat'], $loc['lng']],
    'circle' => ['center' => [$loc['lat'], $loc['lng']], 'radius' => $loc['radius'], 'color' => '#65676b'],
    'areas' => $areas,
    'markers' => $markers,
    'me' => [$loc['lat'], $loc['lng']],
] : null;

$counts = array_fill_keys(array_keys(outage_utilities()), 0);
foreach ($incidents as $inc) {
    $counts[$inc['utility']]++;
}

$pageTitle = 'Utility outages';
$needsMap = (bool)$loc && $tab !== 'stats';
require __DIR__ . '/includes/header.php';
?>
<section class="page-head row outage-head">
    <div>
        <h1>⚡ Utility outages</h1>
        <p class="muted">Power, water, gas and internet outages near you. Report one, confirm what neighbours report and follow repairs.</p>
    </div>
    <div class="outage-head-actions">
        <a class="btn btn-danger" href="outage_report.php<?= $flt['utility'] ? '?utility=' . e($flt['utility']) : '' ?>">📣 Report an outage</a>
    </div>
</section>

<?php if (!$loc): ?>
    <section class="card hero">
        <div class="hero-icon">📍</div>
        <h1>Share your location to see outages nearby</h1>
        <p>The outage tracker shows incidents within your chosen radius.</p>
        <button class="btn btn-primary btn-lg" type="button" data-locate>📡 Use my current location</button>
        <?php if (config('allow_manual_location')): ?><p><a href="location.php">or pick a place on the map</a></p><?php endif; ?>
        <p class="muted small" data-locate-status></p>
    </section>
<?php else: ?>

<nav class="tabs" aria-label="Outage views">
    <a href="<?= e(outages_url(['tab' => 'active', 'sort' => ''])) ?>" class="<?= $tab === 'active' ? 'active' : '' ?>">🔴 Active</a>
    <a href="<?= e(outages_url(['tab' => 'history', 'status' => '', 'sort' => ''])) ?>" class="<?= $tab === 'history' ? 'active' : '' ?>">🕘 History</a>
    <a href="<?= e(outages_url(['tab' => 'stats', 'view' => ''])) ?>" class="<?= $tab === 'stats' ? 'active' : '' ?>">📊 Statistics</a>
    <?php if ($tab !== 'stats'): ?>
        <span class="spacer"></span>
        <a href="<?= e(outages_url(['view' => 'list'])) ?>" class="<?= $flt['view'] === 'list' ? 'active' : '' ?>">☰ List</a>
        <a href="<?= e(outages_url(['view' => 'map'])) ?>" class="<?= $flt['view'] === 'map' ? 'active' : '' ?>">🗺 Map</a>
    <?php endif; ?>
</nav>

<form class="card toolbar" method="get">
    <?php if ($tab !== 'active'): ?><input type="hidden" name="tab" value="<?= e($tab) ?>"><?php endif; ?>
    <?php if ($flt['view'] === 'map' && $tab !== 'stats'): ?><input type="hidden" name="view" value="map"><?php endif; ?>
    <?php if ($tab !== 'stats'): ?>
        <input type="search" name="q" value="<?= e($flt['q']) ?>" placeholder="Area, road or landmark…" aria-label="Search by area">
        <select name="utility" aria-label="Utility" onchange="this.form.submit()">
            <option value="">All utilities</option>
            <?php foreach (outage_utilities() as $k => $u): ?>
                <option value="<?= e($k) ?>" <?= $flt['utility'] === $k ? 'selected' : '' ?>><?= $u['icon'] ?> <?= e($u['label']) ?></option>
            <?php endforeach; ?>
        </select>
    <?php endif; ?>
    <?php if ($tab === 'active'): ?>
        <select name="status" aria-label="Status" onchange="this.form.submit()">
            <option value="">Any open status</option>
            <?php foreach (outage_statuses() as $k => $s): if ($k === 'restored') continue; ?>
                <option value="<?= e($k) ?>" <?= $flt['status'] === $k ? 'selected' : '' ?>><?= $s['icon'] ?> <?= e($s['label']) ?></option>
            <?php endforeach; ?>
        </select>
    <?php else: ?>
        <select name="days" aria-label="Period" onchange="this.form.submit()">
            <?php foreach ($periods as $d => $l): ?><option value="<?= $d ?>" <?= $flt['days'] === $d ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
        </select>
    <?php endif; ?>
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
    <?php if ($tab !== 'stats'): ?>
        <select name="sort" aria-label="Sort" onchange="this.form.submit()">
            <option value="new" <?= $flt['sort'] === 'new' ? 'selected' : '' ?>>Most recent</option>
            <option value="near" <?= $flt['sort'] === 'near' ? 'selected' : '' ?>>Nearest</option>
            <option value="reports" <?= $flt['sort'] === 'reports' ? 'selected' : '' ?>>Most reported</option>
            <option value="duration" <?= $flt['sort'] === 'duration' ? 'selected' : '' ?>>Longest</option>
        </select>
        <button class="btn" type="submit">Search</button>
    <?php endif; ?>
</form>

<?php if ($loc['stale']): ?>
    <div class="flash flash-warning">Your location was set a while ago.
        <button class="linklike" type="button" data-locate>Refresh it</button> to see accurate outages.</div>
<?php endif; ?>

<?php if ($tab === 'stats'): ?>
    <?php $maxUtil = max(1, max(array_column($stats['by_util'], 'count'))); ?>
    <div class="card">
        <h2>Outages within <?= e(format_radius($loc['radius'])) ?> · <?= e(strtolower($periods[$flt['days']])) ?></h2>
        <div class="stats outage-stats">
            <div><b><?= (int)$stats['total'] ?></b><span>incidents</span></div>
            <div><b><?= (int)$stats['open'] ?></b><span>still open</span></div>
            <div><b><?= (int)$stats['restored'] ?></b><span>restored</span></div>
            <div><b><?= $stats['avg'] !== null ? e(outage_duration($stats['avg'])) : '—' ?></b><span>average outage</span></div>
            <div><b><?= (int)$stats['verified'] ?></b><span>verified</span></div>
        </div>
    </div>
    <div class="grid-2">
        <div class="card table-wrap">
            <h3>By utility</h3>
            <table class="table outage-table">
                <thead><tr><th>Utility</th><th>Incidents</th><th>Open</th><th>Average</th><th>Longest</th></tr></thead>
                <tbody>
                <?php foreach ($stats['by_util'] as $k => $s): $u = outage_utility($k); ?>
                    <tr>
                        <td><?= $u['icon'] ?> <?= e($u['label']) ?>
                            <span class="outage-bar" style="--w:<?= round($s['count'] / $maxUtil * 100) ?>%;--c:<?= e($u['color']) ?>"></span></td>
                        <td><?= (int)$s['count'] ?></td>
                        <td><?= (int)$s['open'] ?></td>
                        <td><?= $s['avg'] !== null ? e(outage_duration($s['avg'])) : '—' ?></td>
                        <td><?= $s['max'] !== null ? e(outage_duration($s['max'])) : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="small muted">Durations count from the earliest reported start to restoration.</p>
        </div>
        <div class="card">
            <h3>Most affected areas</h3>
            <?php if (!$stats['areas']): ?><p class="muted">No named areas in this period.</p><?php endif; ?>
            <ol class="outage-areas">
                <?php foreach ($stats['areas'] as $a): ?>
                    <li><a href="<?= e(outages_url(['tab' => 'history', 'q' => $a['name']])) ?>"><?= e($a['name']) ?></a>
                        <span class="muted"><?= (int)$a['n'] ?> incident<?= $a['n'] === 1 ? '' : 's' ?></span></li>
                <?php endforeach; ?>
            </ol>
            <h3>By status</h3>
            <p class="outage-badges">
                <?php foreach ($stats['by_status'] as $k => $n): ?><?= outage_status_badge($k) ?> <b><?= (int)$n ?></b>&nbsp;<?php endforeach; ?>
            </p>
        </div>
    </div>
<?php else: ?>

    <?php if ($flt['view'] === 'map'): ?>
        <div class="card map-card">
            <div class="map map-lg" data-map='<?= e(json_encode($mapCfg)) ?>'></div>
            <p class="small muted">Shaded circles are estimated affected areas (approximate, to protect reporters' privacy). Grey circle = your <?= e(format_radius($loc['radius'])) ?> radius.</p>
        </div>
    <?php endif; ?>

    <div class="<?= $flt['view'] === 'map' ? '' : 'post-layout' ?>">
        <div>
            <?php if (!$incidents): ?>
                <div class="card empty">
                    <p><?= $tab === 'history' ? '🕘 No restored outages' : '✅ No open outages' ?> within <?= e(format_radius($loc['radius'])) ?><?= $flt['utility'] ? ' for ' . e(strtolower(outage_utility($flt['utility'])['label'])) : '' ?>.</p>
                    <p><?php if ($tab === 'active'): ?><a class="btn btn-primary" href="outage_report.php">Report an outage</a><?php endif; ?>
                        <?php if ($loc['radius'] < max(config('radius_options'))): ?>
                            <a href="<?= e(outages_url(['radius' => max(config('radius_options'))])) ?>">Widen your radius</a>
                        <?php endif; ?>
                    </p>
                </div>
            <?php endif; ?>
            <div class="<?= $flt['view'] === 'map' ? 'outage-grid' : 'outage-list' ?>">
                <?php foreach ($incidents as $inc): ?>
                    <?php require __DIR__ . '/includes/outage_card.php'; ?>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if ($flt['view'] === 'list'): ?>
            <aside>
                <div class="sticky">
                    <div class="card map-card">
                        <div class="map map-sm" data-map='<?= e(json_encode($mapCfg)) ?>'></div>
                        <p class="small muted">
                            <?php foreach ($counts as $k => $n): if (!$n) continue; ?><?= outage_utility($k)['icon'] ?> <?= $n ?> &nbsp;<?php endforeach; ?>
                            <?= count($incidents) ?> <?= $tab === 'history' ? 'restored' : 'open' ?> within <?= e(format_radius($loc['radius'])) ?>. Areas are approximate.
                        </p>
                    </div>
                    <div class="card small">
                        <h3>How it works</h3>
                        <ul class="pet-tips">
                            <li>Reports of the same utility close together are grouped into one incident automatically.</li>
                            <li><?= (int)outage_cfg('confirm_count') ?> reports or confirmations mark an outage <strong>Confirmed</strong>; trusted locals and moderators can verify it straight away.</li>
                            <li>When <?= (int)outage_cfg('restore_claims') ?> neighbours say “it is back”, it is marked <strong>Restored</strong>.</li>
                            <li>Follow an incident to be notified of status changes and restoration estimates. Add a <a href="areas.php">watch area</a> with “Local Alert” to hear about new outages.</li>
                        </ul>
                    </div>
                </div>
            </aside>
        <?php endif; ?>
    </div>
<?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>

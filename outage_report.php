<?php
/**
 * Report a utility outage. Creates an 'alert' post plus an outage_reports row (and outage_photos), and either joins
 * the nearest open incident of the same utility or starts a new one.
 */
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();
$loc = user_location();

if (!$loc) {
    flash('info', 'Set your location first. Outage reports are shown to people near the affected area.');
    redirect('location.php');
}

$maxKm = outage_cfg('max_report_km');
$maxPhotos = outage_cfg('max_photos');
$form = [
    'utility' => isset(outage_utilities()[$_GET['utility'] ?? '']) ? $_GET['utility'] : 'electricity',
    'location_text' => '', 'body' => '', 'started_at' => datetime_local(),
    'lat' => (string)$loc['lat'], 'lng' => (string)$loc['lng'], 'radius_m' => (string)config('default_radius'),
    'is_anonymous' => '',
];
$errors = [];

if (is_post()) {
    verify_csrf();
    foreach ($form as $k => $_) {
        $form[$k] = input($k);
    }
    $radius = (int)$form['radius_m'];
    $startTs = strtotime($form['started_at']) ?: null;

    if (honeypot_tripped()) {
        $errors[] = 'Report rejected.';
    }
    if (!isset(outage_utilities()[$form['utility']])) {
        $errors[] = 'Choose which utility is out.';
        $form['utility'] = 'electricity';
    }
    if (mb_strlen($form['location_text']) < 2 || mb_strlen($form['location_text']) > 190) {
        $errors[] = 'Name the affected area (e.g. "Road 7, Block C" or "near the mosque"), up to 190 characters.';
    }
    if (mb_strlen($form['body']) > 2000) {
        $errors[] = 'The description can be at most 2000 characters.';
    }
    if (count_links($form['body']) > config('max_links_per_post')) {
        $errors[] = 'Too many links in the description.';
    }
    if (!$startTs) {
        $errors[] = 'When did the outage start?';
    } elseif ($startTs > time() + 600) {
        $errors[] = 'The start time cannot be in the future.';
    } elseif ($startTs < time() - 7 * 86400) {
        $errors[] = 'The start time is more than a week ago.';
    }
    if (!valid_coords($form['lat'], $form['lng'])) {
        $errors[] = 'Mark the approximate location on the map or use GPS.';
    } elseif (haversine($loc['lat'], $loc['lng'], (float)$form['lat'], (float)$form['lng']) > $maxKm * 1000) {
        $errors[] = "The location must be within $maxKm km of you.";
    }
    if (!in_array($radius, config('radius_options'), true)) {
        $errors[] = 'Choose who can see the report.';
    }

    // Same spam rules as normal posts.
    if (!$errors && !has_role('moderator', $me) && rate_limited('posts', (int)$me['id'], (int)config('rate_limit_posts'))) {
        $errors[] = 'You are posting too quickly. Please wait a few minutes.';
    }

    $match = null;
    if (!$errors) {
        $match = find_matching_outage($form['utility'], (float)$form['lat'], (float)$form['lng']);
        if ($match && outage_has_reported((int)$match['id'], (int)$me['id'])) {
            flash('info', 'You already reported this outage. Post an update instead, for example when it comes back.');
            redirect(outage_url((int)$match['id']) . '#updates');
        }
    }

    $photos = [];
    if (!$errors) {
        try {
            $photos = handle_multi_image_upload('photos', $maxPhotos);
        } catch (RuntimeException $ex) {
            $errors[] = $ex->getMessage();
        }
    }

    if (!$errors) {
        $u = outage_utility($form['utility']);
        $title = outage_report_title($form['utility'], $form['location_text']);
        $started = date('Y-m-d H:i:s', min($startTs, time()));
        $body = $form['body'] !== '' ? $form['body'] : $u['noun'] . ' since ' . format_datetime($started) . '.';
        $pdo = db();
        $pdo->beginTransaction();
        try {
            // Report posts stay up while the incident is open (outage_set_status() sets the expiry on restoration).
            q(
                'INSERT INTO posts (user_id, category, subtype, title, body, image, lat, lng, radius_m, is_anonymous, location_text)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $me['id'], 'alert', $u['subtype'], $title, $body, $photos[0] ?? null,
                    (float)$form['lat'], (float)$form['lng'], $radius, $form['is_anonymous'] ? 1 : 0, $form['location_text'],
                ]
            );
            $postId = (int)$pdo->lastInsertId();
            if ($match) {
                $incidentId = (int)$match['id'];
            } else {
                q(
                    'INSERT INTO outage_incidents (utility, lat, lng, affected_radius_m, visible_radius_m, area_name, primary_post_id,
                                                   report_count, started_at, last_report_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, NOW())',
                    [$form['utility'], (float)$form['lat'], (float)$form['lng'], outage_cfg('base_area_m'), $radius,
                     $form['location_text'], $postId, $started]
                );
                $incidentId = (int)$pdo->lastInsertId();
            }
            q('INSERT INTO outage_reports (post_id, incident_id, started_at) VALUES (?, ?, ?)', [$postId, $incidentId, $started]);
            foreach ($photos as $p) {
                q('INSERT INTO outage_photos (post_id, filename) VALUES (?, ?)', [$postId, $p]);
            }
            // A report replaces any earlier confirm / dispute by the same person.
            q('DELETE FROM outage_votes WHERE incident_id = ? AND user_id = ?', [$incidentId, $me['id']]);
            outage_subscribe($incidentId, (int)$me['id']);
            outage_add_timeline($incidentId, 'reported', (int)$me['id'], ['note' => $form['location_text']]);
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            array_walk($photos, 'delete_image');
            throw $ex;
        }

        outage_recalculate($incidentId);
        $sent = 0;
        if (!$match) {
            $sent = outage_notify_nearby(get_outage_incident($incidentId), get_post($postId));
        }
        $auto = outage_apply_auto_status($incidentId);

        flash('success', ($match
                ? 'Thanks! Your report was added to an existing ' . strtolower($u['noun']) . ' nearby'
                : 'Outage reported. Visible to people within ' . format_radius($radius) . ' of the spot')
            . ($sent ? " · $sent neighbour(s) notified" : '')
            . ($auto === 'confirmed' ? ' · the outage is now confirmed' : '') . '.');
        redirect(outage_url($incidentId));
    }
}

// Open incidents around the user, so people can confirm instead of filing duplicates.
$nearby = fetch_nearby_outages($loc['lat'], $loc['lng'], max($loc['radius'], outage_cfg('group_m')), ['status' => 'open', 'sort' => 'near', 'limit' => 6]);

$pageTitle = 'Report an outage';
$needsMap = true;
require __DIR__ . '/includes/header.php';
?>
<p><a href="outages.php" class="back-link"><?= icon('back') ?> Utility outages</a></p>
<section class="page-head">
    <h1>📣 Report a utility outage</h1>
    <p class="muted">Nearby reports of the same utility are grouped into one incident automatically. The spot you pick is shown only approximately.</p>
</section>

<?php foreach ($errors as $err): ?><div class="flash flash-error"><?= e($err) ?></div><?php endforeach; ?>

<?php if ($nearby && !is_post()): ?>
    <section class="card outage-dupes">
        <h2>Already reported nearby?</h2>
        <p class="small muted">If one of these is your outage, confirming it helps more than a new report.</p>
        <?php foreach ($nearby as $n): $nu = outage_utility($n['utility']); ?>
            <div class="outage-dupe">
                <span class="outage-dupe-ic"><?= $nu['icon'] ?></span>
                <div class="outage-dupe-main">
                    <a href="<?= e(outage_url((int)$n['id'])) ?>"><strong><?= e($nu['noun']) ?></strong><?= $n['area_name'] ? ' · ' . e($n['area_name']) : '' ?></a>
                    <div class="small muted"><?= outage_status_badge($n['status']) ?> · <?= e(format_distance((float)$n['distance'])) ?> away · started <?= e(time_ago($n['started_at'])) ?> · 📣 <?= (int)$n['report_count'] ?> 👍 <?= (int)$n['confirm_count'] ?></div>
                </div>
                <?php if (!$n['my_vote'] && !outage_has_reported((int)$n['id'], (int)$me['id'])): ?>
                    <form method="post" action="outage_actions.php" class="inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="vote">
                        <input type="hidden" name="vote" value="confirm">
                        <input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
                        <button class="btn btn-sm btn-primary" type="submit">👍 Affects me too</button>
                    </form>
                <?php else: ?>
                    <span class="small muted">You're on it ✓</span>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </section>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" class="form card post-form" id="outageForm">
    <?= csrf_field() ?>
    <?= honeypot_field() ?>

    <fieldset>
        <legend>What is out?</legend>
        <div class="cat-picker outage-util-picker">
            <?php foreach (outage_utilities() as $k => $u): ?>
                <label class="cat-option">
                    <input type="radio" name="utility" value="<?= e($k) ?>" <?= $form['utility'] === $k ? 'checked' : '' ?>>
                    <span><b><?= $u['icon'] ?> <?= e($u['label']) ?></b><small><?= e($u['noun']) ?></small></span>
                </label>
            <?php endforeach; ?>
        </div>
    </fieldset>

    <div class="grid-2">
        <label>Affected area
            <input type="text" name="location_text" maxlength="190" required value="<?= e($form['location_text']) ?>" placeholder="e.g. Road 7, Block C / whole building">
        </label>
        <label>Started at
            <input type="datetime-local" name="started_at" value="<?= e($form['started_at']) ?>" max="<?= e(datetime_local(time() + 600)) ?>" required>
        </label>
    </div>

    <label>Description (optional)
        <textarea name="body" rows="4" maxlength="2000" placeholder="What do you notice? e.g. no power in the whole lane, low water pressure, a transformer sparked, the provider says…"><?= e($form['body']) ?></textarea>
    </label>

    <label>Photos (optional, up to <?= $maxPhotos ?>, max <?= round(config('upload_max_bytes') / 1048576) ?> MB each)
        <input type="file" name="photos[]" accept="image/jpeg,image/png,image/gif,image/webp" multiple data-max-files="<?= $maxPhotos ?>">
        <small class="muted">e.g. a fallen line, burst pipe or a notice from the provider. Avoid faces and house numbers.</small>
    </label>
    <div class="pet-previews" data-previews-for="photos[]"></div>

    <fieldset>
        <legend>Approximate location</legend>
        <p class="small muted">Tap the map near the affected spot, or
            <button class="linklike" type="button" data-fill-coords="#o_lat,#o_lng">📡 use my GPS position</button>.
            Must be within <?= $maxKm ?> km of you. Others only see an approximate area, never your exact pin.</p>
        <div class="map" data-map='<?= e(json_encode([
            'center' => [(float)$form['lat'] ?: $loc['lat'], (float)$form['lng'] ?: $loc['lng']],
            'zoom' => 15,
            'circle' => ['center' => [(float)$form['lat'] ?: $loc['lat'], (float)$form['lng'] ?: $loc['lng']], 'radius' => (int)$form['radius_m'], 'color' => '#e8a200', 'bind' => '[data-radius-select]', 'follow' => true],
            'me' => [$loc['lat'], $loc['lng']],
            'picker' => ['lat' => '#o_lat', 'lng' => '#o_lng', 'marker' => valid_coords($form['lat'], $form['lng']) ? [(float)$form['lat'], (float)$form['lng']] : null],
        ])) ?>'></div>
        <input type="hidden" name="lat" id="o_lat" value="<?= e($form['lat']) ?>">
        <input type="hidden" name="lng" id="o_lng" value="<?= e($form['lng']) ?>">
    </fieldset>

    <div class="grid-2">
        <label>Who can see it?
            <select name="radius_m" data-radius-select>
                <?php foreach (config('radius_options') as $r): ?>
                    <option value="<?= $r ?>" <?= (int)$form['radius_m'] === $r ? 'selected' : '' ?>>People within <?= e(format_radius($r)) ?> of the spot</option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="check outage-anon"><input type="checkbox" name="is_anonymous" value="1" <?= $form['is_anonymous'] ? 'checked' : '' ?>>
            <span>Hide my name <small class="muted">— moderators can still see it to prevent abuse.</small></span></label>
    </div>

    <div class="form-actions">
        <a class="btn" href="outages.php">Cancel</a>
        <button class="btn btn-primary" type="submit">Report outage</button>
    </div>
</form>
<?php
$extraScripts = ['assets/js/pets.js?v=1']; // reuses the photo preview / max-files helper
require __DIR__ . '/includes/footer.php';

<?php
/**
 * Submit or edit a Local Service Directory listing.
 * New listings and edits are saved as 'pending' and appear in the directory once an admin approves them.
 */
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();
$loc = user_location();
$maxKm = service_cfg('max_km');

// Edit mode: only the submitter may edit.
$editing = null;
if (isset($_GET['edit'])) {
    $editing = get_service((int)$_GET['edit']);
    if (!$editing || (int)$editing['user_id'] !== (int)$me['id']) {
        flash('error', 'You can only edit your own service listings.');
        redirect('services.php?mine=1');
    }
}
if (!$editing && !$loc) {
    flash('info', 'Set your location first. Service providers are listed for people near their address.');
    redirect('location.php');
}

$form = $editing ? [
    'name' => $editing['name'], 'category' => $editing['category'], 'phone' => $editing['phone'],
    'whatsapp' => $editing['whatsapp'] ? '1' : '', 'email' => (string)$editing['email'], 'address' => $editing['address'],
    'hours' => (string)$editing['hours'], 'details' => (string)$editing['details'],
    'lat' => (string)$editing['lat'], 'lng' => (string)$editing['lng'],
] : [
    'name' => '', 'category' => isset(service_categories()[$_GET['cat'] ?? '']) ? $_GET['cat'] : 'electrician',
    'phone' => '', 'whatsapp' => '', 'email' => '', 'address' => '', 'hours' => '', 'details' => '',
    'lat' => (string)$loc['lat'], 'lng' => (string)$loc['lng'],
];
$errors = [];

if (is_post()) {
    verify_csrf();
    foreach ($form as $k => $_) {
        $form[$k] = input($k);
    }

    if (honeypot_tripped()) {
        $errors[] = 'Submission rejected.';
    }
    if (mb_strlen($form['name']) < 3 || mb_strlen($form['name']) > 120) {
        $errors[] = 'Enter the provider or business name (3–120 characters).';
    }
    if (!isset(service_categories()[$form['category']])) {
        $errors[] = 'Choose a service category.';
        $form['category'] = 'other';
    }
    if ($form['phone'] === '' || !market_valid_phone($form['phone'])) {
        $errors[] = 'Enter a valid phone number (digits, spaces or dashes, e.g. 01712-345678).';
    }
    if ($form['email'] !== '' && (!filter_var($form['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($form['email']) > 190)) {
        $errors[] = 'Enter a valid email address, or leave it blank.';
    }
    if (mb_strlen($form['address']) < 5 || mb_strlen($form['address']) > 255) {
        $errors[] = 'Enter the address or area served (5–255 characters).';
    }
    if (mb_strlen($form['hours']) > 120) {
        $errors[] = 'Working hours are too long (max 120 characters).';
    }
    if (mb_strlen($form['details']) > 3000) {
        $errors[] = 'Details are too long (max 3000 characters).';
    }
    if (count_links($form['name'] . ' ' . $form['details']) > config('max_links_per_post')) {
        $errors[] = 'Too many links in the details.';
    }

    if (!valid_coords($form['lat'], $form['lng'])) {
        $errors[] = 'Pick the location on the map or use GPS.';
    } elseif ($loc && haversine($loc['lat'], $loc['lng'], (float)$form['lat'], (float)$form['lng']) > $maxKm * 1000) {
        $errors[] = "The location must be within $maxKm km of you.";
    } elseif (!$loc && $editing && ((float)$form['lat'] !== (float)$editing['lat'] || (float)$form['lng'] !== (float)$editing['lng'])) {
        $errors[] = 'Set your location before moving the map pin.';
    }

    if (!$editing && !$errors && !service_can_review($me)) {
        $recent = (int)q('SELECT COUNT(*) FROM service_providers WHERE user_id = ? AND created_at > NOW() - INTERVAL 10 MINUTE', [$me['id']])->fetchColumn();
        $pending = (int)q("SELECT COUNT(*) FROM service_providers WHERE user_id = ? AND status = 'pending'", [$me['id']])->fetchColumn();
        if ($recent >= service_cfg('per_10_min')) {
            $errors[] = 'You are submitting too quickly. Please wait a few minutes.';
        } elseif ($pending >= service_cfg('max_pending')) {
            $errors[] = 'You already have ' . $pending . ' listings waiting for review. Please wait until an admin has checked them.';
        }
    }
    if (!$editing && !$errors && q('SELECT 1 FROM service_providers WHERE user_id = ? AND name = ? AND phone = ?', [$me['id'], $form['name'], $form['phone']])->fetchColumn()) {
        $errors[] = 'You have already submitted this provider. Edit the existing listing instead.';
    }

    if (!$errors) {
        $values = [
            $form['name'], $form['category'], $form['phone'], $form['whatsapp'] ? 1 : 0, $form['email'] ?: null,
            $form['address'], $form['details'] ?: null, $form['hours'] ?: null, (float)$form['lat'], (float)$form['lng'],
        ];
        if ($editing) {
            // Any edit goes back to the review queue so admins see what is published.
            q(
                "UPDATE service_providers SET name = ?, category = ?, phone = ?, whatsapp = ?, email = ?, address = ?, details = ?,
                        hours = ?, lat = ?, lng = ?, status = 'pending', review_note = NULL, reviewed_by = NULL, reviewed_at = NULL
                 WHERE id = ?",
                [...$values, (int)$editing['id']]
            );
            $id = (int)$editing['id'];
            flash('success', 'Changes saved. Your listing will be visible again once an admin approves the update.');
        } else {
            q(
                'INSERT INTO service_providers (user_id, name, category, phone, whatsapp, email, address, details, hours, lat, lng)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$me['id'], ...$values]
            );
            $id = (int)db()->lastInsertId();
            flash('success', 'Thanks! Your listing was submitted and will appear in the directory once an admin approves it.');
        }
        redirect(service_url($id));
    }
}

$center = valid_coords($form['lat'], $form['lng'])
    ? [(float)$form['lat'], (float)$form['lng']]
    : ($loc ? [$loc['lat'], $loc['lng']] : [(float)$editing['lat'], (float)$editing['lng']]);
$pageTitle = $editing ? 'Edit service listing' : 'Add a service';
$needsMap = true;
require __DIR__ . '/includes/header.php';
?>
<p><a href="<?= $editing ? e(service_url((int)$editing['id'])) : 'services.php' ?>" class="back-link"><?= icon('back') ?> <?= $editing ? 'Back to listing' : 'Service directory' ?></a></p>
<section class="page-head">
    <h1>🧰 <?= $editing ? 'Edit service listing' : 'Add a service provider' ?></h1>
    <p class="muted">List your own service or a provider you recommend. An admin checks every listing before it appears in the directory<?= $editing && $editing['status'] === 'approved' ? ', so saving changes hides it until it is approved again' : '' ?>.</p>
</section>

<?php foreach ($errors as $err): ?><div class="flash flash-error"><?= e($err) ?></div><?php endforeach; ?>

<form method="post" class="form card post-form">
    <?= csrf_field() ?>
    <?= honeypot_field() ?>

    <div class="grid-2">
        <label>Provider / business name
            <input type="text" name="name" maxlength="120" required minlength="3" value="<?= e($form['name']) ?>" placeholder="e.g. Rafiq Electric Works">
        </label>
        <label>Service category
            <select name="category">
                <?php foreach (service_categories() as $k => $c): ?>
                    <option value="<?= e($k) ?>" <?= $form['category'] === $k ? 'selected' : '' ?>><?= $c['icon'] ?> <?= e($c['label']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Phone number
            <input type="tel" name="phone" maxlength="30" required value="<?= e($form['phone']) ?>" placeholder="e.g. 01712-345678">
        </label>
        <label>Email (optional)
            <input type="email" name="email" maxlength="190" value="<?= e($form['email']) ?>" placeholder="name@example.com">
        </label>
    </div>
    <label class="check"><input type="checkbox" name="whatsapp" value="1" <?= $form['whatsapp'] ? 'checked' : '' ?>>
        <span>This number is on WhatsApp <small class="muted">— shows a “WhatsApp” button</small></span></label>

    <label>Address / area served
        <input type="text" name="address" maxlength="255" required minlength="5" value="<?= e($form['address']) ?>" placeholder="e.g. Shop 7, Market Lane, Mirpur 10 (home visits within 3 km)">
    </label>
    <label>Working hours (optional)
        <input type="text" name="hours" maxlength="120" value="<?= e($form['hours']) ?>" placeholder="e.g. Sat–Thu 9am – 8pm, emergency calls 24/7">
    </label>
    <label>Details (optional)
        <textarea name="details" rows="5" maxlength="3000" placeholder="Skills, experience, typical prices, subjects and classes taught, brands repaired, home visits…"><?= e($form['details']) ?></textarea>
    </label>

    <fieldset>
        <legend>Location on the map</legend>
        <p class="small muted">Tap the map to set where the provider is based, or
            <button class="linklike" type="button" data-fill-coords="#s_lat,#s_lng">📡 use my GPS position</button>.
            Must be within <?= $maxKm ?> km of you. The address, phone and pin are shown to members once approved.</p>
        <div class="map" data-map='<?= e(json_encode([
            'center' => $center,
            'zoom' => 15,
            'me' => $loc ? [$loc['lat'], $loc['lng']] : null,
            'picker' => ['lat' => '#s_lat', 'lng' => '#s_lng', 'marker' => $center],
        ])) ?>'></div>
        <input type="hidden" name="lat" id="s_lat" value="<?= e($form['lat']) ?>">
        <input type="hidden" name="lng" id="s_lng" value="<?= e($form['lng']) ?>">
    </fieldset>

    <div class="form-actions">
        <a class="btn" href="<?= $editing ? e(service_url((int)$editing['id'])) : 'services.php' ?>">Cancel</a>
        <button class="btn btn-primary" type="submit"><?= $editing ? 'Save and resubmit' : 'Submit for review' ?></button>
    </div>
</form>
<?php require __DIR__ . '/includes/footer.php'; ?>

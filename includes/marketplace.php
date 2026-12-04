<?php
declare(strict_types=1);

/**
 * Community Marketplace.
 *
 * A listing is a regular post (category 'marketplace', subtype sell / buy / exchange / free / service)
 * with an extra row in `market_listings` and photos in `market_photos`. Comments, reactions, reports,
 * moderation, watch-area notifications, expiry and the radius access rules all work unchanged.
 * Marketplace posts made before this feature (no `market_listings` row) are shown with defaults.
 */

/* ---------- static definitions ---------- */

function market_categories(): array
{
    return [
        'electronics' => ['label' => 'Electronics', 'icon' => '💻'],
        'mobiles'     => ['label' => 'Mobile phones', 'icon' => '📱'],
        'furniture'   => ['label' => 'Furniture', 'icon' => '🛋️'],
        'home'        => ['label' => 'Home & kitchen', 'icon' => '🍳'],
        'fashion'     => ['label' => 'Clothing & fashion', 'icon' => '👕'],
        'books'       => ['label' => 'Books & study', 'icon' => '📚'],
        'vehicles'    => ['label' => 'Vehicles & bikes', 'icon' => '🚲'],
        'sports'      => ['label' => 'Sports & hobbies', 'icon' => '⚽'],
        'kids'        => ['label' => 'Baby & kids', 'icon' => '🧸'],
        'food'        => ['label' => 'Food & groceries', 'icon' => '🥭'],
        'handmade'    => ['label' => 'Handmade & crafts', 'icon' => '🧶'],
        'other'       => ['label' => 'Other', 'icon' => '📦'],
    ];
}

function market_category(?string $key): array
{
    return market_categories()[$key ?? ''] ?? market_categories()['other'];
}

function market_conditions(): array
{
    return [
        'new'       => 'Brand new',
        'like_new'  => 'Like new',
        'good'      => 'Good',
        'fair'      => 'Fair',
        'for_parts' => 'For parts / not working',
    ];
}

function market_statuses(): array
{
    return [
        'available' => ['label' => 'Available', 'hint' => 'Still for sale'],
        'reserved'  => ['label' => 'Reserved', 'hint' => 'A buyer is arranging pick-up'],
        'sold'      => ['label' => 'Sold', 'hint' => 'No longer available'],
    ];
}

/** Listing types = the existing marketplace subtypes (sell, buy, exchange, free, service). */
function market_types(): array
{
    return category('marketplace')['subtypes'];
}

function market_cfg(string $key): int
{
    return (int)(config('marketplace')[$key] ?? 0);
}

function market_url(int $postId): string
{
    return 'market_item.php?id=' . $postId;
}

/* ---------- loading ---------- */

/** SQL columns that fill in defaults for marketplace posts without a market_listings row. */
function market_columns(): string
{
    return "COALESCE(ml.item_category, 'other') AS item_category, ml.item_condition,
            COALESCE(ml.negotiable, 0) AS negotiable, COALESCE(ml.sale_status, 'available') AS sale_status,
            ml.status_changed_at, ml.phone, COALESCE(ml.whatsapp, 0) AS whatsapp, ml.email,
            (ml.post_id IS NOT NULL) AS has_listing";
}

/** Full listing (post + listing columns), or null if the post is not a marketplace post. */
function get_listing(int $postId): ?array
{
    $post = get_post($postId);
    if (!$post || $post['category'] !== 'marketplace') {
        return null;
    }
    $row = q('SELECT ' . market_columns() . ' FROM posts p LEFT JOIN market_listings ml ON ml.post_id = p.id WHERE p.id = ?', [$postId])->fetch();
    return $post + $row;
}

/** Photos of a listing. Older posts only have posts.image, which is returned as a single photo. */
function market_photos(array $listing): array
{
    $rows = q('SELECT id, filename FROM market_photos WHERE post_id = ? ORDER BY id', [$listing['id']])->fetchAll();
    if (!$rows && $listing['image']) {
        $rows = [['id' => 0, 'filename' => $listing['image']]];
    }
    return $rows;
}

/* ---------- browse query ---------- */

/**
 * Listings visible from a point: within the viewer's radius AND within each listing's own radius
 * (the same rule as fetch_nearby_posts()).
 * $opts: q, cat, type, cond, min, max, status (open|available|sold|all), photos (bool),
 *        sort (new|near|price_asc|price_desc), exclude (post id), limit
 */
function fetch_nearby_listings(float $lat, float $lng, int $radius, array $opts = []): array
{
    $where = [
        "p.status = 'active'",
        "p.category = 'marketplace'",
        '(p.expires_at IS NULL OR p.expires_at > NOW())',
        'p.lat BETWEEN :minlat AND :maxlat',
        'p.lng BETWEEN :minlng AND :maxlng',
    ];
    $params = distance_params($lat, $lng) + bbox_params($lat, $lng, $radius) + ['radius' => $radius];
    market_filters($opts, $where, $params);

    $order = match ($opts['sort'] ?? 'new') {
        'near'       => 't.distance ASC',
        'price_asc'  => 't.price IS NULL, t.price ASC, t.created_at DESC',
        'price_desc' => 't.price IS NULL, t.price DESC, t.created_at DESC',
        default      => 't.created_at DESC',
    };
    $limit = max(1, min(200, (int)($opts['limit'] ?? 120)));

    $sql = "SELECT * FROM (
                SELECT p.*, u.name AS author_name, u.role AS author_role, " . market_columns() . ",
                       " . distance_sql('p.lat', 'p.lng') . " AS distance,
                       COALESCE((SELECT mp.filename FROM market_photos mp WHERE mp.post_id = p.id ORDER BY mp.id LIMIT 1), p.image) AS photo,
                       (SELECT COUNT(*) FROM comments c WHERE c.post_id = p.id AND c.status = 'active') AS comment_count
                FROM posts p
                LEFT JOIN market_listings ml ON ml.post_id = p.id
                JOIN users u ON u.id = p.user_id
                WHERE " . implode(' AND ', $where) . "
            ) t
            WHERE t.distance <= LEAST(t.radius_m, :radius)
            ORDER BY $order
            LIMIT $limit";

    return q($sql, $params)->fetchAll();
}

/** A seller's own listings (any distance, including sold, hidden and expired-soon ones). */
function fetch_my_listings(int $userId): array
{
    return q(
        "SELECT p.*, u.name AS author_name, u.role AS author_role, " . market_columns() . ",
                COALESCE((SELECT mp.filename FROM market_photos mp WHERE mp.post_id = p.id ORDER BY mp.id LIMIT 1), p.image) AS photo,
                (SELECT COUNT(*) FROM comments c WHERE c.post_id = p.id AND c.status = 'active') AS comment_count
         FROM posts p
         LEFT JOIN market_listings ml ON ml.post_id = p.id
         JOIN users u ON u.id = p.user_id
         WHERE p.user_id = ? AND p.category = 'marketplace' AND p.status <> 'removed'
         ORDER BY FIELD(COALESCE(ml.sale_status, 'available'), 'available', 'reserved', 'sold'), p.created_at DESC
         LIMIT 200",
        [$userId]
    )->fetchAll();
}

/** Adds WHERE clauses for the browse filters. */
function market_filters(array $opts, array &$where, array &$params): void
{
    if (!empty($opts['cat']) && isset(market_categories()[$opts['cat']])) {
        $where[] = "COALESCE(ml.item_category, 'other') = :mcat";
        $params['mcat'] = $opts['cat'];
    }
    if (!empty($opts['type']) && isset(market_types()[$opts['type']])) {
        $where[] = 'p.subtype = :mtype';
        $params['mtype'] = $opts['type'];
    }
    if (!empty($opts['cond']) && isset(market_conditions()[$opts['cond']])) {
        $where[] = 'ml.item_condition = :mcond';
        $params['mcond'] = $opts['cond'];
    }
    if (isset($opts['min']) && $opts['min'] !== '' && is_numeric($opts['min'])) {
        $where[] = 'p.price >= :pmin';
        $params['pmin'] = (float)$opts['min'];
    }
    if (isset($opts['max']) && $opts['max'] !== '' && is_numeric($opts['max'])) {
        $where[] = 'p.price <= :pmax';
        $params['pmax'] = (float)$opts['max'];
    }
    $status = $opts['status'] ?? 'open';
    if ($status === 'open') {
        $where[] = "COALESCE(ml.sale_status, 'available') IN ('available','reserved')";
    } elseif (isset(market_statuses()[$status])) {
        $where[] = "COALESCE(ml.sale_status, 'available') = :mstatus";
        $params['mstatus'] = $status;
    }
    if (!empty($opts['photos'])) {
        $where[] = '(p.image IS NOT NULL OR EXISTS (SELECT 1 FROM market_photos mp2 WHERE mp2.post_id = p.id))';
    }
    if (!empty($opts['exclude'])) {
        $where[] = 'p.id <> :exclude';
        $params['exclude'] = (int)$opts['exclude'];
    }
    if (!empty($opts['q'])) {
        $like = '%' . addcslashes($opts['q'], '%_\\') . '%';
        $where[] = '(p.title LIKE :mq1 OR p.body LIKE :mq2 OR p.location_text LIKE :mq3)';
        $params += ['mq1' => $like, 'mq2' => $like, 'mq3' => $like];
    }
}

/* ---------- status & housekeeping ---------- */

function market_set_status(array $listing, string $status): void
{
    market_ensure_row($listing);
    q('UPDATE market_listings SET sale_status = ?, status_changed_at = NOW() WHERE post_id = ?', [$status, $listing['id']]);
    if ($status === 'sold') {
        // Sold listings stay visible for a few days ("Sold" badge), then are cleaned up like other expired posts.
        q(
            'UPDATE posts SET expires_at = LEAST(COALESCE(expires_at, NOW() + INTERVAL ? DAY), NOW() + INTERVAL ? DAY) WHERE id = ?',
            [market_cfg('sold_days'), market_cfg('sold_days'), $listing['id']]
        );
    }
}

/** Older marketplace posts get their listing row the first time the seller manages them. */
function market_ensure_row(array $listing): void
{
    q('INSERT IGNORE INTO market_listings (post_id) VALUES (?)', [$listing['id']]);
}

/** Give a listing another full lifetime (e.g. "Renew for 30 days"). */
function market_renew(array $listing): void
{
    q('UPDATE posts SET expires_at = NOW() + INTERVAL ? DAY WHERE id = ?', [market_cfg('expiry_days'), $listing['id']]);
}

/** Delete photo files of listings belonging to these posts (rows cascade with the post). */
function market_delete_files(array $postIds): void
{
    $ids = array_values(array_filter(array_map('intval', $postIds)));
    if (!$ids) {
        return;
    }
    $in = implode(',', $ids);
    $files = q("SELECT filename FROM market_photos WHERE post_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN);
    $mainImages = q("SELECT image FROM posts WHERE id IN ($in) AND image IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    foreach (array_diff(array_unique($files), $mainImages) as $file) { // post image is deleted by the caller
        delete_image($file);
    }
}

/** Keep posts.image (used by the feed card) pointing at the first listing photo. */
function market_sync_cover(int $postId): void
{
    $first = q('SELECT filename FROM market_photos WHERE post_id = ? ORDER BY id LIMIT 1', [$postId])->fetchColumn();
    q('UPDATE posts SET image = ? WHERE id = ?', [$first ?: null, $postId]);
}

/* ---------- contact ---------- */

/** Phone numbers: digits, spaces, dashes, optional leading +. */
function market_valid_phone(string $phone): bool
{
    return (bool)preg_match('/^\+?[0-9][0-9 \-]{5,24}$/', $phone);
}

/** International digits for wa.me links. Local Bangladeshi numbers (01XXXXXXXXX) get the 880 prefix. */
function market_whatsapp_number(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone);
    if (strlen($digits) === 11 && str_starts_with($digits, '01')) {
        $digits = '88' . $digits;
    }
    return $digits;
}

/** Call / WhatsApp / email buttons for a listing: list of [kind, label, href]. */
function market_contact_links(array $l): array
{
    $links = [];
    $subject = 'About your ' . config('app_name') . ' listing: ' . $l['title'];
    if ($l['phone']) {
        $links[] = ['call', '📞 Call ' . $l['phone'], 'tel:' . preg_replace('/[^0-9+]/', '', $l['phone'])];
        if ($l['whatsapp']) {
            $text = 'Hi! Is "' . $l['title'] . '" still available? (seen on ' . config('app_name') . ')';
            $links[] = ['whatsapp', '💬 WhatsApp', 'https://wa.me/' . market_whatsapp_number($l['phone']) . '?text=' . rawurlencode($text)];
        }
        $links[] = ['sms', '✉️ Send SMS', 'sms:' . preg_replace('/[^0-9+]/', '', $l['phone'])];
    }
    if ($l['email']) {
        $links[] = ['email', '📧 Email seller', 'mailto:' . $l['email'] . '?subject=' . rawurlencode($subject)];
    }
    return $links;
}

/* ---------- UI ---------- */

function market_price_label(array $l): string
{
    if ($l['subtype'] === 'free') {
        return 'Free';
    }
    if ($l['price'] === null) {
        return $l['subtype'] === 'buy' ? 'Budget open' : ($l['subtype'] === 'exchange' ? 'Exchange' : 'Ask for price');
    }
    $p = (float)$l['price'];
    if ($p == 0.0) {
        return 'Free';
    }
    $amount = '৳ ' . number_format($p, floor($p) == $p ? 0 : 2);
    return $l['subtype'] === 'buy' ? 'Up to ' . $amount : $amount;
}

function market_status_badge(string $status): string
{
    $s = market_statuses()[$status] ?? market_statuses()['available'];
    return '<span class="mk-status mk-status-' . e($status) . '" title="' . e($s['hint']) . '">' . e($s['label']) . '</span>';
}

function market_type_badge(?string $type): string
{
    $label = market_types()[$type ?? ''] ?? 'For sale';
    return '<span class="mk-type mk-type-' . e($type ?: 'sell') . '">' . e($label) . '</span>';
}

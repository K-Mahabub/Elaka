<?php
declare(strict_types=1);

/* ---------- static definitions ---------- */

/**
 * Post categories. 'expiry' = default lifetime in hours (null = never expires).
 */
function categories(): array
{
    return [
        'alert' => [
            'label' => 'Local Alert', 'icon' => '🚨', 'expiry' => 24,
            'hint' => 'Roadblocks, power cuts, emergencies and safety warnings.',
            'subtypes' => [
                'roadblock' => 'Roadblock / traffic', 'power_outage' => 'Power outage',
                'water_supply' => 'Water / gas supply', 'gas_outage' => 'Gas outage',
                'internet_outage' => 'Internet outage', 'emergency' => 'Emergency',
                'safety' => 'Safety warning', 'weather' => 'Weather / flooding', 'other' => 'Other',
            ],
        ],
        'event' => [
            'label' => 'Event', 'icon' => '📅', 'expiry' => null,
            'hint' => 'Workshops, gatherings, sports, festivals nearby.',
            'subtypes' => [
                'workshop' => 'Workshop / class', 'gathering' => 'Gathering / meetup',
                'sports' => 'Sports', 'cultural' => 'Cultural / festival', 'religious' => 'Religious',
                'market' => 'Fair / market', 'volunteer' => 'Volunteering', 'other' => 'Other',
            ],
        ],
        'lost_found' => [
            'label' => 'Lost & Found', 'icon' => '🔎', 'expiry' => 720,
            'hint' => 'Report lost items or things you found.',
            'subtypes' => ['lost' => 'Lost', 'found' => 'Found'],
        ],
        'marketplace' => [
            'label' => 'Marketplace', 'icon' => '🛒', 'expiry' => 720,
            'hint' => 'Buy, sell, exchange or give away locally.',
            'subtypes' => [
                'sell' => 'For sale', 'buy' => 'Wanted', 'exchange' => 'Exchange',
                'free' => 'Free / giveaway', 'service' => 'Service offered',
            ],
        ],
        'service' => [
            'label' => 'Nearby Service', 'icon' => '🏪', 'expiry' => null,
            'hint' => 'Shops, restaurants, repair and other local businesses.',
            'subtypes' => [
                'shop' => 'Shop / grocery', 'restaurant' => 'Restaurant / food', 'repair' => 'Repair',
                'health' => 'Health / pharmacy', 'education' => 'Education / tuition',
                'transport' => 'Transport', 'other' => 'Other',
            ],
        ],
        'news' => [
            'label' => 'Local News', 'icon' => '📰', 'expiry' => 168,
            'hint' => 'What is happening in the neighbourhood.', 'subtypes' => [],
        ],
        'discussion' => [
            'label' => 'Discussion', 'icon' => '💬', 'expiry' => null,
            'hint' => 'Talk about local issues with people nearby.', 'subtypes' => [],
        ],
        'poll' => [
            'label' => 'Poll', 'icon' => '📊', 'expiry' => 168,
            'hint' => 'Ask the community and make decisions together.', 'subtypes' => [],
        ],
    ];
}

function category(string $key): ?array
{
    return categories()[$key] ?? null;
}

function expiry_options(): array
{
    return [
        'auto' => 'Category default', '1' => '1 hour', '6' => '6 hours', '24' => '1 day',
        '72' => '3 days', '168' => '1 week', '720' => '30 days', 'never' => 'Never',
    ];
}

function reaction_types(): array
{
    return [
        'like'      => ['icon' => '👍', 'label' => 'Like'],
        'helpful'   => ['icon' => '🙏', 'label' => 'Helpful'],
        'important' => ['icon' => '⚠️', 'label' => 'Important'],
        'love'      => ['icon' => '❤️', 'label' => 'Love'],
    ];
}

function report_reasons(): array
{
    return [
        'spam' => 'Spam or advertising', 'scam' => 'Scam or fraud', 'harassment' => 'Harassment or hate',
        'misinformation' => 'False information', 'privacy' => 'Reveals private information',
        'inappropriate' => 'Inappropriate content', 'other' => 'Other',
    ];
}

/* ---------- geo SQL ---------- */

/** SQL expression for the distance (m) between :glat/:glng and the given columns. */
function distance_sql(string $latCol, string $lngCol): string
{
    return "(6371000 * ACOS(LEAST(1, GREATEST(-1,
        COS(RADIANS(:glat1)) * COS(RADIANS($latCol)) * COS(RADIANS($lngCol) - RADIANS(:glng))
        + SIN(RADIANS(:glat2)) * SIN(RADIANS($latCol))))))";
}

function distance_params(float $lat, float $lng): array
{
    return ['glat1' => $lat, 'glat2' => $lat, 'glng' => $lng];
}

/** Bounding box params for a cheap index-friendly prefilter. */
function bbox_params(float $lat, float $lng, float $radius): array
{
    $dLat = $radius / 111320;
    $dLng = $radius / (111320 * max(0.01, cos(deg2rad($lat))));
    return ['minlat' => $lat - $dLat, 'maxlat' => $lat + $dLat, 'minlng' => $lng - $dLng, 'maxlng' => $lng + $dLng];
}

/* ---------- queries ---------- */

/**
 * Posts visible from a location: within the viewer's radius AND within each post's own radius.
 * $opts: cat, q, sort (new|near|top|upcoming), limit
 */
function fetch_nearby_posts(float $lat, float $lng, int $radius, array $opts = []): array
{
    $where = [
        "p.status = 'active'",
        '(p.expires_at IS NULL OR p.expires_at > NOW())',
        'p.lat BETWEEN :minlat AND :maxlat',
        'p.lng BETWEEN :minlng AND :maxlng',
    ];
    $params = distance_params($lat, $lng) + bbox_params($lat, $lng, $radius)
        + ['radius' => $radius, 'uid' => user_id()];

    if (!empty($opts['cat']) && category($opts['cat'])) {
        $where[] = 'p.category = :cat';
        $params['cat'] = $opts['cat'];
    }
    if (!empty($opts['q'])) {
        $where[] = '(p.title LIKE :q1 OR p.body LIKE :q2 OR p.location_text LIKE :q3)';
        $like = '%' . addcslashes($opts['q'], '%_\\') . '%';
        $params += ['q1' => $like, 'q2' => $like, 'q3' => $like];
    }

    $order = match ($opts['sort'] ?? 'new') {
        'near'     => 't.distance ASC',
        'top'      => '(t.reaction_count + t.comment_count) DESC, t.created_at DESC',
        'upcoming' => 't.event_start IS NULL, t.event_start ASC',
        default    => 't.created_at DESC',
    };
    $limit = max(1, min(200, (int)($opts['limit'] ?? 60)));

    $sql = "SELECT * FROM (
                SELECT p.*, u.name AS author_name, u.role AS author_role,
                       " . distance_sql('p.lat', 'p.lng') . " AS distance,
                       (SELECT COUNT(*) FROM reactions r WHERE r.post_id = p.id) AS reaction_count,
                       (SELECT COUNT(*) FROM comments c WHERE c.post_id = p.id AND c.status = 'active') AS comment_count,
                       (SELECT r2.type FROM reactions r2 WHERE r2.post_id = p.id AND r2.user_id = :uid) AS my_reaction
                FROM posts p
                JOIN users u ON u.id = p.user_id
                WHERE " . implode(' AND ', $where) . "
            ) t
            WHERE t.distance <= LEAST(t.radius_m, :radius)
            ORDER BY $order
            LIMIT $limit";

    return q($sql, $params)->fetchAll();
}

function get_post(int $id): ?array
{
    $row = q(
        "SELECT p.*, u.name AS author_name, u.role AS author_role, v.name AS verifier_name,
                (SELECT COUNT(*) FROM reactions r WHERE r.post_id = p.id) AS reaction_count,
                (SELECT COUNT(*) FROM comments c WHERE c.post_id = p.id AND c.status = 'active') AS comment_count,
                (SELECT r2.type FROM reactions r2 WHERE r2.post_id = p.id AND r2.user_id = ?) AS my_reaction
         FROM posts p
         JOIN users u ON u.id = p.user_id
         LEFT JOIN users v ON v.id = p.verified_by
         WHERE p.id = ?",
        [user_id(), $id]
    )->fetch();
    return $row ?: null;
}

function post_is_expired(array $post): bool
{
    return $post['expires_at'] !== null && strtotime($post['expires_at']) <= time();
}

/** Distance from the viewer's current location to the post (null if unknown). */
function post_distance(array $post): ?float
{
    $loc = user_location();
    return $loc ? haversine($loc['lat'], $loc['lng'], (float)$post['lat'], (float)$post['lng']) : null;
}

/**
 * Can the current user see / interact with this post?
 * Returns [bool allowed, string reason-if-denied].
 */
function post_access(array $post): array
{
    $user = current_user();
    if (!$user) {
        return [false, 'login'];
    }
    $isAuthor = (int)$post['user_id'] === (int)$user['id'];
    if ($isAuthor || has_role('moderator', $user)) {
        return [true, ''];
    }
    if ($post['status'] !== 'active') {
        return [false, 'removed'];
    }
    if (post_is_expired($post)) {
        return [false, 'expired'];
    }
    $d = post_distance($post);
    if ($d !== null && $d <= (int)$post['radius_m']) {
        return [true, ''];
    }
    // Pet reports opened through their share link / QR code (while the owner allows link sharing).
    if ($post['category'] === 'lost_found' && pet_link_access((int)$post['id'])) {
        return [true, ''];
    }
    // Users notified through one of their watch areas may open the post.
    $notified = q('SELECT 1 FROM notifications WHERE user_id = ? AND post_id = ? LIMIT 1', [$user['id'], $post['id']])->fetchColumn();
    if ($notified) {
        return [true, ''];
    }
    return [false, $d === null ? 'no_location' : 'out_of_range'];
}

function can_access_post(array $post): bool
{
    return post_access($post)[0];
}

/** Name shown for a post/comment author, respecting anonymity. */
function author_label(array $row, string $nameKey = 'author_name'): string
{
    if (!empty($row['is_anonymous'])) {
        return has_role('moderator') ? 'Anonymous (' . $row[$nameKey] . ')' : 'Anonymous neighbour';
    }
    return (string)$row[$nameKey];
}

function poll_results(int $postId): array
{
    $options = q(
        'SELECT o.id, o.label, COUNT(v.user_id) AS votes
         FROM poll_options o LEFT JOIN poll_votes v ON v.option_id = o.id
         WHERE o.post_id = ? GROUP BY o.id, o.label ORDER BY o.id',
        [$postId]
    )->fetchAll();
    $total = array_sum(array_column($options, 'votes'));
    $mine = q('SELECT option_id FROM poll_votes WHERE post_id = ? AND user_id = ?', [$postId, user_id()])->fetchColumn();
    return ['options' => $options, 'total' => (int)$total, 'mine' => $mine ? (int)$mine : null];
}

/* ---------- notifications ---------- */

function notify(int $userId, ?int $postId, string $type, string $message): void
{
    q(
        'INSERT INTO notifications (user_id, post_id, type, message) VALUES (?, ?, ?, ?)',
        [$userId, $postId, $type, mb_substr($message, 0, 255)]
    );
}

/** Notify users whose watch areas contain this post and follow its category. */
function notify_watchers(array $post): int
{
    $params = distance_params((float)$post['lat'], (float)$post['lng'])
        + ['author' => $post['user_id'], 'cat' => $post['category']];
    $rows = q(
        "SELECT * FROM (
            SELECT w.user_id, w.name, w.radius_m, w.categories, " . distance_sql('w.lat', 'w.lng') . " AS distance
            FROM watch_areas w JOIN users u ON u.id = w.user_id
            WHERE w.user_id <> :author AND u.is_banned = 0
         ) t
         WHERE t.distance <= t.radius_m AND FIND_IN_SET(:cat, t.categories) > 0",
        $params
    )->fetchAll();

    $cat = category($post['category']);
    $sent = [];
    foreach ($rows as $r) {
        if (isset($sent[$r['user_id']])) {
            continue;
        }
        $sent[$r['user_id']] = true;
        notify(
            (int)$r['user_id'],
            (int)$post['id'],
            'area_post',
            $cat['icon'] . ' New ' . strtolower($cat['label']) . ' near “' . $r['name'] . '”: ' . $post['title']
        );
    }
    return count($sent);
}

/* ---------- uploads ---------- */

/**
 * Validate and store an uploaded image. Returns the stored filename, or null when no file was sent.
 * Throws RuntimeException with a user-friendly message on failure.
 */
function handle_image_upload(string $field): ?string
{
    $f = $_FILES[$field] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($f['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Image upload failed (code ' . (int)$f['error'] . ').');
    }
    if ($f['size'] > config('upload_max_bytes')) {
        throw new RuntimeException('Image is too large (max ' . round(config('upload_max_bytes') / 1048576) . ' MB).');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext || @getimagesize($f['tmp_name']) === false) {
        throw new RuntimeException('Only JPG, PNG, GIF or WebP images are allowed.');
    }
    $dir = config('upload_dir');
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) {
        throw new RuntimeException('Could not save the image.');
    }
    return $name;
}

function image_url(?string $name): ?string
{
    return $name ? config('upload_url') . '/' . rawurlencode($name) : null;
}

function delete_image(?string $name): void
{
    if ($name && preg_match('/^[a-f0-9]{32}\.(jpg|png|gif|webp)$/', $name)) {
        @unlink(config('upload_dir') . '/' . $name);
    }
}

/* ---------- spam protection & moderation ---------- */

function rate_limited(string $table, int $userId, int $limit): bool
{
    $table = in_array($table, ['posts', 'comments', 'reports'], true) ? $table : 'posts';
    $minutes = (int)config('rate_limit_minutes', 10);
    $n = (int)q(
        "SELECT COUNT(*) FROM $table WHERE user_id = ? AND created_at > NOW() - INTERVAL $minutes MINUTE",
        [$userId]
    )->fetchColumn();
    return $n >= $limit;
}

function count_links(string $text): int
{
    return preg_match_all('#https?://#i', $text);
}

/** Hide a post automatically once enough distinct users report it. */
function maybe_auto_hide(int $postId): bool
{
    $n = (int)q(
        "SELECT COUNT(DISTINCT user_id) FROM reports WHERE post_id = ? AND comment_id IS NULL AND status = 'open'",
        [$postId]
    )->fetchColumn();
    if ($n >= (int)config('auto_hide_reports', 3)) {
        $st = q("UPDATE posts SET status = 'hidden' WHERE id = ? AND status = 'active'", [$postId]);
        return $st->rowCount() > 0;
    }
    return false;
}

/** Permanently delete posts whose expiry time has passed. Returns number deleted. */
function cleanup_expired_posts(): int
{
    $rows = q('SELECT id, image FROM posts WHERE expires_at IS NOT NULL AND expires_at <= NOW() LIMIT 500')->fetchAll();
    if (!$rows) {
        return 0;
    }
    foreach ($rows as $r) {
        delete_image($r['image']);
    }
    $ids = array_map('intval', array_column($rows, 'id'));
    pet_delete_files($ids);
    market_delete_files($ids);
    outage_delete_files($ids);
    q('DELETE FROM posts WHERE id IN (' . implode(',', $ids) . ')');
    return count($ids);
}

function delete_post_completely(array $post): void
{
    pet_delete_files([(int)$post['id']]);
    market_delete_files([(int)$post['id']]);
    outage_delete_files([(int)$post['id']]);
    delete_image($post['image']);
    q('DELETE FROM posts WHERE id = ?', [$post['id']]);
}

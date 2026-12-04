<?php
declare(strict_types=1);

/**
 * Lost Pet Tracking Board.
 *
 * A pet report is a regular post (category 'lost_found', subtype 'lost' or 'found') with an extra
 * row in `pet_reports`. That way comments, reactions, reports, moderation, watch-area notifications
 * and the radius access rules all work unchanged. Sightings are comments with a `pet_sightings` row.
 */

/* ---------- static definitions ---------- */

function pet_types(): array
{
    return [
        'dog'     => ['label' => 'Dog', 'icon' => '🐶'],
        'cat'     => ['label' => 'Cat', 'icon' => '🐱'],
        'bird'    => ['label' => 'Bird', 'icon' => '🐦'],
        'rabbit'  => ['label' => 'Rabbit', 'icon' => '🐰'],
        'hamster' => ['label' => 'Hamster / small pet', 'icon' => '🐹'],
        'reptile' => ['label' => 'Reptile', 'icon' => '🦎'],
        'other'   => ['label' => 'Other', 'icon' => '🐾'],
    ];
}

function pet_type(string $key): array
{
    return pet_types()[$key] ?? pet_types()['other'];
}

function pet_statuses(): array
{
    return [
        'active'   => ['label' => 'Active', 'hint' => 'Still looking'],
        'sighted'  => ['label' => 'Sighted', 'hint' => 'Someone reported seeing this pet'],
        'reunited' => ['label' => 'Reunited', 'hint' => 'Back home 🎉'],
        'closed'   => ['label' => 'Closed', 'hint' => 'No longer active'],
    ];
}

function pet_kinds(): array
{
    return ['lost' => 'Lost', 'found' => 'Found'];
}

function pet_sexes(): array
{
    return ['unknown' => 'Unknown', 'male' => 'Male', 'female' => 'Female'];
}

function pet_contact_visibilities(): array
{
    return [
        'members'  => 'Signed-in neighbours who can see the report',
        'everyone' => 'Everyone, including people opening the share link / QR code',
        'hidden'   => 'Nobody — people reach me through comments and sightings',
    ];
}

function pet_cfg(string $key): int
{
    return (int)(config('pets')[$key] ?? 0);
}

/* ---------- loading ---------- */

/** Full pet report (post + pet columns), or null if the post is not a pet report. */
function get_pet_report(int $postId): ?array
{
    $post = get_post($postId);
    if (!$post) {
        return null;
    }
    $pet = q('SELECT * FROM pet_reports WHERE post_id = ?', [$postId])->fetch();
    return $pet ? $post + $pet : null;
}

function is_pet_post(int $postId): bool
{
    return (bool)q('SELECT 1 FROM pet_reports WHERE post_id = ?', [$postId])->fetchColumn();
}

function pet_photos(int $postId): array
{
    return q('SELECT * FROM pet_photos WHERE post_id = ? ORDER BY id', [$postId])->fetchAll();
}

/** Active sightings, oldest first. Removed ones are included for moderators. */
function pet_sightings(int $postId, bool $includeRemoved = false): array
{
    return q(
        "SELECT s.*, c.body, c.user_id, c.is_anonymous, c.status, c.created_at, u.name AS author_name, u.role AS author_role
         FROM pet_sightings s
         JOIN comments c ON c.id = s.comment_id
         JOIN users u ON u.id = c.user_id
         WHERE s.post_id = ? AND (c.status = 'active' OR ?)
         ORDER BY s.seen_at ASC, s.comment_id ASC",
        [$postId, $includeRemoved ? 1 : 0]
    )->fetchAll();
}

/** "Lost Dog: Bruno" style title stored on the post. */
function pet_report_title(string $kind, string $type, string $name, string $breed, string $color): string
{
    $title = pet_kinds()[$kind] . ' ' . strtolower(pet_type($type)['label']);
    if ($name !== '') {
        $title .= ': ' . $name;
    }
    $desc = implode(', ', array_filter([$breed, $color], fn($v) => $v !== ''));
    if ($desc !== '') {
        $title .= ' (' . $desc . ')';
    }
    return mb_substr($title, 0, 150);
}

/* ---------- board query ---------- */

/**
 * Pet reports visible from a point: within the viewer's radius AND within each report's own radius
 * (the same rule as fetch_nearby_posts()).
 * $opts: kind (lost|found), type, status (open|all|active|sighted|reunited|closed), q, area, sort (new|near|seen), limit
 */
function fetch_nearby_pets(float $lat, float $lng, int $radius, array $opts = []): array
{
    $where = [
        "p.status = 'active'",
        "p.category = 'lost_found'",
        '(p.expires_at IS NULL OR p.expires_at > NOW())',
        'p.lat BETWEEN :minlat AND :maxlat',
        'p.lng BETWEEN :minlng AND :maxlng',
    ];
    $params = distance_params($lat, $lng) + bbox_params($lat, $lng, $radius) + ['radius' => $radius];

    if (!empty($opts['kind']) && isset(pet_kinds()[$opts['kind']])) {
        $where[] = 'p.subtype = :kind';
        $params['kind'] = $opts['kind'];
    }
    if (!empty($opts['type']) && isset(pet_types()[$opts['type']])) {
        $where[] = 'pr.pet_type = :ptype';
        $params['ptype'] = $opts['type'];
    }
    $status = $opts['status'] ?? 'open';
    if ($status === 'open') {
        $where[] = "pr.pet_status IN ('active','sighted')";
    } elseif (isset(pet_statuses()[$status])) {
        $where[] = 'pr.pet_status = :pstatus';
        $params['pstatus'] = $status;
    }
    if (!empty($opts['q'])) {
        $like = '%' . addcslashes($opts['q'], '%_\\') . '%';
        $where[] = '(pr.pet_name LIKE :q1 OR pr.breed LIKE :q2 OR pr.color LIKE :q3 OR p.title LIKE :q4 OR p.body LIKE :q5)';
        $params += ['q1' => $like, 'q2' => $like, 'q3' => $like, 'q4' => $like, 'q5' => $like];
    }
    if (!empty($opts['area'])) {
        $where[] = 'p.location_text LIKE :area';
        $params['area'] = '%' . addcslashes($opts['area'], '%_\\') . '%';
    }

    $order = match ($opts['sort'] ?? 'new') {
        'near' => 't.distance ASC',
        'seen' => 't.seen_at DESC',
        default => 't.created_at DESC',
    };
    $limit = max(1, min(200, (int)($opts['limit'] ?? 100)));

    $sql = "SELECT * FROM (
                SELECT p.*, u.name AS author_name, u.role AS author_role,
                       pr.pet_name, pr.pet_type, pr.breed, pr.color, pr.sex, pr.seen_at, pr.pet_status,
                       pr.link_sharing, pr.share_token, pr.precise_location,
                       " . distance_sql('p.lat', 'p.lng') . " AS distance,
                       (SELECT ph.filename FROM pet_photos ph WHERE ph.post_id = p.id ORDER BY ph.id LIMIT 1) AS photo,
                       (SELECT COUNT(*) FROM pet_sightings s JOIN comments c ON c.id = s.comment_id
                         WHERE s.post_id = p.id AND c.status = 'active') AS sighting_count
                FROM posts p
                JOIN pet_reports pr ON pr.post_id = p.id
                JOIN users u ON u.id = p.user_id
                WHERE " . implode(' AND ', $where) . "
            ) t
            WHERE t.distance <= LEAST(t.radius_m, :radius)
            ORDER BY $order
            LIMIT $limit";

    return q($sql, $params)->fetchAll();
}

/* ---------- access & privacy ---------- */

/**
 * Share-link access: someone who opened ?t=<token> may view (and interact with) a report whose owner
 * allows link sharing, even from outside its radius. Called from post_access().
 */
function pet_link_access(int $postId): bool
{
    $token = $_SESSION['pet_links'][$postId] ?? null;
    if (!is_string($token) || $token === '') {
        return false;
    }
    return (bool)q(
        'SELECT 1 FROM pet_reports WHERE post_id = ? AND link_sharing = 1 AND share_token = ?',
        [$postId, $token]
    )->fetchColumn();
}

/** Remember a valid share token for this session. Returns true if the token is valid. */
function pet_accept_share_token(array $pet, string $token): bool
{
    if ($token === '' || !$pet['link_sharing'] || !hash_equals((string)$pet['share_token'], $token)) {
        return false;
    }
    $_SESSION['pet_links'][(int)$pet['post_id']] = $token;
    return true;
}

/** Can the current viewer see the owner's contact details? */
function pet_contact_visible(array $pet, bool $guest): bool
{
    if (!$pet['contact']) {
        return false;
    }
    if ((int)$pet['user_id'] === user_id() || has_role('moderator')) {
        return true;
    }
    return match ($pet['contact_visibility']) {
        'everyone' => true,
        'members'  => !$guest,
        default    => false,
    };
}

/** Coordinates shown on maps: exact only when the owner chose it, or for owner / moderators. */
function pet_map_point(array $pet): array
{
    $lat = (float)$pet['lat'];
    $lng = (float)$pet['lng'];
    $exact = !empty($pet['precise_location']) || (int)$pet['user_id'] === user_id() || has_role('moderator');
    return $exact ? [round($lat, 6), round($lng, 6)] : [fuzz_coord($lat), fuzz_coord($lng)];
}

/* ---------- links ---------- */

/** Absolute URL of the app folder (for share links and QR codes). */
function app_base_url(): string
{
    $base = trim((string)config('base_url', ''));
    if ($base !== '') {
        return rtrim($base, '/');
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = preg_replace('/[^a-z0-9.\-:\[\]]/i', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}

function pet_url(int $postId): string
{
    return 'pet.php?id=' . $postId;
}

/** Shareable link (works outside the radius and for logged-out visitors while link sharing is on). */
function pet_share_url(array $pet): string
{
    return app_base_url() . '/pet.php?id=' . (int)$pet['post_id'] . '&t=' . rawurlencode((string)$pet['share_token']);
}

/* ---------- photos ---------- */

/**
 * Store up to $max images from a multi-file input (name="field[]") using handle_image_upload().
 * Returns stored filenames. Throws RuntimeException (already-stored files are removed).
 */
function handle_multi_image_upload(string $field, int $max): array
{
    $f = $_FILES[$field] ?? null;
    if (!$f || !is_array($f['name'] ?? null)) {
        return [];
    }
    $stored = [];
    try {
        foreach (array_keys($f['name']) as $i) {
            if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if (count($stored) >= $max) {
                throw new RuntimeException("You can upload at most $max photos.");
            }
            $_FILES['__pet_upload'] = [
                'name' => $f['name'][$i], 'type' => $f['type'][$i], 'tmp_name' => $f['tmp_name'][$i],
                'error' => $f['error'][$i], 'size' => $f['size'][$i],
            ];
            $name = handle_image_upload('__pet_upload');
            if ($name) {
                $stored[] = $name;
            }
        }
    } catch (RuntimeException $ex) {
        array_walk($stored, 'delete_image');
        throw $ex;
    } finally {
        unset($_FILES['__pet_upload']);
    }
    return $stored;
}

/** Delete photo files of pet reports / sightings belonging to these posts (rows cascade with the post). */
function pet_delete_files(array $postIds): void
{
    $ids = array_values(array_filter(array_map('intval', $postIds)));
    if (!$ids) {
        return;
    }
    $in = implode(',', $ids);
    $files = array_merge(
        q("SELECT filename FROM pet_photos WHERE post_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN),
        q("SELECT photo FROM pet_sightings WHERE post_id IN ($in) AND photo IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN)
    );
    $mainImages = q("SELECT image FROM posts WHERE id IN ($in) AND image IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    foreach (array_diff(array_unique($files), $mainImages) as $file) { // post image is deleted by the caller
        delete_image($file);
    }
}

/* ---------- status ---------- */

function pet_set_status(array $pet, string $status): void
{
    q('UPDATE pet_reports SET pet_status = ?, status_changed_at = NOW() WHERE post_id = ?', [$status, $pet['post_id']]);
}

/** Tell everyone who helped (sightings / comments) that the pet is home. */
function pet_notify_helpers_reunited(array $pet): int
{
    $ids = q(
        "SELECT DISTINCT user_id FROM comments WHERE post_id = ? AND status = 'active' AND user_id <> ?",
        [$pet['post_id'], $pet['user_id']]
    )->fetchAll(PDO::FETCH_COLUMN);
    $name = $pet['pet_name'] ?: 'The ' . strtolower(pet_type($pet['pet_type'])['label']);
    foreach ($ids as $uid) {
        notify((int)$uid, (int)$pet['post_id'], 'pet_reunited', "🎉 $name from “{$pet['title']}” is back home. Thanks for helping!");
    }
    return count($ids);
}

/* ---------- similar-pet matching ---------- */

/** Lower-case word set, with common colour synonyms folded together. */
function pet_tokens(?string $text, bool $colors = false): array
{
    static $stop = [
        'the', 'and', 'with', 'has', 'have', 'was', 'were', 'very', 'near', 'from', 'this', 'that', 'his', 'her',
        'she', 'him', 'its', 'our', 'your', 'found', 'lost', 'seen', 'last', 'please', 'call', 'contact', 'around',
        'small', 'big', 'pet', 'dog', 'cat', 'one', 'some', 'when', 'who', 'are', 'not', 'any', 'for', 'but',
    ];
    static $syn = [
        'gray' => 'grey', 'ginger' => 'orange', 'golden' => 'gold', 'blonde' => 'cream', 'beige' => 'cream',
        'tan' => 'brown', 'chocolate' => 'brown', 'dark' => '', 'light' => '', 'and' => '', 'with' => '',
        'tabby' => 'striped', 'stripes' => 'striped', 'spots' => 'spotted', 'spot' => 'spotted', 'patches' => 'patched',
        'tricolor' => 'tricolour', 'calico' => 'tricolour',
    ];
    $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string)$text), -1, PREG_SPLIT_NO_EMPTY);
    $out = [];
    foreach ($words as $w) {
        if ($colors) {
            $w = $syn[$w] ?? $w;
            if ($w === '') {
                continue;
            }
        } elseif (mb_strlen($w) < 3 || in_array($w, $stop, true)) {
            continue;
        }
        $out[$w] = true;
    }
    return array_keys($out);
}

function pet_jaccard(array $a, array $b): float
{
    if (!$a || !$b) {
        return 0.0;
    }
    $inter = count(array_intersect($a, $b));
    return $inter / count(array_unique(array_merge($a, $b)));
}

/**
 * Score how likely two reports describe the same animal (0–100) with readable reasons.
 * Requires the same pet type; the caller ensures one is lost and the other found.
 */
function pet_match_score(array $a, array $b, float $distance): array
{
    $maxM = max(1, pet_cfg('match_km')) * 1000;
    $score = 0.0;
    $why = ['same type'];

    $ca = pet_tokens($a['color'], true);
    $cb = pet_tokens($b['color'], true);
    $colorSim = pet_jaccard($ca, $cb);
    $score += 40 * $colorSim;
    if ($shared = array_intersect($ca, $cb)) {
        $why[] = 'colour: ' . implode(', ', $shared);
    }

    $ba = pet_tokens($a['breed'] ?? '', true);
    $bb = pet_tokens($b['breed'] ?? '', true);
    if ($ba && $bb && array_intersect($ba, $bb)) {
        $score += 15 * max(0.5, pet_jaccard($ba, $bb));
        $why[] = 'similar breed';
    }

    $desc = pet_jaccard(pet_tokens($a['body'] ?? ''), pet_tokens($b['body'] ?? ''));
    if ($desc > 0) {
        $score += min(20, 60 * $desc);
        if ($desc >= 0.1) {
            $why[] = 'similar description';
        }
    }

    $score += 20 * max(0, 1 - $distance / $maxM);
    $why[] = format_distance($distance) . ' apart';

    $days = abs(strtotime($a['seen_at']) - strtotime($b['seen_at'])) / 86400;
    if ($days <= 7) {
        $score += 5;
    }

    if ($a['sex'] !== 'unknown' && $b['sex'] !== 'unknown' && $a['sex'] !== $b['sex']) {
        $score -= 25;
        $why[] = 'different sex';
    }

    return ['score' => (int)max(0, min(100, round($score))), 'reasons' => $why];
}

/**
 * Open reports of the opposite kind (lost ↔ found) and the same type near this one, best matches first.
 * Each row gets 'match_score', 'match_reasons' and 'match_distance'.
 */
function find_pet_matches(array $pet, ?int $minScore = null, int $limit = 6): array
{
    $minScore ??= pet_cfg('match_show');
    $lat = (float)$pet['lat'];
    $lng = (float)$pet['lng'];
    $radius = max(1, pet_cfg('match_km')) * 1000;
    $opposite = $pet['subtype'] === 'lost' ? 'found' : 'lost';

    $params = distance_params($lat, $lng) + bbox_params($lat, $lng, $radius) + [
        'radius' => $radius, 'opp' => $opposite, 'ptype' => $pet['pet_type'], 'self' => $pet['post_id'],
        'days' => max(1, pet_cfg('match_days')),
    ];
    $rows = q(
        "SELECT * FROM (
            SELECT p.id, p.user_id, p.title, p.body, p.subtype, p.lat, p.lng, p.radius_m, p.created_at, p.location_text,
                   pr.post_id, pr.pet_name, pr.pet_type, pr.breed, pr.color, pr.sex, pr.seen_at, pr.pet_status,
                   pr.link_sharing, pr.share_token,
                   " . distance_sql('p.lat', 'p.lng') . " AS distance,
                   (SELECT ph.filename FROM pet_photos ph WHERE ph.post_id = p.id ORDER BY ph.id LIMIT 1) AS photo
            FROM posts p JOIN pet_reports pr ON pr.post_id = p.id
            WHERE p.status = 'active' AND p.id <> :self AND p.subtype = :opp AND pr.pet_type = :ptype
              AND pr.pet_status IN ('active','sighted')
              AND pr.seen_at > NOW() - INTERVAL :days DAY
              AND p.lat BETWEEN :minlat AND :maxlat AND p.lng BETWEEN :minlng AND :maxlng
         ) t WHERE t.distance <= :radius
         LIMIT 200",
        $params
    )->fetchAll();

    $out = [];
    foreach ($rows as $r) {
        $m = pet_match_score($pet, $r, (float)$r['distance']);
        if ($m['score'] >= $minScore) {
            $r['match_score'] = $m['score'];
            $r['match_reasons'] = $m['reasons'];
            $r['match_distance'] = (float)$r['distance'];
            $out[] = $r;
        }
    }
    usort($out, fn($x, $y) => $y['match_score'] <=> $x['match_score']);
    return array_slice($out, 0, $limit);
}

/**
 * Link to a matched report that the viewer can actually open:
 * the share link if its owner allows sharing, the normal link if the viewer is within its radius, else null.
 */
function pet_match_link(array $match): ?string
{
    if ((int)$match['user_id'] === user_id() || has_role('moderator')) {
        return pet_url((int)$match['post_id']);
    }
    if ($match['link_sharing']) {
        return 'pet.php?id=' . (int)$match['post_id'] . '&t=' . rawurlencode($match['share_token']);
    }
    $loc = user_location();
    if ($loc && haversine($loc['lat'], $loc['lng'], (float)$match['lat'], (float)$match['lng']) <= (int)$match['radius_m']) {
        return pet_url((int)$match['post_id']);
    }
    return null;
}

/** After a new report: notify owners of strongly matching reports. Returns matches found (for display). */
function notify_pet_matches(array $pet): array
{
    $matches = find_pet_matches($pet, pet_cfg('match_show'), 10);
    $icon = pet_type($pet['pet_type'])['icon'];
    foreach ($matches as $m) {
        if ($m['match_score'] < pet_cfg('match_notify') || (int)$m['user_id'] === (int)$pet['user_id']) {
            continue;
        }
        // The notification also lets the other owner open this report (see post_access()).
        notify(
            (int)$m['user_id'],
            (int)$pet['post_id'],
            'pet_match',
            "$icon Possible match ({$m['match_score']}%) for your report “{$m['title']}”: " . $pet['title']
        );
    }
    return $matches;
}

/* ---------- UI ---------- */

function pet_status_badge(string $status): string
{
    $s = pet_statuses()[$status] ?? pet_statuses()['active'];
    return '<span class="pet-status pet-status-' . e($status) . '" title="' . e($s['hint']) . '">' . e($s['label']) . '</span>';
}

function pet_kind_badge(string $kind): string
{
    return '<span class="pet-kind pet-kind-' . e($kind) . '">' . e(pet_kinds()[$kind] ?? $kind) . '</span>';
}

/** Value for <input type="datetime-local">. */
function datetime_local(?int $ts = null): string
{
    return date('Y-m-d\TH:i', $ts ?? time());
}

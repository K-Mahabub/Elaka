<?php
declare(strict_types=1);

/**
 * Utility Outage Tracker.
 *
 * A report is a regular post (category 'alert', subtype from outage_utilities()) with a row in
 * `outage_reports`, so radius rules, comments, flagging, auto-hide, moderation and watch-area notifications
 * work unchanged. Reports of the same utility close to an open incident are grouped into it
 * (`outage_incidents`), which tracks the estimated affected area, status, ETA and verification.
 * Confirm / dispute votes, followers and the timeline live in outage_votes / outage_subscriptions /
 * outage_updates. User updates are comments on the incident's primary post plus an outage_updates row.
 */

/* ---------- static definitions ---------- */

function outage_utilities(): array
{
    return [
        'electricity' => ['label' => 'Electricity', 'icon' => '⚡', 'noun' => 'Power outage', 'subtype' => 'power_outage', 'color' => '#e8a200'],
        'water'       => ['label' => 'Water', 'icon' => '💧', 'noun' => 'Water outage', 'subtype' => 'water_supply', 'color' => '#1877f2'],
        'gas'         => ['label' => 'Gas', 'icon' => '🔥', 'noun' => 'Gas outage', 'subtype' => 'gas_outage', 'color' => '#e4572e'],
        'internet'    => ['label' => 'Internet', 'icon' => '🌐', 'noun' => 'Internet outage', 'subtype' => 'internet_outage', 'color' => '#7b61ff'],
    ];
}

function outage_utility(string $key): array
{
    return outage_utilities()[$key] ?? outage_utilities()['electricity'];
}

function outage_statuses(): array
{
    return [
        'reported'  => ['label' => 'Reported', 'icon' => '📣', 'hint' => 'Reported by neighbours, not yet confirmed'],
        'confirmed' => ['label' => 'Confirmed', 'icon' => '✅', 'hint' => 'Confirmed by several neighbours or a moderator'],
        'repairing' => ['label' => 'Repairing', 'icon' => '🛠', 'hint' => 'Repair work is under way'],
        'restored'  => ['label' => 'Restored', 'icon' => '💡', 'hint' => 'Supply is back'],
    ];
}

/** Kinds of update a neighbour can post. 'default' is used when they leave the message empty. */
function outage_update_kinds(): array
{
    return [
        'info'      => ['label' => 'General update', 'icon' => '💬', 'default' => null],
        'still_out' => ['label' => 'Still out here', 'icon' => '❌', 'default' => 'Still out at my place.'],
        'restored'  => ['label' => 'It is back for me', 'icon' => '✅', 'default' => 'Supply is back at my place.'],
        'crew'      => ['label' => 'Repair crew seen', 'icon' => '🛠', 'default' => 'Repair crew seen working on it.'],
    ];
}

function outage_cfg(string $key): int
{
    static $defaults = [
        'max_photos' => 4, 'max_report_km' => 10, 'group_m' => 1000, 'base_area_m' => 300, 'max_area_m' => 5000,
        'confirm_count' => 3, 'dispute_count' => 3, 'restore_claims' => 3, 'stale_hours' => 72, 'history_days' => 30,
        'notify_nearby' => 200,
    ];
    return (int)(config('outages')[$key] ?? $defaults[$key] ?? 0);
}

/* ---------- permissions ---------- */

/** Trusted locals and moderators may verify incidents, mark repairs under way and set restoration estimates. */
function outage_can_verify(?array $user = null): bool
{
    return has_role('trusted', $user);
}

/** Moderators may mark incidents restored, reopen and remove them. */
function outage_can_resolve(?array $user = null): bool
{
    return has_role('moderator', $user);
}

/* ---------- loading ---------- */

/** Live counters used by lists and the incident page. Needs a :uid parameter only if $withMine. */
function outage_count_columns(bool $withMine = false): string
{
    $cols = "(SELECT COUNT(*) FROM outage_reports orp JOIN posts rp ON rp.id = orp.post_id
               WHERE orp.incident_id = i.id AND rp.status = 'active') AS active_reports,
             (SELECT COUNT(*) FROM outage_votes ov WHERE ov.incident_id = i.id AND ov.vote = 'confirm') AS confirm_count,
             (SELECT COUNT(*) FROM outage_votes ov WHERE ov.incident_id = i.id AND ov.vote = 'dispute') AS dispute_count,
             (SELECT ph.filename FROM outage_photos ph JOIN outage_reports orp2 ON orp2.post_id = ph.post_id
               JOIN posts pp ON pp.id = ph.post_id
               WHERE orp2.incident_id = i.id AND pp.status = 'active' ORDER BY ph.id LIMIT 1) AS photo";
    if ($withMine) {
        $cols .= ",
             (SELECT ov.vote FROM outage_votes ov WHERE ov.incident_id = i.id AND ov.user_id = :uid) AS my_vote";
    }
    return $cols;
}

function get_outage_incident(int $id): ?array
{
    $row = q(
        'SELECT i.*, v.name AS verifier_name, r.name AS resolver_name, ' . outage_count_columns(true) . '
         FROM outage_incidents i
         LEFT JOIN users v ON v.id = i.verified_by
         LEFT JOIN users r ON r.id = i.resolved_by
         WHERE i.id = :id',
        ['id' => $id, 'uid' => user_id()]
    )->fetch();
    if (!$row) {
        return null;
    }
    // The primary post (which carries the update comments) was deleted: promote another report.
    if (!$row['primary_post_id']) {
        $next = q(
            "SELECT orp.post_id FROM outage_reports orp JOIN posts p ON p.id = orp.post_id
             WHERE orp.incident_id = ? ORDER BY p.status = 'active' DESC, p.created_at ASC LIMIT 1",
            [$id]
        )->fetchColumn();
        if ($next) {
            q('UPDATE outage_incidents SET primary_post_id = ? WHERE id = ?', [(int)$next, $id]);
            $row['primary_post_id'] = (int)$next;
        }
    }
    return $row;
}

/** Incident id for an outage report post, or null if the post is not an outage report. */
function outage_incident_id_for_post(int $postId): ?int
{
    $id = q('SELECT incident_id FROM outage_reports WHERE post_id = ?', [$postId])->fetchColumn();
    return $id ? (int)$id : null;
}

function outage_url(int $incidentId): string
{
    return 'outage.php?id=' . $incidentId;
}

/** Reports in an incident, oldest first. Hidden / removed ones are included for moderators. */
function outage_reports(int $incidentId, bool $includeHidden = false): array
{
    return q(
        "SELECT p.*, orp.started_at, u.name AS author_name, u.role AS author_role
         FROM outage_reports orp
         JOIN posts p ON p.id = orp.post_id
         JOIN users u ON u.id = p.user_id
         WHERE orp.incident_id = ? AND (p.status = 'active' OR ?)
         ORDER BY p.created_at ASC",
        [$incidentId, $includeHidden ? 1 : 0]
    )->fetchAll();
}

/** Photos per report post: [post_id => [filename, ...]]. */
function outage_photos_by_post(array $postIds): array
{
    $ids = array_values(array_filter(array_map('intval', $postIds)));
    if (!$ids) {
        return [];
    }
    $out = [];
    foreach (q('SELECT post_id, filename FROM outage_photos WHERE post_id IN (' . implode(',', $ids) . ') ORDER BY id')->fetchAll() as $r) {
        $out[(int)$r['post_id']][] = $r['filename'];
    }
    return $out;
}

/** Timeline, newest first. Updates whose comment was removed are only shown to moderators. */
function outage_timeline(int $incidentId, bool $includeRemoved = false): array
{
    return q(
        "SELECT ou.*, c.body, c.is_anonymous, c.status AS comment_status, u.name AS author_name, u.role AS author_role
         FROM outage_updates ou
         LEFT JOIN comments c ON c.id = ou.comment_id
         LEFT JOIN users u ON u.id = ou.user_id
         WHERE ou.incident_id = ? AND (ou.comment_id IS NULL OR c.status = 'active' OR ?)
         ORDER BY ou.created_at DESC, ou.id DESC
         LIMIT 200",
        [$incidentId, $includeRemoved ? 1 : 0]
    )->fetchAll();
}

/* ---------- nearby queries ---------- */

/**
 * Incidents visible from a point. Same rule as fetch_nearby_posts() — within the viewer's radius AND within the
 * radius its reporters chose — plus: anyone inside the estimated affected area sees it.
 * Open incidents need at least one active (not hidden / removed) report.
 * $opts: utility, status (open|history|all|<status>), q, days, sort (new|near|reports|duration), limit
 */
function fetch_nearby_outages(float $lat, float $lng, int $radius, array $opts = []): array
{
    $where = ['i.is_removed = 0', 'i.report_count > 0', 'i.lat BETWEEN :minlat AND :maxlat', 'i.lng BETWEEN :minlng AND :maxlng'];
    $params = distance_params($lat, $lng) + bbox_params($lat, $lng, max($radius, outage_cfg('max_area_m')))
        + ['radius' => $radius, 'uid' => user_id()];

    if (!empty($opts['utility']) && isset(outage_utilities()[$opts['utility']])) {
        $where[] = 'i.utility = :util';
        $params['util'] = $opts['utility'];
    }
    $status = $opts['status'] ?? 'open';
    if ($status === 'open') {
        $where[] = "i.status <> 'restored'";
    } elseif ($status === 'history') {
        $where[] = "i.status = 'restored'";
    } elseif (isset(outage_statuses()[$status])) {
        $where[] = 'i.status = :st';
        $params['st'] = $status;
    }
    if (!empty($opts['q'])) {
        $where[] = 'i.area_name LIKE :q';
        $params['q'] = '%' . addcslashes($opts['q'], '%_\\') . '%';
    }
    if (!empty($opts['days'])) {
        $where[] = 'i.started_at > NOW() - INTERVAL :days DAY';
        $params['days'] = max(1, (int)$opts['days']);
    }

    $order = match ($opts['sort'] ?? 'new') {
        'near'     => 't.distance ASC',
        'reports'  => '(t.report_count + t.confirm_count) DESC, t.started_at DESC',
        'duration' => 'TIMESTAMPDIFF(SECOND, t.started_at, COALESCE(t.restored_at, NOW())) DESC',
        default    => 't.started_at DESC',
    };
    $limit = max(1, min(1000, (int)($opts['limit'] ?? 100)));

    $sql = "SELECT * FROM (
                SELECT i.*, " . distance_sql('i.lat', 'i.lng') . " AS distance, " . outage_count_columns(true) . "
                FROM outage_incidents i
                WHERE " . implode(' AND ', $where) . "
            ) t
            WHERE (t.distance <= LEAST(:radius, t.visible_radius_m) OR t.distance <= t.affected_radius_m)
              AND (t.status = 'restored' OR t.active_reports > 0)
            ORDER BY $order
            LIMIT $limit";
    return q($sql, $params)->fetchAll();
}

/** The open incident of this utility that a new report at this point belongs to, or null. */
function find_matching_outage(string $utility, float $lat, float $lng): ?array
{
    $group = outage_cfg('group_m');
    $params = distance_params($lat, $lng) + bbox_params($lat, $lng, max($group, outage_cfg('max_area_m')))
        + ['util' => $utility, 'grp' => $group];
    $row = q(
        "SELECT * FROM (
            SELECT i.*, " . distance_sql('i.lat', 'i.lng') . " AS distance
            FROM outage_incidents i
            WHERE i.is_removed = 0 AND i.status <> 'restored' AND i.utility = :util
              AND i.lat BETWEEN :minlat AND :maxlat AND i.lng BETWEEN :minlng AND :maxlng
         ) t
         WHERE t.distance <= GREATEST(:grp, t.affected_radius_m)
         ORDER BY t.distance ASC
         LIMIT 1",
        $params
    )->fetch();
    return $row ?: null;
}

/* ---------- access & privacy ---------- */

function outage_is_subscribed(int $incidentId, int $userId): bool
{
    return (bool)q('SELECT 1 FROM outage_subscriptions WHERE incident_id = ? AND user_id = ?', [$incidentId, $userId])->fetchColumn();
}

function outage_has_reported(int $incidentId, int $userId): bool
{
    return (bool)q(
        'SELECT 1 FROM outage_reports orp JOIN posts p ON p.id = orp.post_id WHERE orp.incident_id = ? AND p.user_id = ?',
        [$incidentId, $userId]
    )->fetchColumn();
}

/** Distance from the viewer to the incident's estimated centre (null if unknown). */
function outage_distance(array $inc): ?float
{
    $loc = user_location();
    return $loc ? haversine($loc['lat'], $loc['lng'], (float)$inc['lat'], (float)$inc['lng']) : null;
}

/**
 * Can the current user see this incident? Returns [bool allowed, string reason-if-denied].
 * Moderators always; otherwise people within its visible radius or affected area, its reporters and followers,
 * and people notified about one of its reports (same idea as post_access()).
 */
function outage_access(array $inc): array
{
    $user = current_user();
    if (!$user) {
        return [false, 'login'];
    }
    if (has_role('moderator', $user)) {
        return [true, ''];
    }
    if ($inc['is_removed'] || ($inc['status'] !== 'restored' && (int)$inc['active_reports'] === 0)) {
        return [false, 'removed'];
    }
    if (outage_is_subscribed((int)$inc['id'], (int)$user['id'])) {
        return [true, ''];
    }
    $d = outage_distance($inc);
    if ($d !== null && $d <= max((int)$inc['visible_radius_m'], (int)$inc['affected_radius_m'])) {
        return [true, ''];
    }
    $notified = q(
        'SELECT 1 FROM notifications n JOIN outage_reports orp ON orp.post_id = n.post_id
         WHERE n.user_id = ? AND orp.incident_id = ? LIMIT 1',
        [$user['id'], $inc['id']]
    )->fetchColumn();
    if ($notified) {
        return [true, ''];
    }
    return [false, $d === null ? 'no_location' : 'out_of_range'];
}

/** Map centre for the incident: rounded (~100 m) for everyone except moderators. */
function outage_map_point(array $inc): array
{
    $lat = (float)$inc['lat'];
    $lng = (float)$inc['lng'];
    return has_role('moderator') ? [round($lat, 6), round($lng, 6)] : [fuzz_coord($lat), fuzz_coord($lng)];
}

/** Open incident with more disputes than support: shown to moderators for review. */
function outage_is_disputed(array $inc): bool
{
    $disputes = (int)$inc['dispute_count'];
    return $disputes >= outage_cfg('dispute_count') && $disputes > (int)$inc['confirm_count'] + (int)$inc['report_count'];
}

/* ---------- writing ---------- */

function outage_subscribe(int $incidentId, int $userId): void
{
    q('INSERT IGNORE INTO outage_subscriptions (incident_id, user_id) VALUES (?, ?)', [$incidentId, $userId]);
}

function outage_add_timeline(int $incidentId, string $kind, ?int $userId, array $extra = []): int
{
    q(
        'INSERT INTO outage_updates (incident_id, user_id, comment_id, kind, status_to, eta, note) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [
            $incidentId, $userId, $extra['comment_id'] ?? null, $kind, $extra['status_to'] ?? null,
            $extra['eta'] ?? null, isset($extra['note']) ? mb_substr((string)$extra['note'], 0, 255) : null,
        ]
    );
    return (int)db()->lastInsertId();
}

/** Title stored on the report post, e.g. "⚡ Power outage: Road 7, Block C". */
function outage_report_title(string $utility, string $area): string
{
    $u = outage_utility($utility);
    return mb_substr($u['icon'] . ' ' . $u['noun'] . ($area !== '' ? ': ' . $area : ''), 0, 150);
}

/**
 * Re-estimate an incident from its active reports: centre = mean of the report points, affected radius = farthest
 * report from the centre plus a buffer (base_area_m … max_area_m), area name = most common place name,
 * start = earliest reported start.
 */
function outage_recalculate(int $incidentId): void
{
    $rows = q(
        "SELECT p.lat, p.lng, p.radius_m, p.location_text, orp.started_at, p.created_at
         FROM outage_reports orp JOIN posts p ON p.id = orp.post_id
         WHERE orp.incident_id = ? AND p.status = 'active'",
        [$incidentId]
    )->fetchAll();
    $total = (int)q('SELECT COUNT(*) FROM outage_reports WHERE incident_id = ?', [$incidentId])->fetchColumn();
    if (!$rows) {
        if ($total) {
            q('UPDATE outage_incidents SET report_count = ? WHERE id = ?', [$total, $incidentId]);
        }
        return;
    }

    $lat = array_sum(array_map(fn($r) => (float)$r['lat'], $rows)) / count($rows);
    $lng = array_sum(array_map(fn($r) => (float)$r['lng'], $rows)) / count($rows);
    $far = 0.0;
    foreach ($rows as $r) {
        $far = max($far, haversine($lat, $lng, (float)$r['lat'], (float)$r['lng']));
    }
    $base = outage_cfg('base_area_m');
    $affected = (int)min(outage_cfg('max_area_m'), max($base, ceil(($far + $base) / 50) * 50));
    $visible = max(array_map(fn($r) => (int)$r['radius_m'], $rows));
    $started = min(array_column($rows, 'started_at'));
    $last = max(array_column($rows, 'created_at'));

    $names = [];
    foreach ($rows as $r) {
        $n = trim((string)$r['location_text']);
        if ($n !== '') {
            $key = mb_strtolower($n);
            $names[$key] = ['name' => $names[$key]['name'] ?? $n, 'n' => ($names[$key]['n'] ?? 0) + 1];
        }
    }
    uasort($names, fn($a, $b) => $b['n'] <=> $a['n']);
    $area = $names ? reset($names)['name'] : null;

    q(
        'UPDATE outage_incidents
         SET lat = ?, lng = ?, affected_radius_m = ?, visible_radius_m = ?, started_at = ?,
             last_report_at = GREATEST(last_report_at, ?), report_count = ?, area_name = COALESCE(?, area_name)
         WHERE id = ?',
        [round($lat, 7), round($lng, 7), $affected, $visible, $started, $last, $total, $area, $incidentId]
    );
}

/** Notify everyone following the incident (except $exceptUserId). Returns the number notified. */
function outage_notify_subscribers(array $inc, string $message, ?int $exceptUserId, string $type = 'outage_update'): int
{
    $ids = q(
        'SELECT s.user_id FROM outage_subscriptions s JOIN users u ON u.id = s.user_id
         WHERE s.incident_id = ? AND u.is_banned = 0 AND s.user_id <> ?',
        [$inc['id'], $exceptUserId ?? 0]
    )->fetchAll(PDO::FETCH_COLUMN);
    // The notification links to the primary report post, which post.php forwards to the incident page.
    $postId = $inc['primary_post_id'] ? (int)$inc['primary_post_id'] : null;
    foreach ($ids as $uid) {
        notify((int)$uid, $postId, $type, $message);
    }
    return count($ids);
}

/**
 * A new incident started: notify watch areas that follow local alerts (existing notify_watchers()) and people
 * whose last known location lies inside the area the report covers. Returns the number of people notified.
 */
function outage_notify_nearby(array $inc, array $post): int
{
    $sent = notify_watchers($post);
    $max = outage_cfg('notify_nearby');
    if ($max <= 0) {
        return $sent;
    }
    $already = array_map('intval', q('SELECT user_id FROM notifications WHERE post_id = ?', [$post['id']])->fetchAll(PDO::FETCH_COLUMN));
    $radius = max((int)$post['radius_m'], (int)$inc['affected_radius_m']);
    $lat = (float)$post['lat'];
    $lng = (float)$post['lng'];
    $params = distance_params($lat, $lng) + bbox_params($lat, $lng, $radius) + ['r' => $radius, 'author' => $post['user_id']];
    $ids = q(
        "SELECT id FROM (
            SELECT u.id, " . distance_sql('u.last_lat', 'u.last_lng') . " AS distance
            FROM users u
            WHERE u.is_banned = 0 AND u.id <> :author AND u.last_lat IS NOT NULL
              AND u.last_lat BETWEEN :minlat AND :maxlat AND u.last_lng BETWEEN :minlng AND :maxlng
         ) t WHERE t.distance <= :r
         LIMIT " . (int)$max,
        $params
    )->fetchAll(PDO::FETCH_COLUMN);

    $u = outage_utility($inc['utility']);
    $where = $inc['area_name'] ? ' around ' . $inc['area_name'] : ' near you';
    foreach ($ids as $uid) {
        if (in_array((int)$uid, $already, true)) {
            continue;
        }
        notify((int)$uid, (int)$post['id'], 'outage_nearby', $u['icon'] . ' ' . $u['noun'] . ' reported' . $where . '. Are you affected? Confirm it or follow updates.');
        $sent++;
    }
    return $sent;
}

/** Short label like "⚡ Power outage around Road 7" for notifications. */
function outage_label(array $inc): string
{
    $u = outage_utility($inc['utility']);
    return $u['icon'] . ' ' . $u['noun'] . ($inc['area_name'] ? ' around ' . $inc['area_name'] : '');
}

/**
 * Change the incident status, write the timeline, keep report posts alive while open (and for history_days after
 * restoration), and notify followers.
 */
function outage_set_status(array $inc, string $status, ?int $actorId, string $note = ''): void
{
    if (!isset(outage_statuses()[$status]) || $status === $inc['status']) {
        return;
    }
    $id = (int)$inc['id'];
    $reopen = $inc['status'] === 'restored';
    if ($status === 'restored') {
        q(
            'UPDATE outage_incidents SET status = ?, status_changed_at = NOW(), restored_at = NOW(), resolved_by = ? WHERE id = ?',
            [$status, $actorId, $id]
        );
        q(
            'UPDATE posts p JOIN outage_reports orp ON orp.post_id = p.id
             SET p.expires_at = NOW() + INTERVAL ' . max(1, outage_cfg('history_days')) . ' DAY WHERE orp.incident_id = ?',
            [$id]
        );
    } else {
        q(
            'UPDATE outage_incidents SET status = ?, status_changed_at = NOW(), restored_at = NULL, resolved_by = NULL,
                    last_report_at = IF(?, NOW(), last_report_at) WHERE id = ?',
            [$status, $reopen ? 1 : 0, $id]
        );
        if ($reopen) {
            q('UPDATE posts p JOIN outage_reports orp ON orp.post_id = p.id SET p.expires_at = NULL WHERE orp.incident_id = ?', [$id]);
        }
    }
    outage_add_timeline($id, $reopen ? 'reopened' : 'status', $actorId, ['status_to' => $status, 'note' => $note ?: null]);

    $s = outage_statuses()[$status];
    $msg = $reopen
        ? '⚠ ' . outage_label($inc) . ' was reopened: ' . $s['label'] . '.'
        : $s['icon'] . ' ' . outage_label($inc) . ' is now ' . $s['label'] . ($status === 'restored' ? '. Supply should be back.' : '.');
    outage_notify_subscribers($inc, $msg . ($note !== '' ? ' ' . $note : ''), $actorId, 'outage_status');
}

/** Mark verified by a trusted member / moderator; also verifies the report posts and confirms the incident. */
function outage_verify(array $inc, array $actor): void
{
    if ($inc['is_verified']) {
        return;
    }
    q('UPDATE outage_incidents SET is_verified = 1, verified_by = ?, verified_at = NOW() WHERE id = ?', [$actor['id'], $inc['id']]);
    q(
        "UPDATE posts p JOIN outage_reports orp ON orp.post_id = p.id
         SET p.is_verified = 1, p.verified_by = ?, p.verified_at = NOW()
         WHERE orp.incident_id = ? AND p.is_verified = 0 AND p.user_id <> ?",
        [$actor['id'], $inc['id'], $actor['id']]
    );
    outage_add_timeline((int)$inc['id'], 'verified', (int)$actor['id']);
    if ($inc['status'] === 'reported') {
        outage_set_status($inc, 'confirmed', (int)$actor['id'], 'Verified by ' . ROLE_LABELS[$actor['role']] . '.');
    } else {
        outage_notify_subscribers($inc, '✔ ' . outage_label($inc) . ' was verified by a ' . strtolower(ROLE_LABELS[$actor['role']]) . '.', (int)$actor['id'], 'outage_status');
    }
}

function outage_set_eta(array $inc, ?int $etaTs, int $actorId): void
{
    $eta = $etaTs ? date('Y-m-d H:i:s', $etaTs) : null;
    q('UPDATE outage_incidents SET estimated_restore_at = ? WHERE id = ?', [$eta, $inc['id']]);
    outage_add_timeline((int)$inc['id'], 'eta', $actorId, ['eta' => $eta]);
    outage_notify_subscribers(
        $inc,
        '🕒 ' . outage_label($inc) . ($eta ? ': estimated restoration ' . format_datetime($eta) . '.' : ': the restoration estimate was withdrawn.'),
        $actorId
    );
}

/** Neighbours whose latest "still out" / "it is back" update says it is back (since the last reopen). */
function outage_restore_claims(int $incidentId): int
{
    $since = q("SELECT MAX(created_at) FROM outage_updates WHERE incident_id = ? AND kind = 'reopened'", [$incidentId])->fetchColumn() ?: '1970-01-01';
    return (int)q(
        "SELECT COUNT(*) FROM (
            SELECT ou.user_id, SUBSTRING_INDEX(GROUP_CONCAT(ou.kind ORDER BY ou.id DESC), ',', 1) AS last_kind
            FROM outage_updates ou LEFT JOIN comments c ON c.id = ou.comment_id
            WHERE ou.incident_id = ? AND ou.user_id IS NOT NULL AND ou.kind IN ('still_out','restored')
              AND (ou.comment_id IS NULL OR c.status = 'active') AND ou.created_at >= ?
            GROUP BY ou.user_id
         ) t WHERE t.last_kind = 'restored'",
        [$incidentId, $since]
    )->fetchColumn();
}

/**
 * Community-driven status changes: enough reports + confirmations → Confirmed;
 * enough "it is back" updates → Restored. Returns the new status, or null if unchanged.
 */
function outage_apply_auto_status(int $incidentId): ?string
{
    $inc = get_outage_incident($incidentId);
    if (!$inc || $inc['is_removed'] || $inc['status'] === 'restored') {
        return null;
    }
    $claims = outage_restore_claims($incidentId);
    if ($claims >= max(1, outage_cfg('restore_claims'))) {
        outage_set_status($inc, 'restored', null, "$claims neighbours say supply is back.");
        return 'restored';
    }
    $support = (int)$inc['report_count'] + (int)$inc['confirm_count'];
    if ($inc['status'] === 'reported' && $support >= max(1, outage_cfg('confirm_count')) && $support > (int)$inc['dispute_count']) {
        outage_set_status($inc, 'confirmed', null, "Confirmed by $support neighbours.");
        return 'confirmed';
    }
    return null;
}

/**
 * Periodic clean-up (called with the existing housekeeping and cron.php):
 * - open incidents whose reports were all deleted / moderated away are removed;
 * - open incidents with no activity for stale_hours (and no future ETA) are closed as restored.
 */
function outage_housekeeping(): int
{
    $n = 0;
    $orphans = q(
        "SELECT i.id FROM outage_incidents i
         WHERE i.is_removed = 0 AND i.status <> 'restored'
           AND i.created_at < NOW() - INTERVAL 1 HOUR
           AND NOT EXISTS (SELECT 1 FROM outage_reports orp JOIN posts p ON p.id = orp.post_id
                           WHERE orp.incident_id = i.id AND p.status = 'active')
         LIMIT 200"
    )->fetchAll(PDO::FETCH_COLUMN);
    if ($orphans) {
        q('UPDATE outage_incidents SET is_removed = 1 WHERE id IN (' . implode(',', array_map('intval', $orphans)) . ')');
        $n += count($orphans);
    }

    $hours = max(1, outage_cfg('stale_hours'));
    $stale = q(
        "SELECT i.* FROM outage_incidents i
         WHERE i.is_removed = 0 AND i.status <> 'restored'
           AND (i.estimated_restore_at IS NULL OR i.estimated_restore_at < NOW())
           AND GREATEST(i.last_report_at, COALESCE(i.status_changed_at, i.created_at),
                        COALESCE((SELECT MAX(ou.created_at) FROM outage_updates ou WHERE ou.incident_id = i.id), i.created_at))
               < NOW() - INTERVAL $hours HOUR
         LIMIT 100"
    )->fetchAll();
    foreach ($stale as $inc) {
        outage_set_status($inc, 'restored', null, "Closed automatically: no new reports or updates for $hours hours.");
        $n++;
    }
    return $n;
}

/** Delete photo files of outage reports belonging to these posts (rows cascade with the post). */
function outage_delete_files(array $postIds): void
{
    $ids = array_values(array_filter(array_map('intval', $postIds)));
    if (!$ids) {
        return;
    }
    $in = implode(',', $ids);
    $files = q("SELECT filename FROM outage_photos WHERE post_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN);
    $mainImages = q("SELECT image FROM posts WHERE id IN ($in) AND image IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    foreach (array_diff(array_unique($files), $mainImages) as $file) { // post image is deleted by the caller
        delete_image($file);
    }
}

/* ---------- statistics ---------- */

/** Summary of incidents visible from a point over the last $days days. */
function outage_stats(float $lat, float $lng, int $radius, int $days): array
{
    $rows = fetch_nearby_outages($lat, $lng, $radius, ['status' => 'all', 'days' => $days, 'limit' => 1000]);
    $byUtil = [];
    foreach (outage_utilities() as $k => $_) {
        $byUtil[$k] = ['count' => 0, 'open' => 0, 'durations' => [], 'reports' => 0];
    }
    $areas = [];
    $byStatus = array_fill_keys(array_keys(outage_statuses()), 0);
    $durations = [];
    $verified = 0;
    foreach ($rows as $r) {
        $u = &$byUtil[$r['utility']];
        $u['count']++;
        $u['reports'] += (int)$r['report_count'];
        $byStatus[$r['status']]++;
        if ($r['status'] !== 'restored') {
            $u['open']++;
        } elseif ($r['restored_at']) {
            $d = max(0, strtotime($r['restored_at']) - strtotime($r['started_at']));
            $u['durations'][] = $d;
            $durations[] = $d;
        }
        $verified += (int)$r['is_verified'];
        if ($r['area_name']) {
            $key = mb_strtolower(trim($r['area_name']));
            $areas[$key] = ['name' => $areas[$key]['name'] ?? $r['area_name'], 'n' => ($areas[$key]['n'] ?? 0) + 1];
        }
        unset($u);
    }
    uasort($areas, fn($a, $b) => $b['n'] <=> $a['n']);
    foreach ($byUtil as &$u) {
        $u['avg'] = $u['durations'] ? (int)(array_sum($u['durations']) / count($u['durations'])) : null;
        $u['max'] = $u['durations'] ? max($u['durations']) : null;
        unset($u['durations']);
    }
    unset($u);
    return [
        'total'    => count($rows),
        'open'     => count($rows) - $byStatus['restored'],
        'restored' => $byStatus['restored'],
        'verified' => $verified,
        'avg'      => $durations ? (int)(array_sum($durations) / count($durations)) : null,
        'by_util'  => $byUtil,
        'by_status'=> $byStatus,
        'areas'    => array_slice(array_values($areas), 0, 8),
    ];
}

/* ---------- UI ---------- */

function outage_status_badge(string $status): string
{
    $s = outage_statuses()[$status] ?? outage_statuses()['reported'];
    return '<span class="outage-status outage-status-' . e($status) . '" title="' . e($s['hint']) . '">' . $s['icon'] . ' ' . e($s['label']) . '</span>';
}

function outage_utility_badge(string $utility): string
{
    $u = outage_utility($utility);
    return '<span class="outage-util outage-util-' . e($utility) . '">' . $u['icon'] . ' ' . e($u['label']) . '</span>';
}

/** "2 h 15 min", "3 d 4 h", "< 1 min". */
function outage_duration(int $seconds): string
{
    if ($seconds < 60) {
        return '< 1 min';
    }
    $d = intdiv($seconds, 86400);
    $h = intdiv($seconds % 86400, 3600);
    $m = intdiv($seconds % 3600, 60);
    if ($d) {
        return $d . ' d' . ($h ? " $h h" : '');
    }
    return $h ? $h . ' h' . ($m ? " $m min" : '') : $m . ' min';
}

/** How long the outage has lasted (or lasted, once restored). */
function outage_elapsed(array $inc): string
{
    $end = $inc['restored_at'] ? strtotime($inc['restored_at']) : time();
    return outage_duration(max(0, $end - strtotime($inc['started_at'])));
}

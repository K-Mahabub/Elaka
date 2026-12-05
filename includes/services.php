<?php
declare(strict_types=1);

/**
 * Local Service Directory.
 *
 * Electricians, plumbers, tutors, repair workers and other local providers, stored in `service_providers`
 * (separate from posts, so the feed, radius rules and post moderation are not affected).
 * Members submit listings, which stay 'pending' until an admin approves or rejects them.
 * Only approved listings appear in the directory. Editing an approved listing sends it back for review.
 */

/* ---------- static definitions ---------- */

function service_categories(): array
{
    return [
        'electrician' => ['label' => 'Electrician', 'icon' => '💡'],
        'plumber'     => ['label' => 'Plumber', 'icon' => '🚰'],
        'tutor'       => ['label' => 'Tutor', 'icon' => '📚'],
        'repair'      => ['label' => 'Repair worker', 'icon' => '🔧'],
        'appliance'   => ['label' => 'AC & appliance', 'icon' => '❄️'],
        'mobile'      => ['label' => 'Mobile & computer', 'icon' => '📱'],
        'carpenter'   => ['label' => 'Carpenter', 'icon' => '🪚'],
        'painter'     => ['label' => 'Painter', 'icon' => '🎨'],
        'cleaner'     => ['label' => 'Cleaner & maid', 'icon' => '🧹'],
        'mechanic'    => ['label' => 'Mechanic', 'icon' => '🚗'],
        'tailor'      => ['label' => 'Tailor', 'icon' => '🧵'],
        'other'       => ['label' => 'Other service', 'icon' => '🧰'],
    ];
}

function service_category(?string $key): array
{
    return service_categories()[$key ?? ''] ?? service_categories()['other'];
}

function service_statuses(): array
{
    return [
        'pending'  => ['label' => 'Pending review', 'hint' => 'Waiting for an admin to approve it'],
        'approved' => ['label' => 'Approved', 'hint' => 'Visible in the directory'],
        'rejected' => ['label' => 'Rejected', 'hint' => 'Not shown in the directory'],
    ];
}

function service_cfg(string $key): int
{
    static $defaults = ['max_km' => 10, 'max_pending' => 5, 'per_10_min' => 3];
    return (int)(config('services')[$key] ?? $defaults[$key] ?? 0);
}

function service_url(int $id): string
{
    return 'service.php?id=' . $id;
}

/* ---------- permissions ---------- */

/** Only admins approve or reject listings (change to 'moderator' to let moderators review too). */
function service_can_review(?array $user = null): bool
{
    return has_role('admin', $user);
}

/** Approved listings are public to members. Pending / rejected ones only to their submitter and reviewers. */
function service_can_view(array $s, ?array $user = null): bool
{
    $user ??= current_user();
    return $s['status'] === 'approved'
        || ($user && (int)$s['user_id'] === (int)$user['id'])
        || service_can_review($user);
}

/* ---------- loading ---------- */

function get_service(int $id): ?array
{
    $row = q(
        'SELECT s.*, u.name AS submitter_name, r.name AS reviewer_name
         FROM service_providers s
         JOIN users u ON u.id = s.user_id
         LEFT JOIN users r ON r.id = s.reviewed_by
         WHERE s.id = ?',
        [$id]
    )->fetch();
    return $row ?: null;
}

/**
 * Approved providers within $radius metres of a point.
 * $opts: q, cat, sort (near|new|name), limit
 */
function fetch_nearby_services(float $lat, float $lng, int $radius, array $opts = []): array
{
    $where = [
        "s.status = 'approved'",
        's.lat BETWEEN :minlat AND :maxlat',
        's.lng BETWEEN :minlng AND :maxlng',
    ];
    $params = distance_params($lat, $lng) + bbox_params($lat, $lng, $radius) + ['radius' => $radius];

    if (!empty($opts['cat']) && isset(service_categories()[$opts['cat']])) {
        $where[] = 's.category = :scat';
        $params['scat'] = $opts['cat'];
    }
    if (!empty($opts['q'])) {
        $like = '%' . addcslashes($opts['q'], '%_\\') . '%';
        $where[] = '(s.name LIKE :sq1 OR s.details LIKE :sq2 OR s.address LIKE :sq3)';
        $params += ['sq1' => $like, 'sq2' => $like, 'sq3' => $like];
    }

    $order = match ($opts['sort'] ?? 'near') {
        'new'   => 't.reviewed_at DESC, t.id DESC',
        'name'  => 't.name ASC',
        default => 't.distance ASC',
    };
    $limit = max(1, min(200, (int)($opts['limit'] ?? 150)));

    $sql = 'SELECT * FROM (
                SELECT s.*, ' . distance_sql('s.lat', 's.lng') . ' AS distance
                FROM service_providers s
                WHERE ' . implode(' AND ', $where) . "
            ) t
            WHERE t.distance <= :radius
            ORDER BY $order
            LIMIT $limit";

    return q($sql, $params)->fetchAll();
}

/** Everything a member has submitted, whatever its review status. */
function fetch_my_services(int $userId): array
{
    return q(
        "SELECT s.* FROM service_providers s WHERE s.user_id = ?
         ORDER BY FIELD(s.status, 'pending', 'rejected', 'approved'), s.updated_at DESC",
        [$userId]
    )->fetchAll();
}

function service_pending_count(): int
{
    return (int)q("SELECT COUNT(*) FROM service_providers WHERE status = 'pending'")->fetchColumn();
}

/* ---------- review ---------- */

/** Approve or reject a listing and tell the submitter. */
function service_review(array $s, string $status, int $reviewerId, string $note = ''): void
{
    if (!in_array($status, ['approved', 'rejected'], true)) {
        return;
    }
    $note = mb_substr(trim($note), 0, 255);
    q(
        'UPDATE service_providers SET status = ?, review_note = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?',
        [$status, $note !== '' ? $note : null, $reviewerId, $s['id']]
    );
    if ((int)$s['user_id'] !== $reviewerId) {
        $msg = $status === 'approved'
            ? "🧰 Your service listing “{$s['name']}” was approved and is now in the directory."
            : "🧰 Your service listing “{$s['name']}” was not approved" . ($note !== '' ? ": $note" : '.') . ' You can edit and resubmit it.';
        notify((int)$s['user_id'], null, 'service_' . $status, $msg);
    }
}

/* ---------- contact & UI ---------- */

/** Call / WhatsApp / SMS / email buttons: list of [kind, label, href]. Reuses the marketplace phone helpers. */
function service_contact_links(array $s): array
{
    $links = [];
    $tel = preg_replace('/[^0-9+]/', '', (string)$s['phone']);
    if ($tel !== '') {
        $links[] = ['call', '📞 Call ' . $s['phone'], 'tel:' . $tel];
        if ($s['whatsapp']) {
            $text = 'Hi! I found you on ' . config('app_name') . ' and need a ' . strtolower(service_category($s['category'])['label']) . '.';
            $links[] = ['whatsapp', '💬 WhatsApp', 'https://wa.me/' . market_whatsapp_number($s['phone']) . '?text=' . rawurlencode($text)];
        }
        $links[] = ['sms', '✉️ Send SMS', 'sms:' . $tel];
    }
    if (!empty($s['email'])) {
        $links[] = ['email', '📧 Email', 'mailto:' . $s['email'] . '?subject=' . rawurlencode('Service enquiry via ' . config('app_name'))];
    }
    return $links;
}

function service_status_badge(string $status): string
{
    $s = service_statuses()[$status] ?? service_statuses()['pending'];
    return '<span class="sv-status sv-status-' . e($status) . '" title="' . e($s['hint']) . '">' . e($s['label']) . '</span>';
}

function service_category_badge(?string $key): string
{
    $c = service_category($key);
    return '<span class="sub-tag">' . $c['icon'] . ' ' . e($c['label']) . '</span>';
}

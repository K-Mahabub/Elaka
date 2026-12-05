<?php
declare(strict_types=1);

function config(string $key, mixed $default = null): mixed
{
    return $GLOBALS['config'][$key] ?? $default;
}

/** HTML-escape. */
function e(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function input(string $key, string $default = ''): string
{
    $v = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

/* ---------- flash messages ---------- */

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

/* ---------- CSRF ---------- */

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    $sent = $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(419);
        exit('Your session expired or the form is invalid. Please go back and try again.');
    }
}

/** Honeypot: bots fill every field, humans never see this one. */
function honeypot_field(): string
{
    return '<div class="hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';
}

function honeypot_tripped(): bool
{
    return !empty($_POST['website']);
}

/* ---------- JSON ---------- */

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

/** Only allow redirects back to local pages. */
function safe_return(?string $url, string $fallback = 'index.php'): string
{
    if ($url !== null && preg_match('#^[a-z_]+\.php(\?[^\s]*)?$#i', $url)) {
        return $url;
    }
    return $fallback;
}

/* ---------- formatting ---------- */

function format_distance(float $metres): string
{
    if ($metres < 100) {
        return '< 100 m';
    }
    if ($metres < 1000) {
        return (string)(round($metres / 50) * 50) . ' m';
    }
    return number_format($metres / 1000, 1) . ' km';
}

function format_radius(int $metres): string
{
    return $metres >= 1000 ? rtrim(rtrim(number_format($metres / 1000, 2, '.', ''), '0'), '.') . ' km' : $metres . ' m';
}

function time_ago(?string $datetime): string
{
    if (!$datetime) {
        return '';
    }
    $diff = time() - strtotime($datetime);
    if ($diff < 60)     return 'just now';
    if ($diff < 3600)   return floor($diff / 60) . ' min ago';
    if ($diff < 86400)  return floor($diff / 3600) . ' h ago';
    if ($diff < 604800) return floor($diff / 86400) . ' d ago';
    return date('j M Y', strtotime($datetime));
}

function time_until(?string $datetime): string
{
    if (!$datetime) {
        return '';
    }
    $diff = strtotime($datetime) - time();
    if ($diff <= 0)     return 'expired';
    if ($diff < 3600)   return 'in ' . max(1, (int)floor($diff / 60)) . ' min';
    if ($diff < 86400)  return 'in ' . floor($diff / 3600) . ' h';
    return 'in ' . floor($diff / 86400) . ' d';
}

function format_datetime(?string $datetime): string
{
    return $datetime ? date('D, j M Y · g:i A', strtotime($datetime)) : '';
}

/** Escape text, then turn URLs into links and newlines into <br>. */
function render_text(?string $text): string
{
    $html = e($text);
    $html = preg_replace(
        '#\bhttps?://[^\s<]+#i',
        '<a href="$0" target="_blank" rel="nofollow noopener noreferrer">$0</a>',
        $html
    );
    return nl2br($html);
}

function excerpt(?string $text, int $len = 220): string
{
    $text = trim(preg_replace('/\s+/', ' ', (string)$text));
    return mb_strlen($text) > $len ? mb_substr($text, 0, $len) . '…' : $text;
}

/* ---------- geo ---------- */

/** Great-circle distance in metres. */
function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $r = 6371000;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return 2 * $r * asin(min(1, sqrt($a)));
}

function valid_coords(mixed $lat, mixed $lng): bool
{
    return is_numeric($lat) && is_numeric($lng)
        && (float)$lat >= -90 && (float)$lat <= 90
        && (float)$lng >= -180 && (float)$lng <= 180;
}

/** Current viewer location from the session, or null. */
function user_location(): ?array
{
    $loc = $_SESSION['loc'] ?? null;
    if (!$loc) {
        return null;
    }
    $loc['radius'] = viewer_radius();
    $loc['stale'] = (time() - (int)$loc['at']) > config('location_stale_hours', 6) * 3600;
    return $loc;
}

function set_user_location(float $lat, float $lng, string $source): void
{
    $_SESSION['loc'] = ['lat' => $lat, 'lng' => $lng, 'source' => $source, 'at' => time()];
}

function viewer_radius(): int
{
    $r = (int)($_SESSION['radius'] ?? config('default_radius'));
    return valid_viewer_radius($r) ? $r : (int)config('default_radius');
}

/** Any whole number of metres between radius_min and radius_max is allowed. */
function valid_viewer_radius(int $metres): bool
{
    return $metres >= (int)config('radius_min', 100) && $metres <= (int)config('radius_max', 50000);
}

/** Coarsen coordinates (~110 m) before exposing them on a map. */
function fuzz_coord(float $c): float
{
    return round($c, 3);
}

/* ---------- UI helpers ---------- */

/** Round initial-letter avatar with a colour derived from the name. */
function avatar(?string $name, string $size = '', bool $anonymous = false): string
{
    $cls = 'avatar' . ($size ? ' avatar-' . $size : '');
    if ($anonymous) {
        return '<span class="' . $cls . ' avatar-anon" aria-hidden="true">?</span>';
    }
    $name = trim((string)$name) ?: '?';
    $hue = crc32($name) % 360;
    return '<span class="' . $cls . '" style="--hue:' . $hue . '" aria-hidden="true">' . e(mb_strtoupper(mb_substr($name, 0, 1))) . '</span>';
}

/** Inline SVG icon (Facebook-style line/filled glyphs). */
function icon(string $name): string
{
    static $paths = [
        'home'   => '<path d="M12 3 2.5 11.2a1 1 0 0 0 1.3 1.5L5 11.7V20a1 1 0 0 0 1 1h4.5v-6h3v6H18a1 1 0 0 0 1-1v-8.3l1.2 1a1 1 0 0 0 1.3-1.5Z"/>',
        'bell'   => '<path d="M12 22a2.5 2.5 0 0 0 2.4-2h-4.8a2.5 2.5 0 0 0 2.4 2Zm7-6.6V11a7 7 0 0 0-5.5-6.8V3.5a1.5 1.5 0 0 0-3 0v.7A7 7 0 0 0 5 11v4.4l-1.7 1.8A1 1 0 0 0 4 19h16a1 1 0 0 0 .7-1.8Z"/>',
        'pin'    => '<path d="M12 2a7.5 7.5 0 0 0-7.5 7.5c0 5.3 6.4 11.6 6.7 11.9a1.1 1.1 0 0 0 1.6 0c.3-.3 6.7-6.6 6.7-11.9A7.5 7.5 0 0 0 12 2Zm0 10.3a2.8 2.8 0 1 1 0-5.6 2.8 2.8 0 0 1 0 5.6Z"/>',
        'radar'  => '<path d="M12 2a10 10 0 1 0 10 10A10 10 0 0 0 12 2Zm0 18a8 8 0 1 1 8-8 8 8 0 0 1-8 8Zm0-13a5 5 0 1 0 5 5 5 5 0 0 0-5-5Zm0 7.5a2.5 2.5 0 1 1 2.5-2.5 2.5 2.5 0 0 1-2.5 2.5Z"/>',
        'shield' => '<path d="M12 2 4 5v6c0 5 3.4 9.7 8 11 4.6-1.3 8-6 8-11V5Zm-1.2 14.2-3.5-3.5 1.4-1.4 2.1 2.1 4.6-4.6 1.4 1.4Z"/>',
        'plus'   => '<path d="M13 5a1 1 0 0 0-2 0v6H5a1 1 0 0 0 0 2h6v6a1 1 0 0 0 2 0v-6h6a1 1 0 0 0 0-2h-6Z"/>',
        'search' => '<path d="M10.5 3a7.5 7.5 0 0 1 5.9 12.1l4.3 4.2a1 1 0 0 1-1.4 1.4l-4.2-4.3A7.5 7.5 0 1 1 10.5 3Zm0 2a5.5 5.5 0 1 0 0 11 5.5 5.5 0 0 0 0-11Z"/>',
        'menu'   => '<path d="M4 6h16a1 1 0 0 0 0-2H4a1 1 0 0 0 0 2Zm16 5H4a1 1 0 0 0 0 2h16a1 1 0 0 0 0-2Zm0 7H4a1 1 0 0 0 0 2h16a1 1 0 0 0 0-2Z"/>',
        'like'   => '<path d="M7 10v11H3.5A1.5 1.5 0 0 1 2 19.5v-8A1.5 1.5 0 0 1 3.5 10Zm2 11h8.6a3 3 0 0 0 3-2.4l1.3-6.5A2.5 2.5 0 0 0 19.4 9H15V5a3 3 0 0 0-3-3l-3 8Z"/>',
        'comment'=> '<path d="M12 2.5C6.5 2.5 2 6.5 2 11.5a8.7 8.7 0 0 0 3.2 6.6L4.5 21a.6.6 0 0 0 .8.7l3.4-1.6a11 11 0 0 0 3.3.5c5.5 0 10-4 10-9s-4.5-9.1-10-9.1Zm0 16.1a9 9 0 0 1-3-.5l-2 1 .4-1.8-.7-.6a6.8 6.8 0 0 1-2.7-5.2c0-3.9 3.6-7 8-7s8 3.1 8 7-3.6 7.1-8 7.1Z"/>',
        'logout' => '<path d="M10 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h5a1 1 0 0 0 0-2H5V5h5a1 1 0 0 0 0-2Zm11.7 8.3-4-4a1 1 0 0 0-1.4 1.4l2.3 2.3H9a1 1 0 0 0 0 2h9.6l-2.3 2.3a1 1 0 1 0 1.4 1.4l4-4a1 1 0 0 0 0-1.4Z"/>',
        'globe'  => '<path d="M12 2a10 10 0 1 0 10 10A10 10 0 0 0 12 2Zm6.9 6h-3a15.7 15.7 0 0 0-1.3-3.9A8 8 0 0 1 18.9 8ZM12 4a13.8 13.8 0 0 1 1.9 4h-3.8A13.8 13.8 0 0 1 12 4ZM4.3 14a7.9 7.9 0 0 1 0-4h3.4a16.5 16.5 0 0 0 0 4Zm.8 2h3a15.7 15.7 0 0 0 1.3 3.9A8 8 0 0 1 5.1 16Zm3-8h-3a8 8 0 0 1 4.3-3.9A15.7 15.7 0 0 0 8.1 8ZM12 20a13.8 13.8 0 0 1-1.9-4h3.8A13.8 13.8 0 0 1 12 20Zm2.3-6H9.7a14.7 14.7 0 0 1 0-4h4.6a14.7 14.7 0 0 1 0 4Zm.3 5.9a15.7 15.7 0 0 0 1.3-3.9h3a8 8 0 0 1-4.3 3.9Zm1.7-5.9a16.5 16.5 0 0 0 0-4h3.4a7.9 7.9 0 0 1 0 4Z"/>',
        'photo'  => '<path d="M19 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V5a2 2 0 0 0-2-2ZM8.5 7A1.5 1.5 0 1 1 7 8.5 1.5 1.5 0 0 1 8.5 7ZM18 18H6l3.5-4.5 2.5 3 3.5-4.5Z"/>',
        'back'   => '<path d="M20 11H6.4l5.3-5.3a1 1 0 0 0-1.4-1.4l-7 7a1 1 0 0 0 0 1.4l7 7a1 1 0 0 0 1.4-1.4L6.4 13H20a1 1 0 0 0 0-2Z"/>',
        'friends'=> '<path d="M9 11a4 4 0 1 0-4-4 4 4 0 0 0 4 4Zm7.5 0A3.5 3.5 0 1 0 13 7.5a3.5 3.5 0 0 0 3.5 3.5ZM9 13c-3.3 0-7 1.7-7 4.5V20a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-2.5C16 14.7 12.3 13 9 13Zm7.5 0a7.8 7.8 0 0 0-1.6.2A5.6 5.6 0 0 1 18 17.5V21h3a1 1 0 0 0 1-1v-2.3c0-2.6-3-4.7-5.5-4.7Z"/>',
        'person_add' => '<path d="M10 11a4 4 0 1 0-4-4 4 4 0 0 0 4 4Zm0 2c-3.3 0-8 1.7-8 4.5V20a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-2.5c0-2.8-4.7-4.5-8-4.5Zm11-3h-2V8a1 1 0 0 0-2 0v2h-2a1 1 0 0 0 0 2h2v2a1 1 0 0 0 2 0v-2h2a1 1 0 0 0 0-2Z"/>',
        'paw'    => '<path d="M8.4 10.6c1.3 0 2.3-1.5 2.3-3.3S9.7 4 8.4 4 6.1 5.5 6.1 7.3s1 3.3 2.3 3.3Zm7.2 0c1.3 0 2.3-1.5 2.3-3.3S16.9 4 15.6 4s-2.3 1.5-2.3 3.3 1 3.3 2.3 3.3ZM4.6 15c1.2 0 2-1.3 2-2.8s-.8-2.8-2-2.8-2 1.3-2 2.8.9 2.8 2 2.8Zm14.8 0c1.2 0 2-1.3 2-2.8s-.8-2.8-2-2.8-2 1.3-2 2.8.9 2.8 2 2.8ZM12 12.5c-2.6 0-6 3.6-6 6.2 0 1.6 1.2 2.3 2.6 2.3 1.5 0 2.3-.8 3.4-.8s1.9.8 3.4.8c1.4 0 2.6-.7 2.6-2.3 0-2.6-3.4-6.2-6-6.2Z"/>',
        'shop'   => '<path fill-rule="evenodd" d="M8 7V6a4 4 0 0 1 8 0v1h3a1 1 0 0 1 1 .9l1 12.1A2 2 0 0 1 19 22H5a2 2 0 0 1-2-2l1-12.1A1 1 0 0 1 5 7Zm2 0h4V6a2 2 0 0 0-4 0Z"/>',
        'bolt'   => '<path d="M13.5 2a1 1 0 0 0-.9.5l-7 11A1 1 0 0 0 6.5 15h4.3l-1.8 5.8a1 1 0 0 0 1.8.8l7-11A1 1 0 0 0 17 9h-4.3l1.8-5.7A1 1 0 0 0 13.5 2Z"/>',
        'chat'   => '<path d="M12 2C6.4 2 2 6.1 2 11.2c0 2.9 1.4 5.5 3.7 7.2V22l3.4-1.9c.9.3 1.9.4 2.9.4 5.6 0 10-4.1 10-9.2S17.6 2 12 2Zm1 12.4-2.5-2.7-5 2.7 5.5-5.8 2.6 2.7 4.9-2.7Z"/>',
        'send'   => '<path d="M3.4 20.4 21.3 12.8a.9.9 0 0 0 0-1.6L3.4 3.6a.9.9 0 0 0-1.2 1.1L4.5 11 14 12l-9.5 1-2.3 6.3a.9.9 0 0 0 1.2 1.1Z"/>',
        'phone'  => '<path d="M20 15.5c-1.2 0-2.4-.2-3.6-.6a1 1 0 0 0-1 .2l-2.2 2.2a15 15 0 0 1-6.6-6.6l2.2-2.2a1 1 0 0 0 .3-1A11.4 11.4 0 0 1 8.5 4a1 1 0 0 0-1-1H4a1 1 0 0 0-1 1 17 17 0 0 0 17 17 1 1 0 0 0 1-1v-3.5a1 1 0 0 0-1-1Z"/>',
        'video'  => '<path d="M15 6H4a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2v-2.4l4.4 2.9a1 1 0 0 0 1.6-.8V8.3a1 1 0 0 0-1.6-.8L17 10.4V8a2 2 0 0 0-2-2Z"/>',
        'mic'    => '<path d="M12 14a3 3 0 0 0 3-3V5a3 3 0 0 0-6 0v6a3 3 0 0 0 3 3Zm5-3a1 1 0 0 1 2 0 7 7 0 0 1-6 6.9V20h2a1 1 0 0 1 0 2H9a1 1 0 0 1 0-2h2v-2.1A7 7 0 0 1 5 11a1 1 0 0 1 2 0 5 5 0 0 0 10 0Z"/>',
        'hangup' => '<path d="M12 9c-1.6 0-3.1.3-4.6.7v3.1a1 1 0 0 1-.6.9 11.5 11.5 0 0 0-2.7 1.9 1 1 0 0 1-1.4 0L.3 13.2a1 1 0 0 1 0-1.4C3.4 8.9 7.5 7 12 7s8.6 1.9 11.7 4.8a1 1 0 0 1 0 1.4l-2.4 2.4a1 1 0 0 1-1.4 0 11.5 11.5 0 0 0-2.7-1.9 1 1 0 0 1-.6-.9V9.7A15 15 0 0 0 12 9Z"/>',
        'moon'   =>'<path d="M21 14.6A9 9 0 0 1 9.4 3a.8.8 0 0 0-1-1A10 10 0 1 0 22 15.6a.8.8 0 0 0-1-1Z"/>',
        'sun'    => '<path d="M12 7a5 5 0 1 0 5 5 5 5 0 0 0-5-5Zm0-5a1 1 0 0 0-1 1v2a1 1 0 0 0 2 0V3a1 1 0 0 0-1-1Zm0 17a1 1 0 0 0-1 1v1a1 1 0 0 0 2 0v-1a1 1 0 0 0-1-1ZM3 11H2a1 1 0 0 0 0 2h1a1 1 0 0 0 0-2Zm19 0h-2a1 1 0 0 0 0 2h2a1 1 0 0 0 0-2ZM5.6 4.2a1 1 0 0 0-1.4 1.4l1.4 1.4A1 1 0 0 0 7 5.6Zm13.8 13.8a1 1 0 0 0-1.4 1.4l.7.7a1 1 0 0 0 1.4-1.4ZM19.8 4.2a1 1 0 0 0-1.4 0L17 5.6A1 1 0 0 0 18.4 7l1.4-1.4a1 1 0 0 0 0-1.4ZM6.3 17.7l-1.4 1.4a1 1 0 1 0 1.4 1.4l1.4-1.4a1 1 0 0 0-1.4-1.4Z"/>',
    ];
    return '<svg class="icon" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">' . ($paths[$name] ?? '') . '</svg>';
}

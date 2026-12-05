<?php
declare(strict_types=1);

const ROLE_RANK = ['user' => 0, 'trusted' => 1, 'moderator' => 2, 'admin' => 3];

const ROLE_LABELS = [
    'user'      => 'Member',
    'trusted'   => 'Trusted local',
    'moderator' => 'Moderator',
    'admin'     => 'Admin',
];

/** Logged-in user row (re-read every request so bans/role changes apply at once). */
function current_user(): ?array
{
    static $user = false;
    if ($user === false) {
        $user = null;
        if (!empty($_SESSION['user_id'])) {
            $row = q('SELECT * FROM users WHERE id = ?', [$_SESSION['user_id']])->fetch();
            if ($row && !$row['is_banned']) {
                $user = $row;
            } else {
                unset($_SESSION['user_id']);
                if ($row && $row['is_banned']) {
                    flash('error', 'Your account has been suspended by a moderator.');
                }
            }
        }
    }
    return $user;
}

function user_id(): int
{
    return (int)(current_user()['id'] ?? 0);
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        $qs = $_SERVER['QUERY_STRING'] ?? '';
        $_SESSION['after_login'] = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php') . ($qs !== '' ? '?' . $qs : '');
        flash('info', 'Please log in to continue.');
        redirect('login.php');
    }
    return $u;
}

function has_role(string $min, ?array $user = null): bool
{
    $user ??= current_user();
    return $user !== null && ROLE_RANK[$user['role']] >= ROLE_RANK[$min];
}

function require_role(string $min): array
{
    $u = require_login();
    if (!has_role($min, $u)) {
        http_response_code(403);
        flash('error', 'You do not have permission to view that page.');
        redirect('index.php');
    }
    return $u;
}

function login_user(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['id'];
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

function unread_notification_count(): int
{
    if (!user_id()) {
        return 0;
    }
    return (int)q('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [user_id()])->fetchColumn();
}

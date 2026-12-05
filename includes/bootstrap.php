<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

$GLOBALS['config'] = require APP_ROOT . '/config.php';
date_default_timezone_set($GLOBALS['config']['timezone']);

if (PHP_SAPI !== 'cli') {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: geolocation=(self)');

    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
        session_name('elaka_sid');
        session_start();
    }
}

require APP_ROOT . '/includes/helpers.php';
require APP_ROOT . '/includes/db.php';
require APP_ROOT . '/includes/auth.php';
require APP_ROOT . '/includes/posts.php';
require APP_ROOT . '/includes/friends.php';
require APP_ROOT . '/includes/messages.php';
require APP_ROOT . '/includes/groups.php';
require APP_ROOT . '/includes/calls.php';
require APP_ROOT . '/includes/pets.php';
require APP_ROOT . '/includes/marketplace.php';
require APP_ROOT . '/includes/outages.php';

// Opportunistic housekeeping: remove expired posts on ~5% of requests (cron.php does it reliably).
if (!defined('SKIP_MAINTENANCE') && mt_rand(1, 20) === 1) {
    try {
        cleanup_expired_posts();
        outage_housekeeping();
    } catch (Throwable $e) {
        // never break a page because of housekeeping
    }
}

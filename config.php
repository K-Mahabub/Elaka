<?php
/**
 * Elaka configuration.
 * Adjust the database credentials to match your MySQL setup, then open install.php once.
 */
return [
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => (int)(getenv('ELAKA_DB_PORT') ?: 3307), // XAMPP MariaDB; set ELAKA_DB_PORT to override (3306 is used by the MySQL80 service)
        'name'    => 'elaka',
        'user'    => 'elaka',
        'pass'    => 'elaka_pass',
        'charset' => 'utf8mb4',
    ],

    'app_name' => 'Elaka',
    'timezone' => 'Asia/Dhaka',

    // Radius choices (metres) offered to viewers and posters.
    'radius_options' => [500, 1000, 2000, 5000],
    'default_radius' => 1000,
    // Viewers may also type any custom viewing radius within these limits (metres).
    'radius_min' => 100,
    'radius_max' => 50000,

    // When true, users may pick their location on a map (handy for desktop demos).
    // Set to false to require real GPS / browser geolocation.
    'allow_manual_location' => true,

    // Location older than this many hours is flagged as stale.
    'location_stale_hours' => 6,

    // Watch areas (location-based notifications).
    'max_watch_areas'      => 5,
    'watch_area_max_km'    => 10, // centre must be within this distance of you

    // Uploads.
    'upload_dir'       => __DIR__ . '/uploads',
    'upload_url'       => 'uploads',
    'upload_max_bytes' => 3 * 1024 * 1024,

    // Spam protection.
    'rate_limit_posts'    => 5,   // posts ...
    'rate_limit_comments' => 20,  // comments ...
    'rate_limit_minutes'  => 10,  // ... per this many minutes
    'max_links_per_post'  => 3,

    // Moderation: a post is auto-hidden after this many distinct user reports.
    'auto_hide_reports' => 3,

    // Lost Pet Tracking Board.
    'pets' => [
        'max_photos'      => 5,   // photos per report
        'max_report_km'   => 10,  // last-seen / sighting point must be this close to you
        'match_km'        => 5,   // similar-pet matching looks this far around a report
        'match_days'      => 90,  // ... and this many days back
        'match_show'      => 35,  // minimum score (0–100) to list a possible match
        'match_notify'    => 55,  // minimum score to notify the other report's owner
    ],
    // Community Marketplace.
    'marketplace' => [
        'max_photos'  => 6,   // photos per listing
        'max_km'      => 10,  // pick-up point must be this close to you
        'expiry_days' => 30,  // listings expire after this many days (sellers can renew)
        'sold_days'   => 7,   // sold listings are cleared this many days after being marked sold
    ],
    // Utility Outage Tracker.
    'outages' => [
        'max_photos'     => 4,    // photos per report
        'max_report_km'  => 10,   // the reported spot must be this close to you
        'group_m'        => 1000, // reports of the same utility this close to an open incident join it
        'base_area_m'    => 300,  // smallest estimated affected radius (also keeps single reports approximate)
        'max_area_m'     => 5000, // largest estimated affected radius
        'confirm_count'  => 3,    // reports + confirmations needed to mark an incident Confirmed
        'dispute_count'  => 3,    // disputes (outnumbering confirmations) that flag an incident for moderators
        'restore_claims' => 3,    // neighbours saying "it's back" needed to mark an incident Restored
        'stale_hours'    => 72,   // open incidents with no activity for this long are closed automatically
        'history_days'   => 30,   // report posts are kept this long after restoration (the incident summary stays)
        'notify_nearby'  => 200,  // most people notified by last known location when a new incident starts
    ],
    // Voice / video calls: our own TURN relay (turn/turn_server.py), so calls also connect between
    // different networks (mobile data, university Wi-Fi). Run the relay on a machine with a public IP
    // using the SAME secret, and put that machine's public IP or hostname in 'host'.
    // Empty host = no relay: calls then only connect when both people are on the same network.
    'turn' => [
        'host'   => getenv('ELAKA_TURN_HOST') ?: '',   // e.g. '203.0.113.10' or 'elaka.example.com'
        'port'   => (int)(getenv('ELAKA_TURN_PORT') ?: 3478),
        'secret' => getenv('ELAKA_TURN_SECRET') ?: '', // long random string, same as the relay's ELAKA_TURN_SECRET
        'ttl'    => 12 * 3600,                         // how long issued call credentials stay valid (seconds)
    ],

    // Google Maps JavaScript API key. Empty = use free OpenStreetMap maps (Leaflet) instead.
    'google_maps_key' => getenv('ELAKA_GOOGLE_MAPS_KEY') ?: '',

    // Absolute base URL for share links / QR codes, e.g. 'https://elaka.example'. Empty = detect.
    'base_url' => '',
];

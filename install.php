<?php
/**
 * One-time installer: creates the tables, an admin account and (optionally) demo posts.
 * Usage: open /install.php in the browser, or run `php install.php [--demo LAT LNG]` from the CLI.
 * Delete or protect this file after installing on a public server.
 */
define('SKIP_MAINTENANCE', true);
require __DIR__ . '/includes/bootstrap.php';

function run_install(bool $demo, float $lat, float $lng): array
{
    $log = [];
    $c = config('db');

    // Create the database itself if the account is allowed to.
    try {
        $pdo = new PDO(sprintf('mysql:host=%s;port=%d;charset=%s', $c['host'], $c['port'], $c['charset']), $c['user'], $c['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '', $c['name']) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $log[] = 'Database `' . $c['name'] . '` ready.';
    } catch (PDOException $e) {
        throw new RuntimeException('Cannot connect to MySQL: ' . $e->getMessage());
    }

    $sql = file_get_contents(__DIR__ . '/schema.sql');
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        if (!preg_match('/^(--[^\n]*\n\s*)*$/', $stmt)) {
            db()->exec($stmt);
        }
    }
    $log[] = 'Tables created.';

    if (!q("SELECT 1 FROM users WHERE email = 'admin@elaka.local'")->fetchColumn()) {
        q(
            "INSERT INTO users (name, email, password_hash, role) VALUES ('Elaka Admin', 'admin@elaka.local', ?, 'admin')",
            [password_hash('admin123', PASSWORD_DEFAULT)]
        );
        $log[] = 'Admin account created: admin@elaka.local / admin123 (change this password!).';
    } else {
        $log[] = 'Admin account already exists.';
    }

    if ($demo) {
        $log[] = seed_demo($lat, $lng) . ' demo posts added around ' . $lat . ', ' . $lng . '.';
        $log[] = seed_demo_outages($lat, $lng) . ' demo utility outages added (open and restored).';
        $log[] = seed_demo_services($lat, $lng) . ' demo service providers added (approved and pending).';
    }
    return $log;
}

/** Offset a point by metres north/east. */
function offset(float $lat, float $lng, float $north, float $east): array
{
    return [$lat + $north / 111320, $lng + $east / (111320 * cos(deg2rad($lat)))];
}

function seed_demo(float $lat, float $lng): int
{
    $users = [
        ['Rahim Uddin', 'rahim@elaka.local', 'trusted'],
        ['Nusrat Jahan', 'nusrat@elaka.local', 'user'],
        ['Karim Store', 'karim@elaka.local', 'user'],
        ['Moderator Mitu', 'mod@elaka.local', 'moderator'],
    ];
    $ids = [];
    foreach ($users as [$name, $email, $role]) {
        $id = q('SELECT id FROM users WHERE email = ?', [$email])->fetchColumn();
        if (!$id) {
            q('INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, ?)', [$name, $email, password_hash('password123', PASSWORD_DEFAULT), $role]);
            $id = db()->lastInsertId();
        }
        $ids[] = (int)$id;
    }
    [$rahim, $nusrat, $karim, $mod] = $ids;
    $h = fn(int $hours) => date('Y-m-d H:i:s', time() + $hours * 3600);

    $posts = [
        // [user, category, subtype, title, body, north, east, radius, extra]
        [$rahim, 'alert', 'roadblock', 'Road closed near the bazaar for pipe repair', 'The main road beside the bazaar is dug up for WASA pipe work. Use the lane behind the mosque instead. Expected to reopen tonight.', 150, -120, 2000, ['expires_at' => $h(12), 'is_verified' => 1, 'verified_by' => $mod]],
        [$nusrat, 'alert', 'power_outage', 'Power outage in Block C since 3 pm', 'No electricity in Block C. DESCO says a transformer tripped; crew is on the way.', -300, 200, 1000, ['expires_at' => $h(8)]],
        [$karim, 'event', 'market', 'Weekend winter fair at the school field', 'Pitha, handicrafts, games for kids. Everyone welcome! Stalls still available — contact me.', 400, 350, 2000, ['event_start' => $h(48), 'event_end' => $h(56), 'expires_at' => $h(56), 'location_text' => 'Govt. Primary School field', 'contact' => '01700-000000']],
        [$rahim, 'event', 'volunteer', 'Neighbourhood clean-up drive on Friday', 'Bring gloves if you have them; bags will be provided. Meet at the playground.', -100, -400, 1000, ['event_start' => $h(72), 'event_end' => $h(75), 'expires_at' => $h(75), 'location_text' => 'Central playground']],
        [$nusrat, 'lost_found', 'lost', 'Lost: black wallet near the bus stand', 'Black leather wallet with NID card. Reward offered. Please comment or call.', 250, 50, 2000, ['expires_at' => $h(720), 'location_text' => 'Bus stand / tea stall area', 'contact' => 'Comment here']],
        [$karim, 'lost_found', 'found', 'Found a set of keys with a blue keyring', 'Found this morning on Road 4. Describe the keyring to claim.', -50, 80, 1000, ['expires_at' => $h(720)]],
        [$nusrat, 'marketplace', 'sell', 'Selling used study table — good condition', 'Wooden study table, 4 ft, two drawers. Pick-up only.', 600, -200, 5000, ['price' => 2500, 'expires_at' => $h(720), 'contact' => 'Message in comments']],
        [$karim, 'marketplace', 'free', 'Free: old textbooks for class 8', 'Bangla and English medium books. First come, first served.', 80, 60, 2000, ['price' => 0, 'expires_at' => $h(720)]],
        [$karim, 'service', 'shop', 'Karim General Store — open late', 'Groceries, mobile recharge, bKash. Home delivery within 1 km.', 30, -30, 2000, ['location_text' => 'House 12, Road 3', 'business_hours' => 'Daily 7am – 11pm', 'contact' => '01800-000000']],
        [$rahim, 'service', 'repair', 'Reliable mobile & laptop repair', 'Screen, battery and software fixes. Same-day service for most phones.', -350, -250, 5000, ['location_text' => 'Market lane, shop 7', 'business_hours' => 'Sat–Thu 10am – 9pm']],
        [$nusrat, 'news', null, 'New streetlights installed on Lake Road', 'City corporation installed 12 new LED streetlights. Walking at night feels much safer now.', 500, 500, 2000, ['expires_at' => $h(168)]],
        [$rahim, 'discussion', null, 'Should we ask for a speed breaker near the school?', 'Bikes go very fast past the school gate during pick-up time. What do you all think?', 200, 300, 2000, []],
        [$nusrat, 'discussion', null, 'Stray dogs getting aggressive at night', 'Several people were chased near the canal. Anyone know who to contact?', -200, 100, 1000, ['is_anonymous' => 1]],
        [$rahim, 'poll', null, 'Best time for the monthly community meeting?', 'Let us pick a time that works for most people.', 100, -100, 2000, ['expires_at' => $h(168), 'poll' => ['Friday after Jumma', 'Saturday evening', 'Sunday morning']]],
        // Far away (3.5 km): only visible with the 5 km radius.
        [$karim, 'news', null, 'New bridge opening across the river', 'The new bridge in the next union opens next week.', 3500, 0, 5000, ['expires_at' => $h(168)]],
    ];

    $n = 0;
    foreach ($posts as [$uid, $cat, $sub, $title, $body, $north, $east, $radius, $x]) {
        if (q('SELECT 1 FROM posts WHERE title = ?', [$title])->fetchColumn()) {
            continue;
        }
        [$plat, $plng] = offset($lat, $lng, $north, $east);
        q(
            'INSERT INTO posts (user_id, category, subtype, title, body, lat, lng, radius_m, is_anonymous, is_verified, verified_by,
                                verified_at, price, contact, location_text, business_hours, event_start, event_end, expires_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW() - INTERVAL ? MINUTE)',
            [
                $uid, $cat, $sub, $title, $body, $plat, $plng, $radius, $x['is_anonymous'] ?? 0,
                $x['is_verified'] ?? 0, $x['verified_by'] ?? null, isset($x['is_verified']) ? date('Y-m-d H:i:s') : null,
                $x['price'] ?? null, $x['contact'] ?? null, $x['location_text'] ?? null, $x['business_hours'] ?? null,
                $x['event_start'] ?? null, $x['event_end'] ?? null, $x['expires_at'] ?? null, random_int(5, 600),
            ]
        );
        $pid = (int)db()->lastInsertId();
        foreach ($x['poll'] ?? [] as $opt) {
            q('INSERT INTO poll_options (post_id, label) VALUES (?, ?)', [$pid, $opt]);
        }
        if ($cat === 'discussion' && $n % 2 === 1) {
            q('INSERT INTO comments (post_id, user_id, body) VALUES (?, ?, ?)', [$pid, $karim, 'Agreed — I can help collect signatures.']);
        }
        q('INSERT IGNORE INTO reactions (post_id, user_id, type) VALUES (?, ?, ?)', [$pid, $nusrat === $uid ? $rahim : $nusrat, 'helpful']);
        $n++;
    }
    return $n;
}

/**
 * Demo outage incidents around the given point: a few open ones (each at a different status) and some restored ones
 * for History / Statistics. Each report is an 'alert' post plus an outage_reports row, as in outage_report.php.
 * Skips incidents that already exist (same report title) and sends no notifications.
 */
function seed_demo_outages(float $lat, float $lng): int
{
    $uid = fn(string $email) => (int)q('SELECT id FROM users WHERE email = ?', [$email])->fetchColumn();
    $rahim = $uid('rahim@elaka.local');
    $nusrat = $uid('nusrat@elaka.local');
    $karim = $uid('karim@elaka.local');
    $mod = $uid('mod@elaka.local');
    $admin = $uid('admin@elaka.local');
    if (!$rahim || !$nusrat || !$karim || !$mod) {
        return 0; // demo users are created by seed_demo()
    }
    $ago = fn(int $min) => date('Y-m-d H:i:s', time() - $min * 60);
    $day = 1440;

    // status: final status. started / restored / eta: minutes ago (eta: minutes ahead).
    // reports: [user, north m, east m, visible radius, minutes ago, description, anonymous]
    // votes: [user, confirm|dispute]. timeline: [kind, user|null, minutes ago, note / update text, status_to]
    $incidents = [
        [
            'utility' => 'electricity', 'status' => 'repairing', 'area' => 'Block C, Road 7', 'started' => 190,
            'eta' => 120, 'verified_by' => $mod,
            'reports' => [
                [$nusrat, -300, 200, 2000, 185, 'No electricity in Block C. A transformer near the mosque sparked and tripped.', 0],
                [$karim, -220, 320, 1000, 160, 'Shop has no power either, running on the generator.', 0],
                [$rahim, -380, 120, 2000, 140, 'Whole of Road 7 is dark. DESCO hotline confirms a transformer fault.', 0],
            ],
            'votes' => [[$admin, 'confirm']],
            'timeline' => [
                ['status', null, 140, 'Confirmed by 4 neighbours.', 'confirmed'],
                ['verified', $mod, 120, null, null],
                ['crew', $rahim, 70, 'DESCO crew is replacing the transformer fuse right now.', null],
                ['status', $rahim, 70, 'Repair crew reported on site.', 'repairing'],
                ['eta', $rahim, 65, null, null],
                ['still_out', $nusrat, 30, 'Still out at my place.', null],
            ],
        ],
        [
            'utility' => 'water', 'status' => 'reported', 'area' => 'Lake Road', 'started' => 45,
            'reports' => [
                [$rahim, 500, 450, 1000, 40, 'No water supply since morning, the tap is completely dry.', 0],
            ],
            'votes' => [[$karim, 'dispute']],
            'timeline' => [
                ['info', $karim, 20, 'Water is running fine on the north end of Lake Road. It may only be a few buildings.', null],
            ],
        ],
        [
            'utility' => 'internet', 'status' => 'confirmed', 'area' => 'Market lane', 'started' => 300,
            'reports' => [
                [$karim, -340, -260, 2000, 290, 'Broadband is down for the whole market lane. The provider says a fibre cable was cut.', 0],
                [$nusrat, -300, -200, 1000, 250, 'Same here, no internet at all.', 1],
            ],
            'votes' => [[$rahim, 'confirm'], [$admin, 'confirm']],
            'timeline' => [
                ['status', null, 240, 'Confirmed by 3 neighbours.', 'confirmed'],
                ['info', $rahim, 90, 'The provider says the fibre will be spliced this evening.', null],
            ],
        ],
        // History (restored).
        [
            'utility' => 'electricity', 'status' => 'restored', 'area' => 'Bus stand area', 'started' => $day + 380,
            'restored' => $day + 120, 'verified_by' => $rahim, 'resolved_by' => $mod,
            'reports' => [
                [$nusrat, 250, 50, 2000, $day + 375, 'Power cut around the bus stand and tea stalls.', 0],
                [$karim, 300, 120, 1000, $day + 330, 'No power here either.', 0],
            ],
            'votes' => [[$rahim, 'confirm']],
            'timeline' => [
                ['status', null, $day + 320, 'Confirmed by 3 neighbours.', 'confirmed'],
                ['verified', $rahim, $day + 300, null, null],
                ['status', $mod, $day + 120, 'DESCO restored the feeder line.', 'restored'],
            ],
        ],
        [
            'utility' => 'gas', 'status' => 'restored', 'area' => 'Road 3', 'started' => 5 * $day + 600,
            'restored' => 4 * $day + 400, 'verified_by' => $mod, 'resolved_by' => $mod,
            'reports' => [
                [$karim, 30, -30, 2000, 5 * $day + 590, 'No gas pressure in the kitchen since this morning.', 0],
                [$rahim, 80, -90, 1000, 5 * $day + 560, 'Our line is out too. Titas says there is maintenance on the main line.', 0],
            ],
            'votes' => [[$nusrat, 'confirm']],
            'timeline' => [
                ['verified', $mod, 5 * $day + 500, null, null],
                ['status', $mod, 5 * $day + 500, 'Verified by Moderator.', 'confirmed'],
                ['status', $mod, 4 * $day + 400, 'Gas supply is back after the maintenance.', 'restored'],
            ],
        ],
        [
            'utility' => 'water', 'status' => 'restored', 'area' => 'Central playground', 'started' => 12 * $day + 200,
            'restored' => 12 * $day - 90,
            'reports' => [
                [$nusrat, -100, -400, 1000, 12 * $day + 190, 'Very low water pressure, the tank is not filling.', 0],
            ],
            'votes' => [],
            'timeline' => [
                ['restored', $nusrat, 12 * $day - 80, 'Pressure is back to normal now.', null],
                ['restored', $karim, 12 * $day - 85, 'Supply is back at my place.', null],
                ['restored', $rahim, 12 * $day - 90, 'Supply is back at my place.', null],
                ['status', null, 12 * $day - 90, '3 neighbours say supply is back.', 'restored'],
            ],
        ],
    ];

    $n = 0;
    foreach ($incidents as $d) {
        $u = outage_utility($d['utility']);
        $title = outage_report_title($d['utility'], $d['area']);
        if (q('SELECT 1 FROM posts WHERE title = ?', [$title])->fetchColumn()) {
            continue;
        }
        $restored = isset($d['restored']) ? $ago($d['restored']) : null;
        $expires = $restored ? date('Y-m-d H:i:s', strtotime($restored) + max(1, outage_cfg('history_days')) * 86400) : null;
        [$clat, $clng] = offset($lat, $lng, $d['reports'][0][1], $d['reports'][0][2]);

        q(
            'INSERT INTO outage_incidents (utility, status, lat, lng, area_name, started_at, last_report_at, estimated_restore_at,
                                           restored_at, status_changed_at, is_verified, verified_by, verified_at, resolved_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $d['utility'], $d['status'], $clat, $clng, $d['area'], $ago($d['started']), $ago($d['started']),
                isset($d['eta']) ? date('Y-m-d H:i:s', time() + $d['eta'] * 60) : null, $restored,
                $restored ?? $ago((int)($d['started'] / 2)), empty($d['verified_by']) ? 0 : 1, $d['verified_by'] ?? null,
                empty($d['verified_by']) ? null : $ago($d['started'] - 30), $d['resolved_by'] ?? null, $ago($d['reports'][0][4]),
            ]
        );
        $iid = (int)db()->lastInsertId();
        $primary = null;
        foreach ($d['reports'] as [$ruid, $north, $east, $radius, $min, $body, $anon]) {
            [$plat, $plng] = offset($lat, $lng, $north, $east);
            q(
                'INSERT INTO posts (user_id, category, subtype, title, body, lat, lng, radius_m, is_anonymous, is_verified,
                                    verified_by, verified_at, location_text, expires_at, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $ruid, 'alert', $u['subtype'], $title, $body, $plat, $plng, $radius, $anon,
                    empty($d['verified_by']) || $d['verified_by'] === $ruid ? 0 : 1,
                    empty($d['verified_by']) || $d['verified_by'] === $ruid ? null : $d['verified_by'],
                    empty($d['verified_by']) || $d['verified_by'] === $ruid ? null : $ago($d['started'] - 30),
                    $d['area'], $expires, $ago($min),
                ]
            );
            $pid = (int)db()->lastInsertId();
            $primary ??= $pid;
            q('INSERT INTO outage_reports (post_id, incident_id, started_at) VALUES (?, ?, ?)', [$pid, $iid, $ago($d['started'])]);
            q('INSERT IGNORE INTO outage_subscriptions (incident_id, user_id, created_at) VALUES (?, ?, ?)', [$iid, $ruid, $ago($min)]);
            q(
                "INSERT INTO outage_updates (incident_id, user_id, kind, note, created_at) VALUES (?, ?, 'reported', ?, ?)",
                [$iid, $ruid, $d['area'], $ago($min)]
            );
        }
        q('UPDATE outage_incidents SET primary_post_id = ? WHERE id = ?', [$primary, $iid]);

        foreach ($d['votes'] as [$vuid, $vote]) {
            q('INSERT IGNORE INTO outage_votes (incident_id, user_id, vote) VALUES (?, ?, ?)', [$iid, $vuid, $vote]);
            if ($vote === 'confirm') {
                q('INSERT IGNORE INTO outage_subscriptions (incident_id, user_id) VALUES (?, ?)', [$iid, $vuid]);
            }
        }

        foreach ($d['timeline'] as [$kind, $tuid, $min, $text, $statusTo]) {
            $commentId = null;
            if (isset(outage_update_kinds()[$kind])) {
                // Neighbour updates are comments on the primary report post.
                q('INSERT INTO comments (post_id, user_id, body, created_at) VALUES (?, ?, ?, ?)', [$primary, $tuid, $text, $ago($min)]);
                $commentId = (int)db()->lastInsertId();
                q('INSERT IGNORE INTO outage_subscriptions (incident_id, user_id) VALUES (?, ?)', [$iid, $tuid]);
                $text = null;
            }
            q(
                'INSERT INTO outage_updates (incident_id, user_id, comment_id, kind, status_to, eta, note, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $iid, $tuid, $commentId, $kind, $statusTo,
                    $kind === 'eta' && isset($d['eta']) ? date('Y-m-d H:i:s', time() + $d['eta'] * 60) : null,
                    $text, $ago($min),
                ]
            );
        }

        outage_recalculate($iid); // estimated centre, affected radius, visible radius, report count
        $n++;
    }
    return $n;
}

/** Demo Local Service Directory listings: mostly approved, one pending so the admin review queue has an entry. */
function seed_demo_services(float $lat, float $lng): int
{
    $uid = fn(string $email) => (int)q('SELECT id FROM users WHERE email = ?', [$email])->fetchColumn();
    $rahim = $uid('rahim@elaka.local');
    $nusrat = $uid('nusrat@elaka.local');
    $karim = $uid('karim@elaka.local');
    $admin = $uid('admin@elaka.local');
    if (!$rahim || !$nusrat || !$karim) {
        return 0; // demo users are created by seed_demo()
    }
    // [user, name, category, phone, whatsapp, address, hours, details, north m, east m, status]
    $rows = [
        [$rahim, 'Rafiq Electric Works', 'electrician', '01711-223344', 1, 'Shop 3, Market Lane', 'Daily 9am – 9pm, emergencies 24/7', 'House wiring, fan and light fitting, circuit breaker and meter board repair. IPS and generator connection. Home visits within 3 km.', 120, -80, 'approved'],
        [$karim, 'Babul Plumbing Service', 'plumber', '01822-334455', 0, 'Road 4, near the mosque', 'Sat–Thu 8am – 7pm', 'Leaking taps, pipe and tank cleaning, motor pump installation, bathroom fittings.', -200, 150, 'approved'],
        [$nusrat, 'Nusrat Apa — Maths & Science Tutor', 'tutor', '01933-445566', 1, 'Block C, Road 7 (home tuition available)', 'Evenings 4pm – 9pm', 'Class 6–10 Maths, Physics and Chemistry (Bangla and English version). 8 years of experience. Small batches of up to 5 students.', 300, 250, 'approved'],
        [$rahim, 'Quick Fix Mobile & Laptop Repair', 'mobile', '01644-556677', 1, 'Market lane, shop 7', 'Sat–Thu 10am – 9pm', 'Screen and battery replacement, software, data recovery. Same-day service for most phones.', -350, -250, 'approved'],
        [$karim, 'Cool Air AC Servicing', 'appliance', '01555-667788', 0, 'Lake Road, beside the pharmacy', 'Daily 9am – 8pm', 'AC servicing, gas refill, fridge and washing machine repair.', 450, -300, 'approved'],
        [$nusrat, 'Hasan Carpentry', 'carpenter', '01766-778899', 0, 'Behind the school field', 'Sat–Thu 9am – 6pm', 'Furniture repair, door and window frames, custom shelves.', -100, 400, 'pending'],
    ];
    $n = 0;
    foreach ($rows as [$user, $name, $cat, $phone, $wa, $address, $hours, $details, $north, $east, $status]) {
        if (q('SELECT 1 FROM service_providers WHERE name = ?', [$name])->fetchColumn()) {
            continue;
        }
        [$slat, $slng] = offset($lat, $lng, $north, $east);
        $approved = $status === 'approved';
        q(
            'INSERT INTO service_providers (user_id, name, category, phone, whatsapp, address, hours, details, lat, lng, status, reviewed_by, reviewed_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$user, $name, $cat, $phone, $wa, $address, $hours, $details, $slat, $slng, $status,
             $approved && $admin ? $admin : null, $approved ? date('Y-m-d H:i:s') : null]
        );
        $n++;
    }
    return $n;
}

/* ---------- CLI ---------- */
if (PHP_SAPI === 'cli') {
    $demo = in_array('--demo', $argv, true);
    $i = array_search('--demo', $argv, true);
    $lat = $demo && isset($argv[$i + 1]) ? (float)$argv[$i + 1] : 23.8103;
    $lng = $demo && isset($argv[$i + 2]) ? (float)$argv[$i + 2] : 90.4125;
    try {
        foreach (run_install($demo, $lat, $lng) as $line) {
            echo "✓ $line\n";
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'Install failed: ' . $e->getMessage() . "\n");
        exit(1);
    }
    exit(0);
}

/* ---------- Web ---------- */
$log = [];
$error = '';
$installed = false;
try {
    $c = config('db');
    $probe = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s', $c['host'], $c['port'], $c['name']), $c['user'], $c['pass']);
    $installed = (bool)$probe->query("SHOW TABLES LIKE 'users'")->fetchColumn();
} catch (Throwable $e) {
    // database not created yet, or wrong credentials: run_install() reports the details
}

if (is_post()) {
    verify_csrf();
    $lat = is_numeric($_POST['lat'] ?? null) ? (float)$_POST['lat'] : 23.8103;
    $lng = is_numeric($_POST['lng'] ?? null) ? (float)$_POST['lng'] : 90.4125;
    try {
        $log = run_install(!empty($_POST['demo']), $lat, $lng);
        $installed = true;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$pageTitle = 'Install';
require __DIR__ . '/includes/header.php';
?>
<section class="auth-wrap">
    <div class="card auth-card wide">
        <h1>Install Elaka</h1>
        <?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>
        <?php foreach ($log as $line): ?><div class="flash flash-success">✓ <?= e($line) ?></div><?php endforeach; ?>

        <?php if ($log): ?>
            <p><a class="btn btn-primary" href="login.php">Go to login</a></p>
            <p class="muted small">Demo users (password <code>password123</code>): rahim@ (trusted), nusrat@, karim@, mod@ (moderator) — all <code>@elaka.local</code>.
                For security, delete <code>install.php</code> on a public server.</p>
        <?php else: ?>
            <p><?= $installed ? 'Elaka is already installed. Running again is safe (existing data is kept).' : 'This will create the database tables and an admin account.' ?></p>
            <form method="post" class="form">
                <?= csrf_field() ?>
                <label class="check"><input type="checkbox" name="demo" value="1" checked>
                    <span>Add demo users and posts around this location</span></label>
                <div class="grid-2">
                    <label>Latitude <input type="text" name="lat" id="i_lat" value="23.8103"></label>
                    <label>Longitude <input type="text" name="lng" id="i_lng" value="90.4125"></label>
                </div>
                <p class="small"><button class="linklike" type="button" data-fill-coords="#i_lat,#i_lng">📡 Use my current location for demo data</button></p>
                <button class="btn btn-primary" type="submit">Install</button>
            </form>
        <?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>

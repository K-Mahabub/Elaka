# Elaka — A Location-Based Social Platform

Elaka connects people through their physical surroundings. Posts are pinned to where they were
created and can only be **seen and created within a chosen radius** (500 m, 1 km, 2 km or 5 km).

Built with plain **PHP 8 + MySQL (PDO)**, Leaflet/OpenStreetMap maps and the browser Geolocation API.
It has no framework and no build step.

## Features

| Feature | Where |
|---|---|
| Location-based posts (radius-limited create & view) | `post_create.php`, `fetch_nearby_posts()` in `includes/posts.php` |
| Nearby feed with category tabs, search, sort, map | `index.php` |
| Local alerts (roadblock, power, emergency, safety…) + alert strip | category `alert` |
| Community events (start/end time, venue, "upcoming" sort) | category `event` |
| Lost & Found | category `lost_found` |
| Local marketplace (sell / wanted / exchange / free) | category `marketplace` |
| Nearby services directory (shops, restaurants, repair…) | category `service` |
| Discussions: comments + reactions (👍 🙏 ⚠️ ❤️) | `post.php`, `actions.php` |
| Anonymous posts & comments (only moderators see the author) | `author_label()` |
| Post expiration (category defaults, custom, auto-delete) | `cleanup_expired_posts()`, `cron.php` |
| Verified local information (trusted users & moderators) | verify action in `actions.php` |
| Location-based notifications via "watch areas" | `areas.php`, `notify_watchers()`, `notifications.php` |
| Community polls | category `poll` |
| Safety & moderation: reports, auto-hide after 3 reports, bans, roles | `moderation.php` |
| Spam protection: CSRF, honeypot, rate limits, duplicate & link checks | `includes/helpers.php`, `includes/posts.php` |
| Privacy: map pins rounded to ~100 m, approximate distances | `fuzz_coord()`, `format_distance()` |
| People & friends: browse profiles, send / accept / decline friend requests, unfriend | `people.php`, `user.php`, `friends.php`, `includes/friends.php` |
| Lost Pet Tracking Board: lost/found pet reports with photos, map + list view, filters, sightings, statuses (Active / Sighted / Reunited / Closed), similar-pet matching, share links & QR posters, privacy options | `pets.php`, `pet.php`, `pet_create.php`, `pet_actions.php`, `includes/pets.php` |
| Community Marketplace: list items with up to 6 photos, price, category, condition, negotiable flag; browse nearby listings in a grid or on a map with search, category tabs, type / condition / price / availability / photo filters and price sorting; call, WhatsApp, SMS and email buttons plus public Q&A comments; sellers mark items Available / Reserved / Sold, renew, edit or delete; "My listings" | `marketplace.php`, `market_item.php`, `market_sell.php`, `market_actions.php`, `includes/marketplace.php`, `includes/market_card.php` |
| Utility Outage Tracker: report electricity / water / gas / internet outages (area, approximate map spot, start time, description, photos); nearby incidents in a list or on a map with estimated affected areas; confirm / dispute; updates ("still out", "it is back", "repair crew seen"); automatic grouping of nearby reports into one incident; statuses Reported → Confirmed → Repairing → Restored; restoration estimates; follow & notifications; verification and resolution by trusted locals / moderators; history & statistics | `outages.php`, `outage.php`, `outage_report.php`, `outage_actions.php`, `includes/outages.php`, `includes/outage_card.php`, Moderation → Outages |
| Local Service Directory: find electricians, plumbers, tutors, repair workers and other local providers near you (name, category, phone, address, hours, details) in a list or on a map, with category tabs, search and sorting; call / WhatsApp / SMS / email buttons; any member can submit a provider, admins approve or reject each listing (with an optional note) and the submitter is notified; edits go back to review; "My listings" shows review status | `services.php`, `service.php`, `service_submit.php`, `service_actions.php`, `includes/services.php`, `includes/service_card.php`, Moderation → Services (admins) |

Pet reports are normal `lost_found` posts with an extra `pet_reports` row, so comments, reports, moderation,
watch-area notifications and radius rules apply to them. Sightings are comments with a `pet_sightings` row.
After updating an existing install, run `php install.php` once to create the new `pet_*` tables.

Marketplace listings are normal `marketplace` posts with an extra `market_listings` row and `market_photos`, so
comments, reports, moderation, watch-area notifications, expiry and radius rules apply. Marketplace posts made
before this feature still appear (with default values) and get their listing row when the seller edits them.
Listings expire after 30 days (renewable) and sold items are cleared 7 days after being marked sold; see the
`marketplace` block in `config.php`. Run `php install.php` once to create the `market_*` tables.

Outage reports are normal `alert` posts with an extra `outage_reports` row (and `outage_photos`), so radius rules,
flagging, auto-hide, moderation and watch-area notifications ("Local Alert") apply. A new report joins the nearest open
incident of the same utility within `group_m` (or its affected area); otherwise it starts a new `outage_incidents` row.
The incident's centre and affected radius are re-estimated from its reports, and maps only ever show the rounded centre
and the area (moderators also see report points). Status rules:
- **Confirmed**: reports + confirmations reach `confirm_count`, or a trusted local / moderator verifies it.
- **Repairing**: set by a trusted local or moderator, or when they post "repair crew seen".
- **Restored**: `restore_claims` neighbours say "it is back", a moderator resolves it, or there has been no activity
  for `stale_hours`.

Reporters, confirmers and people who post updates follow the incident automatically and are notified of status changes
and restoration estimates (set by trusted locals / moderators). When a new incident starts, watch areas and people whose
last location is inside the area are notified. Report posts stay up while the incident is open and expire
`history_days` after restoration. The incident summary stays for **History** and **Statistics**. Updates are comments on
the incident's first report, so the normal comment reporting and removal apply. See the `outages` block in `config.php`.
Run `php install.php` once to create the `outage_*` tables. `schema.sql` is split on `;`, so never put a semicolon in
an SQL comment there.

Service providers live in their own `service_providers` table (not posts), so they never appear in the feed. A listing is `pending`
until an admin approves it, and only `approved` listings are shown in the directory. To let moderators review too,
change `service_can_review()` in `includes/services.php` to `has_role('moderator', ...)`. See the `services` block in `config.php`.

## Setup

1. **Create a database user** (MySQL root on Ubuntu uses socket auth, so use `sudo`):
   ```bash
   sudo mysql -e "CREATE DATABASE elaka CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
                  CREATE USER 'elaka'@'localhost' IDENTIFIED BY 'elaka_pass';
                  CREATE USER 'elaka'@'127.0.0.1' IDENTIFIED BY 'elaka_pass';
                  GRANT ALL ON elaka.* TO 'elaka'@'localhost';
                  GRANT ALL ON elaka.* TO 'elaka'@'127.0.0.1';"
   ```
   If you use different credentials, edit `config.php`.

2. **Install the tables** (pick one):
   ```bash
   php install.php --demo 23.8103 90.4125   # CLI: tables + admin + demo posts near the given lat/lng
   ```
   or start the server and open `http://localhost:8000/install.php`. The page has a button that uses your
   current location for the demo data.

3. **Run it**:
   ```bash
   php -S localhost:8000
   ```
   Open http://localhost:8000. Browsers only allow geolocation on `localhost` or HTTPS.

4. *(Optional)* Remove expired posts on a schedule. The app also does this on about 5% of page loads:
   ```
   */5 * * * * php /path/to/elaka/cron.php
   ```

## Accounts

| Email | Password | Role |
|---|---|---|
| admin@elaka.local | admin123 | Admin |
| mod@elaka.local | password123 | Moderator (demo) |
| rahim@elaka.local | password123 | Trusted local, can verify posts (demo) |
| nusrat@elaka.local, karim@elaka.local | password123 | Members (demo) |
| test1@elaka.local … test10@elaka.local | password123 | Test members with sample friendships (`php seed_test_users.php`) |

Change the admin password after installing. Delete `install.php` before deploying publicly.

## Notes

- For desktop demos you can pick a location on the map (`allow_manual_location` in `config.php`).
  Set it to `false` to require real GPS.
- Roles are `user` < `trusted` < `moderator` < `admin`. Admins change roles in **Moderation → Users**.
- Access rule: you can open a post if you are within its radius, you wrote it, you are a moderator,
  or you were notified about it through one of your watch areas.

## Structure

```
config.php            settings & DB credentials
schema.sql            database schema
install.php, cron.php setup & expiry job
includes/             bootstrap, db, helpers, auth, post logic, layout partials
index.php             nearby feed          post.php / post_create.php / actions.php
location.php          set GPS/manual location (set_location.php stores it)
areas.php             watch areas          notifications.php
moderation.php        reports, content, users
profile.php, login.php, register.php, logout.php
assets/css, assets/js, uploads/
```

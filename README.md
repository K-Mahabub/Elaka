<div align="center">

<img src="logo.png" alt="Elaka logo" width="140">

# Elaka

### Your neighbourhood, online.

A location-based social platform that connects people through the places they share.
Posts, alerts, lost pets and marketplace listings are pinned to a location. You only see and create them within a chosen radius.

![PHP](https://img.shields.io/badge/PHP-8.x-777BB4?style=for-the-badge&logo=php&logoColor=white)
![MySQL](https://img.shields.io/badge/MySQL%20%2F%20MariaDB-PDO-4479A1?style=for-the-badge&logo=mysql&logoColor=white)
![Leaflet](https://img.shields.io/badge/Leaflet-OpenStreetMap-199900?style=for-the-badge&logo=leaflet&logoColor=white)
![No Framework](https://img.shields.io/badge/Framework-None-lightgrey?style=for-the-badge)

[Features](#-features) · [Quick start](#-quick-start) · [Accounts](#-demo-accounts) · [Configuration](#%EF%B8%8F-configuration) · [Structure](#-project-structure)

</div>

---

## 📍 What is Elaka?

*Elaka* (এলাকা) means **"area" or "neighbourhood"** in Bengali. The platform keeps conversations local:

- 📌 **Every post has a location.** It records where it was created.
- 🎯 **Posts have a visible radius.** Choose 500 m, 1 km, 2 km or 5 km, or set a custom viewing radius.
- 🛡️ **Locations are approximate.** Map pins are rounded to about 100 m and distances are approximate.

It is built with plain **PHP 8 + MySQL (PDO)**, **Leaflet / OpenStreetMap** maps and the browser **Geolocation API**. There is no framework and no build step.

---

## ✨ Features

<table>
<tr>
<td width="50%" valign="top">

### 📰 Nearby feed
- Radius-limited posting and viewing
- Category tabs, search, sorting and a map view
- Alert strip for urgent local news

### 🗂️ Post categories
- 🚨 **Alerts**: roadblocks, power cuts, emergencies, safety
- 📅 **Events**: start and end times, venue, "upcoming" sort
- 🔎 **Lost & Found**
- 🛠️ **Services**: shops, restaurants, repair and more
- 📊 **Polls**

### 💬 Discussions
- Comments and reactions (👍 🙏 ⚠️ ❤️)
- Anonymous posts and comments (only moderators see the author)
- Verified local information from trusted users

</td>
<td width="50%" valign="top">

### 🐾 Lost Pet Tracking Board
- Lost and found reports with photos, shown on a map or as a list
- Sightings and status tracking: *Active → Sighted → Reunited → Closed*
- Matching with similar pet reports, plus notifications
- Share links, QR posters and contact privacy options

### 🛒 Community Marketplace
- Sell, wanted, exchange or free listings with up to 6 photos
- Grid and map views, plus filters for category, condition, price and availability
- Call, WhatsApp, SMS and email buttons, plus public Q&A
- Mark items *Available / Reserved / Sold*, then renew, edit or delete them

### 👥 People & Friends
- Browse profiles and see mutual friends
- Send, accept or decline friend requests, and unfriend

</td>
</tr>
</table>

### 🔔 Notifications & Safety

| | |
|---|---|
| **Watch areas** | Get notified about new posts in up to 5 places you care about |
| **Post expiry** | Defaults per category or custom times. Expired posts are deleted automatically |
| **Moderation** | Reports, auto-hide after 3 reports, bans, and user roles |
| **Spam protection** | CSRF tokens, a honeypot field, rate limits, and duplicate and link checks |
| **Roles** | `user` → `trusted` → `moderator` → `admin` |

---

## 🚀 Quick start

### Requirements
- PHP **8.0+** with `pdo_mysql`
- MySQL or MariaDB
- A modern browser. Geolocation only works on `localhost` or HTTPS.

### 1. Clone the repository
```bash
git clone https://github.com/K-Mahabub/Elaka.git
cd Elaka
```

### 2. Create the database
```bash
sudo mysql -e "CREATE DATABASE elaka CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
               CREATE USER 'elaka'@'localhost' IDENTIFIED BY 'elaka_pass';
               CREATE USER 'elaka'@'127.0.0.1' IDENTIFIED BY 'elaka_pass';
               GRANT ALL ON elaka.* TO 'elaka'@'localhost';
               GRANT ALL ON elaka.* TO 'elaka'@'127.0.0.1';"
```
> 💡 Check the host, port and credentials in [`config.php`](config.php). By default it uses port **3307** for XAMPP MariaDB.

### 3. Install the tables
```bash
# Creates the tables, an admin account and demo posts near the given lat/lng (Dhaka shown here)
php install.php --demo 23.8103 90.4125

# Optional: 10 test users with sample friendships
php seed_test_users.php
```
You can also start the server and open **`http://localhost:8000/install.php`** to install from the browser.

### 4. Run it
```bash
php -S localhost:8000
```
Then open **http://localhost:8000** 🎉

### 5. *(Optional)* Schedule expiry cleanup
The app already cleans up expired posts on about 5% of page loads. To run cleanup on a schedule as well, add this cron job:
```cron
*/5 * * * * php /path/to/elaka/cron.php
```

---

## 🔑 Demo accounts

| Email | Password | Role |
|---|---|---|
| `admin@elaka.local` | `admin123` | 👑 Admin |
| `mod@elaka.local` | `password123` | 🛡️ Moderator |
| `rahim@elaka.local` | `password123` | ✅ Trusted (can verify posts) |
| `nusrat@elaka.local`, `karim@elaka.local` | `password123` | 👤 Member |
| `test1@elaka.local` … `test10@elaka.local` | `password123` | 👤 Test members |

> ⚠️ **Before deploying publicly:** change the admin password and delete `install.php`.

---

## ⚙️ Configuration

All settings live in [`config.php`](config.php):

| Setting | Default | Purpose |
|---|---|---|
| `radius_options` | `500, 1000, 2000, 5000` m | Radius choices for posts |
| `radius_min` / `radius_max` | `100` / `50000` m | Range allowed for a custom viewing radius |
| `allow_manual_location` | `true` | Lets you pick a location on the map (handy for desktop demos) |
| `max_watch_areas` | `5` | Watch areas per user |
| `upload_max_bytes` | `3 MB` | Maximum size per image |
| `rate_limit_posts` / `_comments` | `5` / `20` per 10 min | Spam protection |
| `auto_hide_reports` | `3` | Reports needed before a post is hidden automatically |
| `pets.*` | | Photo limit, report distance and match settings |
| `marketplace.*` | `30`-day expiry | Photo limit, pick-up distance, expiry and sold-item cleanup |

---

## 🧭 How access works

You can open a post if **any** of these is true:

1. 📍 You are within its radius
2. ✍️ You wrote it
3. 🛡️ You are a moderator
4. 🔔 You were notified about it through one of your watch areas

Pet reports and marketplace listings are normal posts with extra data attached. Comments, reports, moderation, notifications, expiry and radius rules all apply to them as well.

---

## 📁 Project structure

```
Elaka/
├── config.php              # Settings & database credentials
├── schema.sql              # Database schema (15 tables)
├── install.php             # Installer (CLI or browser)
├── cron.php                # Expired-post cleanup job
├── seed_test_users.php     # Sample users & friendships
│
├── index.php               # Nearby feed
├── post.php                # Single post + comments
├── post_create.php         # Create / edit a post
├── actions.php             # Comments, reactions, votes, reports
├── location.php            # Set GPS / manual location
├── areas.php               # Watch areas
├── notifications.php       # Notification centre
├── moderation.php          # Reports, content & user management
│
├── pets.php · pet.php · pet_create.php · pet_actions.php                       # 🐾 Lost pets
├── marketplace.php · market_item.php · market_sell.php · market_actions.php   # 🛒 Marketplace
├── people.php · user.php · friends.php                                          # 👥 Friends
├── profile.php · login.php · register.php · logout.php                          # 🔐 Accounts
│
├── includes/               # Bootstrap, DB, auth, helpers, feature logic, layout partials
├── assets/                 # CSS & JavaScript
└── uploads/                # User-uploaded images
```

---

## 🗄️ Database

`users` · `posts` · `comments` · `reactions` · `poll_options` · `poll_votes` · `reports` · `watch_areas` · `notifications` · `friendships` · `pet_reports` · `pet_photos` · `pet_sightings` · `market_listings` · `market_photos`

> After updating an existing install, run `php install.php` again to create any new tables.

---

<div align="center">

**Made with ❤️ for local communities**

*Software Development 2 · University Project*

</div>

<div align="center">

<img src="https://capsule-render.vercel.app/api?type=waving&color=0:1877f2,100:42b72a&height=120&section=header" width="100%" alt="">

<img src="logo.png" alt="Elaka logo" width="140">

# Elaka

<a href="#-what-is-elaka"><img src="https://readme-typing-svg.demolab.com?font=Fira+Code&weight=600&size=22&pause=1200&color=1877F2&center=true&vCenter=true&width=520&lines=Your+neighbourhood%2C+online.;Alerts+%C2%B7+Events+%C2%B7+Lost+pets+%C2%B7+Marketplace;Everything+within+your+radius." alt="Your neighbourhood, online."></a>

A location-based social platform that connects people through the places they share.
Posts, alerts, lost pets and marketplace listings are pinned to a location. You only see and create them within a chosen radius.

![PHP](https://img.shields.io/badge/PHP-8.x-777BB4?style=for-the-badge&logo=php&logoColor=white)
![MySQL](https://img.shields.io/badge/MySQL%20%2F%20MariaDB-PDO-4479A1?style=for-the-badge&logo=mysql&logoColor=white)
![Leaflet](https://img.shields.io/badge/Leaflet-OpenStreetMap-199900?style=for-the-badge&logo=leaflet&logoColor=white)
![No Framework](https://img.shields.io/badge/Framework-None-lightgrey?style=for-the-badge)

![Tables](https://img.shields.io/badge/DB%20tables-21-1877f2?style=flat-square)
![Categories](https://img.shields.io/badge/post%20categories-8-42b72a?style=flat-square)
![Roles](https://img.shields.io/badge/user%20roles-4-e41e3f?style=flat-square)
![Build](https://img.shields.io/badge/build%20step-none-65676b?style=flat-square)
![Last commit](https://img.shields.io/github/last-commit/K-Mahabub/Elaka?style=flat-square&color=1877f2)
![Repo size](https://img.shields.io/github/repo-size/K-Mahabub/Elaka?style=flat-square&color=42b72a)

<br>

<img src="https://skillicons.dev/icons?i=php,mysql,html,css,js&theme=light" alt="PHP, MySQL, HTML, CSS, JavaScript">

[Features](#-features) · [Quick start](#-quick-start) · [Accounts](#-demo-accounts) · [Configuration](#%EF%B8%8F-configuration) · [Structure](#-project-structure)

</div>

---

## 📍 What is Elaka?

*Elaka* (এলাকা) means **"area" or "neighbourhood"** in Bengali. The platform keeps conversations local:

- 📌 **Every post has a location.** It records where it was created.
- 🎯 **Posts have a visible radius.** Choose 500 m, 1 km, 2 km or 5 km, or set a custom viewing radius.
- 🛡️ **Locations are approximate.** Map pins are rounded to about 100 m and distances are approximate.

It is built with plain **PHP 8 + MySQL (PDO)**, **Leaflet / OpenStreetMap** maps and the browser **Geolocation API**. There is no framework and no build step.

### 🏗️ Architecture at a glance

```mermaid
flowchart LR
    subgraph Browser["🌐 Browser"]
        GEO["📍 Geolocation API"]
        MAP["🗺️ Leaflet + OSM tiles"]
        JS["⚙️ assets/js/app.js"]
    end

    subgraph Server["🐘 PHP 8 (no framework)"]
        PAGES["Pages<br/>index · post · pets<br/>marketplace · people"]
        ACT["Actions<br/>actions · pet_actions<br/>market_actions"]
        INC["includes/<br/>bootstrap · auth · db<br/>helpers · posts"]
        CRON["cron.php<br/>expiry cleanup"]
    end

    DB[("🗄️ MySQL / MariaDB<br/>21 tables")]
    UP[["🖼️ uploads/"]]

    GEO --> JS
    JS -- "lat / lng" --> PAGES
    MAP <--> PAGES
    PAGES --> INC
    ACT --> INC
    INC -- PDO --> DB
    ACT --> UP
    CRON --> DB
```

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

### ⚡ Utility Outage Tracker
- Report **electricity, water, gas or internet** outages with an area, an approximate map spot, a start time and photos
- Nearby reports of the same utility are **grouped into one incident** with an estimated affected area
- Neighbours confirm or dispute, and post updates: *still out*, *it is back*, *repair crew seen*
- Follow an incident to be notified about status changes and restoration estimates
- Trusted locals and moderators verify and resolve incidents, with history and statistics pages

### 🔔 Notifications & Safety

| | |
|---|---|
| **Watch areas** | Get notified about new posts in up to 5 places you care about |
| **Post expiry** | Defaults per category or custom times. Expired posts are deleted automatically |
| **Moderation** | Reports, auto-hide after 3 reports, bans, and user roles |
| **Spam protection** | CSRF tokens, a honeypot field, rate limits, and duplicate and link checks |
| **Roles** | `user` → `trusted` → `moderator` → `admin` |

### 🔄 Status lifecycles

<table>
<tr>
<td width="50%" valign="top">

**🐾 Pet reports**

```mermaid
stateDiagram-v2
    direction LR
    [*] --> Active
    Active --> Sighted: sighting added
    Sighted --> Active
    Active --> Reunited
    Sighted --> Reunited
    Reunited --> Closed
    Active --> Closed
    Closed --> [*]
```

</td>
<td width="50%" valign="top">

**🛒 Marketplace listings**

```mermaid
stateDiagram-v2
    direction LR
    [*] --> Available
    Available --> Reserved
    Reserved --> Available
    Reserved --> Sold
    Available --> Sold
    Sold --> [*]: cleared after 7 days
```

</td>
</tr>
</table>

**⚡ Outage incidents**

```mermaid
stateDiagram-v2
    direction LR
    [*] --> Reported
    Reported --> Confirmed: 3 confirmations or verified
    Reported --> Repairing
    Confirmed --> Repairing: repair crew seen
    Reported --> Restored
    Confirmed --> Restored
    Repairing --> Restored: back on, resolved or 72 h quiet
    Restored --> [*]
```

**🛡️ Moderation flow**

```mermaid
flowchart LR
    P["📝 Post published"] --> R{"🚩 Reports ≥ 3?"}
    R -- no --> V["👀 Visible in radius"]
    R -- yes --> H["🙈 Auto-hidden"]
    H --> M{"🛡️ Moderator review"}
    M -- restore --> V
    M -- remove --> X["🗑️ Removed"]
    M -- ban author --> B["⛔ User suspended,<br/>all posts hidden"]
    V -- expiry time reached --> E["⌛ Deleted by cleanup"]
```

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
| `outages.*` | `1 km` grouping | Grouping distance, confirm and restore thresholds, auto-close after `72 h` |

---

## 🧭 How access works

You can open a post if **any** of these is true:

1. 📍 You are within its radius
2. ✍️ You wrote it
3. 🛡️ You are a moderator
4. 🔔 You were notified about it through one of your watch areas

```mermaid
flowchart TD
    A(["Open a post"]) --> B{"📍 Inside its radius?"}
    B -- yes --> OK(["✅ Show post"])
    B -- no --> C{"✍️ You wrote it?"}
    C -- yes --> OK
    C -- no --> D{"🛡️ Moderator?"}
    D -- yes --> OK
    D -- no --> E{"🔔 Watch-area notification?"}
    E -- yes --> OK
    E -- no --> NO(["🚫 Out of range"])

    style OK fill:#42b72a,color:#fff,stroke:#36a420
    style NO fill:#e41e3f,color:#fff,stroke:#b3172f
```

Pet reports, marketplace listings and outage reports are normal posts with extra data attached. Comments, reports, moderation, notifications, expiry and radius rules all apply to them as well.

---

## 📁 Project structure

```
Elaka/
├── config.php              # Settings & database credentials
├── schema.sql              # Database schema (21 tables)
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
├── outages.php · outage.php · outage_report.php · outage_actions.php          # ⚡ Outages
├── people.php · user.php · friends.php                                          # 👥 Friends
├── profile.php · login.php · register.php · logout.php                          # 🔐 Accounts
│
├── includes/               # Bootstrap, DB, auth, helpers, feature logic, layout partials
├── assets/                 # CSS & JavaScript
└── uploads/                # User-uploaded images
```

---

## 🗄️ Database

`users` · `posts` · `comments` · `reactions` · `poll_options` · `poll_votes` · `reports` · `watch_areas` · `notifications` · `friendships` · `pet_reports` · `pet_photos` · `pet_sightings` · `market_listings` · `market_photos` · `outage_incidents` · `outage_reports` · `outage_photos` · `outage_votes` · `outage_subscriptions` · `outage_updates`

<details>
<summary><b>📊 Show entity-relationship diagram</b></summary>
<br>

```mermaid
erDiagram
    users ||--o{ posts : writes
    users ||--o{ comments : writes
    users ||--o{ reactions : gives
    users ||--o{ poll_votes : casts
    users ||--o{ reports : files
    users ||--o{ watch_areas : owns
    users ||--o{ notifications : receives
    users ||--o{ friendships : "requests / receives"

    posts ||--o{ comments : has
    posts ||--o{ reactions : has
    posts ||--o{ poll_options : offers
    posts ||--o{ poll_votes : collects
    posts ||--o{ reports : "reported in"
    posts ||--o{ notifications : triggers
    poll_options ||--o{ poll_votes : receives
    comments ||--o{ reports : "reported in"

    posts ||--o| pet_reports : "extends (pet)"
    posts ||--o{ pet_photos : has
    posts ||--o{ pet_sightings : has
    comments ||--o| pet_sightings : "logged as"

    posts ||--o| market_listings : "extends (listing)"
    posts ||--o{ market_photos : has

    posts ||--o| outage_reports : "extends (outage)"
    posts ||--o{ outage_photos : has
    outage_incidents ||--o{ outage_reports : groups
    outage_incidents ||--o{ outage_votes : "confirm / dispute"
    outage_incidents ||--o{ outage_subscriptions : "followed by"
    outage_incidents ||--o{ outage_updates : has
    users ||--o{ outage_votes : casts
    users ||--o{ outage_subscriptions : follows
```

</details>

> After updating an existing install, run `php install.php` again to create any new tables.

---

<div align="center">

**Made with ❤️ for local communities**

*Software Development 2 · University Project*

<img src="https://capsule-render.vercel.app/api?type=waving&color=0:42b72a,100:1877f2&height=100&section=footer" width="100%" alt="">

</div>

-- Elaka database schema (MySQL 8 / MariaDB 10.4+)
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS users (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(80)  NOT NULL,
    email         VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role          ENUM('user','trusted','moderator','admin') NOT NULL DEFAULT 'user',
    is_banned     TINYINT(1)   NOT NULL DEFAULT 0,
    last_lat      DECIMAL(10,7) NULL,
    last_lng      DECIMAL(10,7) NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS posts (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id        INT UNSIGNED NOT NULL,
    category       ENUM('alert','event','lost_found','marketplace','service','news','discussion','poll') NOT NULL,
    subtype        VARCHAR(30)  NULL,
    title          VARCHAR(150) NOT NULL,
    body           TEXT         NULL,
    image          VARCHAR(100) NULL,
    lat            DECIMAL(10,7) NOT NULL,
    lng            DECIMAL(10,7) NOT NULL,
    radius_m       INT UNSIGNED NOT NULL DEFAULT 1000,
    is_anonymous   TINYINT(1)   NOT NULL DEFAULT 0,
    is_verified    TINYINT(1)   NOT NULL DEFAULT 0,
    verified_by    INT UNSIGNED NULL,
    verified_at    DATETIME     NULL,
    status         ENUM('active','hidden','removed') NOT NULL DEFAULT 'active',
    price          DECIMAL(12,2) NULL,
    contact        VARCHAR(120) NULL,
    location_text  VARCHAR(190) NULL,
    business_hours VARCHAR(120) NULL,
    event_start    DATETIME     NULL,
    event_end      DATETIME     NULL,
    expires_at     DATETIME     NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_posts_geo (lat, lng),
    INDEX idx_posts_status (status, expires_at),
    INDEX idx_posts_category (category),
    INDEX idx_posts_user (user_id, created_at),
    CONSTRAINT fk_posts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_posts_verifier FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS comments (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    post_id      INT UNSIGNED NOT NULL,
    user_id      INT UNSIGNED NOT NULL,
    body         TEXT NOT NULL,
    is_anonymous TINYINT(1) NOT NULL DEFAULT 0,
    status       ENUM('active','removed') NOT NULL DEFAULT 'active',
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_comments_post (post_id, created_at),
    INDEX idx_comments_user (user_id, created_at),
    CONSTRAINT fk_comments_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_comments_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reactions (
    post_id    INT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    type       ENUM('like','helpful','important','love') NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (post_id, user_id),
    CONSTRAINT fk_reactions_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_reactions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS poll_options (
    id      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    post_id INT UNSIGNED NOT NULL,
    label   VARCHAR(120) NOT NULL,
    CONSTRAINT fk_options_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS poll_votes (
    post_id    INT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    option_id  INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (post_id, user_id),
    CONSTRAINT fk_votes_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_votes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_votes_option FOREIGN KEY (option_id) REFERENCES poll_options(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reports (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    post_id     INT UNSIGNED NULL,
    comment_id  INT UNSIGNED NULL,
    reason      VARCHAR(30)  NOT NULL,
    details     VARCHAR(500) NULL,
    status      ENUM('open','resolved','dismissed') NOT NULL DEFAULT 'open',
    resolved_by INT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_reports_status (status, created_at),
    CONSTRAINT fk_reports_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_reports_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_reports_comment FOREIGN KEY (comment_id) REFERENCES comments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS watch_areas (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NOT NULL,
    name       VARCHAR(60) NOT NULL,
    lat        DECIMAL(10,7) NOT NULL,
    lng        DECIMAL(10,7) NOT NULL,
    radius_m   INT UNSIGNED NOT NULL DEFAULT 1000,
    categories VARCHAR(200) NOT NULL DEFAULT 'alert,event,lost_found',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_watch_geo (lat, lng),
    CONSTRAINT fk_watch_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifications (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NOT NULL,
    post_id    INT UNSIGNED NULL,
    type       VARCHAR(30)  NOT NULL,
    message    VARCHAR(255) NOT NULL,
    is_read    TINYINT(1)   NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_notif_user (user_id, is_read, created_at),
    CONSTRAINT fk_notif_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_notif_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Friend requests / friendships. One row per pair, requester sends, addressee accepts.
CREATE TABLE IF NOT EXISTS friendships (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    requester_id INT UNSIGNED NOT NULL,
    addressee_id INT UNSIGNED NOT NULL,
    status       ENUM('pending','accepted') NOT NULL DEFAULT 'pending',
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    accepted_at  DATETIME NULL,
    UNIQUE KEY uq_friend_pair (requester_id, addressee_id),
    INDEX idx_friend_addressee (addressee_id, status),
    CONSTRAINT fk_friend_requester FOREIGN KEY (requester_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_friend_addressee FOREIGN KEY (addressee_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Private chat messages between friends.
CREATE TABLE IF NOT EXISTS messages (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sender_id    INT UNSIGNED NOT NULL,
    recipient_id INT UNSIGNED NOT NULL,
    body         TEXT NOT NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at      DATETIME NULL,
    INDEX idx_msg_pair (sender_id, recipient_id, id),
    INDEX idx_msg_inbox (recipient_id, read_at),
    CONSTRAINT fk_msg_sender FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_msg_recipient FOREIGN KEY (recipient_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Emoji reactions on chat messages (one per person per message).
CREATE TABLE IF NOT EXISTS message_reactions (
    message_id INT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    emoji      ENUM('like','love','haha','wow','sad','angry') NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (message_id, user_id),
    CONSTRAINT fk_mreact_msg FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
    CONSTRAINT fk_mreact_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Group chats: a name and members (chosen from the creator's friends).
CREATE TABLE IF NOT EXISTS chat_groups (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(80) NOT NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_cgroup_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_group_members (
    group_id     INT UNSIGNED NOT NULL,
    user_id      INT UNSIGNED NOT NULL,
    role         ENUM('admin','member') NOT NULL DEFAULT 'member',
    last_read_id INT UNSIGNED NOT NULL DEFAULT 0,
    joined_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (group_id, user_id),
    INDEX idx_cgm_user (user_id),
    CONSTRAINT fk_cgm_group FOREIGN KEY (group_id) REFERENCES chat_groups(id) ON DELETE CASCADE,
    CONSTRAINT fk_cgm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Group chat messages. sender_id NULL = a system line ("Rahim added Nusrat", call logs).
CREATE TABLE IF NOT EXISTS group_messages (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    group_id   INT UNSIGNED NOT NULL,
    sender_id  INT UNSIGNED NULL,
    body       TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_gmsg_group (group_id, id),
    CONSTRAINT fk_gmsg_group FOREIGN KEY (group_id) REFERENCES chat_groups(id) ON DELETE CASCADE,
    CONSTRAINT fk_gmsg_sender FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS group_message_reactions (
    message_id INT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    emoji      ENUM('like','love','haha','wow','sad','angry') NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (message_id, user_id),
    CONSTRAINT fk_greact_msg FOREIGN KEY (message_id) REFERENCES group_messages(id) ON DELETE CASCADE,
    CONSTRAINT fk_greact_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Voice / video calls (WebRTC). A call is a room: 2 people, or more (group calls, people added mid-call).
CREATE TABLE IF NOT EXISTS calls (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    group_id   INT UNSIGNED NULL,
    kind       ENUM('audio','video') NOT NULL DEFAULT 'audio',
    started_by INT UNSIGNED NOT NULL,
    status     ENUM('active','ended') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ended_at   DATETIME NULL,
    INDEX idx_call_group (group_id, status),
    CONSTRAINT fk_call_group FOREIGN KEY (group_id) REFERENCES chat_groups(id) ON DELETE CASCADE,
    CONSTRAINT fk_call_starter FOREIGN KEY (started_by) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS call_members (
    call_id      INT UNSIGNED NOT NULL,
    user_id      INT UNSIGNED NOT NULL,
    status       ENUM('ringing','joined','left','declined','missed') NOT NULL DEFAULT 'ringing',
    invited_by   INT UNSIGNED NULL,
    invited_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    joined_at    DATETIME NULL,
    left_at      DATETIME NULL,
    last_seen_at DATETIME NULL,
    PRIMARY KEY (call_id, user_id),
    INDEX idx_callm_user (user_id, status),
    CONSTRAINT fk_callm_call FOREIGN KEY (call_id) REFERENCES calls(id) ON DELETE CASCADE,
    CONSTRAINT fk_callm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- WebRTC signalling between two people in a call (offer / answer / ICE candidates).
CREATE TABLE IF NOT EXISTS call_signals (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    call_id    INT UNSIGNED NOT NULL,
    from_id    INT UNSIGNED NOT NULL,
    to_id      INT UNSIGNED NOT NULL,
    type       ENUM('offer','answer','ice') NOT NULL,
    payload    MEDIUMTEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_signal_to (call_id, to_id, id),
    CONSTRAINT fk_signal_call FOREIGN KEY (call_id) REFERENCES calls(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lost Pet Tracking Board. A pet report is a normal 'lost_found' post (so comments, reactions,
-- reports, moderation and notifications all apply) plus one row here with the pet details.
CREATE TABLE IF NOT EXISTS pet_reports (
    post_id            INT UNSIGNED PRIMARY KEY,
    pet_name           VARCHAR(60)  NULL,
    pet_type           VARCHAR(20)  NOT NULL,
    breed              VARCHAR(80)  NULL,
    color              VARCHAR(80)  NOT NULL,
    sex                ENUM('unknown','male','female') NOT NULL DEFAULT 'unknown',
    seen_at            DATETIME     NOT NULL,
    pet_status         ENUM('active','sighted','reunited','closed') NOT NULL DEFAULT 'active',
    status_changed_at  DATETIME     NULL,
    share_token        CHAR(32)     NOT NULL,
    link_sharing       TINYINT(1)   NOT NULL DEFAULT 1,
    contact_visibility ENUM('everyone','members','hidden') NOT NULL DEFAULT 'members',
    precise_location   TINYINT(1)   NOT NULL DEFAULT 0,
    UNIQUE KEY uq_pet_share (share_token),
    INDEX idx_pet_filter (pet_type, pet_status),
    CONSTRAINT fk_pet_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pet_photos (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    post_id    INT UNSIGNED NOT NULL,
    filename   VARCHAR(100) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_pet_photos_post (post_id),
    CONSTRAINT fk_pet_photo_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A sighting is a comment on the report (description, author, anonymity, moderation)
-- plus where and when the pet was seen and an optional photo.
CREATE TABLE IF NOT EXISTS pet_sightings (
    comment_id    INT UNSIGNED PRIMARY KEY,
    post_id       INT UNSIGNED NOT NULL,
    lat           DECIMAL(10,7) NOT NULL,
    lng           DECIMAL(10,7) NOT NULL,
    seen_at       DATETIME     NOT NULL,
    location_text VARCHAR(190) NULL,
    photo         VARCHAR(100) NULL,
    INDEX idx_pet_sightings_post (post_id, seen_at),
    CONSTRAINT fk_sighting_comment FOREIGN KEY (comment_id) REFERENCES comments(id) ON DELETE CASCADE,
    CONSTRAINT fk_sighting_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Community Marketplace. A listing is a normal 'marketplace' post (radius rules, comments, reports,
-- moderation, watch-area notifications and expiry all apply) plus one row here with the sale details.
-- Older marketplace posts without a row here still appear on the marketplace with default values.
CREATE TABLE IF NOT EXISTS market_listings (
    post_id           INT UNSIGNED PRIMARY KEY,
    item_category     VARCHAR(20)  NOT NULL DEFAULT 'other',
    item_condition    ENUM('new','like_new','good','fair','for_parts') NULL,
    negotiable        TINYINT(1)   NOT NULL DEFAULT 0,
    sale_status       ENUM('available','reserved','sold') NOT NULL DEFAULT 'available',
    status_changed_at DATETIME     NULL,
    phone             VARCHAR(30)  NULL,
    whatsapp          TINYINT(1)   NOT NULL DEFAULT 0,
    email             VARCHAR(190) NULL,
    INDEX idx_market_filter (item_category, sale_status),
    CONSTRAINT fk_market_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS market_photos (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    post_id    INT UNSIGNED NOT NULL,
    filename   VARCHAR(100) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_market_photos_post (post_id),
    CONSTRAINT fk_market_photo_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Utility Outage Tracker. A report is a normal 'alert' post (radius rules, comments, reports, moderation and
-- watch-area notifications all apply) plus one row in outage_reports. Reports of the same utility close to each
-- other are grouped into one incident, which keeps its summary for history and statistics after the
-- report posts themselves expire.
CREATE TABLE IF NOT EXISTS outage_incidents (
    id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    utility              ENUM('electricity','water','gas','internet') NOT NULL,
    status               ENUM('reported','confirmed','repairing','restored') NOT NULL DEFAULT 'reported',
    lat                  DECIMAL(10,7) NOT NULL,  -- estimated centre of the affected area
    lng                  DECIMAL(10,7) NOT NULL,
    affected_radius_m    INT UNSIGNED NOT NULL DEFAULT 300,
    visible_radius_m     INT UNSIGNED NOT NULL DEFAULT 1000,
    area_name            VARCHAR(190) NULL,
    primary_post_id      INT UNSIGNED NULL,
    report_count         INT UNSIGNED NOT NULL DEFAULT 0,
    started_at           DATETIME     NOT NULL,
    last_report_at       DATETIME     NOT NULL,
    estimated_restore_at DATETIME     NULL,
    restored_at          DATETIME     NULL,
    status_changed_at    DATETIME     NULL,
    is_verified          TINYINT(1)   NOT NULL DEFAULT 0,
    verified_by          INT UNSIGNED NULL,
    verified_at          DATETIME     NULL,
    resolved_by          INT UNSIGNED NULL,
    is_removed           TINYINT(1)   NOT NULL DEFAULT 0,
    created_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_outage_open (is_removed, status, utility),
    INDEX idx_outage_geo (lat, lng),
    INDEX idx_outage_started (started_at),
    CONSTRAINT fk_outage_primary FOREIGN KEY (primary_post_id) REFERENCES posts(id) ON DELETE SET NULL,
    CONSTRAINT fk_outage_verifier FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_outage_resolver FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS outage_reports (
    post_id     INT UNSIGNED PRIMARY KEY,
    incident_id INT UNSIGNED NOT NULL,
    started_at  DATETIME     NOT NULL,
    INDEX idx_outage_reports_incident (incident_id),
    CONSTRAINT fk_outage_report_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_outage_report_incident FOREIGN KEY (incident_id) REFERENCES outage_incidents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS outage_photos (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    post_id    INT UNSIGNED NOT NULL,
    filename   VARCHAR(100) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_outage_photos_post (post_id),
    CONSTRAINT fk_outage_photo_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One confirm / dispute per user and incident (reporters count as confirmations already).
CREATE TABLE IF NOT EXISTS outage_votes (
    incident_id INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NOT NULL,
    vote        ENUM('confirm','dispute') NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (incident_id, user_id),
    CONSTRAINT fk_outage_vote_incident FOREIGN KEY (incident_id) REFERENCES outage_incidents(id) ON DELETE CASCADE,
    CONSTRAINT fk_outage_vote_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- People following an incident (reporters, confirmers, people who posted updates, or who pressed Follow).
CREATE TABLE IF NOT EXISTS outage_subscriptions (
    incident_id INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (incident_id, user_id),
    INDEX idx_outage_sub_user (user_id),
    CONSTRAINT fk_outage_sub_incident FOREIGN KEY (incident_id) REFERENCES outage_incidents(id) ON DELETE CASCADE,
    CONSTRAINT fk_outage_sub_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Incident timeline. User updates are comments on the incident's primary post (so the normal comment
-- reporting / removal applies) plus a row here. Status, ETA and verification entries have no comment.
CREATE TABLE IF NOT EXISTS outage_updates (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    incident_id INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NULL,
    comment_id  INT UNSIGNED NULL,
    kind        ENUM('reported','info','still_out','restored','crew','status','reopened','eta','verified') NOT NULL,
    status_to   VARCHAR(20)  NULL,
    eta         DATETIME     NULL,
    note        VARCHAR(255) NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_outage_updates_incident (incident_id, created_at),
    CONSTRAINT fk_outage_update_incident FOREIGN KEY (incident_id) REFERENCES outage_incidents(id) ON DELETE CASCADE,
    CONSTRAINT fk_outage_update_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_outage_update_comment FOREIGN KEY (comment_id) REFERENCES comments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

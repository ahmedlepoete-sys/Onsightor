-- Personal Analytics schema v1. All timestamps are UTC unix seconds.

CREATE TABLE IF NOT EXISTS websites (
    id            INTEGER PRIMARY KEY,
    name          TEXT NOT NULL,
    domain        TEXT NOT NULL,              -- e.g. example.com (subdomains are accepted too)
    site_id       TEXT NOT NULL UNIQUE,       -- public tracking ID
    api_key_hash  TEXT NOT NULL,              -- sha256 of the server-side API key
    timezone      TEXT NOT NULL DEFAULT 'UTC',
    keep_params   TEXT NOT NULL DEFAULT '',   -- comma list of query params kept in page paths
    created_at    INTEGER NOT NULL,
    last_event_at INTEGER
);

CREATE TABLE IF NOT EXISTS events (
    id              INTEGER PRIMARY KEY,
    website_id      INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,
    event_id        TEXT NOT NULL,            -- random ID from tracker, used for de-duplication
    visitor_id      TEXT NOT NULL,            -- daily-rotating salted hash, never an IP
    session_id      TEXT,
    name            TEXT NOT NULL,            -- 'pageview' or custom event name
    ts              INTEGER NOT NULL,
    hostname        TEXT,
    path            TEXT,
    title           TEXT,
    referrer_domain TEXT,
    channel         TEXT,                     -- direct|search|social|referral|paid|email|ai
    source          TEXT,                     -- friendly source name (Google, ChatGPT, ...)
    utm_source      TEXT, utm_medium TEXT, utm_campaign TEXT, utm_term TEXT, utm_content TEXT,
    country         TEXT,
    city            TEXT,
    device          TEXT,
    browser         TEXT,
    os              TEXT,
    screen_w        INTEGER,
    scroll          INTEGER NOT NULL DEFAULT 0,   -- max scroll depth % (pageviews)
    engaged         INTEGER NOT NULL DEFAULT 0,   -- visible seconds on page (pageviews)
    props           TEXT                          -- JSON
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_events_eid   ON events(website_id, event_id);
CREATE INDEX IF NOT EXISTS ix_events_site_name_ts ON events(website_id, name, ts);
CREATE INDEX IF NOT EXISTS ix_events_site_ts      ON events(website_id, ts);
CREATE INDEX IF NOT EXISTS ix_events_session      ON events(session_id);

CREATE TABLE IF NOT EXISTS sessions (
    id              INTEGER PRIMARY KEY,
    website_id      INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,
    session_id      TEXT NOT NULL UNIQUE,
    visitor_id      TEXT NOT NULL,
    started_at      INTEGER NOT NULL,
    last_activity   INTEGER NOT NULL,
    entry_path      TEXT,
    exit_path       TEXT,
    pageviews       INTEGER NOT NULL DEFAULT 0,
    events          INTEGER NOT NULL DEFAULT 0,  -- custom events (not pageviews)
    duration        INTEGER NOT NULL DEFAULT 0,  -- sum of visible seconds
    channel         TEXT,
    source          TEXT,
    referrer_domain TEXT,
    utm_campaign    TEXT,
    country         TEXT,
    device          TEXT,
    browser         TEXT
);
CREATE INDEX IF NOT EXISTS ix_sessions_site_start ON sessions(website_id, started_at);
CREATE INDEX IF NOT EXISTS ix_sessions_lookup     ON sessions(website_id, visitor_id, last_activity);

CREATE TABLE IF NOT EXISTS salts (
    day  TEXT PRIMARY KEY,       -- YYYY-MM-DD (UTC)
    salt TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS settings (
    setting_key   TEXT PRIMARY KEY,
    setting_value TEXT
);

CREATE TABLE IF NOT EXISTS admin_users (
    id            INTEGER PRIMARY KEY,
    username      TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    created_at    INTEGER NOT NULL
);

-- Generic fixed-window counters for rate limiting (collector, API, login).
CREATE TABLE IF NOT EXISTS rate_limits (
    k      TEXT PRIMARY KEY,
    win    INTEGER NOT NULL,
    n      INTEGER NOT NULL
);

-- NimVor website: upgrade the database to migration 0010 (telemetry: confirmation by the first heartbeat, a short-lived security log).
--
-- For a site that was set up before this version and has no terminal access.
-- Run it ONCE, on the site's own database, with phpMyAdmin (Import, or the SQL tab) or your host's database tool.
-- It adds two columns to `telemetry_installations` (when the first heartbeat confirmed an installation and when the last one came),
-- fills them in from what is already stored, creates the `telemetry_security_log` table (kept 14 days by
-- `php bin/site telemetry:maintain`) and records the migration so `bin/site migrate` skips it.
-- A new site needs none of this: the setup page creates everything. Running it twice stops with an error
-- ("duplicate column name"); that is harmless, nothing is changed by the second attempt.

ALTER TABLE telemetry_installations ADD COLUMN confirmed_at DATETIME NULL AFTER registered_at, ADD COLUMN last_heartbeat_at DATETIME NULL AFTER confirmed_at, ADD KEY telemetry_installations_confirmed (token_confirmed, confirmed_at), ADD KEY telemetry_installations_heartbeat (last_heartbeat_at);

UPDATE telemetry_installations i SET i.last_heartbeat_at = (SELECT MAX(h.received_at) FROM telemetry_heartbeats h WHERE h.installation_id = i.id) WHERE i.token_confirmed = 1;

UPDATE telemetry_installations i SET i.confirmed_at = COALESCE((SELECT MIN(h.received_at) FROM telemetry_heartbeats h WHERE h.installation_id = i.id), i.last_seen) WHERE i.token_confirmed = 1;

CREATE TABLE telemetry_security_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    created_at DATETIME NOT NULL,
    kind VARCHAR(32) NOT NULL,
    endpoint VARCHAR(16) NOT NULL,
    ip VARCHAR(45) NOT NULL,
    uuid_hash CHAR(16) NULL,
    detail VARCHAR(80) NOT NULL DEFAULT '',
    KEY telemetry_security_created (created_at),
    KEY telemetry_security_kind (kind, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO migrations (name, applied_at) VALUES ('0010_telemetry_confirmation', UTC_TIMESTAMP());

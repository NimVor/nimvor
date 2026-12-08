<?php

declare(strict_types=1);

// Telemetry: an installation counts only after its first authenticated heartbeat. This records when that happened and when
// the last heartbeat came, so "confirmed", "active" and "new" no longer depend on a registration or on any other report.
// The security log keeps the few requests that look like abuse (a limit hit, a wrong token, a refused version) for 14 days
// with the sender's address, because that is what an abuse investigation needs; it is never shown publicly and is not
// part of an installation's record.
return [
    'ALTER TABLE telemetry_installations ADD COLUMN confirmed_at DATETIME NULL AFTER registered_at, ADD COLUMN last_heartbeat_at DATETIME NULL AFTER confirmed_at, ADD KEY telemetry_installations_confirmed (token_confirmed, confirmed_at), ADD KEY telemetry_installations_heartbeat (last_heartbeat_at)',
    'UPDATE telemetry_installations i SET i.last_heartbeat_at = (SELECT MAX(h.received_at) FROM telemetry_heartbeats h WHERE h.installation_id = i.id) WHERE i.token_confirmed = 1',
    'UPDATE telemetry_installations i SET i.confirmed_at = COALESCE((SELECT MIN(h.received_at) FROM telemetry_heartbeats h WHERE h.installation_id = i.id), i.last_seen) WHERE i.token_confirmed = 1',
    <<<'SQL'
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL,
];

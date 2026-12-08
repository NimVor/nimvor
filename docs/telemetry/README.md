# NimVor telemetry

Telemetry is **off by default and always optional**. An installation reports only after its administrator turns
it on (Settings → Telemetry in the panel, or the question the installer asks), and can turn it off, unregister
or ask for everything to be deleted at any time. It is never used for licensing, never required for any feature,
and never sent by a build that is not asked to.

This page is the contract between the three parts:

| Part | Where | Does |
|---|---|---|
| Central interface and developer dashboard | `website/` (`/api/v1/telemetry/*`, `/admin/telemetry`) | Validates, stores, aggregates |
| Collector | `agent/` (read-only action `telemetry.collect`) | Reads the OS, hardware and software facts on the server |
| Consent, settings and sender | `panel/` (Settings → Telemetry) | Asks, stores the choice, sends reports, queues retries |

## What is sent (and what never is)

| Report | Content | Rounded / limited by |
|---|---|---|
| Registration | random installation id, NimVor and agent version | |
| Heartbeat (every 24 h) | versions, days since the server booted, install / upgrade / rollback events (kind, from, to, success) | |
| Inventory (every 7 days) | OS name and major version, kernel `major.minor`, architecture, virtualisation type, init system, CPU core count, memory and disk size, and the version and running state of a fixed list of components (nginx, php, mariadb, …) | memory and disk are rounded **up** to a bucket |
| Features (every 7 days) | **how many** of each thing exists (websites, mailboxes, databases, certificates, …), from a fixed list | counts only, never names |
| Health (every 24 h) | number of services and failed services, disk and memory use, updates pending, last backup ok, certificate expiring, failed jobs | percentages rounded down to tens |

**Never sent:** IP address, host name, domain names, website names, user names, e-mail addresses, file paths,
file contents, logs, passwords, keys, tokens, the machine id or MAC address, anything a customer typed. The
installation id is random (made on the server, not derived from anything on it) and stays the same across
upgrades. An installation's record on the central interface holds no address. To limit abuse it counts requests per address in a
cache for an hour (a day for registrations); the address of a request that looks like abuse is kept in a security log for
14 days, readable by the site's administrators only (see *Addresses and abuse*).

Every field has a fixed type and range on the receiving side; text that is not on an allow-list has nowhere to go.

## Choices an administrator has

- **Off** (default): nothing is sent, nothing is queued, no id or token is made. A server with telemetry off is unknown to
  the central interface: it is in no count, not even as inactive.
- **On**: registers, then reports on the schedule above. Settings → Telemetry shows the id, the time of the last report and exactly what the next one contains.
- **Turn off / unregister**: stops the reports; data already sent stays in aggregate counts.
- **Delete my data**: erases everything stored for the installation; only a hash of the id is kept so a late retry cannot register it again.

## Interface (schema version 1)

`POST https://nimvor.com/api/v1/telemetry/{register|heartbeat|inventory|features|health|unregister}`, JSON body of at
most 16 KB. Every body carries `schema` (1), `installation_uuid` (UUID v4) and `event_id` (a fresh UUID per report: a
retry with the same `event_id` is recognised and counted once). All but `register` need
`Authorization: Bearer <token>`; the token is returned once by `register` and only its hash is stored.
`register` can be repeated until the token has been used once (the answer may have been lost); afterwards an id
cannot be taken over (`409`). A registration is refused (`422 unsupported_version`) when it claims a NimVor older than
1.10.0, the first release with a telemetry client.

Answers: `200` ok / `duplicate`, `201` registered, `400 unsupported_schema` (with the list that is supported), `401`
unauthorised (the same for an unknown id and a wrong token), `410` unregistered or deleted, `413`, `415`, `422
invalid_report` (with the field), `429` (with `Retry-After`), `503 busy` (too many registrations are waiting for a first
heartbeat). Limits per installation and hour: register 5, heartbeat 12, health 12, inventory 6, features 6; per address:
600 requests an hour, 10 registrations a day, 30 wrong tokens an hour; 300 registrations an hour overall; at most 5000
registrations waiting for their first heartbeat.

A client queues what it could not send and retries with exponential back-off and jitter; it never blocks the
panel (reports are sent from the background scheduler) and gives up on a report after 7 days.

## Registration and confirmation

1. The administrator turns telemetry on (Settings → Telemetry, or `--telemetry` at install). Only now is an installation id made.
2. The panel registers; the central interface answers with a token, of which it keeps only a hash.
3. The panel sends its first heartbeat with `Authorization: Bearer <token>`.
4. If the token matches, the installation is **confirmed** (`confirmed_at`); later heartbeats set `last_heartbeat_at`.
   Nothing else confirms an installation: not the registration, not a report of another kind, not an invalid heartbeat,
   not a wrong token. Repeating a heartbeat (a lost answer) is recognised by its `event_id` and changes nothing but the time.

The numbers kept apart everywhere (public statistics, the home page, Admin → Telemetry):

| Number | Meaning |
|---|---|
| Confirmed | opted in, registered and sent the first heartbeat, and has not unregistered |
| Active | confirmed, with a heartbeat in the last 30 days |
| Pending | registered, no first heartbeat yet (never public; deleted after 14 days) |
| Telemetry off | unknown to the central interface: in no number |

The public figures are labelled **telemetry-confirmed installations** and are a lower bound, never the number of NimVor
servers. If a pending registration was deleted before its panel sent a heartbeat, the panel is told `401`, makes a new id and
registers again.

## Addresses and abuse

The sender's address is never part of an installation's record and never identifies one. It is used for two things only:
rate limiting (a counter in a cache that expires after an hour, or a day for registrations) and a **security log** of the few
requests that look like abuse: a limit reached, a wrong or guessed token, a version no real panel can have, one id registering
over and over, a malformed request. A log row holds the time, the kind, the endpoint, the address, a 16-character hash of the
installation id and a short note. At most 20 rows per address and hour are written, rows are deleted after 14 days, and only
administrators of the website see them (Admin → Telemetry). It is never shown publicly.

## Retention

Heartbeats 90 days, feature and health snapshots 180 days, the request log (endpoint, answer code, no address)
30 days, the security log (it holds addresses) 14 days, a registration that never sent its first heartbeat (it is not an
installation) 14 days, an installation that has been silent for 400 days. `php bin/site telemetry:maintain` (daily from cron)
applies this, can be run again at any time, prints what it removed and records the summary for Admin → Telemetry. It never
deletes a confirmed installation that went quiet before 400 days.

## Developer dashboard

Administrators of the website only: Admin → Telemetry. Confirmed and active installations, pending registrations (kept apart), registrations expired by the maintenance, heartbeat activity, suspicious activity, versions, systems,
hardware buckets, software and feature adoption, health, install and upgrade success, interface health; filters for
period, version and system; CSV export of every aggregate. Nothing is shown when there is no data ("N/A"), nothing
is estimated, and a single installation's id is never displayed or exportable. Only installations that opted in are
counted, so the numbers are lower bounds.

## The old installer report

Earlier installers sent one anonymous report (`installer/telemetry.sh` → `/api/v1/installs`: version, OS name and
version, CPU type, random id) without asking. That is replaced by the consent question; the interface still accepts
reports from servers installed before. They are stored and counted separately; they are not added to the public numbers, which are telemetry-confirmed installations only.

## Checking from the command line

Over SSH, `sudo nimvor telemetry:status` shows whether telemetry is on, the installation id, whether the installation is registered, the last answer
from the central service, the last problem and each report still waiting (how often it was tried and when it tries next). `sudo nimvor telemetry:send`
sends what is waiting immediately and prints each answer, then the same status. A refused report names the field the service did not accept. Neither
command sends anything while telemetry is off, and neither shows more than the Telemetry page does.


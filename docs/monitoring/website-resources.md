# Website resource monitoring

*Websites → Resource usage* (server-wide ranking) and *Website → Resource usage* (one website) show what
each website uses, from history recorded with the **existing monitoring pass** (`bin/nimvor monitor`).
There is no second collector or daemon: the pass makes one extra agent call, `sites.metrics`.

## What was already there (audit)

| Area | State before this feature |
|---|---|
| Collector | The agent's `monitoring.Collector` keeps server-wide samples in memory; the panel's `MonitoringService::run` stores them in `metric_samples` (server totals only). Nothing per website. |
| cgroups v2 | **Per hosting account**, not per website: `nimvor-<account>.slice` with the plan's CPU, memory, tasks and I/O limits (`agent/internal/limits`). All websites of an account share its slice. Accounts without limits have no slice. `limits.status` already read memory, CPU time, throttled time, memory events and OOM kills. |
| PHP-FPM | One pool per website, named `nimvor-<domain>` (`sites/render.go`). No `pm.status_path`, so no FPM status page. |
| Nginx | One access log per website, `<sites root>/<domain>/logs/access.log`, combined format (no request time). `webreport.site` summarises it on demand. |
| MariaDB | `performance_schema` is not used anywhere in NimVor. |

## What is measured, and how it is attributed

| Metric | Source | Attribution | Notes |
|---|---|---|---|
| CPU (% of one core, CPU seconds) | `/proc/<pid>/stat` of the pool's workers | Exact: the worker's command line is `php-fpm: pool nimvor-<domain>` | **Sampled**: a worker that starts and ends between two samples is not seen (`workers_exited` counts them). Only PHP workers; not cron, SSH or Nginx. |
| Memory now / highest | `/proc/<pid>/smaps_rollup` (PSS; RSS if unreadable) | Same | PSS splits shared pages fairly. "Highest" is the highest *sampled* value. |
| Disk read / write bytes | `/proc/<pid>/io` (`read_bytes`, `write_bytes`) | Same | What reached the block layer, not cached reads. |
| PHP workers | Count of the pool's processes | Same | Not active/idle: see below. |
| Requests, 2xx–5xx, bytes sent | The website's own access log, counted from where the previous pass stopped | Exact (one log per website) | First sight of a log starts at its end: no backfill. Rotation is detected by inode and size. A log that grew by more than 16 MB between passes is skipped to its end and flagged. |
| Account memory, peak, CPU throttling, memory events, OOM kills, tasks, I/O bytes and IOPS | cgroup v2 files of the account's slice | **Per account**, shared by its websites; the page says so when an account has several | Kernel counters, cumulative; the panel stores the interval's difference and ignores a counter that went backwards. `memory.peak` needs Linux 5.19. |

Every column is `NULL` when it was not measured (no PHP workers, no log, first sample after an agent
start). Charts show a gap; the ranking shows a dash. Nothing is zero-filled.

### What is not measured, and why

* **Anything about an account without resource limits that comes from the kernel's cgroup counters** (memory
  against a limit, throttling, kills, processes, IOPS, disk wait): such an account has no slice, so the kernel
  keeps nothing to read. Moving its PHP-FPM into a slice just to count would change how its websites run, so
  NimVor does not; limits come from the hosting plan and NimVor never adds them by itself. The website's own
  PHP-worker CPU, memory and disk bytes, and its log figures, are still recorded.
* **IOPS per website**: `/proc` counts system calls, not disk operations. IOPS are the account's, from its slice.
* **Disk I/O limit exhaustion**: the kernel keeps no counter for `io.max` throttling. What is recorded is *disk
  wait* (cgroup v2 pressure stall information): the share of a pass in which at least one process of the account
  waited for the disk. It is disk contention, which includes waiting because of a disk limit, so it is a
  **warning** (at 20 % or more of a pass), never a fault, and the warning names the account's disk limits when it
  has some. Kernels without PSI show nothing.
* **PHP-FPM busy / idle workers, the request queue, worker-limit faults**, **response times** and **database
  activity** are recorded only while the matching administrator switch is on (below); each is explained on the
  website's page as measured, switched off or not available.

### Database activity per website (opt-in)

*Resource usage → Settings → Database activity per website → Switch on* sets MariaDB's `userstat` through the database
server settings (the agent's checked, applied-at-once, rolled-back path). MariaDB then counts, per database user,
the statements, the time they ran, CPU time and rows read (`information_schema.USER_STATISTICS`; agent action
`db.user_stats`). **Every database user belongs to one website** (`database_users.website_id`), so the figures
are that website's own, which is why this is reliable where attributing by schema is not; a database user that
belongs to no website is not shown. The monitor takes differences between passes (a restart that resets the
counters gives nothing for that pass) and records statements, execution time and rows read; charts show
statements per minute and the average statement time, and the ranking has a *DB queries* column and sort. It
is MariaDB only (MySQL has no per-user statistics): the switch is not offered there.

## Settings, and what is on by default

The fourth tab, **Settings** (administrators), holds the three recorders below (PHP-FPM status, response times,
database activity) and shows the retention. **A new server setup switches all three on** (the setup step
*Website resource monitoring*, after the services start, for the *web* and *full* profiles): a new server has no
websites yet, so nothing existing is changed and every website created later carries the additions. A recorder
that cannot be switched on (no logrotate, MySQL instead of MariaDB, a service that is not running) is reported in
the step's result and left off, never a failed setup. **Servers that are already running keep their current
state**: nothing is switched on by an update, because it edits live pool and Nginx files; switch them on here.

## The four views

*Websites → Resource usage* has four tabs.

* **Accounts**: the same ranking per *account*, the customer who owns the websites (administrators and resellers see
  their customers, a customer sees their own). Each row adds up the account's websites: CPU over the time measured,
  memory (the sum of each website's PHP memory; the "highest" is the sum of each website's highest, which can be
  more than the account used at one moment), disk I/O, requests, traffic, 4xx/5xx and database queries, with the
  account's CPU and memory limits and its slice's memory now where it has limits. Faults are the account's own (the
  slice's, counted once, not once per website) plus those of its websites. An account's page has the same charts
  summed over its websites (with the limit lines), its slice (memory, CPU limit, processes), its websites ranked,
  and its faults and warnings. API: `GET /api/v1/resources/accounts`.
* **Websites** (the ranking): the websites by CPU, memory, disk I/O, requests, traffic, errors, faults and response time over
  1 hour, 4 hours, 24 hours, 7 days or 30 days, from the recorded history.
* **Current usage**: every website's use *right now*, refreshed in the page (5, 10, 30 or 60 seconds; pause;
  refresh now; search; show the top 10/25/50/100/all; at or near a limit only; click a header to sort). It asks
  the agent for a sample of its own (`sites.metrics` with `live: true`, a collector separate from the 5-minute
  monitor's, so the stored history is unaffected); calls within two seconds share one sample, and nothing is
  stored. Columns: the website's PHP workers' CPU, memory and disk I/O, PHP workers (busy needs PHP-FPM status),
  requests per minute, and the account's memory against its limit, IOPS and processes. The status icon is red
  when a limit was hit in the last interval (CPU throttled, memory limit reached, a process killed, all PHP
  workers busy) and amber from 90 % of a limit. The first sample after opening only starts the counters.
* **Faults**: a table of faults (F, a limit actually hit) and warnings (W, 90 % of a limit) per website and
  resource (CPU, memory, killed for lack of memory, processes, PHP workers) for a timeframe, with *only with
  faults* and *only approaching a limit* filters and search. Account events count for each of the account's
  websites (the slice is shared); PHP worker events are the website's own.

A website's own page charts CPU and memory with the account's limit as a **dashed line** (the limit as it is
now, per account) and has a 4-hour view next to 1 hour, 24 hours, 7 days and 30 days. There are no 10- and
30-minute views: history is recorded with each 5-minute monitoring pass, so a 10-minute chart would have two
points; the Current usage tab is the way to watch the last minutes.

## PHP-FPM status (opt-in)

*Resource usage → Settings → PHP-FPM status → Switch on* (administrators) adds one line, `pm.status_path = /nimvor-status`,
to each website's PHP pool (agent actions `sites.fpm_status`, `sites.fpm_status_set`). It is not on by
default because it edits live pool files:

* The new pool file is the old one plus that line (the flag is part of the pool rendering, so a later save of
  the website keeps it); switching it off restores the previous file byte for byte.
* All pools are written in one change set, the configuration of every affected PHP-FPM master is checked with
  `php-fpm -t` before anything is reloaded, and a refusal or failed reload puts every file back. Pools that
  were edited by hand, or have no pool file, are left alone and listed.
* No limit changes. PHP-FPM answers the status request itself, on the pool's FastCGI socket (the agent asks as
  root; Nginx never routes `/nimvor-status`, and no PHP file runs).

With it on, each monitoring pass also records, per website: busy, idle and total workers, requests waiting in the
listen queue, the highest number busy at once since PHP-FPM started, and (as differences against the previous
pass) accepted requests, slow requests and how often the pool wanted more workers than `pm.max_children`
(`max children reached`). Busy workers are the requests being served at once. Counters that went backwards
(PHP-FPM restarted) give no difference. Faults: *PHP-FPM limit reached* (a fault: the limit was actually hit);
warnings: requests waiting for a worker, and busy workers at 90 % of `pm.max_children`. These belong to the
website, not to its account.

## Response times (opt-in)

*Resource usage → Settings → Response times → Switch on* (administrators; agent actions `sites.timing`, `sites.timing_set`)
adds a **second, small log per website**, `<website>/logs/timing.log`, with one line per request,
`<msec> <status> <request_time>` (about 30 bytes, buffered 32 KB / 10 s). Only the monitor reads it. The access
logs and their format, which the statistics and reports read, are not changed. Switching on:

* writes one http-level file, `nimvor-00-timing.conf` (the log format, named so it loads before the websites'
  files), and one logrotate rule, `/etc/logrotate.d/nimvor-timing` (daily or at 20 MB, two old copies,
  `copytruncate`; the monitor reads a shorter file again from its start). It is refused when logrotate is not
  installed, because the logs would grow without bound;
* adds one `access_log … nimvor_rt buffer=32k flush=10s;` line to the Nginx file of every website NimVor wrote,
  unless someone edited that file by hand (then it is left alone and listed);
* checks the whole change with `nginx -t` before reloading Nginx once, and puts every file back if the check or
  the reload fails. Switching off removes the line, the format file and the rule, and restores each website's file
  byte for byte. A website saved later keeps the line.

With it on, each pass records per website the number of timed responses, their total and slowest time, and how
many took over one second and over three. Charts show the average and slowest response (ms) and the share over
one second; the ranking has an *Avg response* column and a *Response time* sort. The first pass after switching
on only notes where each log ends (no backfill). The time is Nginx's `$request_time`: from the first byte of the
request to the last byte sent, including the time a slow client takes to receive the response.

## Faults and warnings

Recorded per account (`site_resource_events`), shown on each of its websites and counted in the ranking.

| Kind | Severity | Condition |
|---|---|---|
| `oom_kill` | fault | `memory.events oom_kill` increased |
| `memory_limit` | fault | `memory.events max` increased (the hard limit was hit) |
| `cpu_throttled` | fault | `cpu.stat nr_throttled` increased |
| `memory_pressure` | warning | `memory.events high` increased (processes slowed from 90 %) without the limit being hit |
| `cpu_near_limit`, `memory_near_limit`, `processes_near_limit` | warning | at least 90 % of the limit, nothing cut off |

Events of one kind within 15 minutes are one event (`occurrences` counts them).

## History and retention

* Raw samples, one per monitoring pass, feed the 1-hour and 24-hour views (`site_metric_samples`,
  `account_metric_samples`); kept `resource_raw_days` (default 3, 1–14).
* Hourly roll-ups feed the 7-day and 30-day views and the ranking (`site_metric_hourly`); rebuilt for the
  current and previous hour on each pass; kept `resource_hourly_days` (default 90, 31–400), as are events.
* The ranking never scans raw samples except for the 1-hour view; dashboards read the roll-ups.
* `resource_monitoring` (Settings → Monitoring) turns collection off.

## Limits

Limits are the existing per-account plan limits (CPU %, memory, processes, disk read/write MB/s). This
feature only **reads** them. It never changes, lowers or adds a limit; a website's PHP process limit stays on
its PHP settings page.

## API

* `GET /api/v1/websites/{id}/resources?range=1h|24h|7d|30d`: latest sample, history points, account points,
  faults and warnings.
* `GET /api/v1/resources/accounts?range=&sort=cpu|memory|io|requests|traffic|errors|faults|database&q=&faults=1&limit=`
* `GET /api/v1/resources/ranking?range=&sort=cpu|memory|io|requests|traffic|errors|faults&q=&faults=1&limit=`
* Permission `websites.view`; only websites the token may see (customers' websites are scoped to their owner).
* Agent action `sites.metrics` (read-only) takes `{"domains": [...]}`.

## Overhead

One agent call per monitoring pass. A pass over 500 PHP-FPM workers of 100 websites took about 9 ms and
2.8 MB of allocations on a 2.3 GHz virtual machine (`go test -bench Collect ./internal/sitemetrics`, fake
`/proc`; real `/proc` reads are of the same order). The agent keeps only the previous sample's counters in
memory. In the panel a pass adds one row per website (about 100 bytes of SQLite) and one roll-up statement.

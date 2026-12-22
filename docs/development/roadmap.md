# Roadmap

NimVor is built phase by phase; each phase must be production-quality before
the next begins. Write operations start only after read-only discovery is
proven on real servers.

| Release | Phases | Scope | Status |
|---------|--------|-------|--------|
| v0.1.0 | 0 | Foundation: repo, docs, license, dev environment | ✅ done |
| — | 1 | Panel: auth, sessions, RBAC, dashboard shell, users, settings, audit, SQLite | ✅ done |
| v0.2.0 | 2 | Agent: systemd service, secure socket, auth, health, CPU/RAM/disk, OS & services | ✅ done |
| v0.3.0 | 3 | Server dashboard connected to the agent | ✅ done |
| v0.4.0 | 4 | Read-only discovery: sites, domains, PHP, FPM, SSL, databases | ✅ done |
| v0.5.0 | 5–7 | Websites with `nginx -t` gate; PHP versions and pools; databases, users, privileges | ✅ done |
| v0.5.0 | 8–10 | Let's Encrypt; secure file manager; log viewer with live tail | ✅ done |
| v0.5.0 | 11–13 | Cron; systemd workers; Git deployment with webhooks | ✅ done |
| v0.5.0 | 14–17 | Redis; encrypted backups with S3 storage; firewall/SSH/Fail2ban with auto-rollback; monitoring and alerts | ✅ done |
| v0.5.0 | 18–19 | Package management; server actions (reboot, updates, hostname, timezone) | ✅ done |
| v0.5.0 | 20–21 | Multi-server over pinned TLS; hosting users, resellers, plans, quotas | ✅ done |
| v0.5.0 | 22–24 | REST API + OpenAPI; plugins; WordPress and Laravel installers | ✅ done |
| v0.5.0 | 25–27 | Production installer, upgrades with rollback, import of existing websites | ✅ done |
| v0.5.0 | 28 | Hardening: two-factor sign-in, `doctor` self-checks, API contract tests | ✅ done |
| v1.0.0 | — | General availability (2026-10-28) | ✅ done |

## Since 1.0.0

Each line is a release series; the [changelog](../../CHANGELOG.md) has every
release.

| Series | Date | What arrived |
|--------|------|--------------|
| 1.1–1.5 | Oct–Nov 2026 | PHP management; PostgreSQL manager; page cache and Brotli; database browsers for PostgreSQL, MySQL/MariaDB and MongoDB; website migration from another server (experimental) |
| 1.6–1.10 | Nov 2026 | Customer panel themes; website protection (traffic limits, IP/browser/URL lists, country rules); dashboard widgets; per-website `php.ini`; tickets; captcha on public forms; opt-in telemetry |
| 2.0–2.5 | Nov 2026 | The public REST API, documented and covering the panel (about 150 endpoints), with API tokens that carry chosen permissions |
| 2.6–2.14 | Nov–Dec 2026 | Richer dashboard, swap management, one-click applications, phpMyAdmin and Adminer sign-in, the website wizard, internet radio hosting |
| 2.15 | Dec 2026 | Multi web server: Apache instead of Nginx with a verified switch and automatic return, Tomcat for Java applications |
| 2.16–2.34 | Dec 2026 | Desktop-machine guards in the installer, wildcard certificates, HTTP/3, resellers and customer features, the application installer, malware scan, uptime checks, login alerts, security score |
| 2.35–2.42 | Dec 2026 | Apache 2.0 licence; the global installation queue; a backup before every update with one-click undo; off-server backups with restore check; bulk website actions; sending reputation |
| 2.43–2.47 | Dec 2026 | Plugins: the store inside the panel, the signed catalog at nimvor.com, the plugin signer, paid-plugin authentication, `.zip`/`.tar` uploads, hand-installed plugin handling |
| 2.48–2.49 | Dec 2026 | Billing-platform server modules (WHASOLS in 2.48.0, WHMCS in 2.48.1), one-time sign-in links through the API, per-account disk and bandwidth usage in the API (2.49.0); plugins now hear the scheduler's backup events |
| Guide | Dec 2026 | [Plugin developer guide](../plugins/development/README.md) with four complete example plugins |

## Next

Not yet proven on real servers, so not claimed as done:

- `sudo nimvor rollback` after a real update, on each supported OS.
- HTTP/3 with the firewall open to UDP 443, from a real browser.
- `certbot renew --dry-run` with the hooks NimVor installs.
- Real off-server backups to S3 and SFTP, including the restore check.
- The nimvor.com plugin store end to end: a developer submits, the maintainer
  signs the catalog, a panel installs and updates from it.
- Restore drill on a new VM, and an independent review of the agent action
  catalogue (`agent/api/openapi.yaml`, `x-nimvor-actions`) and of the panel's
  authorization (`Permissions.php`, owner scoping).

## Later

- More application installers and backup providers.
- Plugin features that do not exist yet and are listed as limits in the
  [plugin guide](../plugins/development/reference.md): a schedule hook,
  migrations and install/uninstall hooks, static assets, a permission check
  for use inside plugin code.

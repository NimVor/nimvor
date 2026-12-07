# Security Policy

## Reporting a vulnerability

Please **do not open a public issue** for security problems. Use GitHub's
private vulnerability reporting ("Security" tab → "Report a vulnerability")
on this repository. Include affected versions, reproduction steps and impact.

We aim to acknowledge reports within 3 working days and to publish a fix or
mitigation within 30 days, coordinating disclosure with the reporter.

## Supported versions

| Version | Supported |
|---|---|
| 2.16.1 | yes — latest release |
| 2.16.0 | no — upgrade with `nimvor update` |
| 2.15.7 | no — upgrade with `nimvor update` |
| 2.15.6 | no — upgrade with `nimvor update` |
| 2.15.5 | no — upgrade with `nimvor update` |
| 2.15.4 | no — upgrade with `nimvor update` |
| 2.15.3 | no — upgrade with `nimvor update` |
| 2.15.2 | no — upgrade with `nimvor update` |
| 2.15.1 | no — upgrade with `nimvor update` |
| 2.15.0 | no — upgrade with `nimvor update` |
| 2.14.0 | no — upgrade with `nimvor update` |
| 2.13.0 | no — upgrade with `nimvor update` |
| 2.12.0 | no — upgrade with `nimvor update` |
| 2.11.0 | no — upgrade with `nimvor update` |
| 2.9.0 | no — upgrade with `nimvor update` |
| 2.8.1 | no — upgrade with `nimvor update` |
| 2.8.0 | no — upgrade with `nimvor update` |
| 2.7.0 | no — upgrade with `nimvor update` |
| 2.6.0 | no — upgrade with `nimvor update` |
| 2.5.1 | no — upgrade with `nimvor update` |
| 2.5.0 | no — upgrade with `nimvor update` |
| 2.4.0 | no — upgrade with `nimvor update` |
| 2.3.0 | no — upgrade with `nimvor update` |
| 2.2.0 | no — upgrade with `nimvor update` |
| 2.1.0 | no — upgrade with `nimvor update` |
| 2.0.1 | no — upgrade with `nimvor update` |
| 2.0.0 | no — upgrade with `nimvor update` |
| 1.10.1 | no — upgrade with `nimvor update` |
| 1.10.0 | no — tagged before its version files were updated; upgrade with `installer/upgrade.sh` |
| 1.9.0 | no — upgrade with `installer/upgrade.sh` |
| 1.8.5 | no — upgrade with `installer/upgrade.sh` |
| 1.8.4 | no — upgrade with `installer/upgrade.sh` |
| 1.8.3 | no — never published; upgrade with `installer/upgrade.sh` |
| 1.8.2 | no — upgrade with `installer/upgrade.sh` |
| 1.8.1 | no — upgrade with `installer/upgrade.sh` |
| 1.8.0 | no — upgrade with `installer/upgrade.sh` |
| 1.7.0 | no — upgrade with `installer/upgrade.sh` |
| 1.6.0 | no — upgrade with `installer/upgrade.sh` |
| 1.5.9 | no — upgrade with `installer/upgrade.sh` |
| 1.5.8 | no — upgrade with `installer/upgrade.sh` |
| 1.5.7 | no — upgrade with `installer/upgrade.sh` |
| 1.5.6 | no — upgrade with `installer/upgrade.sh` |
| 1.5.5 | no — upgrade with `installer/upgrade.sh` |
| 1.5.4 | no — upgrade with `installer/upgrade.sh` |
| 1.5.3 | no — upgrade with `installer/upgrade.sh` |
| 1.5.2 | no — upgrade with `installer/upgrade.sh` |
| 1.5.1 | no — upgrade with `installer/upgrade.sh` |
| 1.5.0 | no — upgrade with `installer/upgrade.sh` |
| 1.4.2 | no — upgrade with `installer/upgrade.sh` |
| 1.4.1 | no — upgrade with `installer/upgrade.sh` |
| 1.4.0 | no — upgrade with `installer/upgrade.sh` |
| 1.3.2 | no — upgrade with `installer/upgrade.sh` |
| 1.3.1 | no — upgrade with `installer/upgrade.sh` |
| 1.3.0 | no — upgrade with `installer/upgrade.sh` |
| 1.2.1 | no — upgrade with `installer/upgrade.sh` |
| 1.2.0 | no — upgrade with `installer/upgrade.sh` |
| 1.1.4 | no — upgrade with `installer/upgrade.sh` |
| 1.1.3 | no — upgrade with `installer/upgrade.sh` |
| 1.1.2 | no — upgrade with `installer/upgrade.sh` |
| 1.1.1 | no — upgrade with `installer/upgrade.sh` |
| 1.1.0 | no — upgrade with `installer/upgrade.sh` |
| 1.0.0 | no — upgrade with `installer/upgrade.sh` |
| 1.0.0-rc1 (release candidate) | no — upgrade with `installer/upgrade.sh` |
| 0.5.0 and older (never released separately) | no — upgrade with `installer/upgrade.sh` |

Only the latest release receives security fixes.

## Scope

In scope: the panel, the agent, the installer, default configuration and
systemd units. Out of scope: vulnerabilities in third-party software NimVor
observes (Nginx, PHP, MariaDB, …) unless NimVor makes them exploitable.

## Trust model

- **Administrators** (and any role with `plugins.manage`, `settings.manage`,
  `security.manage` or `servers.manage`) control the whole server.
- **Operators** run hosting without managing users, settings or security.
  **Viewers** read only.
- **Resellers and customers** see and change only their own websites and
  those websites' resources. Every route checks the role's permission, and
  every resource's owner, on the server. This is covered by the release-gate
  suites in `panel/tests/Security`.
- **Plugins** are fully trusted code inside the panel (see
  [docs/plugins](docs/plugins/README.md)).
- **Website accounts:** cron jobs, workers, deploy hooks and application
  installers run as the website's own account (UID ≥ 1000), never as root.
- **The agent** runs as root and only performs named actions with
  validated parameters. It has no generic command endpoint, and commands
  come from a fixed allowlist.

## Design summary

The security model is documented in [docs/security](docs/security/README.md):
local-only agent socket with token and peer-UID checks (or pinned TLS 1.3
for remote servers), a fixed, reviewed action catalogue with a write gate,
validate-before-reload with automatic rollback, a sandboxed agent in
read-only mode, strict CSP, CSRF protection, throttled logins with optional
two-factor sign-in, and a complete audit log.

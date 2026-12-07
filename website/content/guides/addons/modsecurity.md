---
title: ModSecurity add-on for NimVor
summary: A web application firewall with the OWASP Core Rule Set. NimVor installs the connector in one reversible transaction, starts in detection only, and lets you switch blocking on per website once the events look clean.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9 · Nginx (ModSecurity 3) and Apache (mod_security2)
status: partial
review: The exact connector and rule-set versions NimVor picks depend on the distribution and were taken from the administration guide and the code, not re-run on a live server for this guide; a screenshot of the Server-wide settings dialog and of the Installation tab is still to be added
related: malware-scans, anti-intrusion
---
ModSecurity inspects each web request against rules and can refuse the ones that look like attacks, such as SQL injection, cross-site scripting and scanners. NimVor installs it, loads the OWASP Core Rule Set, and keeps it in detection-only mode until you decide to block.

## Overview

- **Administrators** set it up under **Security → ModSecurity**. A website's owner sees a **Web firewall** page for their own website and may switch it between On, Detection only and Off; vendors, rules and server-wide settings stay with administrators.
- **Detection first.** New installations log what they *would* block. Nothing is refused until you turn **Detection only** off.
- **Per website.** Each website is Off, Detection only, or On (block with HTTP 403). Nothing is filtered for a website until its mode is turned on.
- **Reversible.** Every install and update is a recorded transaction that can be rolled back.

## How NimVor integrates it

- **On Nginx** it uses libmodsecurity 3 with the ModSecurity-Nginx connector. NimVor detects what is installed by what it does (it reads `nginx -V`, the active `load_module` lines, and test-loads the module), whether it came from a package, from source, or was copied by hand. A working connector is left alone.
- **On Apache** the same rule files run in `mod_security2` (the `libapache2-mod-security2` package, or `mod_security` on Red Hat family systems). Per-website mode and removed rules carry over. ModSecurity 2 and 3 can differ on some rules.
- **Rules** are loaded once at the http level (`nimvor-00-modsecurity.conf`) with the engine off. A website's virtual host includes `/etc/nginx/nimvor-modsec/sites/<domain>.conf`, which turns the engine on for that website, removes whole vendors by rule ID range and disables single rules.
- Every change is checked with `nginx -t` and rolled back if Nginx refuses or fails to reload.

## Install

Open **Security → ModSecurity**, then the **Installation** tab. If a package path would replace Nginx itself (for example with nginx.org's Nginx), NimVor builds the connector instead.

:::steps
1. Press **Install ModSecurity**. Choose **How**: the default is "Package when it is compatible, otherwise build from source (recommended)"; the other choice is "Always build from source".
2. If Nginx was not installed from a package, paste the **SHA-256 of Nginx's source** (from nginx.org, for `nginx-<version>.tar.gz`).
3. Press **Install**. It runs as one background job and takes a few minutes; you can close the page.
4. Back on the **Installation** tab press **Install Core Rule Set**. It comes from the distribution's `modsecurity-crs` package or from the pinned release (checksum verified). It starts in **detection only**.
:::

What the installer does, in order:

1. Detects the system, Nginx and any existing connector.
2. Copies `/etc/nginx`, `/etc/modsecurity`, the CRS setup, `/etc/ld.so.conf(.d)`, `/usr/share/nginx/modules` and NimVor's ModSecurity state into a snapshot under `/var/lib/nimvor-agent/transactions/modsec/<id>/snapshot`.
3. Uses the distribution's package when a dry run shows it will not remove or replace Nginx. Otherwise it builds the official connector for the exact installed Nginx, with libmodsecurity from a package or built from a pinned, SHA-256 verified release. The build installs compilers and development packages and runs as a temporary unprivileged account, `nimvor-build`, removed afterwards. Nginx must be built with `--with-compat`. **The Nginx program itself is never installed, replaced or upgraded.**
4. Installs new versioned files under `/usr/local/lib/nimvor/`, checks that the libraries resolve and that Nginx loads the module, then switches the `load_module` line (`modules-enabled/50-nimvor-modsecurity.conf`), runs `nginx -t`, reloads and checks again.
5. If any step fails, everything is rolled back: files restored with owner and mode, new files and added packages removed, previous configuration reloaded. If the agent stops mid-way, the next start rolls the unfinished install back. Running it again is safe.

The **Installation** tab lists every installation and rollback with its sources, versions and errors. **Roll back** undoes the newest installation. Records are kept for the setting "ModSecurity installation backups: keep (days)" under **Settings** (default 30; the one in effect is always kept).

> [!NOTE]
> The page's status bar tells you where you are: "Nginx connector working", "Connector installed, not usable" (with the reason: not loaded, a library missing, built for another Nginx) or "Nginx connector not installed".

## Turn it on, watching first

:::steps
1. Press **Server-wide settings** and switch **ModSecurity on**. Leave **OWASP Core Rule Set** on, **Paranoia level** at "1 — few false positives (recommended)", and **Detection only (do not block yet)** on. Save.
2. On the **Websites** tab press **Edit** next to a website, set **Mode** to **On (block attacks)** (it still only logs while Detection only is on), keep the **Rule vendors** you want, and press **Save and check**.
3. Open **Recent events** after real traffic. Each event shows the time, host, address, request line, result and matched rules. If a rule hits your own application, turn that rule off for that website (from the event, or in **Rules turned off (IDs)**).
4. When the events are quiet, open **Server-wide settings** and turn **Detection only** off. Websites set to On now block with 403.
:::

![The ModSecurity page, Websites tab, in the NimVor panel](/assets/docs/panel-modsec.jpg)

Server-wide settings you can change:

| Setting | Default | Range |
|---|---|---|
| Paranoia level | 1 | 1 to 4 (higher is stricter and more false positives) |
| Inbound anomaly threshold | 5 | 2 to 1000 |
| Outbound anomaly threshold | 4 | 2 to 1000 |
| Custom rules | set in the dialog | on or off |

A request is blocked when the rules it matches add up to the threshold.

## Rule vendors and custom rules

- **Vendors** tab: the OWASP Core Rule Set (rule IDs 900000 to 999999) and your **custom rules** (IDs 10000 to 99999). **Update rules** runs the package update, checks Nginx, and turns the Core Rule Set off if the new rules do not load, so websites keep working. Commercial rule sets need their vendor's licence and are not bundled.
- **Custom rules** tab: **New rule** (with an optional description) or edit the whole list, then **Save and check**. Only rule directives are allowed (`SecRule`, `SecAction`, `SecMarker`, `SecRuleRemove...`, `SecRuleUpdate...`). `exec`, file operators and includes are refused.

## Files and locations

| What | Where |
|---|---|
| Base settings and enabled vendors | `/etc/nginx/nimvor-modsec/main.conf` |
| CRS and custom rules | `/etc/nginx/nimvor-modsec/crs.conf`, `custom.conf` |
| Per-website settings | `/etc/nginx/nimvor-modsec/sites/<domain>.conf` |
| Rules loaded once at http level | `nimvor-00-modsecurity.conf` in the Nginx enabled folder (`/etc/nginx/sites-enabled` on Debian and Ubuntu, `/etc/nginx/conf.d` on RHEL family) |
| Module load line | `modules-enabled/50-nimvor-modsecurity.conf` |
| Audit log (JSON) | `/var/log/nginx/nimvor-modsec-audit.json` |
| Built connector files | `/usr/local/lib/nimvor/nginx-modules/`, `/usr/local/lib/nimvor/modsecurity/<version>/` |
| Rule set from a release | `/usr/local/lib/nimvor/coreruleset/<version>/` |

The audit log records only parts `ABHZ`, so request and response bodies are not stored. The panel's scheduler keeps the log under 50 MiB. The command line has `nimvor modsec:installs` and `nimvor modsec:rollback <id>`.

```bash
$ sudo nginx -t
$ sudo tail -n 5 /var/log/nginx/nimvor-modsec-audit.json
```

## Security notes

- Start in detection only, read the events, then block. This avoids refusing your own visitors.
- Higher paranoia levels catch more but produce more false positives and need tuning.
- It is a second layer after patching, not a replacement for it. Pair it with [malware scans](/addons/malware-scans) and [Anti-Intrusion](/addons/anti-intrusion).

## Troubleshooting

:::faq
### "Connector installed, not usable"
The reason is on the page: module not loaded, a library missing, or built for another Nginx. Use **Install ModSecurity** (or **Upgrade connector**) on the Installation tab; the previous module stays in place until the new one works.

### The install failed
Everything is rolled back and Nginx keeps working. Open the failed row on the **Installation** tab to see the error and the sources.

### My own application triggers rules
Find the event on **Recent events**, then turn that rule off for that website. Keep blocking on for the rest.

### Nginx is not built with `--with-compat`
The connector cannot be built for that Nginx. Use a distribution Nginx build that has it.

### On Apache nothing is filtered
Apache needs `libapache2-mod-security2` (Debian family) or `mod_security` (Red Hat family). Without it a website that uses ModSecurity is reported as losing it.
:::

## Frequently asked questions

:::faq
### Will it block my own visitors?
Not at first: it starts in detection-only mode, so requests are only logged.

### Does it work on Apache too?
Yes. When Apache serves the websites, NimVor uses `mod_security2` with the same rule files and per-website settings.

### Can I switch it off for one website?
Yes. Set that website's mode to Off.

### Does it change Nginx?
Only its configuration, and only with a snapshot and a validation first. The Nginx program is never replaced.
:::

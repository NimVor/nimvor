---
title: Automation and extension in NimVor
summary: Script it or extend it. A REST API with personal access tokens, described by an OpenAPI file.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Read from the panel routes, the OpenAPI file, the token view and docs/api and docs/plugins, not run against a live server; plugin development is only summarised from docs/plugins
related: hosting, server, security
---
NimVor can be scripted and extended three ways: a REST API with personal access tokens, plugins that add pages to the panel, and a command-line tool for administrators on the server.

## Overview

- **REST API** under `/api/v1`, for administrators and resellers. Hosting customers do not have it.
- **Personal access tokens** that act as you, limited to the permissions you choose.
- **OpenAPI description** served by every panel at `/api/v1/openapi.json`, and a rendered reference on the website at [/api-reference](/api-reference).
- **Plugins** for the panel, installed on disk by an administrator.
- **`nimvor` command** for updates, checks and account recovery.

## How NimVor integrates it

The API is part of the panel (PHP), sessionless, and uses the same permissions as the panel. The panel asks the agent for named actions, and changes are written to the audit log. Long operations return a `job_id` you can follow with `GET /api/v1/jobs/{id}`.

## Create an API token

![Your profile, API tokens tab: the create-token form with name, access, expiry and permissions (NimVor panel, version 2.16.1)](/assets/docs/panel-api-tokens.jpg)

:::steps
1. Open your **Profile** from the user menu at the top right and find the **API tokens** card.
2. Under **Create a token** enter a **Name** (for example `billing system`).
3. Choose **Access**: **Read-only (GET requests)** or **Read and write**.
4. Choose **Expires**: in 30 days, in 90 days (the default), in 1 year or never.
5. Under **Permissions** tick what the token may do, in the groups Hosting, Server, Security and Administration, or tick **Everything** (every permission you have, now and in the future). Managing something includes viewing it.
6. Click **Create token** and copy the token now. It starts with `nimvor_` and is shown only once.
:::

A token only ever has permissions its owner holds. A call that needs a permission the token lacks answers `403 scope_missing` and names the permission. The token list shows each token's access, permissions, expiry and last use (time and address), and tokens can be revoked. Changes are written to the audit log.

> [!WARNING]
> A token with **Everything** and **Read and write** can do whatever you can. Prefer narrow permissions, a short expiry, and keep tokens out of source control.

## Call the API

Send the token as a bearer token:

```bash
$ curl -s -H "Authorization: Bearer nimvor_…" https://panel.example.com/api/v1/me
$ curl -s -H "Authorization: Bearer nimvor_…" https://panel.example.com/api/v1/websites
```

Create a website (a token with write access and the website management permission):

```bash
$ curl -s -X POST https://panel.example.com/api/v1/websites \
    -H "Authorization: Bearer nimvor_…" -H "Content-Type: application/json" \
    -d '{"domain": "shop.example.com", "aliases": ["www.shop.example.com"], "kind": "php", "php_version": "8.3"}'
```

`kind` is `php`, `static` or `proxy`; a `proxy` site needs `proxy_pass`. To act on another managed server send the `X-NimVor-Server` header with its id; by default the server the panel runs on is used.

Every response uses `{"success": true, "data": …}`. Errors use `{"success": false, "error": {"code", "message", …}}`, with `reason`, `action` or `fields` where relevant.

- Limit: **120 requests per minute per token**; beyond it the API answers `429 rate_limited`.
- Read-only tokens are refused on requests that change something.
- The API uses no cookies and no CSRF token.

## What it covers

The OpenAPI file groups operations by area: Account, Server, Jobs, Notifications, Websites, SSL, Backups and Backup schedules, Deployments, Subdomains and redirects, Applications, Web protection, ModSecurity, Databases and Database users, Users, Accounts and Plans, DNS zones and DNS records, Email domains, Mailboxes, Email aliases and filters, Mail server, Cron jobs, Workers, FTP and SFTP, Firewall, Website settings, PHP settings, Resources, Services, and Security headers and cache. Each operation names the permission it needs. The full reference is at [/api-reference](/api-reference).

## Plugins

A plugin adds pages, sidebar entries and event listeners to the panel. It is PHP that runs inside the panel process, so it is trusted like an administrator:

- Plugins are installed on disk by an administrator as root, in `/opt/nimvor/plugins/<name>/`, with a `plugin.json` manifest and a `plugin.php`. They cannot be uploaded through the web interface.
- They run only after an administrator enables them under **Administration → Plugins**.
- Files that are group- or world-writable, and symbolic links, are refused.
- A plugin's permissions are named `plugin.<name>.<something>`, appear in role management and are granted to administrators when it is enabled.

> [!WARNING]
> Enabling a plugin is like giving its author administrator access. Install only plugins whose code you have reviewed. The development guide is in the repository: [plugins](/docs/plugins).

## The `nimvor` command

Run on the server as root, with `sudo nimvor <command>`. Commands listed by `nimvor help`:

| Command | What it does |
|---|---|
| `update [--check] [--version X.Y.Z \| --branch NAME]` | Update NimVor, with its database migrations |
| `version` | Print the installed version |
| `doctor` | Check the installation (exit code 1 on failures) |
| `agent:check` | Check the connection to the server agent |
| `migrate` | Apply database migrations and sync roles |
| `schedule:run` | One monitoring and scheduler pass (run every 5 minutes by `nimvor-scheduler.timer`) |
| `discovery:run` | Read the server's state and store a snapshot |
| `cron:sync` | Write every website's cron schedule again |
| `setup:apply --profile=full\|web\|minimal` | Set the server up for a profile (idempotent) |
| `setup:status` | The last server setup and each step's result |
| `user:create <username> <email> [--role=admin\|operator\|viewer]` | Create a panel user |
| `user:password <username>` | Reset a password |
| `user:2fa-reset <username>` | Turn off two-factor sign-in (for a lost phone) |
| `user:verify-ip <username> <ip>` | Let a user sign in from an address without an emailed code |
| `users:count` | Number of panel users |
| `hulk:unblock <ip\|user\|all>` | Remove brute-force protection blocks |
| `hulk:geo-import <file>` | Load the DB-IP country database |
| `modsec:installs`, `modsec:rollback <installation id>` | List and roll back ModSecurity installations |

## Security

- Tokens are for administrators and resellers; a token acts as its owner within the owner's resource scope.
- Give each integration its own token with the smallest permission set and an expiry.
- Revoke a token you no longer use, and check **Last used** for surprises.

## Troubleshooting

:::faq
### 401 unauthorized
The token is missing, mistyped, expired or revoked. Send it as `Authorization: Bearer nimvor_…`.

### 403 scope_missing
The token lacks a permission the call needs; the answer names it. Create a new token with that permission, or tick it when you create the token.

### 403 api_not_available
The API is only for administrators and resellers.

### 429 rate_limited
More than 120 requests in a minute with one token. Slow down or spread the work across tokens.
:::

## Frequently asked questions

:::faq
### Is there an API reference?
Yes, at [/api-reference](/api-reference), generated from the panel's own OpenAPI description, which your panel also serves at `/api/v1/openapi.json`.

### Can customers use the API?
No. Tokens are for administrators and resellers; hosting customers use the panel.

### Can I run it against several servers?
Yes, with the `X-NimVor-Server` header carrying the managed server's id.
:::

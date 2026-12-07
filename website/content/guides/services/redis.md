---
title: Redis with NimVor
summary: Run Redis for caching and queues, give each website its own isolated user, browse keys in the panel and tune memory safely.
updated: 2.16.1
applies: Redis (or Valkey) as provided by your operating system
status: verified
related: memcached, php, mariadb
---
Redis is an in-memory store that applications use for caching, sessions and queues. NimVor installs it on request, lets you set its memory limit and password, creates a separate user for each website so sites cannot read each other's keys, and gives you a key browser.

## Overview

- **Isolation by user:** NimVor can create a Redis ACL user limited to a key prefix, so each website only reaches its own keys.
- **Memory control:** set `maxmemory` and the eviction policy from the panel; they are persisted with `CONFIG REWRITE`.
- **Key browser:** list keys, read and edit them, set TTLs, rename and delete, from the panel.
- **Local only:** Redis serves the server itself. Do not expose it to the network.

## Install and enable

Install **Redis** from **Server → Components** (the web and full setup profiles include it) and start it. The Components page shows whether it runs and starts at boot.

:::tabs
== Ubuntu and Debian
```bash
$ sudo apt install redis-server
$ redis-cli ping
PONG
```
== AlmaLinux, Rocky, RHEL
```bash
$ sudo dnf install redis
$ redis-cli ping
PONG
```
:::

## Configure memory and password

Open **Redis** in the panel. The server information shows the version, memory, clients, the key count and the ACL users.

:::steps
1. Set **maxmemory** (for example `256mb`) and an eviction policy such as `allkeys-lru` for a cache. The change is written with `CONFIG REWRITE`, so it survives a restart.
2. Optionally set a password for the default user. Applications then need it in their connection settings.
3. Save and watch the memory figure.
:::

> [!WARNING]
> Without `maxmemory`, a cache can grow until the server runs out of memory. Always set a limit on a shared server.

## Give a website its own user

Create an ACL user limited to a key prefix for the website, then use that user and prefix in the application (for WordPress object caching or Laravel, for example). Remove the user from the panel when the site is removed.

```bash
$ redis-cli ACL LIST
```

## Browse keys

**Redis → Browser** lists keys by prefix (it scans, it never blocks the server). Open a key to read strings (up to 1 MiB) or collections (up to 500 elements), edit values, set a TTL, rename or delete. **Flush** deletes every key of one database and needs a confirmation.

## Files, service and logs

| What | Path |
|---|---|
| Configuration | `/etc/redis/redis.conf` (also `/etc/redis.conf` or `/etc/valkey/valkey.conf` where used) |
| Service | `redis-server.service` or `redis.service` |

```bash
$ systemctl status redis-server --no-pager
$ redis-cli INFO memory | head
$ redis-cli --scan --pattern 'site1:*' | head
```

## Security and optimisation

- Keep Redis on `127.0.0.1`; never open its port in the [firewall](/services/firewall).
- Use per-website users with key prefixes on shared servers.
- Set `maxmemory` and an eviction policy that matches the use (`allkeys-lru` for caches, `noeviction` for queues).
- Do not use Redis as the only copy of data you cannot lose.

## Troubleshooting

:::faq
### "NOAUTH Authentication required"
A password is set for the default user. Add it to the application's connection settings.

### "OOM command not allowed when used memory > maxmemory"
The limit was reached with `noeviction`. Raise `maxmemory`, change the policy, or flush a cache you can rebuild.

### The application cannot connect
Check `redis-cli ping`, that Redis listens on the address the application uses, and the user and prefix if you use ACLs.

### Memory keeps growing
Look at the key browser for large or never-expiring keys and set TTLs in the application.
:::

## Frequently asked questions

:::faq
### Do websites share one Redis?
They can, safely, with one ACL user and key prefix per website.

### Is Redis or Memcached better?
Redis has more features (persistence, ACLs, data types); Memcached is a simple cache. See [Memcached](/services/memcached).

### Can I remove Redis?
Yes, from **Server → Components**, after a plan. Applications using it fall back or fail until reconfigured.
:::

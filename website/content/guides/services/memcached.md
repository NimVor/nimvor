---
title: Memcached with NimVor
summary: Install Memcached, set its memory and listen addresses safely, read hit ratio and evictions, flush the cache, and connect a PHP application.
updated: 2.16.1
applies: Memcached as provided by Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: verified
related: redis, php, firewall
---
Memcached is a small in-memory cache. Applications store pieces of data in it (rendered pages, query results, sessions) under a key, and read them back much faster than from a database. NimVor installs the package, shows its statistics, changes its memory limit and flushes it, all from one page.

## Overview

- **Cache only:** Memcached keeps keys and values in memory. Nothing is saved to disk, so the cache is empty after every restart.
- **No password:** Memcached has no authentication. NimVor therefore accepts only loopback listen addresses (`127.0.0.1`, `::1`, `localhost`).
- **Shared:** one Memcached serves every website on the server. There is no per-site separation, so each application should use its own key prefix.
- **Statistics in the panel:** memory in use, items, hit ratio, evictions and connections.

## How NimVor integrates it

The panel never touches Memcached directly. It asks the agent for a few named actions: `memcached.status` (installed? running? settings and statistics), `memcached.configure` and `memcached.flush`. Installing goes through the normal package installer, and restarting through the normal service control.

The configuration file belongs to the Memcached package. NimVor edits it only after you tick a confirmation box. It changes just three things (memory, connection limit and listen addresses), leaves every other line as it was, keeps a backup, restarts Memcached and checks that it answers. If it does not come back, the previous file is restored and Memcached is started again with it.

## Install and enable

![The Memcached page before it is installed (NimVor panel, version 2.16.1)](/assets/docs/panel-memcached.jpg)

The **web** and **full** setup profiles include Memcached. You can also install it later:

:::steps
1. Open **Memcached** in the side menu (the **Hosting** section). If it is not installed, the page says so.
2. Click **Install Memcached**. A background job runs the package installation and you can follow its log.
3. When it finishes, reload the page. The status badge shows **running**.
:::

**Server → Components** also lists Memcached with its service state.

:::tabs
== Ubuntu and Debian
```bash
$ sudo apt install memcached
$ systemctl is-active memcached
active
```
== AlmaLinux, Rocky, RHEL
```bash
$ sudo dnf install memcached
$ systemctl is-active memcached
active
```
:::

> [!NOTE]
> PHP websites also need the `memcached` PHP extension (listed as "Memcached client" among the PHP extensions). Enable it for the PHP version the site uses.

## The Memcached page

The **Memcached** page has two tabs.

**Overview** shows the status badge and these values:

| Value | Meaning |
|---|---|
| Memory | Bytes in use compared with the configured limit, as a progress bar. The bar turns amber above 90 percent. |
| Version, Uptime | The running version and how long it has been up. |
| Items | How many keys are stored now. |
| Hit ratio | Hits divided by hits plus misses, with the raw counts. |
| Evictions | Items removed to make room. A number that keeps growing means the cache is too small. |
| Connections | Current connections out of the configured maximum. |
| Listening on | The addresses and port (11211 by default). |

The **Settings** and **Restart** buttons appear if you may manage services.

**Danger zone** holds **Flush all**. Type `flush` in the box first; every cached item is removed at once. Applications fill the cache again on their next miss.

## Change memory, connections and listen addresses

:::steps
1. Open **Memcached** and click **Settings**.
2. Set **Memory (MB)** (16 to 262144) and **Max. connections** (16 to 65536).
3. Leave **Listen addresses** on loopback. One to four addresses are accepted, separated by spaces or commas.
4. Tick the confirmation that NimVor may edit the package's configuration file.
5. Click **Save and restart**.
:::

> [!WARNING]
> Memcached restarts and loses everything it held. Pick a quiet moment for busy sites, and size the memory so the database and PHP keep enough for themselves.

NimVor writes these lines, in the format of your system family (the values are examples):

```ini
# file: /etc/memcached.conf  (Ubuntu and Debian)
-m 128
-c 1024
-l 127.0.0.1
```

```ini
# file: /etc/sysconfig/memcached  (AlmaLinux, Rocky, RHEL)
CACHESIZE="128"
MAXCONN="1024"
OPTIONS="-l 127.0.0.1"
```

## Connect an application

**Websites → (site) → Memcached** gives the connection details for the site: host `127.0.0.1`, the port, and "None (local connections only)" for authentication. If Memcached is not installed, the page tells the customer to ask the administrator.

A quick test in PHP, which is also shown on that page:

```php
$m = new Memcached();
$m->addServer('127.0.0.1', 11211);
$m->set('hello', 'world', 60);
echo $m->get('hello');
```

Because the cache is shared, use a key prefix of your own, for example the domain name, so one site cannot overwrite another's keys.

## Where the files are

| What | Ubuntu and Debian | AlmaLinux, Rocky, RHEL |
|---|---|---|
| Configuration | `/etc/memcached.conf` | `/etc/sysconfig/memcached` |
| Service | `memcached.service` | `memcached.service` |
| Default port | 11211 | 11211 |
| NimVor's backups of the file | `/var/lib/nimvor-agent/config-backups` | `/var/lib/nimvor-agent/config-backups` |

## Service management and logs

Start, stop, restart and enable at boot from **Server → Services**, or use the **Restart** button on the Memcached page. From a terminal:

```bash
$ systemctl status memcached --no-pager
$ journalctl -u memcached -n 50 --no-pager
```

## Security

- Never open port 11211 in the [firewall](/services/firewall). Memcached has no password, and an exposed instance can be read, changed or abused by anyone.
- Keep the listen address on loopback. NimVor refuses any other address.
- Do not store anything in Memcached that you cannot rebuild.
- Do not put secrets in cached values on a shared server: every site on it can read every key.

## Troubleshooting

:::faq
### The page says "Memcached is not answering"
The service may be stopped or still starting. Check `systemctl status memcached`, press **Restart**, and read the journal lines for an error such as a port already in use or an invalid option in the configuration file.

### Saving settings says Memcached did not start with the new settings
NimVor restored the previous file and started Memcached again, so nothing is lost. The message includes the reason. Common causes are an address the server does not have, or a manual edit of the file that Memcached cannot parse.

### Saving is refused because of a non-loopback address
Only `127.0.0.1`, `::1` and `localhost` are accepted. This is deliberate, because Memcached has no authentication.

### Evictions keep growing
The cache is smaller than the data you put in it. Raise **Memory (MB)**, or cache less.

### PHP says "Class Memcached not found"
The PHP extension is missing for that site's PHP version. Enable it on the PHP pages and try again.
:::

## Frequently asked questions

:::faq
### Is Memcached or Redis better?
Redis offers persistence, ACL users per website and more data types. Memcached is simpler and shared by all sites. See [Redis](/services/redis).

### Is it exposed to the network?
Not by default and not through the panel: only loopback addresses can be set. Do not add a firewall rule for it.

### Does the cache survive a restart?
No. Memcached keeps everything in memory only.

### Can I remove Memcached?
Yes, from **Server → Components**, after the plan it shows. Applications that depend on it must be switched to another cache first.
:::

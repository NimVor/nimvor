---
title: Internet radio in NimVor
summary: Icecast and SHOUTcast servers for your customers' stations, with a player they can put on their site. Install Icecast or SHOUTcast from the panel and run one radio server per website account, each as its own system service with its own port from 8100 to 8998.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Read from the panel views, the agent's streammgr package and docs/administration, not run against a live server; the SHOUTcast download was not tried; how many streams one account may create is set by the customer's plan and was not checked per plan; there is no screenshot of the Streaming or Radio pages in the capture set
related: hosting, monitoring, security
---
NimVor can run internet radio servers for your hosting customers. Each station is one Icecast or SHOUTcast server running as that customer's website account, on its own port, with a public player and an embed code for their site. Administrators manage all streams under **Streaming**; customers see only their own under **Radio**.

## Overview

- **Two server types:** Icecast (open source, from your distribution) and SHOUTcast DNAS (proprietary, downloaded from the publisher after you accept its licence).
- **One service per station:** each stream is its own systemd service running as the website account, so it can read and write nothing that account cannot.
- **Its own port:** from 8100 to 8998. NimVor opens the port in the firewall when the stream is created and closes it when it is deleted.
- **Statistics:** listeners, traffic and history are read from the streaming servers themselves; a figure a server does not report is shown as **Unavailable**, never invented.
- **Player and embed code** for each station, and plans that decide what a customer may do with their streams.

## How NimVor integrates it

The agent writes each stream's configuration in `/etc/nimvor-streams` (root-owned and readable by the account only, because it holds the passwords), keeps its data and logs in `/var/lib/nimvor-streams/<id>`, and runs it as `nimvor-stream-<id>.service` with the sandbox settings NimVor uses for its other per-account services (no new privileges, private `/tmp`, read-only system, write access to its own folder only), inside the account's resource-limit slice. SHOUTcast's program is unpacked into `/opt/nimvor-shoutcast`. When the panel itself is served by Nginx over HTTPS, listeners and the player reach a stream through the panel's address, because a browser blocks audio from `http://host:8100` on an HTTPS page; the Nginx locations live in `/etc/nginx/nimvor-streams.d`.

## Install a streaming server

![The Radio streaming page: SHOUTcast not installed, Icecast installed (NimVor panel, version 2.16.1)](/assets/docs/panel-streaming.jpg)

:::steps
1. Open **Streaming** in the sidebar (administrators).
2. Choose the **Icecast** tab and click **Install Icecast**, or the **SHOUTcast** tab, tick the licence box and click **Install SHOUTcast Server**.
3. Wait for the job to finish; the server's card shows **installed**.
:::

Icecast is installed from your distribution's packages (on AlmaLinux and Rocky Linux from EPEL). SHOUTcast DNAS is not open source: NimVor downloads it from shoutcast.com over HTTPS, refuses any other host, and unpacks only the server program. The licence checkbox reads that you accept its terms.

## Create a stream

A stream runs as a website's account, so create the website first.

:::steps
1. On **Streaming**, open **Create service** and choose **SHOUTcast stream** or **Icecast stream**.
2. Pick the **Customer account** and give the **Station name**.
3. Set **Max listeners** (default 100), **Format** (MP3 or AAC; Icecast also offers Ogg and Opus), **Bitrate (kbps)** (default 128) and the **Mount**.
4. Click **Create stream**.
:::

NimVor picks a free port, generates the broadcaster (source) and administration passwords, writes the configuration and service, starts it and opens the port in the firewall. If you hold a provider firewall in front of the server, it must allow the port too.

Customers who are allowed to create streams use **Radio → Create a stream** with **Server**, **Account**, **Station name**, **Max listeners**, **Format**, **Bitrate (kbps)** and an optional **Own domain**. A domain of their own needs an A record pointing at the server; until it does, the server's host name is used and the page says so.

## Manage streams

The **All services** tab shows cards for radio services, SHOUTcast and Icecast services, broadcasting now, listeners now and traffic this month, and a table of every stream (station, customer, server type, host, port, mount, format, bitrate, listeners, traffic, status) that can be searched, sorted and filtered. Per stream:

- **Details** opens the stream's page; **Start** and **Stop** (stop asks for confirmation and disconnects listeners).
- The three-dots menu has **Restart**, **Show passwords** (each view is recorded in the audit log), new passwords (the broadcaster is disconnected until it uses them), **Open port again** (repeats the firewall rule if it was removed or the firewall was installed later), and delete (removes configuration and logs, disconnects listeners and closes the firewall port).
- **Start all** and **Stop all** on each server card act on every stream of that type.

Deleting a website does not delete its streams; remove them here.

## A station's page

Customers open **Radio** and choose a stream. Its page shows the listeners now, the traffic of the month and a 24-hour listener chart, and has these tabs:

- **Player and embed:** **Title**, an optional **Station logo** (an https address of an image), **Theme**, **Width** and **Height (px)**, a **Preview** and the **Embed code** to paste into a site. The player never starts by itself, because browsers block sound that starts without a click.
- **Settings:** **Station name**, **Audio format** and **Bitrate (kbps)** describe what the broadcasting software sends; saving restarts the stream, which briefly disconnects the broadcaster and listeners. Administrators also see **Server settings**: **Maximum listeners**, **Own domain**, **Port** and **Extra mountpoints** (up to 4, separated by commas, for Icecast).
- **Log:** the last lines of the stream server's own log; listener addresses are never part of it.

The page also lists the connection details and the DNS and firewall requirements. Embedding and the preview need the panel to be served by Nginx over HTTPS.

## Plans, limits and alerts

A hosting plan decides what customers may do: see their own streams, start and stop them, change settings, create and delete streams, see connection details and the source password, and change player settings. The plan limits are **Radio: streams**, **Radio: listeners per stream** and **Radio: monthly traffic (MB)** (0 means unlimited). The limit warns; it does not stop streams. Notifications are raised when traffic reaches 80% and 100% of the monthly limit (once a month), when a stream's service stops and when its broadcaster disconnects (at most once an hour per stream).

## Where the files are

| What | Path |
|---|---|
| Stream configuration | `/etc/nimvor-streams` |
| Stream data and logs | `/var/lib/nimvor-streams/<id>` |
| Systemd unit | `nimvor-stream-<id>.service` |
| SHOUTcast program | `/opt/nimvor-shoutcast` |
| Nginx locations for streams | `/etc/nginx/nimvor-streams.d` |

```bash
$ systemctl status nimvor-stream-<id>.service --no-pager
$ journalctl -u nimvor-stream-<id>.service -n 50 --no-pager
```

## Security

- Each stream runs as the customer's own account in a sandbox, not as root.
- Passwords are shown only on request, and every view is audited. The administration password stays with the administrator.
- Give broadcasters the source password only; rotate it with new passwords if it leaks.

## Troubleshooting

:::faq
### A listener cannot connect from outside
Check that the port is open in the server's firewall (**Open port again**) and in any firewall at your hosting provider.

### The station shows "Unavailable" for listeners
The streaming server does not report that figure, or the stream is stopped. Nothing is estimated.

### The player or embed does not work
The preview and embed code need the panel to be served by Nginx over HTTPS. Without it, listeners can still connect directly to `http://<server>:PORT/<mount>`.

### My own domain is not used
Its A record must point to this server. Until it does, the server's host name is given out and the stream's page explains the difference.
:::

## Frequently asked questions

:::faq
### Which servers?
Icecast and SHOUTcast.

### Can each station have its own domain?
Yes, a domain or subdomain of one of the customer's own websites, once its DNS points to the server.

### Does a stream stop when traffic is used up?
No. At 80% and 100% of the plan's monthly traffic a notification is raised; streams keep running.

### Are streams removed when a website is deleted?
No. Remove them from **Streaming** yourself.
:::

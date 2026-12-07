---
title: SHOUTcast with NimVor
summary: Install the proprietary SHOUTcast DNAS server from its publisher after accepting its licence, then run each stream as its own service with its own ports and firewall rule.
updated: 2.16.1
applies: Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9 (64-bit Linux; the program is downloaded, not packaged)
status: partial
review: The download from shoutcast.com could not be tried from the development environment (the project documentation says so), so the install step is unverified on a live network; a capture of a running SHOUTcast stream is still to be added
related: icecast, firewall, dns
---
SHOUTcast DNAS is a proprietary streaming server that many broadcasters and directories already use. NimVor does not ship it and no distribution packages it. If you choose it, NimVor downloads the server program from its publisher, after you accept the licence, and manages one server per stream.

If you have no reason to use SHOUTcast, [Icecast](/services/icecast) is open source and installs from your distribution.

## Overview

- **Downloaded on request.** The **Install SHOUTcast Server** button fetches the program. Nothing is downloaded until you tick the licence box.
- **One service per stream.** Each stream is its own systemd unit, `nimvor-stream-<id>.service`, with an id like `sc-1a2b3c4d`, running as the website account that owns it.
- **Two ports per stream.** SHOUTcast uses the stream's port and the next one, so every stream reserves a pair from the range 8100 to 8998.
- **Formats.** MP3 and AAC only.

## Install SHOUTcast

![The Radio streaming page: SHOUTcast not installed, Icecast installed (NimVor panel, version 2.16.1)](/assets/docs/panel-streaming.jpg)

:::steps
1. Open **Hosting → Streaming** and choose the **SHOUTcast Server** tab.
2. Tick the box that says SHOUTcast DNAS is proprietary software, that NimVor downloads it from shoutcast.com and that you accept its licence terms. Without it the button is refused with "Confirm that you accept the SHOUTcast licence."
3. Press **Install SHOUTcast Server**. The panel shows the SHA-256 of the installed program.
:::

What the agent does:

- Downloads `https://download.nullsoft.com/shoutcast/tools/sc_serv2_linux_x64-latest.tar.gz`. Only HTTPS and the hosts `download.nullsoft.com`, `www.shoutcast.com` and `shoutcast.com` are accepted, redirects included.
- Limits the download to 64 MiB, and unpacks only the file named `sc_serv` from the archive, ignoring everything else in it.
- Writes it to `/opt/nimvor-shoutcast/sc_serv` (mode 0755, owned by root) and records the SHA-256, because no checksum is published to compare with.
- Changes nothing if the download or the archive is not what it expects.

> [!NOTE]
> The server needs to reach `download.nullsoft.com` over HTTPS during the install. If your server restricts outgoing connections, allow it for the install.

## Create a stream

:::steps
1. On **Hosting → Streaming**, open the **SHOUTcast Server** tab. A stream runs as a website's account, so create the website first.
2. Under **New SHOUTcast stream** choose the **Customer account**, type a **Station name**, and set **Max listeners** (1 to 10000, default 100), **Format** (MP3 or AAC) and **Bitrate (kbps)** (0 to 512, default 128).
3. Press **Create stream**. NimVor picks a free port pair, writes the configuration and unit, starts the service, checks that it stays running and opens the ports in the firewall.
4. Open the stream's **Details** and copy the server, port and **source password** into your broadcasting software.
:::

SHOUTcast has no mount choice in the panel; the stream path is fixed at `/stream`. The format and bitrate describe what the broadcaster sends and are not enforced by the server.

Customers with the plan feature can create their own streams on **Hosting → Radio**; the plan limits the number of streams and the listeners per stream.

## What NimVor writes

| What | Path |
|---|---|
| Server program | `/opt/nimvor-shoutcast/sc_serv` |
| Stream configuration | `/etc/nimvor-streams/<id>.conf` (root-owned, readable by the account's group) |
| Service unit | `nimvor-stream-<id>.service` |
| Stream folder and logs | `/var/lib/nimvor-streams/<id>/` with `sc_serv.log`, `sc_w3c.log`, `sc_serv.ban`, `sc_serv.rip` |
| Stream list and passwords | `streams.json` in the agent's state folder (mode 0600) |

The generated configuration is short. It begins with a comment that it is managed by NimVor, and changes you make by hand are overwritten:

```ini
# file: /etc/nimvor-streams/sc-1a2b3c4d.conf
; Managed by NimVor. Do not edit: changes are overwritten.
portbase=8100
password=<source password>
adminpassword=<administration password>
maxuser=100
logfile=/var/lib/nimvor-streams/sc-1a2b3c4d/sc_serv.log
publicserver=never
streamid_1=1
streampath_1=/stream
```

The unit runs `/opt/nimvor-shoutcast/sc_serv /etc/nimvor-streams/<id>.conf` as the account, with `NoNewPrivileges`, private `/tmp`, `ProtectSystem=full`, `ProtectHome=yes` and write access only to the stream's folder. `publicserver=never` keeps the station out of public directories.

## Ports, firewall and HTTPS

A stream on port 8100 needs 8100 and 8101. NimVor opens `8100:8101` in the [firewall](/services/firewall) when the stream is created and closes it when it is deleted, and removes only its own rule. **Open port again** in the stream's menu repeats the rule. Your provider's firewall must allow both ports as well.

When the panel is served by Nginx, players use the HTTPS address `https://<panel host>/radio/<token>`, which Nginx forwards to the stream; otherwise listeners connect to `http://<server>:<port>/stream` directly and the embeddable player cannot play the stream. See [Icecast](/services/icecast) for the details of the proxy, which is the same for both.

## Management, logs and statistics

Start, stop and restart from **Hosting → Streaming** (row buttons and menu, or **Start all** and **Stop all** on the SHOUTcast card). **Show passwords** and **New passwords** are in the row menu; each view is audited.

```bash
$ systemctl status nimvor-stream-sc-1a2b3c4d --no-pager
$ tail -n 50 /var/lib/nimvor-streams/sc-1a2b3c4d/sc_serv.log
```

The stream's page has **Show the log** under **Server log** for the last lines of `sc_serv.log`. Listeners and traffic are read from the running server; where it does not report a figure the panel shows "Unavailable" instead of inventing one.

## Troubleshooting

:::faq
### The install says SHOUTcast could not be downloaded
Nothing was changed. Check that the server can reach `download.nullsoft.com` over HTTPS and try again.

### "SHOUTcast is not installed. Install it first."
Create a stream only after the install on the **SHOUTcast Server** tab has succeeded.

### The stream shows "no source"
The server runs but no broadcaster is connected. Check the server, port and source password in your encoder.

### A stream was created but stopped again
The panel reports what the service logged and does not leave the stream behind. Check `journalctl -u nimvor-stream-<id>`.
:::

## Frequently asked questions

:::faq
### Is SHOUTcast included in NimVor?
No. NimVor manages the server where you install it; the software comes from its publisher under its own licence.

### Which version do I get?
Whatever the publisher offers at the "latest" download address when you install it.

### Can I choose Ogg or Opus?
Not with SHOUTcast. Use [Icecast](/services/icecast) for those formats.
:::

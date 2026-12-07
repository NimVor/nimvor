---
title: Icecast with NimVor
summary: Run internet-radio streams with Icecast, one isolated service per website account, with its own port, passwords, firewall rule, player and listener statistics.
updated: 2.16.1
applies: Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9 (Icecast from the distribution packages; EPEL on the RHEL family)
status: partial
review: The Radio streaming page is shown; a capture of a running stream's page is still to be added; the file paths, ports, unit settings and menu labels were checked against the code, but a live end-to-end run (installing the package, connecting a broadcaster) was not repeated for this guide
related: shoutcast, firewall, dns, nginx
---
Icecast is an open-source streaming server for internet radio. A broadcaster sends audio to it, and listeners tune in with a player or a browser. NimVor installs Icecast from your distribution, then creates one separate Icecast server for each stream, running as the website account that owns it.

## Overview

- **One service per stream.** A stream is its own systemd unit, `nimvor-stream-<id>.service`, where the id looks like `ic-1a2b3c4d`. It is not one shared Icecast with many mounts for all customers.
- **Runs as the account.** The unit runs as the website's system user, with the sandbox NimVor uses for other per-account services (`NoNewPrivileges`, private `/tmp`, `ProtectSystem=full`, `ProtectHome`, write access only to the stream's own folder) and inside the account's resource-limit slice if it has one.
- **Own port and passwords.** Each stream gets a port from 8100 to 8998 and its own generated source and administration passwords.
- **Player and statistics.** The panel reads the listener count and bytes sent from the server itself and offers a public player with embed code.

## How NimVor integrates it

The panel never runs commands. It asks the agent for named actions such as `streams.create`, `streams.update`, `streams.logs` and `streams.secrets`. The agent writes the files, installs the unit, starts it and checks that it stays running; if the new server starts and stops again, the change is rolled back and you see what the service logged.

Two pages use this:

- **Hosting → Streaming** is for administrators: install the server software, create streams for any account, start and stop them.
- **Hosting → Radio** is for customers: they see only the streams of their own accounts, within what their plan allows.

## Install Icecast

![The Radio streaming page: SHOUTcast not installed, Icecast installed (NimVor panel, version 2.16.1)](/assets/docs/panel-streaming.jpg)

Open **Hosting → Streaming** and the **Icecast Server** tab. If it is not installed, press **Install Icecast**. NimVor installs the `icecast2` package as a background job. On AlmaLinux, Rocky Linux and RHEL the package is called `icecast` and comes from EPEL.

```bash
# What the panel does for you, shown for reference
$ sudo apt install icecast2          # Ubuntu, Debian
$ sudo dnf install icecast           # AlmaLinux, Rocky, RHEL (EPEL enabled)
```

> [!NOTE]
> The package's own `icecast2` service is not what NimVor uses. Each stream has its own unit. You do not need to enable or edit the package's default configuration.

## Create a stream

:::steps
1. Open **Hosting → Streaming** and choose the **Icecast Server** tab. A stream runs as a website's account, so create the website first.
2. Under **New Icecast stream** choose the **Customer account** and type a **Station name** (1 to 60 characters, without `<`, `>`, `&` or quotes).
3. Set **Max listeners** (1 to 10000, default 100), the **Format** (MP3, AAC, Ogg or Opus), the **Bitrate (kbps)** (0 to 512, default 128) and the **Mount**, a path such as `/live` (lowercase letters, digits, `.`, `_`, `-`, up to 40 characters; `/live` if left empty).
4. Press **Create stream**. NimVor picks a free port, writes the files, starts the service and opens the port in the firewall.
5. Open the stream's **Details** and use **Connect your broadcasting software** to copy the server, port, mount and password into your encoder.
:::

The format and bitrate describe what your broadcaster sends. Icecast takes whatever arrives; NimVor shows these values to listeners and uses them in the player but does not enforce them.

A customer can create a stream from **Hosting → Radio → Create a stream** if the plan allows it. The plan also limits the number of streams and how many listeners one stream may allow.

## Settings of a stream

On a stream's page (**Hosting → Radio**, then the station):

- **Stream settings** (customer): **Station name**, **Audio format**, **Bitrate (kbps)**.
- **Server settings** (administrator): **Maximum listeners**, **Main mountpoint**, **Own domain**, **Port** (8100 to 8998), and **Extra mountpoints** (up to four, separated by commas). Each extra mountpoint is a separate stream a broadcaster can feed, with the same listener limit; extra mountpoints have no HTTPS address and no player.
- **Player settings**: title, logo address (an `https` image), theme, width and height, and the **Embed code** to copy.
- **Show the source password** reveals the broadcaster password; every reveal is recorded in the audit log.

Saving a change rewrites the configuration and restarts the stream. If the restart fails, the previous settings are put back.

### Own domain

You can give a stream its own host name, such as `radio.example.com`. NimVor only uses it in the connection details when it points at this server. Create the record yourself in [DNS](/services/dns), or at your DNS provider, and wait for it to propagate.

## What NimVor writes

| What | Path |
|---|---|
| Stream configuration | `/etc/nimvor-streams/<id>.xml` (root-owned, readable by the account's group, mode 0640) |
| Service unit | `nimvor-stream-<id>.service` in the systemd unit directory |
| Stream folder | `/var/lib/nimvor-streams/<id>/` |
| Logs | `/var/lib/nimvor-streams/<id>/logs/error.log` and `access.log` |
| Stream list and passwords | `streams.json` in the agent's state folder (mode 0600) |
| HTTPS proxy snippet | `/etc/nginx/nimvor-streams.d/streams.conf` |
| Icecast program | `/usr/bin/icecast2` (Debian family) or `/usr/bin/icecast` (RHEL family) |

The configuration file starts with a comment saying it is managed by NimVor. Do not edit it: changes are overwritten the next time you save the stream. Here is the shape of a generated file, with the passwords left out:

```xml
# file: /etc/nimvor-streams/ic-1a2b3c4d.xml
<!-- Managed by NimVor. Do not edit: changes are overwritten. -->
<icecast>
  <limits>
    <clients>100</clients>
    <sources>2</sources>
  </limits>
  <hostname>radio.example.com</hostname>
  <listen-socket>
    <port>8100</port>
  </listen-socket>
  <mount type="normal">
    <mount-name>/live</mount-name>
    <max-listeners>100</max-listeners>
    <stream-name>My radio</stream-name>
    <public>0</public>
  </mount>
  <security>
    <chroot>0</chroot>
  </security>
</icecast>
```

Streams are not listed in public directories (`<public>0</public>`).

## Listeners and HTTPS

A browser on an HTTPS page will not play audio from plain `http://host:8100`. When the panel itself is served by Nginx, NimVor adds one location per stream to `/etc/nginx/nimvor-streams.d/streams.conf`, which the panel's Nginx site includes. The player then uses `https://<panel host>/radio/<token>`, forwarded to the stream's loopback port with buffering off. NimVor tests the Nginx configuration before it reloads, and puts the old files back if the test fails.

If the panel is not served by Nginx (for example it was installed with `--public-https`), streams have no HTTPS address and the embeddable player cannot play them. Players can still connect to `http://<server>:<port><mount>`.

## Firewall

The stream's port is opened when the stream is created and closed when it is deleted. Only the rule NimVor made for that stream is ever removed. If the rule was removed by hand, or the [firewall](/services/firewall) was installed later, use **Open port again** in the stream's menu on **Hosting → Streaming**. A firewall at your hosting provider must allow the port as well.

## Service management and logs

Start, stop and restart a stream with **Start**, **Stop** and the **Restart** item of the row menu on **Hosting → Streaming**, or with **Start all** and **Stop all** on the Icecast card. **Show passwords** and **New passwords** are in the same menu; new passwords disconnect the broadcaster until it uses them. **Delete** removes the stream's configuration, logs, firewall rule and listeners.

On the server:

```bash
$ systemctl status nimvor-stream-ic-1a2b3c4d --no-pager
$ journalctl -u nimvor-stream-ic-1a2b3c4d -n 50 --no-pager
$ tail -n 50 /var/lib/nimvor-streams/ic-1a2b3c4d/logs/error.log
```

On the stream's page, **Server log** has **Show the log** for the last lines of `error.log`. Listener addresses (the access log) are never shown there.

## Security

- Passwords are random, stored only in the agent's state folder, and shown only on request; each view is audited.
- The configuration is readable only by root and the owning account's group, because it holds the passwords.
- The broadcaster port is open to the network, so keep the source password private and rotate it with **New passwords** if it leaks.
- Deleting a website does not delete its streams. Remove them on **Hosting → Streaming**.

## Troubleshooting

:::faq
### The stream shows "no source"
The server runs but no broadcaster is connected. Check the server, port, mount and password in your encoder against the stream's **Connect your broadcasting software** block.

### The encoder cannot connect from outside
Check the firewall: use **Open port again**, and make sure your provider's firewall allows the port. Check that a custom domain points at this server.

### Creating the stream failed with "Icecast is not installed"
Install it first from the **Icecast Server** tab and wait for the job to finish.

### "There is no free streaming port left"
The range 8100 to 8998 is used up, counting two ports per SHOUTcast stream. Delete unused streams.

### The player does not play
It needs the HTTPS address, which exists only when the panel is served by Nginx and the stream has a source connected.
:::

## Frequently asked questions

:::faq
### Can I use my own Icecast configuration?
No. NimVor owns the file and rewrites it. Use the stream settings the panel offers.

### How many mountpoints can a stream have?
The main one plus up to four extra mountpoints.

### Does Icecast convert the audio?
No. It relays what the broadcaster sends. Format and bitrate in the panel are labels.

### Can I use SHOUTcast instead?
Yes, see [SHOUTcast](/services/shoutcast).
:::

---
title: Apache Tomcat with NimVor
summary: Install Tomcat from the Web Server page, keep its connectors on the loopback address, put Nginx or Apache in front, and remove it without losing your applications.
updated: 2.16.1
applies: Tomcat 10 or 9 from your operating system's packages · Nginx or Apache in front
status: verified
related: nginx, apache, nodejs
---
Tomcat is the Java runtime for servlet applications (WAR files). It is not a third web server: Nginx or Apache stays in front and proxies your domain to it, so one HTTPS front serves everything. NimVor installs it on request and keeps it off the network.

## Overview

- **Install on request.** Tomcat is not installed by any setup profile. You install it from the Web Server page.
- **Loopback only.** NimVor binds every connector of Tomcat to `127.0.0.1`, so it can only be reached through the web server.
- **Reverse-proxied.** A website of the reverse-proxy kind sends the domain to Tomcat's connector.
- **Removable.** Removing Tomcat keeps your web applications on disk.

## Install

:::steps
1. Open **Server → Web Server → Java (Tomcat)**.
2. Press **Install**. NimVor installs the distribution's Tomcat (version 10 or 9, whichever it offers) as a background job.
3. When the job finishes, the page shows whether Tomcat runs and which ports its connectors use.
:::

The job keeps the connectors on `127.0.0.1`, then starts Tomcat. If a connector in `server.xml` has no address, or listens on another address, NimVor changes it in one validated step, restarts Tomcat, and **puts the previous file back if Tomcat does not come up**.

## Where the files are

| What | Path |
|---|---|
| Configuration | `/etc/tomcat10/server.xml` (or `/etc/tomcat9/`, `/etc/tomcat/`, by the installed version) |
| Service | `tomcat10.service` (or `tomcat9.service`, `tomcat.service`) |

```bash
$ systemctl status tomcat10 --no-pager
$ sudo journalctl -u tomcat10 --since "10 minutes ago"
$ ss -ltnp | grep -E ':(8080|8009)\b'
```

The `ss` line should show `127.0.0.1` for each Tomcat port, never `0.0.0.0` or `*`.

## Serve a domain from Tomcat

:::steps
1. Deploy your application into Tomcat (for example a `.war` in its `webapps` folder).
2. Open **Websites → Add site** and choose **Reverse proxy**.
3. Enter the domain and the address of Tomcat's HTTP connector, for example `http://127.0.0.1:8080`.
4. Create the site, then issue a certificate on its **SSL / HTTPS** page.
:::

The reverse-proxy site forwards the usual headers (`Host`, `X-Forwarded-For`, `X-Forwarded-Proto`) and WebSocket upgrades. In your application, trust those headers so it sees the real client address and `https`.

## Security

- **Never open Tomcat's ports in the [firewall](/services/firewall).** The panel warns if a connector listens on the network.
- Remove the default Tomcat example applications and the manager application if you do not use them.
- Keep Tomcat updated with your system's updates.

## Remove it

Use **Remove…** on the Java tab or on **Server → Components**. Removal shows a plan first, keeps the web applications on disk, and removes nothing else with Tomcat.

## Troubleshooting

:::faq
### The page says a connector is reachable from outside
Press the button that restricts Tomcat to the loopback address, or check `server.xml` for a `Connector` with another `address`. NimVor validates the change and restores the old file if Tomcat fails to start.

### 502 Bad Gateway
Tomcat is not running or the port in the reverse-proxy site is wrong. Check `systemctl status tomcat10` and the connector port in `server.xml`.

### The application sees `http` and the wrong client address
Configure the application (or Tomcat's `RemoteIpValve`) to trust the `X-Forwarded-*` headers the proxy sends.

### Tomcat will not start after a change
The previous `server.xml` is restored automatically when NimVor made the change. If you edited the file yourself, check it is well-formed XML.
:::

## Frequently asked questions

:::faq
### Does Tomcat work with Apache as the web server?
Yes. Nginx and Apache proxy to it alike.

### Which Java version does it use?
The one your system's Tomcat package depends on.

### Can I run several Tomcat instances?
NimVor manages the distribution's single Tomcat service. Run extra instances by hand if you need them.
:::

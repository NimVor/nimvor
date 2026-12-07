---
title: Server management in NimVor
summary: Look after the machine itself from the panel. The Server page, health checks, disk use, swap, kernel and restart state, the setup wizard, Components and Packages, services, runtimes, the web server choice and managing other servers.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Page names, tabs, buttons and the profile and removable-component lists were read from the panel views and the agent's component list; none of the actions was run on a live server for this guide; The Services, Runtimes, Web Server and Swap pages have screenshots only for Services and Web Server and those were not compared with the text
related: dashboard, security, hosting, php
---
The **Server** group of the sidebar holds everything about the machine NimVor runs on. Most pages need server permissions, which administrators have.

## Overview

| Page | What it is for |
|---|---|
| Server | Hostname, system facts, disks, network interfaces, time zone, root password, restart |
| Health | Every check in one place |
| Disk usage | Where the disk space goes, per website, and the biggest files |
| Swap | Create, resize or remove the swap file |
| Secure Kernel | Running kernel, restart needed or not, and live kernel patching |
| Setup wizard | Pick a server profile and see what is done and what is left |
| Components | What each part of the server needs, and what is missing |
| Packages | Install system updates and optional software |
| Services | Start, stop and restart services |
| Runtimes | Node.js and Python versions for website apps and workers |
| Web Server | Which web server owns ports 80 and 443 |
| All servers | Other servers managed from this panel |
| System accounts, IP addresses, FFmpeg, PHP Manager | Linux accounts, addresses, media conversion, PHP versions |

## The Server page

**Server** has four tabs: **System**, **Disks**, **Network interfaces** and **Server settings**.

![The Server page, System tab (NimVor panel)](/assets/docs/panel-overview.jpg)

The **System** tab lists the host name, operating system (with *supported* or *not officially supported*), OS family, kernel, architecture, CPU, memory, swap, uptime, boot time, time zone, load average, firewall and agent version. **Server settings** lets you change:

- **Host name**: a fully qualified name such as `server1.example.com`. Point its DNS A record at the server before issuing its certificate. NimVor updates `/etc/hosts` and, if mail is set up, the mail server, and a link finds the old name left in DNS zones.
- **Time zone** (and shows the clock sync state).
- **Root password**: at least 14 characters with three of lower case, upper case, digits and symbols. NimVor does not store it, and SSH may still refuse root password logins by its own settings.
- **Graphical login screen**: turn it off on a server so the desktop session no longer runs; nothing is uninstalled.
- **Restart the server**: choose *in 1 minute*, *in 5 minutes*, *in 30 minutes* or *in 1 hour* and type the host name to confirm. Logged-in users are warned and you can cancel until then. Websites are down while it restarts.

## Health, disk usage and swap

- **Server → Health** (*Is anything wrong? Every check in one place*) groups checks with a status each. Press **Check again** to rerun them; each group has an **Open** link to the page where you can fix it.
- **Server → Disk usage** lists filesystems (used, size and inodes) and, after **Scan the disk**, where the space goes: places, websites (with a link to each website's own **Disk usage**) and the biggest files. You can choose to list files from 10 MB, 50 MB, 100 MB, 500 MB or 1 GB. Deleting selected files cannot be undone, and active log files are emptied instead of removed.
- **Server → Swap** shows RAM, swap, swappiness and swap areas. NimVor changes only its own swap file (`/swapfile`, or Ubuntu's `/swap.img`); swap on a partition or elsewhere is left alone. Resizing builds the new file next to the current one, switches over and updates `/etc/fstab` so it comes back after a restart; if a step fails the previous swap is put back.

## Kernel and restarts

![The Secure Kernel page, Kernel and restart tab (NimVor panel, version 2.16.1)](/assets/docs/panel-kernel.jpg)

**Server → Secure Kernel** shows the running kernel, the newest installed kernel, kernel updates waiting and whether a restart is needed. A kernel update installed on disk takes effect after a restart; a live patching service applies the same security fixes to the running kernel without one. NimVor never installs a live patching client for you (follow your provider's instructions) and never restarts the server by itself. To restart, use **Server → Server settings → Restart**.

## Setup wizard

**Server → Setup wizard** shows a checklist ("*n of m left*") and lets an administrator run a server profile in the browser:

| Profile | What it sets up | Suggested for |
|---|---|---|
| Full hosting server | Web server, PHP, MariaDB, email (Postfix, Dovecot, OpenDKIM, Rspamd), authoritative DNS, FTP, Redis, Memcached, ClamAV, firewall with protections, Fail2ban, hardening, SMTP restrictions, automatic security updates | 4 GB of memory or more |
| Web hosting only | The same without email, DNS and the malware scanner | 2 GB or more |
| Minimal | Web server, PHP, MariaDB, Let's Encrypt, firewall, Fail2ban, hardening, automatic security updates | less than 2 GB |

Every profile also creates the plans Starter, Business, Pro and Email only (with feature lists) and weekly backups of every website. You can set the server host name for email and choose the PHP versions. Steps already in place are skipped, and the firewall change is kept only after checking that SSH, the panel and the agent stay reachable. Keep the page open while it runs. **Close the wizard** hides it.

## Components and Packages

**Server → Components** shows what each part of the server needs (web server, PHP, database, email, DNS, FTP, caches, security) with a state per step. A step that is not done has a **Fix** button; opening ports is undone after 2 minutes unless you keep the change, and installing runs in the background with a job log. **What this server should have** chooses which components are expected.

![The Components page (NimVor panel)](/assets/docs/panel-components.jpg)

**Server → Packages** has two tabs, **Updates** and **Components**. It counts pending updates, security updates, components installed, not installed, failed and in the queue. **Check for updates** refreshes the package index, **Install all updates** installs what is pending (services may restart briefly; local configuration files are kept), and the **Installation queue** installs several components at once. If a previous installation was interrupted, a **Repair** button reinstalls packages whose install script failed and installs missing dependencies; nothing is removed.

![The Packages page (NimVor panel)](/assets/docs/panel-packages.jpg)

### Removing a component

On **Components**, **Remove…** shows a plan first. It can remove MongoDB, PostgreSQL, MariaDB, Redis, Memcached, the FTP server, the DNS server (BIND), Apache Tomcat, the malware scanner (ClamAV) and Fail2ban. The packages are removed but never purged: the data and settings stay on disk, and installing again finds them. A server that holds databases needs you to tick *I have a backup…* and type the component's name to confirm. If the removal fails, what was running is started again.

## Services

**Server → Services** (*systemd units monitored by NimVor*) has two lists. The first, **NimVor**, shows the agent (`nimvor-agent.service`), the panel (`nimvor-panel.service`) and the scheduler (`nimvor-scheduler.timer`), each with a **Restart** button. The second lists other services such as `nginx.service`, `mariadb.service` and the PHP-FPM units with their state, boot setting, process ID, memory and since when, and icon buttons to reload, restart, stop or start them. The agent and panel cannot be stopped from here, and SSH can be reloaded and restarted (its configuration is tested first) but not stopped. Nginx is always tested with `nginx -t` before it is reloaded or restarted.

![The Services page (NimVor panel)](/assets/docs/panel-services.jpg)

## Runtimes

![The Runtimes page (NimVor panel, version 2.16.1)](/assets/docs/panel-runtimes.jpg)

**Server → Runtimes** installs **Node.js** and **Python** versions for website apps and workers. You tick stable versions in **Install Node.js** or **Install Python**; each is downloaded, verified against its published checksum and installed alongside others. Removing one makes workers that use it fail until you change them. System interpreters are listed separately.

## Web Server

**Server → Web Server** has the tabs **Overview**, **Engines**, **Websites**, **Migration preview**, **Java (Tomcat)** and **Logs**. Only one web server may own ports 80 and 443 on an address, and NimVor will not start a second one while another holds them. Nginx is the default. Apache runs as NimVor's own instance, `nimvor-apache.service`, and Nginx's configuration is kept so you can return from the **Engines** tab. See [Nginx](/services/nginx), [Apache](/services/apache) and [Tomcat](/services/tomcat).

![The Web Server page (NimVor panel)](/assets/docs/panel-webserver.jpg)

## Managing other servers

**Server → All servers** (*Manage several servers from this panel*) lists each server with agent, status and websites. **Connect a server** asks for a **Name**, the **Agent address** (for example `https://203.0.113.10:8443`), the **Certificate pin** (`sha256//…`) and the **Agent token**. On the new server run the installer with `--agent-only --remote-access 0.0.0.0:8443 --allow-from <this server's IP>`; it prints the pin and token. Compare the pin over a trusted channel such as your SSH session. The token is stored encrypted, and requests are refused unless the server presents exactly the pinned key. **Remove** only forgets the server in NimVor; nothing changes on the server itself.

## Updating NimVor

The **NimVor updates** page shows the installed version, the newest one and the last update. **Check now** looks for a newer version and **Update now** runs the installer, which pulls and installs it; the panel and the agent restart for about a minute.

## Troubleshooting

:::faq
### Health shows problems
Open each group's **Open** link and follow the page. Press **Check again** to confirm.

### A restart is required but I cannot restart now
Open **Server → Secure Kernel**. If live kernel patching is active, a restart may be optional. Otherwise schedule the restart for a quiet time under **Server settings**.

### Packages reports problems
Press **Repair** on the Package problems list. It reinstalls packages whose scripts failed and installs missing dependencies without removing anything.

### Connecting a server fails
Check that the agent address is reachable on port 8443, that the pin matches exactly and that the installer was run with `--allow-from` set to this server's IP.
:::

## Frequently asked questions

:::faq
### Does NimVor restart the server on its own?
No. It never restarts the server by itself; restarts are scheduled by you.

### Does removing a component delete its data?
No. Packages are removed but not purged, so the data stays on disk.

### Can one panel manage several servers?
Yes, through **All servers**, with an agent on each over pinned TLS.
:::

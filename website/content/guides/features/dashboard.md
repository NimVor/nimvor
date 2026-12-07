---
title: Dashboard in NimVor
summary: One screen for the server and its websites. What each dashboard widget shows, how to arrange, resize and hide widgets, how often they refresh, and how the layout is saved per user.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Widget names, descriptions, default sizes, refresh choices and the Arrange and Customize controls were read from the panel code; the dashboard was not opened in a browser for this guide, so how the widgets look on a live server is not described; A screenshot of the dashboard is still to be added
related: monitoring, security, server
---
The **Dashboard** is the first page after sign-in. It is a grid of widgets that read what the panel and the monitor have recorded. Each person arranges their own, and the choice is saved for that user.

## Overview

The top of the page greets you and links to **Websites** and to any active alert. Quick links to common jobs appear when your role allows them: **Create website**, **New account**, **Databases**, **WordPress**, **Backups**, **Terminal**, **Security**, **Packages** and **Settings**. A message can also offer the setup wizard (*Finish setting up this server*) with **Open the setup wizard** and **Hide**.

Below that are the widgets, then **Recent activity** with a link to the **Audit log** if you may read it. Resellers get a different home page showing their customers, websites and plan use.

## The widgets

Each widget is only listed if your role may see it. The name, default width and what it shows:

| Widget | Default width | What it shows |
|---|---|---|
| CPU, Memory, Disk (/), Load average | Small | Live values with a sparkline of the last hour |
| Software | Full | The installed parts of the server (web server, PHP, databases, caches, mail, FTP, security) as tiles, with start, stop, restart and a link to the settings page |
| Alerts and attention | Half | Two tabs: open alerts by severity (acknowledge and resolve), and websites and certificates that need attention |
| Performance history | Large | CPU, memory, load and network over the last hour, 6 hours, 24 hours or 7 days, drawn from what the monitor recorded |
| Disk | Half | Space on each filesystem and where it goes |
| Website statistics | Half | Tabs: **Overview**, **Slowest websites**, **Created per month**, **Websites** (the real HTTP checks, uptime, websites by state, PHP versions and certificates) |
| Security overview | Large | Firewall, fail2ban, SSH and panel sign-in failures, malware scanner, ModSecurity and the security audit |
| Service health | Medium | How many enabled services run, are stopped or have failed |
| Databases | Large | MariaDB/MySQL and PostgreSQL: connections against the limit, slow queries, cache hit ratio and lock waits |
| Capacity forecast | Large | When the disk or memory is likely to fill at the current pace, and CPU and load against the week before. It needs about a week of measurements |
| Traffic | Half | Network use over 24 hours and the websites that sent the most this month |
| Backup health | Half | Websites without a recent backup, the latest failure, schedules, off-server copies and encryption |
| System updates | Medium | Package updates waiting (security ones separately) and whether a restart is needed |
| Deployments | Medium | Deployments in the last seven days, any running now, and the latest failure |
| Request trends | Half | Requests per hour over 24 hours against the day before, the share of errors and the busiest websites |
| WordPress | Medium | WordPress installations: out-of-date core, plugin and theme updates, open issues |

Several widgets link to the page that has the full story, for example **Disk usage**, **Services**, **Monitoring**, **Backups**, **Packages** and **WordPress**. A figure that could not be measured is shown as N/A rather than as a made-up zero.

## Arrange the dashboard

:::steps
1. In the **Widgets** area, press **Arrange**. Drag a widget by its title to move it. Drag its right edge, or use the arrow keys on it, to change its width. Changes are saved as you go. Press **Done** when finished.
2. Press **Customize** for the list form. For each widget you can show or hide it, move it up or down, choose its width and choose how often it refreshes. Press **Save**.
3. **Restore default** returns to the default layout, after a confirmation.
:::

Widths are **Small**, **Medium**, **Half**, **Large** and **Full width**. The refresh choices are **Only when I ask**, **Every 30 seconds**, **Every minute**, **Every 5 minutes** and **Every 15 minutes**; each widget also has a default. Some widgets are loaded after the page itself, so you may briefly see *Loading…*.

> [!NOTE]
> The layout belongs to your user. Another administrator can arrange theirs differently, and a widget you may not see by role is not listed at all.

## Keeping a website out of the health checks

The website health figures come from real HTTP checks of each website. To leave one site out, open **Websites → (site) → Advanced** and switch **Uptime checks** off; see [Websites and domains](/features/websites).

## Related pages

- **Operations → Monitoring** for history and alerts: [Monitoring](/features/monitoring).
- **Security → Overview**: [Security](/features/security).
- **Server → Health** and **Server → Disk usage**: [Server](/features/server).

## Troubleshooting

:::faq
### A widget I expect is missing
Widgets depend on your role. Open **Customize**: only the widgets your role may see are listed. A hidden widget can be switched back on there.

### The dashboard looks wrong after I rearranged it
Press **Restore default** in the **Widgets** area.

### A widget shows N/A
That figure could not be measured, for example because the service is not installed or there is not enough history yet. The capacity forecast, for instance, needs about a week of measurements.

### The widgets say "Loading…" for a long time
Some widgets are measured after the page loads. If the agent does not answer, the page shows an agent error at the top; check **Server → Services** and **Logs → NimVor**.
:::

## Frequently asked questions

:::faq
### Is my layout shared with other users?
No. It is saved per user.

### Can I change how often a widget refreshes?
Yes, under **Customize**: from *Only when I ask* to *Every 15 minutes*.

### Does the dashboard change anything on the server?
Widgets read. Only the actions shown in them (for example acknowledging an alert, or start and restart in the Software widget) change something.
:::

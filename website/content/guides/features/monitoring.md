---
title: Monitoring and health in NimVor
summary: Know what the server is doing, and when something is wrong. An alert center: one open alert per problem, with severity, acknowledge and resolve, and the thresholds set in one place.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Read from the panel views, settings definitions and docs/monitoring, not run against a live server; the exact list of conditions that raise an alert (beyond the thresholds in Settings) and the Settings page's category layout were not checked; the screenshot shows the History and alerts tab on a test server with real alerts
related: dashboard, backups, server
---
Monitoring in NimVor has four parts: a **Monitoring** section with history, live numbers and a process list; an **alert center** that raises one alert per problem; **Health** pages that run every check in one place; and **Notifications** for what happened and what failed.

## Overview

- **History and alerts:** CPU, memory, load, disk and network charts for 24 hours, 7 days or 30 days, with the active alerts on top.
- **Live:** current CPU, network, busiest and largest processes and disks.
- **Processes:** the process list, with signals for administrators.
- **Health:** every check on one page, sorted by what needs attention, plus **Site health** across your websites.
- **Resource usage:** what each website and account uses, with faults when a limit is reached.

## How NimVor integrates it

One timer, `nimvor-scheduler.timer`, runs `nimvor schedule:run` every 5 minutes. Each run records metrics, per-website resource use, evaluates alerts, starts due backups and applies retention. Thresholds are ordinary panel settings.

## History and alerts

Open **Monitoring → History and alerts**.

![The Monitoring page, History and alerts tab (NimVor panel, version 2.16.1)](/assets/docs/panel-monitoring.jpg)

- **Range:** **24h**, **7d** or **30d** buttons choose the period of the charts: **CPU and memory**, **Load average (1 min)**, **Fullest disk** and **Network**. Times with no recorded data are shown as gaps.
- **Active alerts:** each has a severity (critical or warning), a message and how long it has been open. The same alert is not raised twice: there is one open alert per problem. Resolved alerts are listed under **Resolved alerts** with start and end time.
- **Acknowledge** and **Resolve** are on the dashboard's alert list. Resolve asks for confirmation; if the problem is still there the alert returns at the next check.

## Alert thresholds

Alerts are checked every 5 minutes. The thresholds and the notification webhook are panel settings, with these defaults:

| Setting | Default | Alert when |
|---|---|---|
| Disk usage alert (%) | 90 | any disk is fuller than this |
| Memory usage alert (%) | 95 | memory stays above this for two samples in a row |
| Load alert (per CPU core) | 2 | the 1-minute load exceeds this many times the number of cores |
| Website down alert (failed checks in a row) | 2 | a website fails this many health checks in a row (about every five minutes) |
| Slow website alert (milliseconds) | 0 (off) | a website needs longer than this in its last three checks |
| Missing backup alert (days) | 3 | a website with an enabled backup schedule has no completed backup for this many days (0 turns it off) |
| Security updates alert (number waiting) | 1 | at least this many security updates are waiting (0 turns it off) |
| Mail queue alert (deferred messages) | 50 | at least this many messages are deferred (0 turns it off) |
| Disk filling alert (days) | 14 | the fullest disk is forecast to be full within this many days; needs about a week of measurements (0 turns it off) |
| Alert webhook URL | empty | an optional `https://` URL that receives alerts as JSON, `{"text": …}`; works with Slack, Mattermost, Discord (`/slack`) and ntfy |

Change them under **Settings** (Monitoring and alerts) or from the link on the History and alerts page.

## Live and processes

**Monitoring → Live** shows the current CPU, network bandwidth, the busiest processes by CPU, the largest by memory, and the disks.

**Monitoring → Processes** lists processes with PID, owner, priority, CPU %, memory %, running time and command. Filters are **All processes**, **Suspicious only** and **Without kernel threads**, and an owner filter. Administrators can send **Ask to stop (TERM)** or **Kill at once (KILL)** to a process, or choose an account and click **End processes** to end everything that account runs; websites, mail or services running as that account stop until they are started again.

## Health pages

- **Health** (sidebar, Server group) answers "is anything wrong?". Sections are **NimVor and the server**, **Resources**, **Components**, **Security**, **Updates**, **Certificates** and **Backups and tasks**. Each check shows **OK**, **Attention** or **Problem** and an **Open** button to the page that fixes it. **Check again** runs them again.
- **Site health** (sidebar) checks every website and lists the sites that need attention, filtered by category.
- A website's own **Site health** and **Resource usage** tabs show the same for one site.

## Resource usage per website and account

**Resource usage** has the tabs **Websites** (a ranking), **Accounts**, **Current usage** (refreshed in the page) and **Faults**, with **Settings** for administrators. Data comes from the same 5-minute pass: PHP workers' CPU, memory and disk I/O, requests from the website's own access log, and the account's cgroup limits. Values that were not measured are shown as gaps or dashes, never as zero. Details are in the repository documentation on [website resource monitoring](/docs/monitoring/website-resources).

## Notifications

**Notifications** (sidebar) lists what happened and what failed: failures, warnings, finished tasks and information. Filter by **Unread** or **All**, by kind and by website; **Mark all read** clears the badge. Failed tasks have a **Log** button and **Open** takes you to the item. **Email me about failures and alerts I can see** sends them to your address.

## Security

- Use an `https://` webhook for alerts and keep its URL private.
- Only users with the server permission can send signals to processes.

## Troubleshooting

:::faq
### The charts have gaps
No sample was recorded for that time, for example while the scheduler or agent was stopped. Nothing is filled in.

### An alert came back after I resolved it
Resolve closes the alert, but the next check opens it again if the problem is still there.

### No alerts update
Check that `nimvor-scheduler.timer` is active.
:::

## Frequently asked questions

:::faq
### How often are checks run?
Every 5 minutes.

### Can alerts go to Slack or ntfy?
Yes. Set the **Alert webhook URL**; it receives JSON with a `text` field.

### Can I turn off an alert type?
Several have 0 as "off": slow websites, missing backups, security updates, mail queue and disk forecast. Disk, memory, load and website-down alerts always run, with thresholds you set.
:::

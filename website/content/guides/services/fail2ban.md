---
title: Fail2ban with NimVor
summary: Ban addresses that keep failing to sign in. Choose the jails, set the ban time and attempts, whitelist your own addresses and unban from the panel.
updated: 2.16.1
applies: Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9 (Fail2ban from the distribution packages)
status: partial
review: The page was checked against the code; the screenshot shows the page before Fail2ban is installed, and a capture with active jails and banned addresses is still to be added; how the ban is enforced in the firewall depends on Fail2ban's own defaults and was not checked here
related: firewall, nginx, email
---
Fail2ban watches log files for repeated failures, such as wrong SSH passwords, and bans the offending address for a while. NimVor installs it, writes one small configuration file for you, and shows the jails and banned addresses on one page.

## Overview

- **Jails** are the rules. Each jail watches one kind of failure.
- **NimVor's jails:** `sshd`, `recidive`, `nginx-http-auth`, `nginx-botsearch` and `nginx-limit-req`. They use the filters that ship with Fail2ban.
- **One file.** NimVor writes only `/etc/fail2ban/jail.d/nimvor.local`. Your other Fail2ban configuration is left alone.
- **Test before reload.** Settings are checked with `fail2ban-client --test` before they are applied, and the old file is restored if Fail2ban cannot load the new one.

## How NimVor integrates it

The panel calls the agent's named actions `fail2ban.status`, `fail2ban.configure` and `fail2ban.unban`. The agent runs only `fail2ban-client` with fixed arguments. Every settings change and every unban is recorded in the audit log.

When you change the SSH port in **Security → SSH**, NimVor also updates the `sshd` jail's port so the new port stays protected.

## Install and enable

Open **Server → Components**, find **Fail2ban** ("Blocks addresses that keep failing to sign in") and install it. It can also be installed from **Packages**; the page tells you so while it is missing. The minimal, web and full server setup profiles install it and apply the recommended settings below.

![The Brute-force protection page, shown here before Fail2ban is installed (NimVor panel, version 2.16.1)](/assets/docs/panel-fail2ban.jpg)

## The Brute-force protection page

Open **Security → Brute-force protection**. At the top you see whether Fail2ban is **Running**, the number of **Active jails** and **Banned now**. Below are two tables:

- **Jails**: each active jail with **Banned now**, **Total** and **Failing**.
- **Banned addresses**: every banned address with its jail and an **Unban** button. You can search by IP address.

Administrators with the right to manage security also see **Protection settings**.

## Choose protection and limits

:::steps
1. Press **Protection settings**.
2. Under **Protect** tick the jails you want:
   - **SSH login failures** (`sshd`)
   - **Repeat offenders (bans for a week)** (`recidive`)
   - **Nginx basic-auth failures** (`nginx-http-auth`)
   - **Scanners probing for common exploits** (`nginx-botsearch`)
   - **Clients exceeding Nginx rate limits** (`nginx-limit-req`)
3. Set **Ban (min)**, **Window (min)** and **Attempts**. The recommended values are 60, 10 and 5: five failures within ten minutes ban the address for an hour.
4. In **Never ban (IP addresses or networks)** list your own office or home addresses, separated by spaces, for example `203.0.113.4 198.51.100.0/24`.
5. Press **Test and apply**.
:::

Limits enforced by the agent: ban time 1 to 525600 minutes, window 1 to 10080 minutes, attempts 1 to 100, and at most 50 never-ban entries. Addresses `127.0.0.1/8` and `::1` are always ignored.

> [!WARNING]
> Add the address you manage the server from to **Never ban** before you lower the attempts. A short ban on your own address is a quick way to lock yourself out of SSH.

### What the file looks like

```ini
# file: /etc/fail2ban/jail.d/nimvor.local
# Managed by NimVor (Security → Fail2ban). Do not edit: changes are overwritten.
[DEFAULT]
bantime = 60m
findtime = 10m
maxretry = 5
ignoreip = 127.0.0.1/8 ::1 203.0.113.4

[recidive]
enabled = true
bantime = 1w
findtime = 1d

[sshd]
enabled = true
port = 22
```

On the AlmaLinux, Rocky and RHEL family (the `dnf` systems) NimVor reads logs from the systemd journal and adds `backend = systemd` to the defaults. The `sshd` jail's `port` follows your real SSH port or ports.

## Unban an address

Find it in **Banned addresses** and press **Unban**. This is the same as:

```bash
$ sudo fail2ban-client set sshd unbanip 203.0.113.50
```

## Where the files are

| What | Debian and Ubuntu | AlmaLinux, Rocky, RHEL |
|---|---|---|
| NimVor's jail file | `/etc/fail2ban/jail.d/nimvor.local` | `/etc/fail2ban/jail.d/nimvor.local` |
| Fail2ban configuration | `/etc/fail2ban` | `/etc/fail2ban` |
| Fail2ban log | `/var/log/fail2ban.log` | `/var/log/fail2ban.log` |
| Service | `fail2ban.service` | `fail2ban.service` |

## Service management and logs

Start, stop, restart and enable at boot from **Server → Services**. **Operations → Logs** has the system logs, and Fail2ban's log is among them. On the command line:

```bash
$ sudo fail2ban-client status
$ sudo fail2ban-client status sshd
$ sudo tail -n 50 /var/log/fail2ban.log
$ journalctl -u fail2ban -n 50 --no-pager
```

**Server → Components** can remove Fail2ban after a confirmed plan.

## Security notes

- The jails only help against the failures they can see in logs. Keep SSH keys or strong passwords in place as well.
- `recidive` catches addresses that are banned again and again by other jails.
- Fail2ban works together with the [firewall](/services/firewall): it does not replace it.

## Troubleshooting

:::faq
### The page says Fail2ban is not installed
Install it from **Server → Components**, then return to **Security → Brute-force protection**.

### "The fail2ban settings were not applied"
The configuration test failed. The message includes Fail2ban's own error. Nothing was changed.

### "fail2ban could not load the settings; the previous settings were restored"
Fail2ban refused the new file when reloading. Check `journalctl -u fail2ban` for the reason.

### I banned myself
Use another route in (the hosting provider's console), then run `sudo fail2ban-client set sshd unbanip <your address>` and add the address to **Never ban**.

### A jail does not appear in the list
Jails listed under **Jails** are the ones Fail2ban reports as running. Tick it under **Protection settings**, apply, and check the log if it still does not start.
:::

## Frequently asked questions

:::faq
### What triggers a ban?
With the recommended settings, five failures within ten minutes ban the address for an hour.

### Can I add my own jails?
You can add your own files under `/etc/fail2ban/jail.d/` with a different name; NimVor only manages `nimvor.local`.

### Does it protect the websites?
The Nginx jails read Nginx's logs for basic-auth failures, exploit scanners and rate-limit hits. They do not inspect application logins.
:::

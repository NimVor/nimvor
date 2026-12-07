---
title: Firewall with NimVor
summary: Turn the firewall on without locking yourself out, open ports for services, add rules, enable flood protections and understand the automatic undo.
updated: 2.16.1
applies: UFW on Ubuntu and Debian · firewalld on AlmaLinux, Rocky Linux and RHEL 9 · nftables for the protections
status: verified
related: fail2ban, nginx, letsencrypt
---
A firewall decides which network connections reach your server. NimVor manages the firewall your system uses (UFW on Debian and Ubuntu, firewalld on the RHEL family) and adds one safety net: **every change is undone automatically unless you confirm it**, so a wrong rule cannot lock you out for long.

## Overview

- **Safe by design:** enabling the firewall first opens SSH, the panel and the agent's listener, and you can also allow the ports of services that are listening.
- **Automatic undo:** a change made from the panel is reverted after a short time unless you confirm it.
- **Protections:** optional rules against SYN floods, too many connections, port floods, invalid packets and ping floods, in NimVor's own nftables table next to your firewall.
- **Visibility:** the page shows the listening ports and whether each is reachable from outside.

## Install and enable

The web, full and minimal setup profiles install a firewall. On a desktop or laptop no firewall step is applied. From **Server → Components** you can install it later.

:::tabs
== Ubuntu and Debian
```bash
$ sudo apt install ufw
$ sudo ufw status verbose
```
== AlmaLinux, Rocky, RHEL
```bash
$ sudo dnf install firewalld
$ sudo systemctl enable --now firewalld
$ sudo firewall-cmd --list-all
```
:::

## Turn the firewall on safely

:::steps
1. Open **Security → Firewall**.
2. Press **Enable**. NimVor opens SSH, the panel and the agent's listener first, and (if you choose) the ports of services that are listening now.
3. **Confirm within the time shown.** If you cannot reach the panel any more, do nothing: the change is undone by itself.
4. Check the listening-ports table: every port you need should be reachable, and every port you do not need should be closed.
:::

![Security, Firewall (NimVor panel)](/assets/docs/panel-firewall.jpg)

> [!WARNING]
> Make sure your provider's own firewall also allows the ports you open. NimVor can only manage this server's firewall.

## Open a port or add a rule

Open a component's ports in one change (for example web ports 80 and 443 for the web server, or mail ports for the mail server), or add a single rule on the **Firewall** page. Ports that are already allowed are skipped. Each change is auto-reverted unless confirmed.

Common ports:

| Service | Ports |
|---|---|
| SSH | 22/tcp (or the port you chose) |
| Web | 80/tcp, 443/tcp |
| The panel over HTTPS | the HTTPS port chosen at install (for example 8443/tcp) |
| Mail | 25, 465, 587, 143, 993, 110, 995 /tcp |
| DNS | 53/tcp and 53/udp |
| FTP | 21/tcp and the passive range you configured |

Never open database or Redis ports to the internet. They serve the server itself.

## Firewall protections

**Security → Firewall → Protections** enables rules in NimVor's own nftables table (`inet nimvor_flood`), next to UFW or firewalld. They only **drop or reject**; they never open anything:

- invalid packets and common port-scan flag combinations,
- a limit on new connections per address (the recommended setup allows 100 per second),
- connection limits and port-flood limits you set,
- a ping rate.

The page shows what each protection dropped. Changes are undone automatically unless confirmed, like any rule.

## Logs and commands

```bash
$ sudo ufw status numbered
$ sudo nft list table inet nimvor_flood
$ sudo journalctl -k --since "10 minutes ago" | grep -i ufw
```

## Security

- **Default deny incoming, allow what you need.** Review the listening-ports table after installing anything.
- **Keep SSH reachable** before you restrict it; combine with [fail2ban](/services/fail2ban).
- **Restrict the panel** to your own addresses if you can.
- Do not disable the firewall to "see if it helps": use the logs.

## Troubleshooting

:::faq
### I enabled the firewall and lost the panel
Do nothing: unconfirmed changes are undone automatically. If you confirmed too early, use the provider's console to run `sudo ufw disable` (or `sudo systemctl stop firewalld`) and re-enable from the panel.

### A service is unreachable from outside
Check the listening-ports table: a port can be allowed and still closed because the service listens on `127.0.0.1` only. Check your provider's firewall too.

### The firewall page says no firewall is installed
Install UFW (Debian, Ubuntu) or firewalld (RHEL family) from **Server → Components** or with your package manager.

### Rules disappeared after a reboot
Make sure the firewall service is enabled (`systemctl is-enabled ufw` or `firewalld`) and that the change was confirmed in the panel.
:::

## Frequently asked questions

:::faq
### UFW or firewalld?
Whichever your operating system family uses; the panel adapts.

### Do the protections replace the firewall?
No. They add drop rules for floods and invalid packets; the firewall still decides what is open.

### Can I allow only my own address to SSH?
Yes, add a rule limited to your address and keep the panel confirmation in mind. Test from a second session before you confirm.
:::

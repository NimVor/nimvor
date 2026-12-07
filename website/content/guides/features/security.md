---
title: Security in NimVor
summary: Hardening that does not lock you out. A security overview with a safety rating and one-click fixes.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Read from the panel views and agent code, not run against a live server; ModSecurity, malware scanning, file integrity and the Brute Force Protection (traffic-based) page are only summarised here or left to other guides and are covered by their own guides or still need a walkthrough; the screenshot shows the overview on a server where fail2ban and the firewall are not installed yet
related: protection, monitoring, hosting
---
The **Security** section collects the protections that live on the server itself: a safety overview, the firewall, SSH, brute-force protection, sign-in policies and a set of hardening switches. Protection of individual websites (traffic limits, access lists, country rules) is a separate guide: [Website protection](/features/protection).

## Overview

- **One overview** with a safety rating, recent SSH and panel logins, and a list of checks with fixes.
- **Changes that could lock you out are guarded:** firewall rules, turning the firewall on, and SSH settings are undone automatically after 2 minutes unless you confirm them.
- **Everything is audited:** privileged actions go to the audit log.

## The overview page

Open **Security → Overview**. It shows:

- **SSH logins** today, failed logins today, and a 7-day count (read from the SSH server's systemd journal).
- **Last login information** for SSH and for the panel (user, IP address, time), with a link to the **Audit log**.
- **Security settings:** a table of the recommended protections, each **Enabled** or **Disabled**, with an **Enable**, **Disable** or **Set up** button and a **Settings** link. The ones listed are malware scans, brute-force protection (fail2ban), compiler access, SMTP restrictions, outgoing connections and the other hardening switches below.
- **Safety rating:** a score out of 100 labelled **Secure** (80 or more), **Fair** (60 to 79) or **Insecure**. Passed checks count by severity, a warning counts half, and informational checks are left out. Failed checks show a remedy and, where one is safe to automate, a fix button.

![The Security overview (NimVor panel, version 2.16.1)](/assets/docs/panel-seconv.jpg)

## Guarded changes

When you add a firewall rule, switch the firewall, or change SSH settings, a yellow banner appears: **Unconfirmed change**. It counts down from 2:00. Open a new SSH session or browser tab to test that you can still connect, then click **Keep change**. If you do nothing, or click **Undo now**, the previous state is restored. The pending rollback is saved on the server, so it also happens if the agent restarts in the meantime.

## Firewall

**Security → Firewall** shows the backend in use (UFW on Debian and Ubuntu, firewalld on the Red Hat family), whether it is on, the SSH port and whether a rule allows it, the ports NimVor keeps open, and your rules. Rules can be allowed, rate-limited, denied or rejected, for a port or an address. If the firewall is not installed the page links to **Packages**. The service itself is described in [Firewall](/services/firewall).

## SSH

**Security → SSH** edits the SSH server's settings: **SSH port**, **Root login**, **Password logins**, **Max. attempts per connection** and **X11 forwarding**. Below that you can **Generate a new key** for an account (with an optional passphrase) or **Add key** with an existing public key. Changes are guarded as above, so test a new session before you click **Keep change**. See also [SSH port](/docs/administration/ssh-port) in the documentation.

## Brute-force protection

**Security → Brute-force protection** configures fail2ban: which jails to protect (SSH, exploit scans, Nginx rate limits), **Ban (min)**, **Window (min)**, **Attempts**, and **Never ban** for your own addresses. **Test and apply** checks the configuration before it is used. The table lists jails and **Banned addresses**, where you can unban. The default shown in the overview is a 60-minute ban after 5 attempts in 10 minutes, with repeat offenders banned for a week. More in [Fail2ban](/services/fail2ban).

## Sign-in security for the panel

- **Two-factor sign-in:** each user can set it up under **Profile → Two-factor sign-in** with an authenticator app (any TOTP app), with recovery codes shown once, and add **Security keys and passkeys**.
- **Require it per role:** **Security → Configure Security Policies → Two-Factor Authentication: Google Authenticator** lets an administrator tick the roles whose users must set up an authenticator app or security key before they can use the panel.
- **Limit logins to verified IP addresses:** a sign-in from an address the user has not verified needs a 6-digit code sent to the user's email. Users can see and **Forget** their verified addresses on the same page.
- **Password Strength** and **Password Age** (days; 0 turns it off) apply to new passwords of panel users, mailboxes and the server's root password. The rules are set under **Security → Password Strength Configuration**.
- Other sessions can be ended with **Sign out other sessions** on the profile page.

## Hardening switches

| Page | What it does |
|---|---|
| **Shell access** | Per website account: **Disabled** (SFTP only, default), **Jailed** (a sandboxed SSH shell) or **Normal** (full shell), or change every account at once |
| **Compiler Access** | **Deny compiler access to unprivileged users** (only root and NimVor's build account may run compilers) |
| **SMTP Restrictions** | Only the mail server may open outgoing SMTP connections (ports 25, 465, 587); needs the `nftables` package |
| **Outgoing Connections** | Limit what websites' code can reach: block cloud metadata addresses (recommended), block private networks, and optionally allow only listed TCP and UDP ports; needs `nftables` |
| **Shell Fork Bomb Protection** | Limits accounts with UID 1000 and up to 200 processes (hard limit 300) in login sessions; applies to new logins |
| **Traceroute Enable/Disable** | Disabled means only root can run traceroute (permissions 700); shown as not installed when the program is missing |

## Checks you can run

- **TLS audit:** probes the server's own TLS endpoints for obsolete protocols, weak ciphers and certificate problems. It only reads.
- **Vulnerability advisories:** pending updates with the operating system's own vulnerability information.
- **File integrity:** package-owned files are checked against the operating system's records, plus a NimVor baseline you can set.
- **Malware scan:** scans websites as their own accounts, optionally quarantining infected files; see [Malware scans](/addons/malware-scans).
- **ModSecurity:** the web application firewall; see [ModSecurity](/addons/modsecurity).

## The audit log

**Audit log** under Administration lists time (UTC), user, action, target, result, IP address and details for every privileged action.

## Security

- Keep the panel behind HTTPS and require two-factor sign-in for administrators.
- Test a guarded change in a second session before you keep it.
- Give shell access only to accounts that need it, and prefer **Jailed**.

## Troubleshooting

:::faq
### I changed the SSH port or a firewall rule and cannot connect
Wait 2 minutes: unconfirmed changes are undone automatically. If you still have the panel open, click **Undo now**.

### A switch is disabled with a note about nftables
SMTP restrictions and outgoing connections use `nftables`. Install the package from **Packages**, then enable the switch.

### The safety rating is low on a new server
Open each failed check on the overview and use its fix button, or follow its remedy. Informational checks do not affect the score.
:::

## Frequently asked questions

:::faq
### Can a fix lock me out?
Firewall and SSH changes are guarded by the 2-minute confirmation, so a mistake undoes itself.

### Does the panel run shell commands?
No. The panel asks the agent for named actions, and the agent runs only allowlisted programs.

### Where do I see who changed what?
In the **Audit log**.
:::

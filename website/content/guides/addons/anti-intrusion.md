---
title: Anti-Intrusion add-on for NimVor
summary: See every program that service and website accounts start, and refuse a blacklist of tools attackers bring, such as port scanners and reverse-shell helpers, without touching programs your sites use.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: verified
related: modsecurity, malware-scans
---
Websites and services run other people's code. Anti-Intrusion watches the accounts you choose. It **logs** every program they start, and it can **protect** them by refusing a **blacklist** of programs that attackers bring and sites almost never need: port scanners, tunnelling and reverse-shell helpers, packet capture and debuggers. Every other program keeps working, so a protected website does not break.

## Overview

- **Administrators only.** Open **Security → Anti-Intrusion**.
- **A master switch** and, per account, two independent switches: **Protection** and **Log**.
- **Accounts you can choose:** the system's service accounts (for example `www-data`, `mysql`, `redis`, `nobody`) and website accounts. Root is never listed.
- **Logging alone blocks nothing.** Protection is what refuses programs.

## How NimVor integrates it

- **Log** uses the kernel audit system. NimVor writes one rules file, `/etc/audit/rules.d/nimvor-exec.rules`, with a line for each logged account's user ID (`-a always,exit -F arch=b64 -S execve -F uid=<id> -k nimvor-exec`), and loads it with `augenrules --load`. The **Program log** reads `/var/log/audit/audit.log`.
- **Protection** puts a POSIX ACL entry on each blacklisted program file that denies execution to each protected account (`setfacl -m u:<account>:--- <program>`). Turning protection off, removing an account or a program, or switching the master switch off removes exactly the entries NimVor added.
- **Package updates** replace program files and so drop the entries. NimVor applies them again after package jobs and when the agent starts.
- The state is kept in `intrusion.json` in the agent's state folder.

## What it needs

| Needed for | Package | Notes |
|---|---|---|
| Logging | `auditd` (named `audit` on AlmaLinux, Rocky and RHEL) | provides `augenrules` |
| Protection | `acl` | provides `setfacl` |

The page tells you when one is missing: "Logging needs the audit system" or "Protection needs the ACL tools". Install them from **Server → Packages**; the setup wizard's **Helper tools** step installs both on the web and full profiles.

## Turn it on

![The Anti-Intrusion page: master switch, requirements and the account table (NimVor panel, version 2.16.1)](/assets/docs/panel-intrusion.jpg)

:::steps
1. Open **Security → Anti-Intrusion**. The **Overview** tab lists the accounts, with columns Account, Total, Today, Refused, Protection, Log and Remark.
2. Switch **Anti-intrusion master switch** on. With the switch off nothing is logged or blocked, and every change NimVor made is taken away again.
3. For each account, switch **Protection** and/or **Log** on, then press **Save**.
4. Open the **Program blacklist** tab and add the programs to refuse (see below). Protection refuses nothing until the list has programs: "The blacklist is empty: protection refuses nothing yet."
:::

The setup wizard's **Anti-intrusion** step (web and full profiles) does this for you: master switch on, every website account logged and protected, and the suggested programs blacklisted, provided `auditd` and `acl` are installed.

![The Security overview of the NimVor panel](/assets/docs/panel-seconv.jpg)

## The program blacklist

The **Program blacklist** tab has an **Add programs** box. Enter names (`nc`) or full paths (`/usr/bin/nmap`), separated by spaces or commas, and press **Add**. Only programs in the system's program directories (`/usr`, `/bin`, `/sbin`, `/opt`) can be listed. Links are followed, so `nc` and `/usr/bin/nc.openbsd` are one entry.

The **Suggested** list offers the ones that are present on this server from this set: `nc`, `ncat`, `netcat`, `socat`, `nmap`, `masscan`, `telnet`, `tcpdump`, `tshark`, `strace`, `ltrace`, `gdb`, `hydra`, `john`, `sqlmap`, `nikto`, `proxychains` and `proxychains4`. Tick the ones you want and press **Add the selected**. The table shows each program, which accounts it is refused to, and a **Remove** button. A **missing** badge means the file is no longer there. The list holds at most 200 programs.

> [!WARNING]
> A blacklist that is too broad can break a site that uses one of the programs, for example a script that calls `telnet` or `tcpdump`. Check the **Program log** first.

## Read the logs

- **Program log** lists time (UTC), account, program, command and result (**Started** or **Refused**). Filter by account with the **Account** menu and **Show**. Command lines are shortened and anything that looks like a password or key is hidden.
- **Operation logs** keeps the agent's record of what was switched on or off, with the date. The panel's **Audit log** also names who did it.
- The counts on the Overview tab come from the audit log the server keeps, which is rotated. They are not lifetime totals.

```bash
$ sudo ausearch -k nimvor-exec -ts today | tail
$ sudo cat /etc/audit/rules.d/nimvor-exec.rules
$ getfacl /usr/bin/nmap
```

## Files and locations

| What | Where |
|---|---|
| Audit rules NimVor owns | `/etc/audit/rules.d/nimvor-exec.rules` |
| Audit log | `/var/log/audit/audit.log` |
| Audit key | `nimvor-exec` |
| State | `intrusion.json` in the agent's state folder |

## Security notes

- A blacklist raises the bar; it is not a wall. Someone who can write a file can still bring and run a program of their own, and a program not on the list is not stopped. Use it next to the PHP sandboxes, the outgoing-connection limits, the firewall, [ModSecurity](/addons/modsecurity) and [malware scans](/addons/malware-scans).
- It does not affect root.
- Every change is recorded in the panel's audit log.

## Troubleshooting

:::faq
### "Logging needs the audit system"
Install the `auditd` package (named `audit` on RHEL-family systems) from **Server → Packages**, then turn logging on for an account.

### "Protection needs the ACL tools"
Install the `acl` package from **Server → Packages**.

### The Program log is empty
Logging must be on for the account, the master switch must be on and `auditd` must be running. The log only shows what the server's rotated audit log still holds.

### A program is "missing" on the blacklist
Its file was removed or moved. Remove it from the list or reinstall the program.

### A site stopped working after protection was turned on
Look at the **Program log** for a **Refused** line, and remove that program from the blacklist or switch the account's protection off.
:::

## Frequently asked questions

:::faq
### Does it affect root?
No. Root is never listed, only the service and website accounts you choose.

### Does it block everything except an allow-list?
No. It is a blacklist: only the listed programs are refused.

### Does it survive package updates?
Yes. NimVor applies the restrictions again after package jobs and when the agent starts.
:::

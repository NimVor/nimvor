---
title: Web terminal add-on for NimVor
summary: A shell in the browser. Website owners open their own account's shell, and administrators can see and close sessions and, if they allow it, open a root shell.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: verified
related: code-editor, secure-kernel
---
The web terminal opens a command line to the server inside the panel, so you can run a quick command without an SSH client. It is built into NimVor; there is nothing to install on your computer.

## Overview

- **Website terminal.** On a website's **Terminal** page the owner (or a reseller or administrator) opens a shell as that website's Linux account, in the account's shell mode.
- **Root shell.** Administrators can turn on a root shell. It is off by default and asks for the panel password again each time.
- **Open sessions.** Under **Server → Web terminal** administrators see every open session and can close it.
- **Not recorded keystrokes.** Starts and ends are logged. Keystrokes are not, because they include passwords typed at prompts.

> [!WARNING]
> A root shell has no sandbox. Treat it like root access, because it is.

## How NimVor integrates it

- The panel decides who may open which account and asks the agent for a single-use ticket, valid for a minute and tied to the browser's address.
- The browser then opens a WebSocket (`/terminal/ws`) which the panel's Nginx site forwards to the agent's loopback-only listener, `127.0.0.1:8091` (the `terminal_listen` setting in `/etc/nimvor/agent.json`).
- A website's terminal signs in as the account's own Linux password, the same one used for SSH and SFTP. That password goes from the browser to the agent only; the panel never receives, stores or logs it.
- Each session runs as its own systemd unit (`nimvor-term-<id>.service`) as the account, with no new privileges, no capabilities, read-only system folders, the account's resource limits and at most 512 processes. A jailed account gets its bubblewrap jail; a normal account gets bash.
- The limits are 3 sessions per account and 20 in all.

## What has to be true

The terminal is available when all of these hold:

1. The panel is served over HTTPS by NimVor's own Nginx site (`install.sh --public-https`). With only an SSH tunnel to the panel there is no web terminal.
2. The agent is in write mode.
3. The website's account has shell access (jailed or normal) under **Security → Shell access**, with its SSH/SFTP login on.
4. The owner's plan includes the feature **SSH shell & web terminal**.

If the terminal is not set up, the **Web terminal** page says it needs "the panel served over HTTPS by Nginx and write mode" and names the command `sudo ./installer/install.sh --reinstall --public-https`.

## Open a website's terminal

:::steps
1. Open the website and choose its **Terminal** page (the file editor also has a **Terminal** button that opens it in a new tab).
2. If it says "Shell access is off for this website", an administrator gives the account a jailed or normal shell under **Security → Shell access**, and turns on its SSH/SFTP login on the **FTP / SFTP** page.
3. Press **Connect**, enter the account's Linux password and press **Sign in**. If you have no password yet, set one on the website's FTP / SFTP page (SSH password login).
4. Press **Close session** when you finish.
:::

A jailed shell sees only that account's website folder. A normal shell sees the server with ordinary file permissions. Accounts that belong to a privileged group (such as `sudo`, `wheel`, `adm`, `docker` or `root`) get no terminal until removed from the group.

## For administrators

![The Web terminal page for administrators: open sessions and how website owners reach their terminal (NimVor panel, version 2.16.1)](/assets/docs/panel-terminal.jpg)

Open **Server → Web terminal** (or the terminal icon at the top of the panel). It has two tabs.

- **Open sessions** lists account, shell mode, who opened it, address, start time, last input and traffic, with a **Close** button on each row.
- **Terminal** has the switches **Web terminal** and **Root shell for administrators**, and the root shell itself. Saving asks for your password, and for an authenticator code if you use two-factor authentication. Turning the terminal off closes every open session.

> [!NOTE]
> The web terminal is on after a normal HTTPS install; root shells stay off until you turn them on. The choice is kept in the agent's `terminal.json`.

To open a root shell: enable **Root shell for administrators**, then connect. You confirm your panel password (and authenticator code) again, and the confirmation lasts 15 minutes. Hosting accounts can never open a root shell.

## Timeouts and settings

A session closes when the shell exits, the tab closes, the idle timeout passes, the maximum duration passes, the panel sign-in signs out, or an administrator closes it. Two settings in **Settings** (Security group) control the time:

| Setting | Default | Range |
|---|---|---|
| Web terminal idle timeout (minutes) | 15 | 1 to 240 |
| Web terminal maximum session (minutes) | 480 | 15 to 1440 |

Changing the account's password, shell mode or login, or suspending the account, also ends its terminals.

## Files and logs

| What | Where |
|---|---|
| Agent settings (`terminal_listen`, `terminal_root`) | `/etc/nimvor/agent.json` |
| Terminal state (on, root allowed) | `terminal.json` in the agent's state folder |
| Session units | `nimvor-term-<id>.service` |

```bash
$ sudo systemctl list-units 'nimvor-term-*'
$ sudo journalctl -u nimvor-agent.service --since "1 hour ago"
```

The panel's **Audit log** records confirmations and openings; the agent's log records starts and ends.

## Security

- Wrong passwords: three tries per ticket, then the connection closes. Five wrong passwords within 15 minutes, for one account or one address, block sign-in for 15 minutes.
- Confirming the panel password for terminal settings is rate limited: five wrong tries lock it for 15 minutes.
- A root shell is off by default. Whoever takes over an administrator's panel session could otherwise control the whole server, which is why it asks for the password again.
- The terminal's page has a strict content security policy; it only allows the style elements xterm.js needs.

## Troubleshooting

:::faq
### "The web terminal is not set up on this server"
The panel is not served over HTTPS by NimVor's own Nginx site, or the agent has no `terminal_listen`. Run `sudo ./installer/install.sh --reinstall --public-https`.

### "Shell access is off for this website"
Give the account a jailed or normal shell under **Security → Shell access**, and turn on its SSH/SFTP login.

### No Terminal page for a customer
Their plan may not include **SSH shell & web terminal**.

### "Confirm your password to open the terminal"
A root shell needs a fresh password confirmation. Enter it (and the authenticator code) and try again.

### The password is refused
Use the Linux account's password, not the panel password. Set it on the website's FTP / SFTP page.
:::

## Frequently asked questions

:::faq
### Can customers use it?
Yes, for their own website's account, if shell access is on and the plan includes it. They cannot open a root shell.

### Does it need SSH?
No. It runs over the panel's own HTTPS address.

### Is what I type recorded?
No. Starts and ends are logged, keystrokes are not.
:::

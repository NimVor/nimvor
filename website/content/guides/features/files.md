---
title: Files and access in NimVor
summary: Reach a website's files from the browser, by FTPS or by SFTP. The File manager, its code editor and trash, FTP accounts with quotas, SFTP access for the site user, the website terminal and the log viewer.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Menu labels, buttons, FTP defaults, SFTP wording and archive formats were checked against the panel and agent code; the OpenSSH side of SFTP (the chroot settings the agent writes) and the exact log files offered per website were not read in detail; The code editor's features were only listed from its toolbar
related: websites, security, backups, web-terminal, code-editor
---
Every website has several ways in: the browser (File manager and its editor), FTPS, SFTP and, when the administrator allows it, a terminal. They all end in the same place, the website's own folder, and none of them can step outside it.

## Overview

| Way in | Where | Good for |
|---|---|---|
| File manager | **Websites → (site) → File manager** | Uploading, editing and extracting in the browser |
| FTP (FTPS) accounts | **FTP / SFTP** page, server side under **Server → FTP server** | Desktop clients such as FileZilla |
| SFTP | **FTP / SFTP** page | Key-based transfers over SSH, no shell needed |
| Terminal | **Terminal** page | A shell as the website's user, if allowed |
| Logs | **Logs** page | Reading and following the website's logs |

## How NimVor integrates it

- The File manager works only inside the website folder. A path that leaves it is refused by the agent.
- FTP is served by `pure-ftpd` from NimVor's own systemd unit, `nimvor-ftpd.service`, with NimVor's own configuration under `/etc/nimvor-ftp`. The distribution's `pure-ftpd` configuration is never edited. Each FTP account is a virtual user that maps to the website's system user and is chrooted to the website folder or a sub-folder.
- TLS is required for FTP by default, so passwords are not sent in clear text.
- SFTP uses the website's own Linux account through OpenSSH, confined to the websites folder with an internal-sftp chroot.

## The File manager

Open **Websites → (site) → File manager**. It opens at the website's document root.

![The File manager (NimVor panel)](/assets/docs/panel-files.jpg)

The toolbar has these buttons: **File** and **Folder** (create), **Copy**, **Move**, **Upload**, **Download**, **Delete**, **Rename**, **Edit**, **Permissions**, **Extract**, **Compress** and **Trash**. Some only work when the right thing is selected: for example **Extract** needs an archive and **Download** needs a file. **Show hidden files** is a switch at the top. You can also drop files or folders onto the page to upload them, and watch progress in **Uploads**.

:::steps
1. Select a file or folder and press the button you need. **Compress** makes a `.zip` or `.tar.gz`; **Extract** unpacks `.zip`, `.tar` and `.tar.gz` (also `.tgz`) archives.
2. Long operations such as compress and extract run as background jobs. Extraction is limited to 50,000 entries and 8 GB uncompressed, symbolic links in archives are skipped, and every entry must stay inside the target folder.
3. After an extract, NimVor scans the unpacked folder; see [Malware scans](/addons/malware-scans).
:::

### Trash

**Delete** moves files into the website's own `.nimvor-trash` folder (a rename, so it is instant). Open **Trash** to **Restore** an item, **Delete permanently** or **Empty trash**. Items stay for the number of days set in **Tweak Settings** under **File Manager trash: keep deleted files (days)** (default 30; 0 keeps them until the trash is emptied).

### The code editor

**Edit** opens a full-page editor with tabs, a file explorer, project search (whole website, document root or the folder of the open file), and a toolbar with **Save**, **Save & close**, **Format**, **Syntax check**, **Find**, **History** and **Preview**, plus a **Terminal** shortcut. For PHP websites the syntax check uses the website's own PHP version. How many versions of a file the history keeps is set by the settings `editor_history_keep` and `editor_history_days` in Tweak Settings. See also the [Code Editor guide](/addons/code-editor).

## FTP accounts

:::steps
1. An administrator opens **Server → FTP server**. If **pure-ftpd** is not installed, press **Install pure-ftpd** (this needs permission to manage packages). Then open **FTP server settings**.
2. Choose the **Encryption**: **TLS required (recommended)** or **TLS optional**, which allows plain FTP that sends passwords unencrypted. The other settings and their defaults are: **Passive ports from** 40110 **to** 40210, **Connections** 50 and **Per address** 8, plus an optional **Public IP for passive mode** (only behind NAT).
3. Save. NimVor writes its own configuration, starts `nimvor-ftpd.service`, and, if the firewall is on, opens port 21 and the passive range. A self-signed certificate is created for the server.
4. For a website, open **Websites → (site) → FTP / SFTP** and press **Add FTP account**. Enter the **Login** (the full login is `<name>@<domain>`), the **Folder** (empty means the whole website; the default is `public_html`), a **Password** (at least 10 characters, or tick **Generate a strong password (shown once)**) and a **Quota (MB)** (0 means none).
:::

Connect with the host name, port 21, **FTP with explicit TLS (FTPS)** and passive mode. Plain FTP is refused while TLS is required.

![Server → FTP server before pure-ftpd is installed (NimVor panel)](/assets/docs/panel-ftp.jpg)

> [!NOTE]
> If another FTP server (the distribution's `pure-ftpd`, `vsftpd` or `proftpd`) is running, setting up NimVor's FTP stops and disables it, and its own accounts are not carried over. Tick the confirmation in the settings window.

## SFTP

On **FTP / SFTP**, the **SFTP access** section has **Allow SFTP for** (the website's account), **Public keys (one per line)**, **Also allow password login** and **Save SFTP access**. You log in as the website's own user on port 22. By default this is file transfer only: the session starts in the website folder, cannot reach anything outside the websites folder and has no shell. Administrators can allow a shell under **Security → Shell access**. The password is the Linux account's own password, which NimVor does not store.

```bash
$ sftp shop@server.example.com
```

(The user name is the website's system user.)

## Terminal

**Websites → (site) → Terminal** opens a shell as the website's user in the browser, after you sign in with that account's Linux password. The session closes after a period without input, when you sign out of the panel and when the account's password or shell access changes, and it is logged. It needs the panel served over HTTPS by Nginx, and shell access turned on for the account under **Security → Shell access**. See [Web terminal](/addons/web-terminal).

## Logs

**Websites → (site) → Logs** shows the website's logs. Pick the log file in the first drop-down (for example `access.log`), how many of the **last lines** to show, an optional **Filter**, switch **Live** on to follow it, **Refresh** to reload and **Download** to save it. Server-wide logs (web server, PHP-FPM, mail, database, security, SSL, system, services, NimVor) are under **Operations → Logs** for administrators.

![The Logs page (NimVor panel)](/assets/docs/panel-logs.jpg)

## Disk usage

**Websites → (site) → Disk usage** measures in the background which folders use the most space and shows size, file count and share per folder, with a separate line for email (mailboxes).

## Where the files are

| Item | Location |
|---|---|
| Website folder | `/home/nimvor/<domain>` by default |
| Document root (new sites) | `/home/nimvor/<domain>/public_html` |
| File manager trash | `<website folder>/.nimvor-trash/` |
| NimVor FTP configuration | `/etc/nimvor-ftp/` (`pure-ftpd.conf`, `accounts.passwd`, `accounts.pdb`, `pure-ftpd.pem`) |
| FTP service | `nimvor-ftpd.service` |
| Deleted websites (root-only trash) | `/var/lib/nimvor-agent/trash` |

## Troubleshooting

:::faq
### FTP connects but the listing hangs
Passive mode needs the passive port range (default 40110 to 40210) open in every firewall in front of the server. Behind NAT, set **Public IP for passive mode**.

### The client says plain FTP is refused
TLS is required by default. Switch the client to explicit FTP over TLS (FTPS), or change **Encryption** to **TLS optional** if you must (not recommended).

### I deleted a file by mistake
Open **Trash** in the File manager and press **Restore**, unless the retention period has passed.

### The Terminal page says shell access is off
Ask the administrator to give the account a jailed or normal shell under **Security → Shell access** and to turn on its SSH/SFTP login.
:::

## Frequently asked questions

:::faq
### Is FTP encrypted?
FTPS accounts require TLS by default, and SFTP works for the website's user without a shell.

### Can a customer reach another customer's files?
No. Every access method is confined to the website's own folder.

### Which archives can I extract?
`.zip`, `.tar` and `.tar.gz`. **Compress** creates `.zip` or `.tar.gz`.
:::

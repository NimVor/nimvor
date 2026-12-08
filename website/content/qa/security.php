<?php

return [
    [
        'id' => 'can-the-firewall-lock-me-out',
        'q' => 'Can the firewall lock me out?',
        'a' => <<<'MD'
No. Every firewall change rolls back unless you confirm it, and the ports for SSH and the panel are checked first.

When you turn the firewall on, NimVor opens SSH, the panel and the agent's listener first. A banner **Unconfirmed change** then counts down from 2:00. If you can still reach the panel, press **Keep change**; if you do nothing, or press **Undo now**, the previous state comes back. The pending rollback is saved on the server, so it also happens if the agent restarts.
MD,
        'related' => [['Firewall guide', '/services/firewall'], ['Security overview', '/features/security']],
        'popular' => true,
        'keywords' => 'ufw firewalld locked out ssh rollback keep change',
    ],
    [
        'id' => 'what-does-modsecurity-do',
        'q' => 'What does ModSecurity do?',
        'a' => <<<'MD'
It checks web requests against the OWASP Core Rule Set. It starts in detection-only mode so you can read the events before turning blocking on.
MD,
        'related' => [['ModSecurity', '/addons/modsecurity']],
        'keywords' => 'waf web application firewall owasp crs',
    ],
    [
        'id' => 'live-kernel-patching',
        'q' => 'Does NimVor sell live kernel patching?',
        'a' => <<<'MD'
No. It shows and enables the service you already have (Canonical Livepatch or KernelCare) and never installs or removes their clients.
MD,
        'related' => [['Secure Kernel', '/addons/secure-kernel']],
        'keywords' => 'livepatch kernelcare reboot',
    ],
    [
        'id' => 'how-are-secrets-handled',
        'q' => 'How are secrets handled?',
        'a' => <<<'MD'
Passwords, tokens and keys are never written to logs, responses or the audit record, and backups are encrypted with AES-256-GCM.
MD,
        'related' => [['Security overview', '/features/security']],
        'keywords' => 'redact password token audit',
    ],
    [
        'id' => 'firewall-lockout-recovery',
        'q' => 'What if I am locked out anyway? How do I get back in?',
        'a' => <<<'MD'
First wait: an unconfirmed firewall or SSH change is undone by itself after 2 minutes. If the panel is still open, press **Undo now**. Open a second SSH session or browser tab to test before you press **Keep change**.

If you pressed **Keep change** too early, or a rule at your provider is the cause, use your provider's web console (not SSH) and turn the firewall off with the system's own command, then switch it on again from the panel:

```bash
$ sudo ufw disable
```

On AlmaLinux, Rocky and RHEL:

```bash
$ sudo systemctl stop firewalld
```

> [!NOTE]
> NimVor manages only this server's firewall. If your hosting provider has its own firewall or security group, it must allow the same ports.
MD,
        'related' => [['Firewall guide', '/services/firewall'], ['Change the SSH port', '/docs/administration/ssh-port']],
        'os' => 'Ubuntu uses UFW (`ufw`); AlmaLinux, Rocky and RHEL use firewalld.',
        'keywords' => 'locked out console recover ufw disable firewalld stop',
        'check' => 'ufw disable and systemctl stop firewalld are the operating systems\' own commands, taken from the firewall guide; they were not run against a host here.',
    ],
    [
        'id' => 'open-a-port',
        'q' => 'How do I open a port in the firewall?',
        'a' => <<<'MD'
:::steps
1. Open **Security → Firewall**.
2. Add a rule for the port (a single rule, or open a component's ports in one change, such as the mail ports). Rules can be allowed, rate-limited, denied or rejected, for a port or an address. Ports that are already allowed are skipped.
3. Within 2 minutes press **Keep change**, or the rule is undone.
:::

Common ports: 22 SSH, 80 HTTP, 443 HTTPS, 3306 MySQL; the panel's own HTTPS port (for example 8443) is opened for you. Never open database or Redis ports to the whole internet; allow a specific address instead, or use an SSH tunnel. If the service still cannot be reached, the listening-ports table shows whether the service listens on `127.0.0.1` only, and your provider's own firewall must allow the port too.
MD,
        'related' => [['Firewall guide', '/services/firewall']],
        'keywords' => 'allow port 80 443 3306 ufw rule',
    ],
    [
        'id' => 'ssh-settings',
        'q' => 'How do I change SSH settings or the SSH port safely?',
        'a' => <<<'MD'
Open **Security → SSH**. It edits **SSH port**, **Root login**, **Password logins**, **Max. attempts per connection** and **X11 forwarding**, and can **Generate a new key** or **Add key** for an account.

Changes are guarded like firewall rules. For a new port NimVor opens it in UFW or firewalld first, checks the SSH configuration, applies it, and only counts the change once SSH answers on the new port; if a step fails it puts the old settings back. Then open a **new** SSH connection from your own computer to the new port before you press **Keep change**: the server cannot see a firewall at your provider. When you confirm, the old port's firewall rule is removed, and fail2ban's `sshd` jail follows the new port.
MD,
        'related' => [['Change the SSH port', '/docs/administration/ssh-port'], ['Security overview', '/features/security']],
        'limits' => 'A plain nftables or iptables firewall that NimVor does not manage stops a port change with instructions instead of being opened.',
        'keywords' => 'sshd port root login password authentication key',
    ],
    [
        'id' => 'brute-force-protection',
        'q' => 'How does brute-force protection (fail2ban) work?',
        'a' => <<<'MD'
Fail2ban watches logs for repeated failures and bans the address for a while. Install **Fail2ban** from **Server → Components**, then open **Security → Brute-force protection**.

:::steps
1. Press **Protection settings** and tick the jails: SSH login failures, repeat offenders, Nginx basic-auth failures, scanners probing for exploits, and clients exceeding Nginx rate limits.
2. Set **Ban (min)**, **Window (min)** and **Attempts**. The recommended values are 60, 10 and 5: five failures within ten minutes ban the address for an hour.
3. List your own addresses under **Never ban**, then press **Test and apply**.
:::

Settings are tested before they are used and the old file is restored if Fail2ban cannot load the new one. Banned addresses appear on the page with an **Unban** button.

> [!WARNING]
> Add the address you manage the server from to **Never ban** before you lower the attempts, or a short ban on yourself can lock you out of SSH.

There is also **Security → Brute Force Protection** (a separate page), which watches failed sign-ins to NimVor, webmail, SSH, IMAP/POP3, SMTP and FTP and has its own whitelist.
MD,
        'related' => [['Fail2ban', '/services/fail2ban'], ['Security overview', '/features/security']],
        'keywords' => 'fail2ban ban unban jail sshd recidive ignoreip',
    ],
    [
        'id' => 'malware-scanning',
        'q' => 'How do I scan my websites for malware?',
        'a' => <<<'MD'
NimVor uses ClamAV. Install **Malware scanner** from **Server → Components** and wait for the first signature download, which can take a few minutes (the page says "No signatures downloaded yet" until then). ClamAV needs memory: the 4 GB or more "full" profile installs it, the "web" profile leaves it out.

- **Scan one website:** open the website, choose **Malware scan** in its menu and press **Scan now**. The result is Clean, Infected or Failed, with the infected files and their signature names.
- **Schedule:** **Security → Malware scan**, **Scan every website**: **Never (manual scans only)** (the default), **Every night**, **Every week**, **Every two weeks** or **Every month**.
- **Quarantine:** **Quarantine infected files** is **off by default**, so scans only report. When on, infected files move to `<website folder>/.nimvor-quarantine/` with no permissions, and an administrator can **Release** a file once it scans clean.

Scans run as the website's own account, so they can only read what that site can read. Uploads and extracted archives in the File Manager are also scanned (on by default when ClamAV is installed).
MD,
        'related' => [['Malware scans', '/addons/malware-scans'], ['Website protection', '/features/protection']],
        'popular' => true,
        'keywords' => 'clamav clamscan virus quarantine freshclam schedule',
    ],
    [
        'id' => 'traffic-and-country-rules',
        'q' => 'How do I limit traffic or block countries for a website?',
        'a' => <<<'MD'
On a website's menu:

- **Traffic protection** adds limits per visitor address. Give a rule a name, choose a folder or exact address (for example `/wp-login.php`), the number of requests per second or minute and a burst. Visitors over the limit get 429, 503 or no answer. Images, style sheets, scripts and fonts are not counted unless you tick **Also count images, style sheets, scripts and fonts**. A site can have up to 20 limits.
- **IP, browser & URL lists** deny or allow by address, browser or URL. An allow entry wins over a deny entry.
- **Country restrictions** refuses visitors from chosen countries, or serves only visitors from them. The country comes from the DB-IP database and is approximate, so use it to cut unwanted traffic, not as a legal barrier.

Allow your own address before you deny a network that contains it. Behind a CDN such as Cloudflare, turn on **Visitor addresses behind Cloudflare** first, or all visitors share one limit.
MD,
        'related' => [['Website protection', '/features/protection']],
        'keywords' => 'rate limit 429 geo country block ip deny allow cloudflare',
    ],
    [
        'id' => 'two-factor-and-api-tokens',
        'q' => 'How do I set up two-factor sign-in and API tokens?',
        'a' => <<<'MD'
**Two-factor sign-in:** each user opens **Profile → Two-factor sign-in** and sets up an authenticator app (any TOTP app); recovery codes are shown once. **Security keys and passkeys** can be added on the same page. An administrator can require it for chosen roles under **Security → Configure Security Policies**.

**API tokens:** open your **Profile**, find the **API tokens** card, enter a **Name**, choose the access, an expiry and the permissions, and press **Create token**. Copy it at once: it starts with `nimvor_` and is shown only once. A token has only permissions its owner holds, and calls it is not allowed to make answer `403 scope_missing`. Send it as a bearer token.

> [!TIP]
> Prefer narrow permissions and a short expiry, and keep tokens out of source control.
MD,
        'related' => [['Security overview', '/features/security'], ['API and plugins', '/features/api']],
        'keywords' => 'totp authenticator passkey 2fa bearer token',
    ],
    [
        'id' => 'hardening-switches-desktops',
        'q' => 'What are the hardening switches, and why are some skipped on a desktop?',
        'a' => <<<'MD'
Under **Security** there are switches for **Shell access** (per website account: Disabled, Jailed or Normal), **Compiler Access** (root-only compilers), **SMTP Restrictions** (only the mail server may open outgoing mail connections), **Outgoing Connections**, **Shell Fork Bomb Protection** (a process cap for ordinary accounts) and **Traceroute Enable/Disable**. SMTP restrictions and outgoing connections need the `nftables` package.

On a desktop or laptop (a display manager is installed and runs or is the boot default), the agent refuses three of them: **Compiler Access**, **Shell Fork Bomb Protection** and **SMTP Restrictions**, because they would break the graphical session or the person's own programs. The setup wizard also leaves the hardening, security defaults, kernel settings, automatic upgrades and firewall steps alone there. You can still force one (`allow_desktop`) if nobody signs in on that screen.

This applies from NimVor 2.16.0. Older releases could turn on the process cap on a desktop and make GNOME fail to start after the next sign-in; the fix for that is in the desktop questions.
MD,
        'related' => [['Security overview', '/features/security'], ['Install NimVor on a desktop or laptop', '/resources/blog/install-nimvor-on-a-desktop-or-laptop']],
        'since' => '2.16.0',
        'min' => '2.16.0',
        'check' => 'The web UI path to force a hardening switch on a desktop was not found; only the agent parameter allow_desktop is confirmed (agent/internal/hardening/actions.go).',
        'keywords' => 'fork bomb compilers smtp restrictions gnome desktop laptop allow_desktop',
    ],
    [
        'id' => 'audit-log',
        'q' => 'Where can I see who changed what?',
        'a' => <<<'MD'
Open **Audit log** under Administration. It lists the time (UTC), user, action, target, result, IP address and details for every privileged action. Passwords, tokens and keys are never written to it. Unban actions, Anti-Intrusion switches and firewall changes are recorded there too.
MD,
        'related' => [['Security overview', '/features/security']],
        'keywords' => 'log history changes who did',
    ],
    [
        'id' => 'anti-intrusion-and-file-integrity',
        'q' => 'What are Anti-Intrusion and File integrity?',
        'a' => <<<'MD'
**Anti-Intrusion** (**Security → Anti-Intrusion**, administrators only) has a master switch and, per account, **Protection** and **Log**. Log records every program an account starts, using the kernel audit system (`auditd`). Protection refuses a blacklist of programs that attackers bring, such as `nc`, `nmap`, `socat` and `tcpdump`, and needs the `acl` package. It blocks nothing until the blacklist has programs, and a blacklist that is too broad can break a site, so read the **Program log** first. It raises the bar but is not a wall.

**File integrity** (**Security → File integrity**) checks package-owned files against the operating system's records, plus a NimVor baseline you can set.
MD,
        'related' => [['Anti-Intrusion', '/addons/anti-intrusion'], ['Security overview', '/features/security']],
        'check' => 'File integrity is described only from the security guide and the menu entry; its page was not read in detail.',
        'keywords' => 'auditd setfacl blacklist program log baseline',
    ],
];

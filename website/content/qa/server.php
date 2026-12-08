<?php

return [
    [
        'id' => 'sudo-nimvor-command-not-found',
        'q' => '`sudo nimvor` says command not found on AlmaLinux',
        'a' => <<<'MD'
On some systems sudo does not search `/usr/local/bin`. Run `sudo /usr/local/bin/nimvor update`, or add that folder to sudo's `secure_path`.

```bash
$ sudo /usr/local/bin/nimvor update
```

From NimVor 2.15.2 the installer also links the command from `/usr/bin`, which sudo searches on AlmaLinux, Rocky Linux and RHEL, so updating once (with the installer, for example `curl -fsSL https://nimvor.com/install | sudo bash`) is enough. The link is never made over a file that is not NimVor's own.
MD,
        'related' => [['Update and check NimVor from the command line', '/resources/blog/update-and-check-nimvor-from-the-command-line']],
        'since' => '2.15.2',
        'os' => 'AlmaLinux, Rocky Linux and RHEL, where sudo uses a fixed secure_path that leaves out /usr/local/bin.',
        'keywords' => 'secure_path sudo: nimvor: command not found rhel rocky',
        'check' => 'Installing an older NimVor than 2.15.2 first needs the full path or an update that runs the newer installer; "from 2.15.2" comes from the CHANGELOG fixed entry.',
    ],
    [
        'id' => 'nimvor-cli-commands',
        'q' => 'Which commands does the `nimvor` command have?',
        'a' => <<<'MD'
`nimvor` is a short command the installer puts in `/usr/local/bin`. It runs the panel's command-line tool as the panel's account and adds nothing of its own. Run it with `sudo`; `sudo nimvor help` prints the list for your version. These exist in 2.17:

| Command | What it does |
|---|---|
| `update [--check] [--version X.Y.Z \| --branch NAME]` | update NimVor, with database migrations; `--check` only reports |
| `url` | print the address to open the panel at |
| `version` | print the installed version |
| `doctor` | check the installation; exit code 1 when something fails |
| `agent:check` | check the connection to the agent |
| `migrate` | apply database migrations |
| `schedule:run` | one monitoring and scheduler pass (the timer runs it) |
| `discovery:run` | read the server's state and store a snapshot |
| `cron:sync` | write every website's cron schedule again |
| `setup:apply --profile=full\|web\|minimal`, `setup:status` | run or inspect the server setup |
| `user:create`, `user:password`, `user:2fa-reset`, `user:verify-ip`, `users:count` | manage panel users |
| `hulk:unblock`, `hulk:geo-import` | brute force protection blocks and country data |
| `modsec:installs`, `modsec:rollback` | ModSecurity installations |

```bash
$ sudo nimvor doctor
$ sudo nimvor user:password admin
```
MD,
        'related' => [['Update and check NimVor from the command line', '/resources/blog/update-and-check-nimvor-from-the-command-line'], ['Installation guide', '/docs/installation']],
        'popular' => true,
        'keywords' => 'cli command line nimvor help doctor update url user:password user:create reset password 2fa',
        'check' => '',
    ],
    [
        'id' => 'setup-wizard',
        'q' => 'What is the setup wizard?',
        'a' => <<<'MD'
**Server, Setup wizard** shows a checklist ("n of m left") and lets an administrator run a server profile from the browser: Full hosting server (4 GB of memory or more), Web hosting only (2 GB or more) or Minimal. You can set the server's host name for email and choose the PHP versions.

Steps already in place are skipped, and the firewall change is kept only after NimVor has checked that SSH, the panel and the agent stay reachable. Keep the page open while it runs. **Close the wizard** hides it.

The same setup runs from the command line, and the last result of each step is shown by `setup:status`:

```bash
$ sudo nimvor setup:apply --profile=web
$ sudo nimvor setup:status
```

On a desktop or laptop the wizard leaves the hardening, security defaults, kernel settings, automatic upgrades and firewall steps alone.
MD,
        'related' => [['What the server profiles set up', '/resources/blog/what-the-server-profiles-set-up'], ['Server management', '/features/server']],
        'keywords' => 'profile wizard checklist setup full web minimal',
        'check' => '',
    ],
    [
        'id' => 'components-vs-packages',
        'q' => 'What is the difference between Components and Packages?',
        'a' => <<<'MD'
**Server, Components** answers "what does this server need?". It lists each part (web server, PHP, database, email, DNS, FTP, caches, security) with a state per step; a step that is not done has a **Fix** button, and installing runs in the background with a job log.

**Server, Packages** is about software on disk. Its **Updates** tab counts pending and security updates and has **Check for updates** and **Install all updates**; its **Components** tab installs optional software, several at once through the **Installation queue**. A **Repair** button finishes an interrupted installation without removing anything.

Removing a component (for example Redis, MariaDB, BIND or ClamAV) is done from Components with **Remove…**, which shows a plan first. Packages are removed but never purged, so data and settings stay on disk.
MD,
        'related' => [['Install and update server components', '/resources/blog/install-and-update-server-components'], ['Remove an installed service without losing data', '/resources/blog/remove-an-installed-service-without-losing-data']],
        'keywords' => 'install packages updates apt dnf repair queue remove component',
        'check' => '',
    ],
    [
        'id' => 'services-page-start-stop-restart',
        'q' => 'How do I start, stop or restart a service?',
        'a' => <<<'MD'
Open **Server, Services**. The first list, **NimVor**, shows the agent, the panel and the scheduler, each with a **Restart** button. The second list shows other services such as Nginx, MariaDB and the PHP-FPM units, with their state, boot setting, process ID and memory, and buttons to reload, restart, stop or start them.

There are guards: Nginx is always tested with `nginx -t` before it is reloaded or restarted, SSH is tested before a reload or restart and cannot be stopped from here, and the agent and the panel cannot be stopped from the panel.
MD,
        'related' => [['Server management', '/features/server']],
        'keywords' => 'systemd systemctl nginx restart stop start reload mariadb php-fpm',
        'check' => '',
    ],
    [
        'id' => 'server-health-disk-swap',
        'q' => 'Where can I see server health, disk use and swap?',
        'a' => <<<'MD'
All three are pages in the **Server** group:

- **Health** lists every check in one place with OK, Attention or Problem and an **Open** button to the page that fixes it. **Check again** reruns them.
- **Disk usage** shows filesystems (used, size and inodes) and, after **Scan the disk**, where the space goes (per website) and the biggest files. Deleting selected files cannot be undone.
- **Swap** shows RAM, swap and swappiness and lets you create, resize or remove the swap file. NimVor changes only its own swap file (`/swapfile`, or Ubuntu's `/swap.img`) and leaves swap on a partition alone; a resize builds the new file next to the old one and puts the old one back if a step fails.
MD,
        'related' => [['Server management', '/features/server'], ['Monitoring', '/features/monitoring']],
        'keywords' => 'disk full space swapfile memory inodes health checks largest files',
        'check' => '',
    ],
    [
        'id' => 'runtimes-nodejs-python',
        'q' => 'How do I install Node.js or Python versions for my websites?',
        'a' => <<<'MD'
Open **Server, Runtimes**, tick the stable versions in **Install Node.js** or **Install Python** and confirm. Each version is downloaded, verified against its published checksum and installed alongside the others. Websites and workers then choose a version.

Removing a version makes workers that use it fail until you change them, so move them first. System interpreters are listed separately and are not touched.
MD,
        'related' => [['Node.js', '/services/nodejs'], ['Python', '/services/python'], ['Run Node.js and Python applications', '/resources/blog/run-nodejs-and-python-applications']],
        'keywords' => 'node python runtime version nvm pyenv worker',
        'check' => '',
    ],
    [
        'id' => 'kernel-and-restart',
        'q' => 'How do I know if the server needs a restart, and how do I restart it?',
        'a' => <<<'MD'
Open **Server, Secure Kernel**. It shows the running kernel, the newest installed kernel, kernel updates waiting and whether a restart is needed. A kernel update takes effect after a restart; a live patching service (Canonical Livepatch, KernelCare or kpatch) applies the same fixes to the running kernel without one. NimVor never installs a live patching client and never restarts the server by itself.

To restart, open **Server**, the **Server settings** tab, and choose **Restart**: pick in 1 minute, 5 minutes, 30 minutes or 1 hour and type the host name to confirm. Logged-in users are warned, you can cancel until then, and websites are down while it restarts.
MD,
        'related' => [['Secure Kernel', '/addons/secure-kernel'], ['The web terminal and Secure Kernel', '/resources/blog/use-the-web-terminal-and-the-secure-kernel-page']],
        'keywords' => 'reboot kernel update livepatch kernelcare restart required',
        'check' => '',
    ],
    [
        'id' => 'change-hostname',
        'q' => 'How do I change the server\'s host name?',
        'a' => <<<'MD'
Open **Server, Server settings** and edit **Host name**. Use a fully qualified name such as `server1.example.com`, and point its DNS A record at the server before you issue its certificate. NimVor updates `/etc/hosts` and, if mail is set up, the mail server, and a link finds the old name left in DNS zones.

The same tab holds the time zone and the root password. You can also give the host name when running a profile with the installer (`--hostname=server.example.com`) or `nimvor setup:apply --hostname=…`.
MD,
        'related' => [['Server management', '/features/server']],
        'keywords' => 'hostname fqdn rename timezone time zone',
        'check' => '',
    ],
    [
        'id' => 'add-a-cron-job',
        'q' => 'How do I add a cron job?',
        'a' => <<<'MD'
Cron jobs belong to a website. Open the website, its **Cron jobs** tab, and press **Add cron job**.

:::steps
1. Choose a **Schedule**: every minute, every 5 or 15 minutes, every hour, every day at 03:00, every Sunday at 03:00, the first day of the month at 03:00, or **Custom…** with five fields such as `30 2 * * 1` (Mondays 02:30).
2. Enter the **Command**. It runs in the website's folder; for a Laravel site that is the scheduler, `php artisan schedule:run`.
3. Optionally add a description, and switch on mailing of the output to yourself.
4. Press **Add job**.
:::

Jobs run as the website's own system user, never as root, and times use the server's time zone. Each job has **Run now**, edit, pause (the switch keeps it without running it) and delete, plus a **Logs** button that shows the output of its runs. How many jobs a customer may have comes from the hosting plan.

The **Cron Jobs** page in the main menu is different: a read-only list of every scheduled task found on the server (system ones, packages and users), with passwords on command lines hidden.
MD,
        'related' => [['Schedule cron jobs and run workers', '/resources/blog/schedule-cron-jobs-and-run-workers']],
        'keywords' => 'crontab schedule scheduler run as user logs output email laravel wordpress wp-cron',
        'check' => '',
    ],
    [
        'id' => 'monitoring-and-alerts',
        'q' => 'How does monitoring and alerting work?',
        'a' => <<<'MD'
A timer, `nimvor-scheduler.timer`, runs one monitoring pass every 5 minutes: it records metrics, website resource use and checks, evaluates alerts, starts due backups and applies retention. Check that the timer is active if charts show gaps or alerts do not update.

The **Monitoring** menu has three pages: **History and alerts** (CPU, memory, load, fullest disk and network for 24 hours, 7 or 30 days, with active alerts on top), **Live** (current CPU, network, busiest and largest processes, disks) and **Processes** (administrators can ask a process to stop or kill it). There is only ever one open alert per problem: it closes by itself when the problem is gone, and you can **Acknowledge** or **Resolve** it from the dashboard's Alert center.
MD,
        'related' => [['Monitoring', '/features/monitoring'], ['Set up alerts and thresholds', '/resources/blog/set-up-alerts-and-thresholds']],
        'keywords' => 'alert center history live processes scheduler timer metrics charts acknowledge resolve',
        'check' => '',
    ],
    [
        'id' => 'alert-thresholds-and-webhook',
        'q' => 'Where do I set alert thresholds and send alerts to Slack or another service?',
        'a' => <<<'MD'
Go to **Settings** and choose **Monitoring and alerts**. The defaults are:

| Alert | Default |
|---|---|
| Disk usage | 90 % |
| Memory usage | 95 % for two samples in a row |
| Load per CPU core | 2 |
| Website down | 2 failed checks in a row |
| Slow website (ms) | 0 (off) |
| Missing backup (days) | 3 |
| Security updates waiting | 1 |
| Mail queue (deferred messages) | 50 |
| Disk filling (days until full) | 14 |

A value of 0 turns off the rules that allow it (slow website, missing backup, security updates, mail queue, disk filling). The optional **Alert webhook URL** takes an `https://` address that receives alerts as JSON, `{"text": …}`; it works with Slack, Mattermost, Discord (the `/slack` address) and ntfy. Keep the URL private. On the **Notifications** page, **Email me about failures and alerts I can see** sends them to your address.
MD,
        'related' => [['Set up alerts and thresholds', '/resources/blog/set-up-alerts-and-thresholds'], ['Monitoring', '/features/monitoring']],
        'keywords' => 'webhook slack discord ntfy mattermost email notifications threshold settings',
        'check' => '',
    ],
    [
        'id' => 'manage-other-servers',
        'q' => 'How do I manage another server from this panel?',
        'a' => <<<'MD'
On the other server, install only the agent, reachable by this panel's address over TLS:

```bash
$ curl -fsSL https://nimvor.com/install | sudo bash -s -- --agent-only --enable-writes --remote-access=0.0.0.0:8443 --allow-from=PANEL_IP
```

It prints an agent address, a certificate pin (`sha256//…`) and a token. In this panel open **Server, All servers**, press **Connect a server** and enter a name, the agent address, the pin and the token. Compare the pin over a channel you trust, such as your SSH session. The token is stored encrypted, and the panel refuses to send it to a server that does not present exactly the pinned key.

Open the port in that server's firewall for this panel's address only. **Remove** only makes the panel forget the server; nothing changes on the server itself.
MD,
        'related' => [['Server management', '/features/server'], ['Installation guide', '/docs/installation']],
        'keywords' => 'remote server agent-only multiple servers pin token connect',
        'check' => 'The one-line example passes --agent-only options through the bootstrap script; the documented form uses ./installer/install.sh directly. The pass-through is by the bootstrap design but this exact combination was not run.',
    ],
];

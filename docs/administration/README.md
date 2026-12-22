# Administration

## Roles and permissions

| Role | Intended for | Can |
|------|--------------|-----|
| Administrator | owners | everything |
| Operator | day-to-day operations | websites, PHP, databases, certificates, files, jobs, services, Redis, discovery; view security and the audit log. Not users, settings, security changes or reboots |
| Viewer | read-only stakeholders | dashboard, monitoring, server, services, websites, PHP, databases, SSL, cron, backups |
| Reseller | selling hosting | their own customers (within their plan) and those customers' websites |
| Hosting customer | website owners | only their own websites, databases, files, jobs and backups, within plan limits |

Custom roles (Administration → Roles) combine any permissions with either
*all resources* or *own resources* scope. Plugins can add permissions; they
are granted to administrators when the plugin is enabled.

The role editor lists, under every permission, the pages it opens
("Opens: Security › ModSecurity · Web terminal…"). The list is built from
the panel's routes, so new pages appear in it without a separate update.
A search box finds a permission by name or page; "All" / "None" tick a
whole group.

Built-in roles can be changed too (Operator, Viewer, Reseller, Hosting
customer):

- The change is kept when NimVor is updated. The role shows *changed*.
- If an update adds default permissions the role lacks, the editor lists
  them.
- **Reset to NimVor defaults** brings back the defaults.

Three limits keep this safe:

- **Administrator always has every permission.** It cannot be edited, so
  the server is never left without a full administrator.
- **Nobody can grant a permission they do not hold themselves**, to any
  role, including their own. A user who can edit roles cannot raise
  their own access this way.
- **Own-scope roles (Reseller, Hosting customer) take only hosting
  permissions**, plus users and plans for resellers. Server-wide
  permissions (server, security, packages, settings…) are locked for them,
  because they would reach beyond the account's own objects.

Permissions are defined in code (`panel/app/Security/Permissions.php`) and
synchronised into the database by `bin/nimvor migrate`. At least one active
administrator must always exist: the panel refuses to delete, disable or
demote the last one. Users cannot delete or disable themselves.

## Sessions and sign-in

- Passwords: Argon2id, minimum 12 characters, must not contain the username.
- Throttling: 5 failures per username or 10 per IP in 15 minutes lock sign-in.
- Sessions end after the idle timeout (setting) or 12 hours, and immediately
  when the user's password changes or the account is disabled.
- **Two-factor sign-in:** each user can turn it on under *Profile* by
  scanning the QR code with any TOTP authenticator app (6 digits, 30 s).
  Administrators can require it per role (*Roles → role → Sign-in
  policy*); members without it can then only reach their profile until they
  set it up. A code works once; the previous
  and next codes are accepted for clock drift. Ten single-use recovery codes
  are shown once. Five wrong codes end the attempt and count towards the
  sign-in throttle. Administrators can reset a user's two-factor sign-in on
  the user's edit page (after verifying who is asking), or with
  `bin/nimvor user:2fa-reset <username>`.
- **Security keys and passkeys (WebAuthn):** under *Profile → Security keys*
  a user adds hardware keys (YubiKey, Titan…) or platform passkeys; up to
  ten per user. A key counts as two-factor sign-in, also for roles that
  require it; users with both a key and an authenticator app can use
  either. Keys are bound to the panel's address (the public panel URL when
  set), so they need HTTPS (or `localhost`) and do not work on a phishing
  site. The signature counter is checked to detect copied keys. Removing a
  key asks for the password; an administrator's two-factor reset removes
  the keys too.

## Forgotten passwords

When email is set up (*Settings → Email*) and the public panel URL is set,
the sign-in page offers *Forgot your password?*. The answer is the same
whether or not the account exists; the link is single-use, valid for 30
minutes, limited to three per account and ten per address per hour, and
never built from the request's host name. Two-factor sign-in is still
required afterwards. Without email, reset passwords on the server with
`sudo nimvor user:password <username>`.

### Code editor

Opening a file from the File Manager opens the code editor (`/sites/{id}/files/edit`):
CodeMirror 6, loaded only on that page, with its languages split into chunks that load when a
file of that type is opened. **Why CodeMirror and not Monaco:** the panel's Content-Security-Policy
(`script-src 'self'`, `style-src 'self'`, no CDN) and its offline, vendored assets; Monaco needs web
workers, a loader and a bundle several times larger, and the project already ships CodeMirror 6 for the
PostgreSQL SQL editor. The editor is mounted in a shadow root so its styles apply without loosening the
policy. The built files are committed (`panel/public/assets/vendor/code-editor/`); rebuild with
`scripts/build-code-editor.sh` (needs Node.js, never needed on a server).

* **Languages:** PHP (with HTML), HTML, CSS/SCSS/LESS, JavaScript, TypeScript, JSON, XML, YAML, SQL,
  Markdown, Bash, Python, Go, INI, Apache configuration, NGINX configuration, plain text. Detected from
  the file name (`.htaccess`, `.env`, `nginx.conf` …) and changeable from the status bar.
* **Editing:** line numbers, indentation (Tab/Shift+Tab, size and tabs/spaces), bracket matching and
  closing, code folding, multiple cursors (Ctrl+Alt+↑/↓, Alt+click, Ctrl+D), find and replace (case, whole
  word, regular expression), go to line, comment toggling, word wrap, a minimap, sticky scroll (the
  enclosing class or function headers), light/dark/follow-the-panel theme, font and size, read-only mode,
  and completion with hover documentation for PHP. **PHP completion is basic, not IntelliSense:** keywords,
  about sixty common built-in functions with their signatures, variables and class names of the open
  file, from a local table; it does not know the project's other classes.
* **Tabs and tree:** several files open at once, an unsaved marker on the tab, close/close others/close
  all, a lazily loaded file tree (new file, new folder, rename, delete to the website's trash, refresh,
  drag a file onto an editor to open it), breadcrumbs, recent files and folders (kept in the browser),
  **Quick open** (Ctrl+P, searched on the server by name; `name:12` jumps to a line), a **command palette**
  (Ctrl+Shift+P), a split editor (right or below, optional synchronised scrolling) and Save all.
* **Saving is safe:** a save is refused when the file changed since it was opened (modified time), and
  the dialog offers *Reload from disk* (your version stays in its own tab), *Compare changes* and *Save my
  version anyway*. Writes are atomic and keep the file's permissions and the account as owner. Before a
  file is overwritten its previous content is kept as a **version** (see History). A file changed on the
  server while open is noticed when the window gets the focus again. Leaving or closing with unsaved
  changes asks first. Optional: auto-save 1.5 s after typing stops, format on save.
* **PHP tools** (PHP websites): *Syntax check* runs `php -l` of **the website's own PHP version** (the CLI
  of the same minor version as its PHP-FPM pool; the status bar names both) on the text in the editor,
  sent on standard input, as the website's own account (never root) in its resource slice, without `php.ini`
  and with a 10 s limit. It never runs the code and no path from the browser reaches a command line. The
  setting *PHP syntax check before saving* is *check and ask when it fails* (default), *check and show
  problems, never block* or *off*. *PHP information* shows the version, the pool's process manager and the
  enabled extensions; PHP settings stay under *Website → PHP & settings*.
* **Format:** JSON is reformatted; for every other language only whitespace is tidied (trailing spaces, one
  final newline), as one undoable step. **No PHP code formatter is provided:** PHP-CS-Fixer and PHPCBF are
  not installed by NimVor and are not on the agent's allowlist; installing one globally is a server-wide
  decision this feature does not make. Formatting a selection is not offered.
* **Search in files** (Ctrl+Shift+F): the current file, open files (including unsaved text), the folder of
  the open file, the document root, the whole website or a folder you type; plain text or regular
  expression, case, whole words, file filters (`.php, *.js`) and left-out folders (default `vendor,
  node_modules, cache, .git`). Results are grouped by file with the matching lines; click one to open it at
  that line. The agent searches (`files.grep`) with bounded work: at most 50,000 files, 2 MB per file, 1,000
  matches and 20 s; binary files and symbolic links are skipped and expressions run in linear time (Go RE2).
  **Replace in files** first previews the files and lines, then replaces only the ticked files
  (`files.replace`), keeping each file's previous version, its permissions and ownership, and skipping a
  file that changed while it ran.
* **File history:** a version is kept before each overwrite from the editor, a replace in files or a restore,
  in `.nimvor-history` in the website's folder (outside the document root, owned by the account, mode 0600,
  invisible to the File Manager). Per file the newest *N* versions are kept (default 10) for *D* days
  (default 7) - *Settings → General*, "Code editor" items - and the newest is always kept. The History dialog compares any version
  with the editor (side by side, changes marked), downloads it or restores it (the current content is kept
  as a version first, so a restore can be undone). A renamed file starts with a new history.
* **Preview** opens the saved file on the website's own hostname and HTTPS in a new tab (files under the
  document root only); nothing is run by the editor. **Terminal** opens the existing website terminal in a
  new tab, with its usual authorisation and isolation; the editor does not embed a shell of its own.
* **Settings** (theme, font, size, tab size, spaces, wrap, minimap, sticky scroll, line numbers, folding,
  auto-save, format on save, PHP check) are stored per user (`users.editor_prefs`), checked and bounded on
  the server.

Security: every operation goes through the File Manager API, which resolves the website from the URL (a
customer reaches only their own websites) and passes only known fields to the agent, which confines every path
to the website folder (`os.Root`: no traversal, no symbolic-link escape), refuses `.nimvor-` names and
limits sizes (2 MB to open, 2 MB to check). The history retention and the PHP version of a syntax check are
set by the panel, never taken from the browser. File contents are only ever put in the page as text.

## Email

*Settings → Email* configures SMTP (TLS on 465 or STARTTLS on 587, with
certificate verification; unencrypted only to a relay on this server). The
password is stored encrypted. Alerts go to the addresses under *Send
alerts to* in addition to the optional webhook. *Send test message to me*
checks the settings.

## Settings

| Setting | Default | Notes |
|---------|---------|-------|
| Panel name | NimVor | header and title |
| Session idle timeout | 30 min | 5–1440 |
| Discovery cache | 300 s | 0 = always ask the agent |
| Dashboard refresh | 10 s | 3–300 |
| Certificate warning | 14 days | highlight threshold |

Infrastructure settings (paths, cookies, proxies) are in `/etc/nimvor/panel.php`.

### Basic WebHost Settings

**Administration → Basic WebHost Settings** has the essentials of a new
server, in four tabs:

- **Contact information:** the server contact email, which receives alerts
  and notifications through the email settings.
- **Basic configuration:** the host name (changed on the Server page), the
  panel's name and public URL, the default IPv4 address for new DNS zones
  (the server's addresses are offered), and the hostmaster address.
- **Name servers:** up to four, used in the NS records of new zones.
- **New accounts:** what the forms for a new account or website start with:
  - the hosting plan and PHP version (when that version is not installed,
    the newest installed one);
  - DKIM, SPF and DMARC records;
  - email routing;
  - the spam filter and the Spam folder.

  Each can still be changed in the form.

### Tweak Settings

**Administration → Tweak Settings** lists every panel setting in tabs:
General, Accounts and websites, DNS, SSL/TLS, Monitoring, Security,
Security policies and Brute force protection.

- **Each setting** shows its description, its default and its key.
- **Changed settings** are marked *Changed* and have **Reset to default**.
  **Reset this tab to defaults** resets the whole tab.
- **The search** looks through every tab at once (name, description or
  key). **Only settings changed from the default** lists what differs.
- **Saving** checks every value, saves only that tab and records the
  change in the audit log.

Rules:

- Security policies and brute force protection are changed by
  administrators only, as on their own pages.
- Saving brute force settings applies its rules at once.
- Two settings are changed only on their own page, because turning them
  on also keeps you from being locked out: brute force protection itself
  (your address is whitelisted) and "Limit logins to verified IP
  addresses" (current addresses count as verified). Tweak Settings shows
  them with a link.
- The Settings page and the pages that own settings stay as they were.
  They all edit the same values.

## Audit log

Recorded: sign-in success/failure/throttling (including the two-factor
step), sign-out, CSRF rejections, access denials, user, role and plan
changes, password and two-factor changes, settings changes, discovery runs,
and every change made through the agent (websites, databases, certificates,
files, jobs, backups, firewall/SSH/Fail2ban, packages, reboots, imports,
API token use, plugin actions). Each entry has user, action, target,
result, IP, user agent and redacted details. Filter by action prefix
(e.g. `user.`), user, result or free text.

The scheduler keeps the audit log for 365 days; set
`'audit' => ['retention_days' => N]` in `/etc/nimvor/panel.php` to change
that (`0` keeps it forever). Each removal is itself recorded
(`audit.pruned`, with the count). Job history is kept 90 days after a job
finished, deployment history 90 days (always the latest 20 per website).

## Notifications

The bell in the top bar and **Notifications** list the results of
background jobs and monitoring alerts:

- **Failures** of any job, whoever started it and whether or not anyone was
  watching: the scheduler checks unfinished jobs every pass.
- **Finished** long jobs: backups (manual and scheduled), restores,
  deployments (panel and webhook), application installs, imports,
  installs of PHP and services, server configuration backups. Quick jobs
  (cron "run now", compressing or extracting files) are reported only when
  they fail.
- **Refused deploy webhooks** (a wrong signature, at most once an hour; a
  replayed delivery) and deployments or scheduled backups that could not
  start.
- **Monitoring alerts** when they open and when they resolve.

Who sees a notification follows the usual scope. Administrators and other
"all"-scope roles see everything. A customer sees their websites' job
results and alerts (certificate, backup) and their own quota alerts, and a
reseller also their customers'. Server matters (packages, services,
disk, memory, load, the agent) are for "all"-scope roles only. A website
that changes owner takes its notifications with it; deleting it removes
them. Website owners can open the log of any job on their website from its
notification.

Read state is per user. Each user can switch on **Email me about failures
and alerts I can see** on the page; failures and alerts are then emailed
through the panel's email settings, one message per recipient. Messages
are short and redacted: the full log stays in the panel.

Notifications are kept 90 days (at most 1000 per website). The bell's
count refreshes every minute while the tab is visible; that request does
not count as activity, so an idle session still signs out. The permission
is `notifications.view` (in every default role).

## Discovery

*Server → Discovery* shows counts, warnings encountered while reading
configuration, and snapshot history. **Re-scan** asks the agent for a fresh
inventory; it only reads. A changed checksum between snapshots means the
server configuration changed.

## CLI

```bash
export NIMVOR_CONFIG=/etc/nimvor/panel.php
sudo -u nimvor -E php /opt/nimvor/panel/bin/nimvor migrate
sudo -u nimvor -E php /opt/nimvor/panel/bin/nimvor user:create alice alice@example.com --role=operator
sudo nimvor user:password alice
sudo -u nimvor -E php /opt/nimvor/panel/bin/nimvor user:2fa-reset alice
sudo -u nimvor -E php /opt/nimvor/panel/bin/nimvor user:verify-ip alice 203.0.113.5
sudo -u nimvor -E php /opt/nimvor/panel/bin/nimvor hulk:unblock 203.0.113.5
sudo -u nimvor -E php /opt/nimvor/panel/bin/nimvor agent:check
sudo -u nimvor -E php /opt/nimvor/panel/bin/nimvor discovery:run
sudo -u nimvor -E php /opt/nimvor/panel/bin/nimvor schedule:run   # normally run by nimvor-scheduler.timer
sudo -u nimvor -E php /opt/nimvor/panel/bin/nimvor doctor
```

## Navigation and dashboards

- **Global search:** press **Ctrl+K** (⌘K on a Mac) or click *Search tools*
  in the top bar, type a few letters and press Enter to open the first
  match. It lists quick actions (create a website, a hosting account or a
  panel user) and every area the signed-in user may open; areas a role or
  plan does not allow are not listed.
- **Administrators' dashboard:** a welcome strip with the server's name,
  uptime, alerts and quick actions; live CPU, memory, disk and load; server,
  services, websites, network and recent activity; and *Tools & settings*,
  every area grouped as in the sidebar.
- **Resellers' dashboard:** their customers (plan, websites, status), their
  websites, plan use (limits with bars, unlimited resources listed) and
  recent notifications, with quick actions. It shows nothing about the
  server itself.
- Hosting customers keep the simple layout (their websites, no sidebar).

## List pages for administrators and resellers

*Websites*, *Databases*, *FTP* and *Security* share one layout: an info
bar (for example the FTP address or the database host and port), a row
of actions with the service and its version, and a table with its
operations inline (`Manage | Log | ⋮`). Search, filters (status,
Inbound/Outbound, rule kind) and paging (10–100 rows, *Goto*, *Total*)
work in the page without reloading; the chosen page size is remembered
in the browser.

- **Websites** is a table for administrators and resellers (cards on
  request): the status switch disables or enables a website after a
  confirmation; *Backup* counts completed backups and links to the
  website's backups; *SSL* shows the days left on the certificate from
  the latest discovery (orange from the warning threshold under
  Settings, red once expired). Resellers see the certificates of their
  own websites only.
- **Security → Overview** counts SSH logins of today, yesterday and the
  last 7 days (accepted and failed, from the journal of `sshd`, also
  `sshd-session` on OpenSSH 9.8+), shows the last SSH and panel sign-ins,
  and rates the server from 0 to 100 from the security checks: a passed
  check counts fully, a warning half, weighted by severity (high 3,
  medium 2, low 1); informational checks do not count.
- **Security → Firewall** lists the rules with their protocol, port,
  source and direction, and whether a program listens on the port
  (*Listening*, *Local only* for 127.0.0.1, *Not listening*, read from
  `/proc/net`). The switch turns the firewall on or off (with the same
  2-minute confirmation as before).

## Websites for hosting customers

Hosting customers (own-scope roles that do not manage users) get a simple
layout without the sidebar. Their home page is their websites as cards
(search, sort by creation date or name, filter by status, "Create site").
Administrators see the same cards through the cards/list switch on
*Websites*.

**Creating a website** is a four-step wizard on *Websites → Create site*:
what you are hosting (PHP, static, Node.js, Python, reverse proxy), the domain
and aliases (and, for administrators, the system user and owner), the type's
settings (versions, port, document root, PHP limits), and a review. The last
step can open the app installer once the website exists. It is one ordinary
form (same fields as before); without JavaScript every step is shown at once.
After a validation error it opens at the first step with a problem.

Opening a website shows its details (site user, root directory, IPv4,
PHP handler and version, site and database size, SSL, last backup) and
**Site managing**: tiles for FTP accounts, Files, Databases, Domains (DNS),
SSL, Scheduler (cron), Mail, Backup copies, Site access (SFTP), Traffic protection, IP, browser & URL lists, Country restrictions, Traffic report, Headers & cache, Settings,
PHP settings, Redirects, Applications, Git, Workers, Redis, Logs, Statistics,
Subdomains, Addon domains and Manual settings (Advanced), plus
**Search…** (press `/`). *Delete the website* leads to the typed
confirmation under Advanced and removes everything that belongs to the
website: its databases (and the database users only they used), its email
domain with all mailboxes and aliases, cron jobs, workers and statistics. The
system user stays unless its option is ticked, and if one removal fails the
website is left in place. *Disable the website* asks first.
Administrators also have the website's menu in the sidebar.

**Redirects** (website → *Redirects*) lists the website's redirects, one record
each, with *Add redirect* (a window asking for the type — permanent 301 or
temporary 302 —, the address to redirect and where it goes) and *Delete*.
A redirect matches that exact address; each is checked (no loops, no duplicates,
at most 100) and applied with the website's configuration, which is undone if the
agent refuses it. **PHP settings** holds everything PHP: the PHP version, the
process limits and security profile, and the website's own `php.ini` directives.
**Settings** keeps domains, application type, the document root and request
limits.

**HTTP/3 (QUIC)** (Server → Web server → *HTTP/3*, from 2.24.0). One switch for every
HTTPS website of Nginx. `webserver.http3` reports whether it can work (Nginx 1.25.1 or
newer with `--with-http_v3_module` in `nginx -V`, and Nginx as the active engine), whether it
is on, how many websites carry it, whether Nginx listens on UDP 443, and whether the
firewall (UFW or firewalld) allows UDP 443; `webserver.http3_set` turns it on or off. It writes
`/etc/nginx/nimvor-http3.conf` (`listen 443 quic; listen [::]:443 quic; http3 on; quic_retry on;`
and `add_header Alt-Svc 'h3=":443"; ma=86400' always;`), which every HTTPS website includes
right after the TLS profile include (websites written earlier get the include added; a website
without the TLS include is left as it is), and a default server `nimvor-http3-default.conf` with
`listen 443 quic reuseport default_server; ssl_reject_handshake on;` (nginx wants exactly one
`reuseport` per address). Off empties the snippet and removes the default server; the websites
keep their include. The change is checked with `nginx -t`, reloaded, and restored on failure.
SELinux is told that the web server may use UDP 443 (`semanage port -t http_port_t -p udp`). The
firewall is never changed by NimVor: the card says when UDP 443 is closed. Audited as
`webserver.http3`.

**Wildcard certificates** (website → *SSL*, from 2.23.0). A certificate for
`example.com` and `*.example.com` is issued with the DNS-01 challenge: certbot runs
`certbot certonly --manual --preferred-challenges dns` with an auth and a cleanup hook,
`<state>/acme-dns-hook.sh auth|cleanup`, which runs `nimvor-agent acme-dns-hook`. The hook
does nothing itself: it reads `CERTBOT_DOMAIN` and `CERTBOT_VALIDATION`, and asks the
running agent (`ssl.dns_challenge`, over its socket with its own token) to add or remove
the TXT record at `_acme-challenge.<domain>`. The action only works for a domain whose
wildcard certificate was set up here (`<state>/acme-dns.json` maps the domain to its DNS),
so it cannot be used to write records for any other name. Two providers:
*This server's DNS* edits the zone file NimVor renders (a TXT line added to the file's text
and the serial raised, then checked with the nameserver's own checker, loaded and verified, as
for any zone change; the panel's records are untouched and its next push leaves the finished
challenge out); *Cloudflare* uses the website's own API token (or the server's), which the
panel sends to the agent with `ssl.dns_credentials` and the agent keeps per domain in
`<state>/acme-dns-<domain>.cloudflare.token` (mode 0600, never returned). The certificate is
stored under the domain's own name, so it replaces that website's certificate and certbot's
timer renews it through the same hooks. The website's subdomain websites are switched to it
unless they carry an uploaded certificate. The hook needs the agent running with write
actions on, as the panel does. Audited as `ssl.wildcard`.

**.htaccess on Apache** (website → *Advanced*, from 2.21.0). Off by default
(*Ignored*): Nginx never reads `.htaccess`, and NimVor keeps both engines
behaving alike. *Common directives* writes `AllowOverride FileInfo Indexes
Options=Indexes,MultiViews,SymLinksIfOwnerMatch` for the website: rewrites,
redirects, headers, error pages, expiry and index settings work; `AuthConfig`
and `Limit` (which carry `Require`) are left out, so a file inside the website
cannot replace NimVor's access lists, password protection or country rules, and
`php_value` is refused (PHP-FPM takes its settings from the website's PHP
settings page). A folder whose `.htaccess` uses a directive that is left out (for example `Require all denied` or
`Deny from all`) answers *500 Internal Server Error* instead of being served: Apache refuses the
directive, so the folder is closed rather than opened (checked with a real Apache). *Every directive* writes `AllowOverride All`. The setting is
saved while Nginx runs and applied when the website is written for Apache; the
migration preview warns that the rules in `.htaccess` stop working on Nginx.

**Page cache on Apache** (from 2.21.0): the website's page cache is rendered as
mod_cache_disk (`CacheRoot /var/cache/nimvor-apache-cache/<id>`, owned by the web
server's account, mode 0700) with the Nginx rules for what is never cached. Both the
request header `Cache-Control: no-cache` and the `no-cache` variable are set for a
skipped request (signed-in, sensitive or listed path, query string, cookie): the
header stops the cached page being served, the variable stops the response being
stored. A response that sets a cookie is marked `private`. The agent's cleaner
(every 10 minutes) removes pages older than a day and trims each website's folder to
256 MB, oldest first. *Empty the cache* clears both engines' folders.

**TLS profile and certificates on Apache**: the server-wide TLS profile is written
as server-level `SSLProtocol`, `SSLCipherSuite`, `SSLHonorCipherOrder` and
`SSLSessionTickets` in the live Apache instance. Changing a service certificate or
the profile re-renders the live instance and restores the previous state if Apache
refuses the new one.

**Sitemap discovery** (from 2.22.0): *By visiting its pages* builds the list by
opening the website's pages from the server itself and following their links, for
websites whose pages a script makes. The agent connects to this machine's own
address (`127.0.0.1:80/443`, or the website's own address when it listens on one)
using the website's name; certificate checks are off because the connection never
leaves the machine. One page at a time with a 100 ms pause; a 429 or 503 is waited
out (`Retry-After`, at most 30 s) and retried up to five times, so a traffic limit
slows it down but cannot stop it. It follows only same-host links without a query
string, skips asset files and `rel="nofollow"` links, honours `robots.txt`,
`noindex` (meta and `X-Robots-Tag`) and canonical addresses, and also reads the
website's own sitemap for addresses no link leads to. It is an agent job (`jobs.get`
holds the result: pages listed, visited, unreadable, and whether it stopped at the
page or time limit); the panel tracks it, links its log, and reads the result on the
next page view or scheduler pass. Before writing any `sitemap.xml` the agent asks
the website for `/sitemap.xml`: a sitemap served by the application is never hidden
by a file unless the customer chose to replace it.

**Sitemap** (website → *Sitemap*, from 2.20.0) writes the website's `sitemap.xml`.
*Generate now* builds it at once; *Generate the sitemap automatically* repeats it
every day or every week from the scheduler pass (`bin/nimvor schedule:run`). The
agent builds it **from the website's files** (`files.sitemap`): no request reaches
the web server, so traffic limits, country rules, the firewall and logins cannot
block or slow it, and visitors pay nothing for it. `.html`, `.htm`, `.xhtml` and
`.shtml` pages and folders with an index file are listed with their modified date;
hidden and system folders (`wp-admin`, `wp-includes`, `wp-content`, `vendor`,
`node_modules`, …), pages with `noindex`, addresses `robots.txt` disallows for all
crawlers and the folders the customer lists are left out. Options: list PHP scripts
as pages, add addresses that are not files (a shop or blog a script creates), and add
a `Sitemap:` line to `robots.txt` (created when missing, nothing else changed).
Above 50,000 addresses (or about 45 MB) it writes `sitemap-1.xml`, `sitemap-2.xml`…
and a `sitemap.xml` index, and removes parts it wrote earlier that are no longer
needed. A `sitemap.xml` NimVor did not write (a plugin's, or by hand) is never
replaced unless the customer turns on *Replace a sitemap.xml that NimVor did not
create*. Files are written atomically as the website's own user. Generation is
audited (`sitemap.generate`, `sitemap.settings`).

### PHP configuration files (per website)

Customers' `php.ini` and `.user.ini` are applied automatically; see [Per-website php.ini and .user.ini](php-config.md) for how they work, the precedence and the limits.

### Environment variables (per website)

Website → **Environment** (permission `websites.manage`: the website's owner or
an administrator) and the **Environment** entry of the Websites list's
three-dot menu edit a website's variables as `NAME=value` lines (`#` starts a
comment; `export` is accepted; a value may be wrapped in single or double
quotes). The panel stores the set encrypted (`site_env`), never logs or audits
values, and sends it with the website's spec on every apply. The agent
validates again (names `^[A-Z][A-Z0-9_]{0,63}$`, at most 100 variables of 4096
characters, no reserved names such as `PATH`, `HOME`, `LD_*`, `PHP*`,
`HTTP_*`, `SERVER_*`, `NIMVOR_*`; no single quote or control character in a
value) and writes `env[NAME] = 'value'` lines into the website's PHP-FPM pool,
which is owned by root and not readable by website accounts. Background
workers of the website receive the same variables (the worker's own win) and
are re-applied when the set changes. A refused change restores the previous
variables.

### Quick PHP-FPM and Nginx settings (Websites list, administrators)

The three-dot menu of each website on **Websites** has **PHP-FPM** (PHP
websites) and **Nginx** entries that open a window. Both are for
administrators only; customers keep the pages they already have.

* **PHP-FPM** saves through the same validated path as the PHP settings page.
* **Nginx** stores per-website tuning (`websites.nginx_settings`): read, send,
  request-body and keep-alive timeouts, the PHP response buffer, gzip on/off
  and level, a per-connection speed limit, and up to 20 extra directives from
  a fixed allowlist (buffer sizes, timeouts, gzip details). Values may contain
  only letters, digits and `. _ : / * + -`, so a line can never carry a
  variable, brace, quote or semicolon, and `root`, `include`, `location`,
  `alias` and the like are refused. The panel checks the fields and the agent
  checks them again when it renders the website's Nginx file; the new file is
  tested with `nginx -t` and the previous one is restored if Nginx refuses it.
  Empty fields keep the server-wide values.

### Security headers and cache rules (per website)

**Headers & cache** (website → *Headers & cache*, permission
`websites.manage`; the owner of a website or an administrator) lets the owner
choose, per website, which security headers browsers receive and how they may
cache the website. It is the only place customers influence Nginx
configuration, and they never write directives: every setting is a choice from
a fixed list or a value checked against a strict grammar, rendered by NimVor's
own template. The agent checks the same rules again, runs `nginx -t` and keeps
the previous working file if anything fails; the panel keeps the previous
choices too.

Security headers: framing protection (`X-Frame-Options` together with CSP
`frame-ancestors`: off, same origin, deny, or a list of https:// sites),
Content Security Policy (validated directive and source grammar, optional
report-only mode, no `frame-ancestors`, which the framing option owns),
Referrer-Policy presets, Permissions-Policy presets or validated custom
directives, and HSTS (lifetime, include subdomains, preload). HSTS is
available only for a website with a certificate and plain HTTP redirected to
HTTPS, and is dropped from the configuration if that stops being true.
`X-Content-Type-Options: nosniff` is always sent by the server and is not a
setting. Saving a headers policy replaces the older "recommended security
headers" switch and HSTS flag of the SSL page, so no header is sent twice.

Cache rules: a browser-cache lifetime for static assets (`expires`, 1 minute
to 1 year), a policy for application-generated pages (leave to the
application — the default —, always revalidate, never store, or a short public
cache of 30 seconds to 1 hour) and extra paths that are never cached
publicly. Whenever a cache rule applies, these always get
`Cache-Control: private, no-store`, whatever the website chooses: sign-in and
administration paths, accounts, carts and checkouts, API endpoints, requests
with an `Authorization` header or a session/sign-in cookie, responses that set
a cookie, and every request other than GET and HEAD. A `Cache-Control` the
application sends itself is never doubled or overridden for ordinary pages.
The rules above are browser/HTTP cache policy. The server-side **page cache** is
separate and described next.

**Page cache (PHP websites).** Turn on *Page cache* on the same tab to let
Nginx keep finished pages and serve them without starting PHP or touching the
database (`fastcgi_cache`). Choose how long a page is kept: 1, 5, 10 (the
default), 30 minutes, 1, 6 hours or 1 day. A page that changed can show its old
version until that time is up; **Empty the page cache** removes everything the
website has cached at once. Each website has its own cache folder
(`/var/cache/nimvor-fastcgi/<id>`, owned by the web server's account, mode
0700, at most 256 MB) and its own cache zone, and the host name is part of every
cache key, so one website can never be served another's pages.

Only plain public pages are kept. These always go to PHP and are never stored:
sign-in, registration and password pages, administration areas, accounts,
carts and checkouts, API endpoints (the same list as above, plus the extra
paths you set), requests with an `Authorization` header or a session or
sign-in cookie, every request that is not GET or HEAD, any address with a query
string, a `%`-encoded character or a `;`, and every response that sets a cookie
or that the application marks private or no-store. The paths are matched on the
address the visitor asked for, so `/my-account/` is recognised even when it is
rewritten to `index.php`. The response header `X-Page-Cache` shows `HIT`,
`MISS`, `BYPASS`, `EXPIRED` or `STALE`; while PHP is slow or failing, a stale
page may be served for a short time. If a website's PHP code does something
personal without a cookie (content by IP address or by browser, for example),
leave the page cache off for it.

Turning it off, or deleting the website, removes its cached pages. The
configuration is checked with `nginx -t` and the previous working file is kept
if anything fails, like every other website change. Agent actions: the cache
policy travels in `sites.apply` (`cache.page_cache`); `sites.page_cache_purge`
empties it. Implementation: `agent/internal/sites/pagecache.go`; tested against
a real Nginx with a FastCGI backend (hits, every bypass rule, security headers on
cached pages).

*Restore defaults* removes the saved choices of a section. Server-level rules
(sensitive-file blocking, PHP restrictions, request limits, ModSecurity, site
passwords) are separate and are not affected. Implementation:
`agent/internal/sites/webpolicy.go` (grammar and rendering),
`panel/app/Services/WebPolicyService.php`, migration `0062_web_policy`.

**Advanced** holds the server details (system user, folders, PHP-FPM
limits, generated Nginx configuration, recent tasks) and the Danger
Zone: disable/enable, reload PHP, re-apply configuration and, set apart,
delete.

Section pages share one pattern: a toolbar with a count, a filter where
lists grow and "+ Add", which opens its form in place (also from links
such as `…/databases#new-database`, and again after a validation error).

### What customers can do (and what stays with administrators)

- **Automatic backups** are set up by administrators. Customers see the
  schedules and back up and restore by hand.
- **DNS zones and mail domains** an administrator creates for a
  customer's website belong to that website: its owner sees and manages
  them.
- **Let's Encrypt** expiry notices go to the email address of the account
  that issues the certificate.
- **Database users** can connect from this server, a specific IP address
  or network (`203.0.113.%`), or any host. Remote access (globe icon)
  gives an existing user another host: a separate login with a new
  password, shown once, and the same database access. Remote connections
  also need MariaDB/MySQL to listen on the network (`bind-address`) and
  port 3306 open in the firewall; NimVor does not change either. Users are
  assigned to the account's databases with *Assign to database*.
- **SQL import:** each website database has an Import action. It uploads
  a `.sql` or `.sql.gz` file into the website's `tmp/` folder (removed
  afterwards) or imports a file already in the website. The file is read
  confined to the website, and the mysql client's own commands (shell,
  files) are turned off.
- **Cron jobs** have a *Logs* page listing their runs (start, duration,
  exit code, scheduled or manual, output) from the last 512 KB of
  `logs/cron-<id>.log`. *Email the output* sends each run's output to
  the email of the account that turned it on (the server must be able
  to send mail); the log keeps it too.
- **Subdomains and addon domains** (Site → Subdomains & addons) are
  websites of their own under the same site account. A subdomain gets an
  A record when the parent's zone is hosted here.
- **System accounts:** customers and resellers can reuse only the account
  of one of their own websites; any other name must not exist on the
  server yet. Deleting a website keeps its account while another website
  uses it.
- **Statistics:** install AWStats under Packages. Each website turns it
  on under Statistics. AWStats then runs every 6 hours as the website's
  account (`/etc/cron.d/nimvor-awstats-*`, configuration in
  `/etc/awstats/awstats.nimvor-<domain>.conf`) and keeps its data in
  `<website>/.awstats`. The panel draws the report (visitors, pages, days,
  hours, referrers, search engines, browsers, systems, countries, errors)
  from AWStats' data file; AWStats' own HTML is not shown.
- **Malware scans:** install ClamAV (and its signature updater) under
  Packages, then set a schedule and quarantine under Security → Malware
  scan. Scans run `clamscan` as the website's account, so they read only
  what that account can read; files it cannot read are counted as errors.
  With quarantine on, infected files move to
  `<website>/.nimvor-quarantine/<time>/` with mode 0000, and the owner can
  delete them in the File manager. Owners can also scan their website
  from its Malware scan page.


### Managing several servers and the fleet overview

*Server → All servers* connects other servers: install the agent there (`install.sh --agent-only --remote-access … --allow-from <this server>`), then enter its address, the pin and the token. The
panel and the agents should run the same version. The selector at the top switches the panel to a server; everything you do then happens on that server (websites, files, databases, services
are per server). The scheduler checks every remote server and records its metrics and alerts. *Fleet overview* shows them all together: status, CPU (with the last 24 hours), memory, disk,
load, services, websites and open alerts, with the reason a server needs attention, and *Open* to work on one. *Check all now* asks every remote server for its health at once.

### Resellers

A reseller manages their own customers and those customers' websites, within their plan. They can add a website **for** a customer (the owner list in *Add website*), suspend and resume
their own customers (not a suspension an administrator made), attach the feature lists an administrator allowed (*Features → Resellers may use this list on their own plans*) to their
own plans, and use SSL hosts, AutoSSL, certificates and keys for their own and their customers' websites. The TLS configuration and the services' certificates stay with administrators.
Everything a customer can do is bounded by the customer's plan and by the reseller's own plan together.

### Signing in as another account

Administrators can *Sign in as* any other account (user list), and resellers as their own customers; on a website's page *Sign in as owner* opens the website as its owner. No password
is used. A bar shows the real person and *Return to my account*; the session ends after an hour at the latest. The start and end are audited (`account.impersonate`,
`account.impersonate_end`) and every action in between is recorded under the real person. Passwords, two-factor settings, security keys, API tokens and sessions of the borrowed account
cannot be changed, accounts cannot be terminated and roles cannot be edited meanwhile, and a suspended or turned-off account cannot be entered.

### Root file manager

*Server → Root file manager* (administrators) opens one file manager over the websites folder: the root lists every website as a folder and a path
starts with the website's domain (`shop.test/public_html/index.php`). Each operation is run by the same code as that website's own file manager,
so file ownership, the protected top-level folders, the trash and the audit trail are the website's. A website's folder itself cannot be
deleted or renamed here, and nothing can be moved or copied between websites. Customers and resellers do not see it; they use the file manager
of their own websites.

### Java (Tomcat) websites

*Add website → Java (Tomcat)* creates a website served by Apache Tomcat (install it first under *Server → Web server → Java*). The website is a
reverse proxy to Tomcat's loopback connector; the *Application name in Tomcat* is the Tomcat context (the `.war` file's name without
`.war`), and `ROOT` serves the application at the website's root. The name is not part of the address: visitors see `example.com/`, and the
application's session cookies are mapped to `/`. Each name belongs to one website. On the website's **Java (Tomcat)** page put the `.war`
in the website's folder (File manager or SFTP), enter its path and press *Deploy*: the agent copies it into Tomcat's applications folder
(only from that website's own folder, symlinks resolved first) and Tomcat unpacks and starts it; deploying again replaces it. *Remove the
application* deletes the archive and the folder Tomcat unpacked from it, never your own file. Customers need the feature *Create Java
(Tomcat) sites*. Actions `tomcat.deploy`, `tomcat.undeploy`; audited as `java.deploy` and `java.undeploy`.

### Backend pool for a reverse-proxy website

A reverse-proxy website normally passes visitors to one local application. Under **Backend pool** (menu of a proxy website only) you can list
several copies of it, one `127.0.0.1:PORT` per line (optional `weight=N` and `backup`). NimVor writes an Nginx `upstream` block (or an Apache
`mod_proxy_balancer` set) and spreads requests by round robin, least connections or, on Nginx, by visitor address. A copy that fails the set
number of times is skipped for the set time and a failed or timed-out request is retried on the next copy; a `backup` copy is used only when
all others are down. **Check now** asks the server to connect to each port (and to request the optional health page) and shows which answer.
Only local addresses are accepted. The config is tested (`nginx -t` / `apache2 -t`) before it is loaded and the previous file is kept on
failure. Apache has no 5xx failover and no visitor-sticky mode; the capability table says so. A single backend is the website's ordinary
target and needs no pool. Action `sites.upstream_health` (read-only); audited as `website.upstream`.

## Traffic protection (websites)

A website's **Traffic protection** page limits how much one visitor can ask
for. A **traffic limit** is a rule: more than N requests per second (or minute)
from one address to this URL, or to the whole website, and Nginx answers with an
error instead of loading the page. A rule can apply to a folder and everything
below it or to one exact address (`/wp-login.php`), may allow a **burst** (a page
and its files load together), and can count an address together with its
browser. What a tripped limit answers is chosen per website: 429, 503, or closing
the connection (444).

The agent renders every rule with Nginx's own `limit_req` module: one zone and
one key map per rule in `nimvor-00-protect.conf` (next to the other http-level
NimVor files); the website's protection file switches the rules on. Rules are
keyed on the requested URL, so they never count other websites or other URLs.
Certificate renewal (`/.well-known/acme-challenge/`) is never limited. Every
change is checked with `nginx -t` and rolled back if Nginx does not accept or
reload it; deleting a website removes its rules.

Visitors are counted by address. Behind a CDN or proxy every visitor has the
proxy's address unless the real address is restored first, so a limit would hit
all of them together. Nginx can only answer with an error; it cannot ban an
address for a while (that is what Fail2ban and Brute Force Protection are for).

## IP, browser and URL lists (websites and server)

A website's **IP, browser & URL lists** page (Websites → the website) and the
server-wide **Website Access Lists** page (Security) refuse or always serve
visitors by **address** (one address, a network such as `10.0.0.0/8`, or a range
like `10.0.0.1-10.0.0.99`, IPv4 and IPv6), by **browser** (the User-Agent
contains the text, any case) or by **URL** (the path starts with it). Each entry
is *allow* or *deny*, with an optional note. What a refused visitor gets is chosen
per list: 403, 404, or closing the connection (444).

**An allow entry always wins** over a deny entry, whatever its type: an allowed
address is served even if its browser is denied, an allowed URL even to a denied
address. Where a network and an address inside it disagree, the more specific
network decides (deny `10.0.0.0/8` and allow `10.0.0.5` lets that address in).
Certificate renewal (`/.well-known/acme-challenge/`) is never refused, and an
allowed address is never counted by the website's traffic limits. The
server-wide list applies to every website; a website's own list is added to it.

Lists can be imported and exported as text, one entry per line
(`deny ip 203.0.113.0/24  # scanner`, `allow url /api/`, `deny ua SemrushBot`).
A bad line stops the whole import. At most 200 entries per website and 1000
server-wide.

The agent renders the lists with Nginx's `geo` (addresses) and `map` (browsers
and URLs) variables in the http-level `nimvor-00-protect.conf`, and the website's
protection file refuses what they flag. Every change is checked with `nginx -t`
and rolled back if Nginx does not accept or reload it (the server-wide list is
applied website by website, each checked on its own). Websites whose
configuration was changed outside NimVor are skipped and listed; a website
created later receives the server-wide list when it is next saved.

Visitors are matched by their address: behind a CDN or proxy every visitor has
the proxy's address unless the real address is restored first.

## Country restrictions (websites)

A website's **Country restrictions** page refuses visitors from the countries you
select, or serves only visitors from them. The country of an address comes from
the DB-IP country database that Brute Force Protection keeps (monthly, CC BY 4.0;
an administrator loads it under Security → Brute Force Protection → Countries
Management). It is approximate: use it to cut unwanted traffic, not as a legal
barrier.

The panel sends each selected country's address ranges to the agent, which turns
them into networks and an Nginx `geo` variable in the http-level
`nimvor-00-protect.conf` (one variable for each distinct set of countries, shared
by the websites that use it). It joins the website's lists: private and loopback
addresses are always served, an address you *allow* in the IP, browser & URL
lists is never refused, certificate renewal is never refused, and a refused
visitor gets the answer chosen on the lists page (403, 404 or no answer). Every
change is checked with `nginx -t` and rolled back if Nginx does not accept or
reload it.

"Serve only" also refuses addresses the database does not place in a selected
country, crawlers from other countries included. The ranges are those of the
database when you save: save again after it is updated to refresh them.

## Traffic report (websites)

A website's **Traffic report** page summarises its access log for the last 24
hours, 3 days or 7 days: requests per hour (with the refused ones in red), the
number of refused or limited requests (answers 403, 429 and 444, shown apart:
traffic limit, connection closed, forbidden), the busiest and the most refused
addresses and URLs, the browsers most refused, a country ranking of the
addresses (from the DB-IP database Brute Force Protection keeps) and what
ModSecurity caught for the website (its latest 500 events: addresses, rules and
URLs). A **Deny** button next to a refused address adds it to the website's
IP, browser & URL lists.

The agent action `webreport.site` only reads the website's own
`logs/access.log` (the newest 48 MiB of it; a larger log is flagged as
partial), never writes, drops query strings (they can carry tokens) and keeps
the lists bounded. A 403 can also be a file the web server may not read, so a
surprising number deserves a look at the URL list. Addresses are those Nginx
sees: behind a CDN or proxy every visitor has the proxy's address unless the
real address is restored first. There is no world map; countries are ranked
in a table.

## Visitor addresses behind Cloudflare (server)

A website whose DNS is on Cloudflare with the orange cloud (proxied) is reached
through Cloudflare, so Nginx sees Cloudflare's address instead of the
visitor's. Traffic limits, the IP, browser and URL lists, country
restrictions, the traffic report, the access log and PHP's `REMOTE_ADDR` all
use the address Nginx sees: without a fix every visitor shares a few
addresses, one limit hits them all and a country list judges Cloudflare's
location.

**Server → Cloudflare → Visitor addresses behind Cloudflare** (administrators;
it does not need a connected Cloudflare account) switches on Nginx's `real_ip`
handling for the whole server: the visitor's address is taken from the
`CF-Connecting-IP` header, but only when the connection comes from one of
Cloudflare's published networks (a list built into the agent;
**Update Cloudflare's networks** replaces it with the current one from
`api.cloudflare.com/client/v4/ips`). A request from anywhere else that carries
the header is ignored, so nobody can choose their own address. Networks wider
than /8 (IPv4) or /16 (IPv6) are refused.

The agent writes `nimvor-00-realip.conf` once, at http level, checks the
configuration with `nginx -t` and restores the previous state if Nginx refuses
or cannot reload it. If `real_ip_header` or `set_real_ip_from` already exist
in your Nginx configuration (added by hand or by another tool), Nginx refuses
the duplicate and nothing changes. The card lists those settings with their
file and line; if they already trust Cloudflare's networks, visitor addresses
are restored and you need nothing here, otherwise remove or comment them out
first. Turn it on only when your websites are
proxied through Cloudflare. Firewall and Brute Force Protection work on the
connection and keep seeing Cloudflare's addresses, as they should.

## Doing one thing for several websites

On *Websites* (table view), tick the websites, pick an action in the bar above the table and press
**Apply** (after a confirmation):

- **Back up now (files and databases)** starts an encrypted backup of each chosen website, kept on this
  server, like the *Back up now* button of one website. Each backup is a job you can follow in its
  website's *Backups* tab. At most 100 websites at a time.
- **Renew the HTTPS certificate** renews the certificate of each chosen website. Websites without HTTPS
  are skipped. At most 25 at a time, because each renewal takes a few seconds.

The result names how many websites were done and which were skipped and why. Each website is checked
with your own access, so a website you cannot reach is reported as not found. The select-all box in the
table header ticks every row.

## Converting an addon domain into an account

On a website's *Subdomains & addons* page, administrators and resellers
(*Manage users*) can use **Convert to account** on an addon domain. It
becomes a hosting account of its own: a new login (a hosting customer
with a plan) and a new system account with the same name, which must not
exist yet.

Nothing is copied:
- **Files:** the website folder is re-owned in place, links are never
  followed, and hard links to files of another account are left alone.
- **Subdomains:** subdomains of the addon domain go with it.
- **Databases:** they change owner, and so do database users that only
  they use.
- **DNS and email:** the DNS zone and the email domain change owner, with
  the mailboxes.
- **Scheduled work:** cron jobs and workers now run as the new account.
- **FTP:** FTP accounts move with their passwords.

The confirmation window lists all of this and asks you to type the
domain. If a step on the server fails, the websites go back to the old
account and the new login is removed. The system account already created
on the server is left without websites; remove it by hand if you do not
retry.

## Account suspension

Administrators suspend a hosting customer or reseller under Users →
account → Account status (with an optional reason). Staff accounts are
turned off with "Account enabled" instead. For the account, and for every
customer of a suspended reseller:

| Service | While suspended |
| --- | --- |
| Panel and API | sign-in and API tokens are refused ("This account is suspended") |
| Websites | offline (the vhost is removed); the website's own on/off setting is kept |
| Cron jobs, workers | not run / stopped; their own settings are kept |
| Email | logins refused (IMAP, POP3, webmail, SMTP AUTH); mail is still delivered |
| Databases | database users are locked (`ACCOUNT LOCK`); data is kept |
| SSH/SFTP, FTP | the website account expires (`usermod --expiredate 1`), which refuses SSH/SFTP logins including keys; FTP password hashes are locked |

Unsuspending reverses each step. Customers suspended on their own stay
suspended when their reseller is resumed. If a server could not apply a
step, the page says which, sign-in stays blocked, and "Apply the
suspension again" retries.

## Plans, limits and bandwidth

- **Overrides:** an administrator can override any limit of one account
  (account page → Plan and limits → Override limits). Empty uses the
  plan's value; 0 is unlimited. The plan and its other accounts are not
  changed.
- **Changing plans:** account page → Change plan compares the current and
  new plan limit by limit, with current usage. A downgrade never deletes
  anything; an account over a new limit just cannot add more.
- **Bandwidth:** each website's data sent is read from its access log on
  every scheduler pass (every 5 minutes). An account that sends more than
  its plan's monthly bandwidth (a reseller's limit covers its customers'
  websites too) is blocked: all its websites answer
  "509 Bandwidth limit exceeded", except `/.well-known/acme-challenge/`, so
  certificates still renew. The account and its reseller get a
  notification, the block is audited (`account.bandwidth_block`), and the
  website dashboard says why. The block ends by itself when the month
  ends, or at once when the plan or an override allows more or an
  administrator presses "Reset" (Users → Bandwidth over limit), which sets
  this month's counter to 0; log positions and earlier months are kept.
  Administrators' websites are never blocked. Only web traffic counted in
  the access logs is measured (not FTP, email or database traffic).
- **Terminating accounts:** select hosting accounts on the Users page and
  choose "Terminate selected". The confirmation lists what will be removed
  and requires typing TERMINATE. Each account's websites (files and system
  account), mailboxes, databases, database users and DNS zones are removed
  through the same code as deleting them one by one; if a step fails, that
  account is kept with what is left and the others continue.

## Swap

**Server → Swap** shows the memory in use, the swap areas and how eagerly the kernel uses them (swappiness), and, for administrators, creates, resizes or removes the swap file. The same numbers appear on the dashboard's Memory card (rest the pointer on it), with a **Create swap** or **Manage swap** button.

NimVor manages exactly two files, `/swapfile` (what it creates) and `/swap.img` (what Ubuntu's installer makes); swap on a partition or at another path is shown but never touched. The agent actions are `swap.status` (read-only), `swap.set` and `swap.remove` (behind the write gate and audited as `server.swap.set` and `server.swap.remove`). Nothing in the panel runs a command.

A change follows the usual order, and undoes itself when a step fails:

1. **Detect.** The file system must be ext4 or XFS (not btrfs, ZFS, tmpfs or a network file system). The disk must have room for the new file next to the old one and keep 1 GB free. If swap is in use, free memory must be able to take back what is in it plus 10% of RAM and 256 MB; otherwise the change is refused, because turning swap off with too little memory would let the kernel's out-of-memory killer stop the panel or a website.
2. **Build.** The new file is made beside the old one (`<file>.new`, mode 0600, allocated with `fallocate`, formatted with `mkswap`). Nothing in use is touched until it is ready.
3. **Switch.** The old swap is turned off, the files are exchanged by renaming and the new one is turned on (`swapoff` and `swapon`, the only commands that run with `CAP_SYS_ADMIN`, and only for those two file names). If that fails, the old file is put back and turned on again.
4. **Persist.** `/etc/fstab` gets one swap line for the file; every other line is kept as it is.
5. **Verify.** `/proc/swaps` must list the file at the size asked for. Asking for the size it already has changes nothing.

The size is between 256 MB and 64 GB (and no more than the disk allows). Removing the swap file turns it off, deletes it and drops its `fstab` line, with the same memory check first.

## Disk quotas

A plan's disk space is enforced with Linux user quotas once an
administrator turns them on: *Server → Resource limits → Disk quotas →
Turn on disk quotas* (once per server). The websites' file system must be
ext4 or XFS.

- **ext4 (Ubuntu, Debian):** the file system is remounted with journaled
  user quotas (`usrjquota=aquota.user,jqfmt=vfsv1`, no downtime), every
  file is counted once with `quotacheck` (slow on a large disk), quotas
  are turned on and the same options are added to its `/etc/fstab` entry
  so they stay on after a reboot. The `quota` package is installed if
  missing; on kernels without the quota module (some cloud images) the
  matching `linux-modules-extra` package is installed. If a step fails,
  `/etc/fstab` is not changed.
- **XFS (AlmaLinux, RHEL):** XFS starts counting quotas only when it is
  mounted, so `uquota` is added to `/etc/fstab` (and, for the root file
  system, `rootflags=uquota` to every kernel with `grubby`). Quotas start
  after the next reboot; the page shows "After the next reboot" until then.

While quotas are on, the scheduler (every 5 minutes, and at once after a
plan, override or website change) reads each website system user's use
and sets its hard limit. An account's disk space is shared by its system
users: each may grow by an equal part of what is left, re-divided on every
pass, so together they never pass the limit. A reseller's disk space
covers its customers' users too. Administrators and accounts without a
limit are not limited. Writing beyond the limit fails with "Disk quota
exceeded". Files owned by the account's system users on the websites' file
system count; email (stored as the mail system's user) and databases do
not. The plan usage shown to accounts then comes from the quota.

The agent does not hold `CAP_SYS_ADMIN`, which quotas need. `setquota`,
`repquota`, `quotaon`, `quotacheck` and `mount` (remount only) run as root
in a short-lived systemd unit started by PID 1 whose capability bounding
set is only `CAP_SYS_ADMIN` (plus `CAP_DAC_READ_SEARCH` and `CAP_LINUX_IMMUTABLE` for `quotacheck`, which must rewrite the quota file the kernel keeps immutable while quotas are on),
with `NoNewPrivileges`. No other command can be started that way.

### Live kernel patching (Server → Secure Kernel)

A kernel update installed by `apt`/`dnf` only takes effect after a restart, so Ubuntu leaves
`/run/reboot-required` and the dashboard says a restart is needed. A **live patching** service applies the same
security fixes to the *running* kernel without one. *Server → Secure Kernel* (its own page under Server in the sidebar, with the tabs *Kernel and restart* and *Live patching*) shows which
service is in charge and whether it covers the running kernel (`server.livepatch`, read-only):

**NimVor never installs, downloads, upgrades or removes a live patching client.** The administrator installs and removes
KernelCare, Canonical Livepatch and kpatch by following each provider's official instructions. NimVor detects the client,
reads its status, and (for Livepatch and KernelCare) hands the administrator's token or key to the client that is already
installed. When a client is missing, the page says so, names the provider's official documentation and links it
(Canonical: ubuntu.com/security/livepatch; TuxCare: docs.tuxcare.com; Red Hat: docs.redhat.com - the links point at the
vendors' sites and the exact pages were not verified), shows no token form, and the enable action refuses with the same
instructions. No setup, update, registration or status check runs a package manager, `snap` or an installer script for a
provider; the agent's command allowlist does not contain `snap` at all and a test fails if any source names such a command.

* **KernelCare (TuxCare)** - detected through `kcarectl --info` (`kpatch-state: patch is applied` for the
  running kernel). Once the administrator has installed it, they register the key here (`kcarectl --register`, then
  `--update`) and can ask it to fetch patches now (`kcarectl --update`: KernelCare's own client fetching its own patches;
  NimVor downloads nothing itself). *Update patches now* is offered, and the action accepts, only when KernelCare is installed
  **and** has reported a patch state (an unregistered client reports none; this signal is not verified against TuxCare's
  documentation). The command has a fixed shape and carries no credential. The answer is the client's own: what it printed
  (secret-looking values removed), its state before and after, and **confirmed** only when KernelCare, asked again, says
  patches are applied for the running kernel. A clean exit alone is reported as "finished, not confirmed"; a failure is
  reported as a failure and nothing is assumed applied. The audit record keeps only whether it was confirmed. NimVor cannot
  know every value a client might print, so a credential that a client itself echoed in an unusual form could appear in the
  output shown to the administrator (not in the audit log); that behaviour of `kcarectl` is not verified.
* **Canonical Livepatch (Ubuntu)** - detected through `canonical-livepatch status`. Once the administrator has installed
  the client, they enable it with an Ubuntu Pro token (`canonical-livepatch enable`, a job).
* **kpatch (Red Hat family)** - reported only (`kpatch list`); patch modules come from the distribution and are installed,
  updated and removed by the administrator.

Other ways a provider package can change on a server, outside this feature: the generic *Packages* page installs only
NimVor's allowlisted components (none of these clients is on it), but *install all updates* (`packages.upgrade`, also the
unattended-updates setting) upgrades whatever pending updates the system's package manager lists, which includes a provider
package the administrator installed through a repository. That is a system-wide update, not a NimVor action on a provider.

A service counts as covering the kernel only when its patches are for the running kernel (the version in
`uname -r`). When it covers it **and** only kernel packages ask for the restart (`linux-image*`, `linux-base`,
`linux-modules*`, `kernel*`), the dashboard's *System updates* tile and the Server page say a restart is
**optional**. If any other package (libc, systemd ...) asks for it, or the patches are not for this kernel, the
restart is still shown as needed. The new kernel is used after the next restart either way.

**Provider status in nine states.** Each provider is shown in one of: *Not installed*, *Installed but disabled*, *Enabled but
not registered*, *Registered but disconnected*, *Connected and operational*, *Patch available*, *Patch applied*,
*Unsupported kernel* or *Provider error*. A state is only named from facts the provider itself reported
(`sysmgr.Observation`: a fact that was not read is "unknown" and never counts as true), so NimVor never says patching is
active, or that a provider is connected, unless something confirmed it. When nothing was confirmed the provider shows
**"Installed; status not confirmed by the provider"** and protects nothing as far as NimVor is concerned. Only *Patch applied*
counts as protecting the running kernel.

**Provider-specific reading is not complete, and the page says so.** Today the existing detection (see above) can
establish *installed* and *patches applied for the running kernel*. The other states, and the provider information rows
*client version, connection, last successful check, last applied patch, CVEs addressed, unapplied or unsupported security
updates*, need each client's own output to be read. That has not been implemented or verified against the vendors'
documentation, so those rows show **"Not reported by NimVor yet"** (never "none") and are listed in each provider's
`unverified` field. The OS compatibility matrix (Ubuntu 22.04/24.04, AlmaLinux 8/9/10, Rocky Linux 9/10, RHEL 8/9/10) is
likewise not asserted: no page claims a provider works on a distribution.

**Kernel and restart intelligence** (`server.livepatch` → `kernel`; nothing here restarts the server):

* the **running kernel** (`/proc/sys/kernel/osrelease`) against the **newest bootable kernel of the same kind**. A kernel
  counts only when the **package database** lists it as installed (`dpkg-query` state `ii`: `rc` and `iU` entries are
  ignored; `rpm -q kernel-core kernel`) **and** its image (`vmlinuz-*`) and initial ramdisk are in `/boot`. A leftover image
  of a removed kernel, a package whose image is missing and a kernel without a ramdisk are listed with a note and are never
  "the newest". Rescue images, `.hmac`/`.old`/`.sig`/`.dpkg-*` files and anything not named like a kernel version are
  skipped. "Kind" means `-generic` against `-aws` against `-lowlatency`; a Red Hat z-stream (`el9_4` → `el9_5`) is the same
  kind. If the package database lists no kernel at all (a kernel that is not a package), the `/boot` files are shown
  **marked unconfirmed**. The running kernel not being provided by an installed package is reported;
* **kernel updates waiting** (kernel packages among the pending updates, not yet installed);
* the operating system's own **restart indicators**: `/run/reboot-required` and its package list on the Debian family,
  `needs-restarting -r` (exit status 1) on the Red Hat family. Each indicator says whether it **could be read**. On the
  Debian family the file is written by `update-notifier-common`'s hooks: Ubuntu has it, plain Debian and minimal images may
  not, and then a missing file proves nothing. On the Red Hat family `needs-restarting` comes with `dnf-utils` and may be
  absent. When no indicator that covers causes other than the kernel could be read, a kernel-only picture is **not trusted**:
  the reason *other_causes_unknown* is added and the restart is *required*, never *optional*; and when nothing is flagged
  the page lists the caveat instead of implying everything was checked;
* a **restart level**: *none* (nothing asks for one), *optional* or *required*, each with its reasons. It is *optional*
  only when every reason is the kernel and a provider is in the *Patch applied* state for the running kernel. Any other
  reason (another package, a restart whose cause the system does not state, `needs-restarting`) makes it *required*, and
  with no confirmed provider a kernel that is behind is *required*. Live patching closes kernel security holes; it
  does not replace a restart, and the page says the new kernel is only used after one.

**What was and was not verified (review of this feature).** Verified on a real Ubuntu 24.04 host: the `dpkg-query` output
format and its exit status (1 when one pattern matches nothing, still printing the others; `rc`/`iU` listed), and that a
transient unit named after its command line would expose arguments in the journal (now fixed, see below). Covered by
simulated host fixtures only, **not run on real hosts**: Debian, AlmaLinux 8/9/10, Rocky Linux 9/10, RHEL 8/9/10 (the
`rpm -q` version format, `needs-restarting -r` exit status 1 = restart needed, which package provides the kernel on each),
and Ubuntu 22.04. **Not read:** the GRUB default entry, so "newest bootable kernel" is the newest one installed, which is
not always the one the next start picks; a custom kernel that is not a package is only seen in `/boot`. Provider-specific
output (what each client prints, supported kernels per provider) and all vendor support claims remain unverified.

**Credentials.** A token or key is passed only to the provider's own client, as the argument that client takes, through
`execx.RunRedacted`: whatever the client prints, an error built from it and anything streamed to the job log has every
copy of the secret replaced with `[hidden]` (also when it is split across two writes). It is never audited (the audit
record holds the provider only), logged or stored by NimVor, and the form is a password field with autocomplete off.
The transient unit gets a fixed description so the argument never appears there or in the journal's unit message, and
the panel marks the agent client's parameters `#[\SensitiveParameter]` so a token is replaced in stack traces it logs.
**Residual exposure (not protected against):** while the client runs, the argument is in `/proc/<pid>/cmdline` and in the
unit's `ExecStart` property; **root can always read both**, and other accounts can read the command line unless `/proc` is
mounted with `hidepid` (the page shows what the server does, and says when it cannot tell). Reading the key from standard
input, a file or an environment variable depends on what each client supports; none is verified from vendor documentation
or real client output, so none is used, and each provider's `credential` field says `verified: false`. kpatch handles no
credential. NimVor does not claim a credential is protected from root-level inspection.

Privilege: these commands run as root in a transient unit, like a package transaction, and only in these exact
shapes: `canonical-livepatch status|enable <token>`,
`kcarectl --info|--update|--uname|--register <key>`, `kpatch list`. A token or key must be letters, digits, `-` and
`_` (8-128 characters), so it can never be read as an option.

## Resource limits (CPU, memory)

A plan can limit its accounts' CPU (100 % = one core), memory, number of
processes and threads, and disk read and write speed (MB/s, on the
websites' file system); 0 means no limit. A reseller's customers get at most
what the reseller's own plan allows. Administrators' websites are not
limited. *Server → Resource limits* lists the limited accounts with their
current memory use, processes, CPU time lost to the limit and
out-of-memory kills; *Apply the plans now* re-applies everything.

NimVor uses systemd and cgroup v2 (Ubuntu 22.04+, Debian 11+, RHEL/AlmaLinux
9): each limited account gets a slice, `nimvor-acct<ID>.slice` (under
`nimvor.slice`), with the plan's limits. It is shared by everything the
account runs:

- PHP: the account's websites get their own PHP-FPM master per PHP version,
  `nimvor-fpm-<user>-<version>.service` (configuration in
  `/etc/nimvor-fpm/`), which runs in the slice; each PHP process and
  whatever it starts is counted. Accounts without limits keep using the
  distribution's PHP-FPM service.
- Cron jobs run through `systemd-run` in the slice, as the account. Root's
  cron line only names the job's script, `/etc/nimvor-cron/…`, which only
  root and the account can read. Personal crontabs and `at` jobs of limited
  accounts are refused (`/etc/cron.deny`, `/etc/at.deny`), because they
  would run outside the slice.
- Workers and commands run for the account from the panel (such as
  *Run now*, deployments and installers) run in the slice.
- SSH and SFTP logins are placed by systemd-logind in `user-<uid>.slice`;
  NimVor gives it the same limits (a separate budget from the websites').

An account cannot leave its slice: moving a process to another cgroup
needs permissions (cgroup delegation) that accounts do not get. The limits
are unit files (`/etc/systemd/system/nimvor-acct*.slice` and
`user-*.slice.d/50-nimvor-limits.conf`), so they apply after a reboot, and
they are also applied to the running slices at once. They follow the
account when its plan or the plan's limits change (upgrade or downgrade),
when websites are added or removed and when it is suspended or restored,
and the scheduler checks every few minutes that the server matches the
plans. Removing the limits moves PHP back to the shared service.

Network speed is not limited this way: cgroup v2 has no network
controller, and shaping by account would need changes to the network
interface's queueing that NimVor does not make. The plans' monthly
bandwidth (data transfer) is enforced instead; see *Plans, limits and
bandwidth*.

## Feature Manager

Plans → Manage feature lists. Each list turns panel features on or off;
assign a list to a plan on the plan's form ("Feature list"). A plan
without a list has every feature. For accounts on the plan, a feature
that is off is refused by the server (403, "not included in your hosting
plan", logged as an access denial) for its pages, form posts and API
calls; hiding the menu entries follows from that. A reseller's customers
get only features that both their own plan and the reseller's plan
include. Administrators and other staff roles are not limited. Deleting a
list gives its plans every feature again. Lists store the features they
turn off, so features added in later versions are on for existing lists.

## Health

**Server → Health** answers "is anything wrong?" on one page. It is built
from the checks the panel already has, grouped into sections:

| Section | Checks |
|---|---|
| NimVor and the server | the `bin/nimvor doctor` checks: PHP, the panel's files and database, the agent, the scheduler, core services, backups configured |
| Resources | each disk, memory, swap and load (the Monitoring alert thresholds) |
| Components | each component this server should have that is not ready |
| Security | the security audit's failures and high-severity items; other recommendations counted |
| Updates | pending updates (security ones) and a stale package index |
| Certificates | websites with expired or soon-expiring certificates |
| Backups and tasks | failed backups (7 days) and failed tasks (24 hours) |

- **Sorting:** the worst items come first in each section, and the top of
  the page counts problems, items to look at and OK.
- **Links:** each item that needs action has **Open**, which goes to the
  page where it is fixed.
- **When the agent cannot be reached,** a section says *Not checked*
  instead of failing the page.
- **It only reads.**

## PostgreSQL

PostgreSQL has its own page (**PostgreSQL** in the Hosting menu) next to the
MariaDB page; the two do not share databases or users, and a customer's plan
limit "SQL databases" counts both.

**Who can do what.** Customers (and anyone with `databases.manage`) create,
change and delete their own databases and users. Their names start with their
user name (`alice_shop`), because PostgreSQL's user names are shared by the
whole server. Administrators see everything, including databases NimVor did not
create (listed read-only, never touched). Installing, adopting and controlling
the server needs the separate permission `postgres.manage` (the Operator role
has it).

**Install or adopt.** *Install* uses the operating system's packages
(`postgresql`, or `postgresql-server` plus the cluster initialisation on the RHEL
family), starts the service and creates one management role. *Adopt* does the
same for a server that is already installed, with a confirmation: it creates the
role through the `postgres` account. The only configuration file it may change is
`pg_hba.conf`, and only when needed (next paragraph). The optional hardening step removes PUBLIC's right to connect to the `postgres` and
`template1` databases so database users cannot enter them; it is off for adopted
servers unless you tick it, because other applications may rely on it.

**Password logins over 127.0.0.1 (`pg_hba.conf`).** NimVor, and the database users
you create for your websites, log in to the local server with a password over
`127.0.0.1`. Debian and Ubuntu allow that by default. The RHEL family
(AlmaLinux, Rocky Linux) ships `pg_hba.conf` with `ident` for `127.0.0.1`, which
refuses every password (`Ident authentication failed`). When that is what stops
NimVor's own login, NimVor adds one marked block at the **top** of `pg_hba.conf`
(`# BEGIN NIMVOR` ... `# END NIMVOR`: `scram-sha-256` for `127.0.0.1` and `::1`,
`md5` on PostgreSQL 13 and older, which also accepts a SCRAM password), keeps the
file as it was beside it (`pg_hba.conf.nimvor-backup`), reloads PostgreSQL and
tries the login again; if the login still fails the file is put back exactly as it
was. Nothing is changed when the login already works. Delete the marked lines to
undo it.

**PostgreSQL 14 and older.** Before PostgreSQL 15 the `public` schema of a new
database belongs to the server's superuser, so the management role (not a
superuser) cannot lock it down. On the local server NimVor does that one step
through the `postgres` account. A registered remote server older than 15 is
refused for new databases, with a message saying so.

**The management role.** `nimvor_admin` can create databases and users but is not
a superuser, and its password lives only in `/etc/nimvor/pg-admin.json` (root,
mode 0600). It is never shown, logged or sent to the browser. NimVor reaches the
server on `127.0.0.1:5432` with it. Customers never use it: later features
(table browser, SQL editor) will connect as the customer's own user.

**Isolation.** A new database is owned by its user. PUBLIC loses `CONNECT` on it
and `USAGE`/`CREATE` on its `public` schema, so only the owner and users you
grant can enter it, whatever `pg_hba.conf` says. A user created by NimVor cannot
create databases or users, is not a superuser and cannot replicate or bypass
row security. Access levels (existing tables and ones created later):

| Level | Connect | Read | Write | Create tables |
|---|---|---|---|---|
| Read only | yes | yes | no | no |
| Read and write | yes | yes | yes | no |
| Full access | yes | yes | yes | yes |

The owner always has full access. Lowering a level takes the higher one's rights
away. A user and a database can only be linked when they belong to the same
account. A user that still owns a database cannot be deleted. Deleting a
database ends the connections to it first; deleting twice is not an error.

**Agent actions** (all behind the write gate except the read-only ones):

| Action | What it does |
|---|---|
| `pg.status` | Installed, running, version, whether NimVor manages it (read-only) |
| `pg.install` | Job: install, start, create the management role |
| `pg.adopt` | Create the management role on an existing server (`confirm` required, optional `harden`) |
| `pg.service` | `start`, `stop`, `restart` or `reload` the service |
| `pg.test` | Test the connection (local, or a registered remote target) (read-only) |
| `pg.overview` | Databases (size, connections) and users (read-only) |
| `pg.role_create`, `pg.role_password`, `pg.role_delete` | Database users |
| `pg.database_create`, `pg.database_delete` | Databases |
| `pg.grant_set`, `pg.grant_list` | Access levels; who may connect |
| `pg.tables`, `pg.table_structure` | Tables, views and materialized views of a database; a table's columns, key and indexes (read-only) |
| `pg.browse` | One page of rows with sorting, search and filters (read-only) |
| `pg.row_insert`, `pg.row_update`, `pg.row_delete` | Add, change or delete one row |

**Table browser.** The table icon on a database opens it in the same layout as the
MySQL database browser: the table list on the left (with a filter) and four tabs,
**Browse**, **Structure**, **Insert** and **SQL**. Browse shows the rows: pages of
25 to 250 rows, sorting by any column, a search across all columns, a filter on
one column, column visibility and **Export CSV** (up to
50,000 rows, NULL as an empty cell). Rows are added, edited and deleted in place
where the table has a primary key (or a unique key of non-null columns); tables
without one, views and materialized views are browse-only, because a row of such
a table cannot be addressed unambiguously. Each column is set to a value, NULL or
its default, so an empty text and NULL are different things. Values longer than
2,048 characters are cut and marked and cannot be edited there. The browser runs
as the database's owner through a dedicated account (see below), never as the management role, so it can do
no more than the owner could; reads run in a read-only transaction with a 15 second
limit; the system schemas are not shown. Table and column names are looked up in
the catalog before use and quoted, values are always parameters. Audit entries
(`postgres.row_insert`, `postgres.row_update`, `postgres.row_delete`,
`postgres.export`) name the table, never the data.

### SQL editor

The terminal icon next to a database (or the **SQL** tab of its browser) opens a SQL editor: syntax highlighting,
completion from the database's table and column names, **Format**, Ctrl+Enter to
run the selection (or everything), **Explain** (the plan, nothing is run) and
**Explain analyze** (really runs the statement, so it asks first), **Cancel**,
a row limit (100 to 1,000), a time limit (5 to 60 seconds) and a **Script** switch
for several statements (otherwise exactly one is run). Results appear in tabs
with paging, NULL marked, long values cut and marked, and CSV export. Errors
show the message, detail, hint, SQLSTATE and the position.

* **Read only** (the default) runs through a read-only account that PostgreSQL
  itself limits to `SELECT`; nothing in the statement can change that.
* **Read and write** needs the `databases.manage` permission, runs as the
  database owner, asks before statements that change or delete data or
  structure, and is audited (`postgres.query`).

Customer SQL never runs as the management role. For each database NimVor keeps
two login accounts (`nimvor_q_*` for writing, `nimvor_qr_*` for reading) plus a
read-only group, with passwords derived from the provisioning secret; they can
only connect to their own database and have no powers beyond the owner's, so a
trigger or function created by a customer cannot be used to reach other
customers' databases. The panel history and the audit trail keep only the
*shape* of a statement (strings, dollar-quoted text and numbers replaced by
`?`), never values; the newest 200 statements per user and database are kept.
Agent actions: `pg.schema_map`, `pg.query`, `pg.query_cancel`. The editor
(CodeMirror 6 and sql-formatter, both MIT licensed) is one prebuilt file,
`panel/public/assets/vendor/codemirror/sql-editor.min.js`; rebuild it with
`scripts/build-sql-editor.sh`.

### Backups and health

The cloud icon next to a database opens its backups. **Back up now** runs
`pg_dump` in the custom format into `<backup folder>/postgres/` as
`<time>_<database>.dump` with a `.sha256` next to it (root-only, mode 0600).
**Restore** checks the checksum, takes a safety backup of the current state (so
a wrong restore can be undone), then runs `pg_restore --clean` for the database;
the access levels given to other users are part of the archive and stay. A restore
that fails the checksum changes nothing. Dumps and restores connect as the
database's own query account acting as its owner, so they hold and touch only what
the owner can; objects owned by someone else are not in the archive.

**Automatic backups** (daily, or weekly on Sunday, at an hour in UTC, keeping the
newest N) are started by the same scheduler pass as the website backups
(`nimvor schedule:run`, every five minutes). Backups beyond N are removed just
before the next one is taken, so one extra archive may exist until then. Backups
stay on the server: copy the backup folder off the machine (or use
the website backup storages) for protection against losing the disk.

Administrators with `postgres.manage` also get a **Health** page: version, uptime,
connections against the limit, each database's size, commits and rollbacks, cache
hit ratio, deadlocks, lock waits and statements running over 30 seconds. Only the
kind of statement (`SELECT`, `UPDATE`, …) is shown, never its text. Agent actions:
`pg.backup_create`, `pg.backup_list`, `pg.backup_delete`, `pg.backup_prune`,
`pg.backup_restore` (create and restore are asynchronous jobs) and `pg.monitor`.
Audit entries: `postgres.backup`, `postgres.restore`, `postgres.backup_delete`,
`postgres.backup_schedule`.

### Remote PostgreSQL servers

Besides the PostgreSQL NimVor installs on this machine, an administrator
(permission `postgres.manage`) can register a server that runs elsewhere:
**PostgreSQL → PostgreSQL servers → Register a server**. Enter the host name or
address, the port, the management user and its password, the encryption mode and,
if the server's certificate is signed by a private CA, that CA certificate.

* The management user needs `CREATEDB` and `CREATEROLE` and must not be a
  superuser (the same shape as the `nimvor_admin` role on the local server).
* The connection must be encrypted: `require`, `verify-ca` or `verify-full`
  (recommended, it also checks the host name). Unencrypted modes are not offered.
* NimVor connects first and saves nothing when that fails. The password is
  stored encrypted with the panel key and is never shown again; it is sent to the
  agent only with the requests for that server.
* Loopback addresses (this machine is already the local server), link-local
  addresses (which include the cloud metadata service) and reserved addresses are
  refused. Private network addresses are allowed.
* A server can be removed from NimVor only when no database or user created
  through NimVor is left on it; removing it never changes anything on the server.

After registering, the administrator chooses the server when adding a database or
user. Everything else (table browser, SQL editor, backups and their schedules, the
Health page) follows the database to its server. Customers always use the local
server. Backups of a registered server are kept in their own sub-folder of the
backup folder (`postgres/remote-<id>/`), so two servers that each have a database
called `shop` never share a list of archives. The SQL and backup features connect
over the network from this machine, so allow its address in the remote server's
`pg_hba.conf` and firewall.

Every identifier of a database or user NimVor creates is checked against `^[a-z_][a-z0-9_]{0,62}$` (reserved names such
as `postgres`, `template1`, `pg_*` and `nimvor_*` are refused) and quoted again
by the server's own `format('%I')`; values are parameters or `format('%L')`.
Actions accept an optional `target` (host, port, user, password, TLS mode, CA)
that only the panel builds from an administrator-registered server; a remote
target must use `require`, `verify-ca` or `verify-full`. Audit entries (`postgres.*`) never contain passwords.

## Components

**Server → Components** shows each part of the server (web server, PHP,
database, email, DNS, FTP, Redis, Memcached, firewall, Fail2ban, malware
scanner, Let's Encrypt) with every step it needs and a fix per step:

| Step | Checked | Fix |
|---|---|---|
| Packages | its packages are installed | **Install** (the Packages queue; job log) |
| Set up | NimVor's setup was done (email, DNS hosting, FTP server) | **Set up** opens that page |
| Running | its services run | **Start** |
| Starts at boot | its services are enabled (RHEL packages do not enable them) | **Start at boot** |
| Ports open | the firewall allows its ports (when the firewall is on) | **Open ports**: all of them in one change, undone after 2 minutes unless you click **Keep change** |

The steps to fix are read from the agent when you click, never from the
page. **What this server should have** (administrators) chooses the
components checked first; the others are listed under *Not used on this
server*. Until it is set, the installed components count. Nothing is
installed or removed from there. Every other page (Packages, Services,
Firewall, PHP, Email, DNS, FTP …) stays as it was; Components links to
them.

### Removing a service

MongoDB, PostgreSQL, MariaDB, Redis, Memcached, the FTP server, BIND, Tomcat,
ClamAV and Fail2ban show **Remove…** (needs *Install and update packages*;
also on the MongoDB, PostgreSQL and Web Server pages). The web server, PHP,
email and the firewall are not removed from here: the web server is changed
on Web Server → Engines, PHP versions on the PHP page.

The page lists, before anything happens: the services that will be stopped
and disabled, the packages (every MongoDB or PostgreSQL package of the
server, not the client tools), the databases the server holds, and the data
and configuration paths that stay on disk. Then:

- Packages are **removed, not purged**. Data (`/var/lib/mongodb`,
  `/var/lib/postgresql`, `/var/lib/mysql` …) and configuration stay, so
  installing the service again finds them. Delete them yourself when you are
  sure.
- A server that holds databases (or that could not be asked what it holds)
  is removed only after you tick *I have a backup, and I accept that the
  data stays on disk but cannot be used* **and** type the component's name.
  The agent checks both; the page cannot skip them.
- If other packages need the ones being removed, nothing is removed and they
  are named. If the removal fails, the services that were running are
  started again.
- NimVor forgets its saved connection to MongoDB or PostgreSQL (the
  administrator file); installing again creates a new one.

## Installation queue

Installing or updating something on the server (a component, the system's package updates, a PHP
version or one of its extensions, the mail server, Memcached, Icecast, the FTP server, BIND) does not
open a window of its own. It adds a task to **the installation queue**, because a server can only
install one thing at a time. The count beside the logo (server administrators) shows how many tasks
are waiting or running; click it to open the queue: the tasks on the left, the output of the selected
one on the right. The same window opens from the **Installation queue** button on *Server → Packages*.

- Tasks run one after another, in the order they were added. A task already waiting is not added twice.
- **Remove** takes out a task that has not started; **Retry** puts a failed one back.
- The queue goes on when nobody has a page open (the scheduler advances it), and a message tells you
  when a task finishes while you are on another page.
- **History (30 days)** lists finished tasks with the end of their output, which is kept with the task;
  **Copy output** copies what is shown.
- Turning a PHP extension on or off is immediate and does not use the queue.

## Search and the "New" badge

**Ctrl+K** (or the search box above the menu) finds every page you may open, including pages that are not in the
menu and are reached from another page (the Redis key browser, the PostgreSQL SQL window, name servers, live resource
usage, the Feature Manager, the certificate signing request page and more); they are listed under *More pages*.

A **New** badge marks, in the menu and in the search, the pages that came with the last two updates applied to this
panel. The panel remembers the versions it has run: if it went 2.41 → 2.42 → 2.43, pages added in 2.42 and 2.43
are New; after the next update, only the pages of the last two updates are. A panel with no recorded history is taken to
have come from 2.41.0, so recent pages are marked at first.

## Plugins and the plugin store

*Administration → Plugins* lists the plugins on the server and switches them on or off. A plugin is PHP code
that runs inside the panel with an administrator's power, so install only plugins you trust. The **Plugin
store** button opens a catalog of plugins: **Install** (or **Update**) downloads one, checks it against the
catalog's checksum and has the agent put it in place as root's own. Nothing is installed from a catalog that
a publisher this server trusts has not signed (the project's key is built in; other publishers' keys go in
`/etc/nimvor/plugin-keys`); with no trusted key the store is closed. An installed plugin
stays off until you enable it. **Remove** deletes a plugin the store installed (plugins put there by hand are
never removed from here). How the signing and the trusted keys work, and how to publish a catalog of your
own: `docs/plugins/README.md`.

## PHP Manager

**Server → PHP Manager** (also a button on the PHP page; needs *Install and
update packages*), in the manner of cPanel's EasyApache:

1. **PHP versions**: tick the versions the server should have. Each shows
   whether it is installed or offered by the repositories, how many
   websites use it, and until when it gets security fixes.
2. **Extensions**: tick the extensions every ticked version gets.
3. **Review changes**: what applying does, grouped as *to install*, *to
   update*, *to switch on*, *to switch off*, *to remove*, *kept or not
   possible* and *no change*. Nothing has changed yet.
4. **Apply**: one job (see its log). Removals need a tick to confirm. The
   agent computes the plan again when the job starts; a version websites
   use, and the PHP version NimVor's panel runs on, are never removed.
   Each version is tested (`php-fpm -t`) and started at boot afterwards.

The applied selection is kept as the server's **PHP profile**: it is the
starting selection next time, and **Export profile** / **Import profile**
move it to another server (an imported profile is reviewed first). The
PHP page and each version's page (extensions, php.ini, PHP-FPM) stay as
they were.

### Updating PHP (security fixes)

The **PHP** page shows, on each installed version's card, when the
repositories have a newer release of that version's own packages (PHP,
PHP-FPM and its extensions): a red **Security update available** card when
at least one of them is a security update, otherwise a yellow **Update
available** one. **Update PHP x.y** upgrades exactly those packages (nothing
else on the server), then tests (`php-fpm -t`) and reloads PHP-FPM; follow
it in the job log. The card shows what the package index looked like when it
was last refreshed: **Check for updates** (needs *Install and update
packages*) downloads the index again, then reload the page. The PHP
Manager's *to update* list shows the same updates.

The ionCube Loader is not a package, so updates do not touch it; if you
need a newer loader, remove and install it again.

### ionCube Loader

Applications protected with ionCube (some commercial scripts and themes)
need the **ionCube Loader**. It is not in any distribution's or Remi's
package repositories, so it is not part of the PHP Manager's package lists:
install it per PHP version on the version's page (**PHP → PHP x.y →
Extensions → ionCube Loader → Install**).

How it is installed, and why it is safe to try:

- The agent downloads ionCube's own archive from `downloads.ioncube.com`
  over HTTPS (the x86-64 or the aarch64 one, to match the server) and takes
  out **only** the loader for that PHP version, by exact file name. Nothing
  else in the archive is extracted, and the file must be an ELF library.
- It is kept in `/usr/local/lib/nimvor/ioncube/<version>/`, owned by root.
- PHP is asked to load it first (`php-fpm<version> -d zend_extension=… -v`)
  and must show ionCube's banner; otherwise nothing is kept.
- It is loaded from a file named `00-ioncube.ini` (priority 00, as ionCube
  requires it to be the first Zend extension), PHP-FPM is tested and
  reloaded, and a change PHP-FPM rejects is undone completely.
- **Switch off / Switch on** works like any extension; **Remove** deletes
  the loader file and its ini and reloads PHP-FPM.

Which PHP versions are covered is whatever ionCube's archive contains (PHP
8.0 and newer where ionCube publishes a loader). For a version it does not
cover yet, the install stops with a message listing the versions it does
cover. The download is not pinned to a checksum, because ionCube publishes
one rolling archive; the checks above and the HTTPS download from ionCube's
own host are what stand between a bad file and PHP.

## Setup wizard

**Server → Setup wizard** (administrators). It opens by itself on an
administrator's first visit to the dashboard, unless the installer already
set the server up. Afterwards the dashboard shows a card leading back to
it until you close the wizard, and it stays under Server.

- **What is done and what is left:**
  - the server setup;
  - every component this server should have, ready;
  - two-factor sign-in for your account;
  - backups kept off the server, and the backup key downloaded;
  - a first hosting account.

  Each open item links to its page.
- **Server profile:** **Full hosting server**, **Web hosting only** or
  **Minimal**. The one that fits the server's memory is marked
  *Recommended*.
- **Options:** the host name for email, the PHP versions, and whether a
  third-party PHP repository may be added.
- **Steps:** the profile's steps run one after another while the page is
  open. A step that installs packages shows the tail of its job log (*Job
  log* opens all of it) and is checked again when the job ends. Each step
  ends as *Done*, *Already in place* or *Failed* with the reason. A step
  that still has work after three jobs is reported as failed instead of
  repeating. The results are kept: reopening the page shows them, and
  *Run the setup again* skips what is in place.

Running it needs every permission it acts on: packages, PHP, services,
security, email, DNS, FTP, plans, backups and settings. In practice that
means the administrator role.

## Server setup

The installer's server profiles (**Full**, **Web only**, **Minimal**; see
the installation guide) run `bin/nimvor setup:apply`, which uses the same
actions as the panel's pages, one step after another: install the
components' packages, PHP versions and extensions (PHP Manager), email,
DNS, FTP, a Redis memory limit, start the services and enable them at
boot, the firewall and the components' ports, firewall protections,
Fail2ban, hardening, automatic security updates, hosting plans with
feature lists, weekly backups, and the server profile on the Components
page. Steps leave alone what is already in place and can run again at any
time; `bin/nimvor setup:status` shows the last run, step by step.

| Plan | Websites | Disk | Email accounts | Databases | Feature list |
|---|---|---|---|---|---|
| Starter | 1 | 5 GB | 5 | 2 | Hosting (no SSH) |
| Business | 5 | 20 GB | 25 | 10 | Hosting (no SSH) |
| Pro | 20 | 50 GB | 100 | 50 | Hosting with SSH |
| Email only | 1 | 10 GB | 50 | — | Email only (email, DNS, SSL, backups) |

Resource limits: Starter 1 CPU and 1 GB of memory, Business 2 CPUs and
2 GB, Pro 4 CPUs and 4 GB, Email only half a CPU and 256 MB. Change them
under Plans like any other plan.

## Server security settings

All under **Security** in the sidebar (administrators).

- **Firewall**: the page lists the ports NimVor keeps open. *Turn on
  firewall* adds allow rules for SSH and the panel's HTTPS port (always),
  the running services' ports (option) and every port from your current
  address (option; it is also added to the brute force protection whitelist), then turns
  the firewall on (UFW, or firewalld on RHEL-family systems). Confirm with
  **Keep change** within 2 minutes; otherwise the firewall is turned off
  and the added rules are removed, so a mistake cannot lock you out.
  The last rule opening SSH or the panel cannot be deleted while the
  firewall is on.
- **Firewall → Protection** (flood and connection limits, next to UFW or
  firewalld, which stay in charge): drop invalid packets and impossible
  TCP flags (PACKET_FILTER), new connections per second per address (SYN
  flood), connections at once per address and port (CONNLIMIT, refused
  with a TCP reset), new connections per minute per address and port
  (PORTFLOOD) and pings per second per address (ICMP_IN_RATE). Exempt
  addresses skip them (your own is added when you apply). They live in the
  nftables table `inet nimvor_flood`, loaded at boot by
  `nimvor-flood.service` from `/etc/nimvor/flood.nft`; it only drops or
  rejects, so it never opens what the firewall closes. Every change is
  undone after 2 minutes unless you click **Keep change**. The page shows
  how many packets each protection dropped since it was loaded.
- **Configure Security Policies**: *Limit logins to verified IP
  addresses* (a NimVor sign-in from a new address needs a 6-digit code sent
  to the user's email; addresses already used count as verified;
  `bin/nimvor user:verify-ip <user> <ip>` verifies one from the shell),
  two-factor authentication required per role, password strength on/off
  and password age (days; 0 = off).
- **Password Strength Configuration**: minimum strength (0–100, 65 or more
  is reported as strong) and minimum numbers of total, special, numeric,
  alphabet, upper case and lower case characters. It applies to NimVor
  users, mailbox passwords typed in (webmail) and the root password.
- **Brute Force Protection**: failed logins are read every minute
  from the journal (sshd, Dovecot, Postfix SMTP AUTH, pure-ftpd) and
  Roundcube's log, and counted at once for NimVor sign-ins. Too many for an
  account lock its NimVor sign-ins; too many from an address block it from
  NimVor and the login ports (SSH, 21, 110, 143, 465, 587, 993, 995, 4190),
  or from every port with the firewall-level options. Blocks live in the
  nftables table `inet nimvor_hulk` and expire by themselves; the scheduler
  restores the table after a restart. Commands run as the panel's account
  (not root) with a 15-second limit and shell-quoted variables. Countries
  use DB-IP's IP to Country Lite database (CC BY 4.0), downloaded monthly;
  blacklisted countries are blocked from NimVor and the login ports, or
  from every port when you choose so on the Countries tab;
  without Internet access import it with `bin/nimvor hulk:geo-import FILE`.
  If you block yourself: `bin/nimvor hulk:unblock <ip|user|all>`. When
  protection is first turned on with an empty whitelist, your own address
  is added to it.
- **Anti-Intrusion** (see [Anti-intrusion](#anti-intrusion)): logs the programs
  service and website accounts start and refuses a blacklist of programs
  to the accounts you protect.
- **Compiler Access**: compilers and the assembler become mode 0750, group
  `nimvor-compiler`, with the accounts you allow as members (ModSecurity
  source builds keep working). Restored exactly when turned off.
- **SMTP Restrictions**: nftables table `inet nimvor_smtp` (loaded at boot
  by `nimvor-smtp-restrict.service`) lets only root, the MTA, Mailman and
  the panel connect to remote ports 25, 465 and 587.
- **Shell Fork Bomb Protection**: `/etc/security/limits.d/90-nimvor-forkbomb.conf`
  caps processes of accounts (UID 1000 and up) in login sessions.
- **Traceroute Enable/Disable**: traceroute and tracepath for root only
  (mode 0700) or everyone.

## Anti-intrusion

Security → Anti-Intrusion (administrators) watches the accounts that run
other people's code: the service accounts (`www-data`, `mysql`, `redis`,
`nobody`, …) and the website accounts. Root is never listed. It has a master
switch and, per account, two independent switches:

- **Log** records every program the account starts, refused attempts
  included. It uses the kernel audit system: NimVor writes
  `/etc/audit/rules.d/nimvor-exec.rules` (one rule per logged account, key
  `nimvor-exec`) and loads it with `augenrules --load`. The **Program log**
  tab reads `/var/log/audit/audit.log`; command lines are shortened and
  anything that looks like a password or key is hidden. The counts on the
  Overview tab come from the audit log the server keeps (it is rotated), not
  from lifetime totals. Needs the `auditd` package (Server → Components).
- **Protection** refuses the programs on the **blacklist** to that account.
  This is a blacklist on purpose: only the listed programs are affected, every
  other program keeps working, so protecting an account does not break a
  website that does not use a listed one. NimVor puts a POSIX ACL entry
  (`setfacl -m u:ACCOUNT:--- PROGRAM`) on each listed program file; removing the
  account or the program, or turning the master switch off, removes exactly the
  entries NimVor added. Package updates replace program files and so drop the
  entries; NimVor sets them again after package jobs and when the agent starts.
  Needs the `acl` package.

The **Program blacklist** tab takes names or full paths of programs in
`/usr`, `/bin`, `/sbin` or `/opt` (links are followed, so `nc` and
`/usr/bin/nc.openbsd` are one entry) and offers the programs sites rarely need
and attackers often bring (`nc`, `ncat`, `socat`, `nmap`, `tcpdump`, `strace`,
`gdb`, password crackers, …) that exist on the server. **Operation logs** keeps
the agent's record of what was switched; the panel's audit log also names who
did it.

What it does not do: a blacklist raises the bar, it is not a wall. Someone who
can write a file can still bring and run a program of their own, and a program
that is not on the list is not stopped. It is a layer next to the PHP
sandboxes, the outgoing-connection limits, the firewall, ModSecurity and the
malware scan. Logging alone blocks nothing.

## Shell access

Security → Shell access (administrators) sets each website account to:

- **Disabled** (default): SFTP only, chrooted to the websites folder.
- **Jailed:** SSH commands and interactive logins run in a bubblewrap
  sandbox (`/usr/local/sbin/nimvor-jailsh` is the login shell and sshd's
  ForceCommand): `/usr` and a short list of `/etc` files read-only
  (no `/etc/shadow`, no service configuration), a generated passwd with
  only root and the account, the account's website folder writable,
  private `/tmp`, `/proc`, IPC and hostname, the network shared, no
  capabilities and no_new_privs. SFTP runs inside the sandbox too.
- **Normal:** `/bin/bash` on the host as the account. It can see other
  processes, `/tmp` and world-readable files; give it only to trusted
  accounts.

A mode applies only while the account's SSH/SFTP login is on (FTP / SFTP
page: keys in `/etc/ssh/nimvor-keys`, optional password); turning that
login off takes the shell away first. Accounts whose plan's feature list
leaves out "SSH shell & web terminal" cannot get a shell, and the
scheduler removes shells a plan no longer includes. A suspended account
cannot log in at all.

On Ubuntu 23.10 and later, AppArmor stops unprivileged programs from
creating user namespaces. The installer then loads the `nimvor-bwrap`
profile for `/usr/local/lib/nimvor/bwrap`, a copy of bubblewrap that only
members of the `nimvor-jail` group (jailed accounts) can run; the agent
refreshes the copy whenever shell access changes. Other accounts and
programs keep the restriction.

## Web server

*Server → Web Server* shows which web server runs your websites. **Nginx is the default and the only web server NimVor builds
website configuration for**; installations and websites work exactly as before. The page has four parts:

- **Overview:** the active web server (Nginx) with its state, version, memory and whether its configuration is valid, and a table of
  who owns ports 80 and 443 (read from the listening sockets). Only one web server may own those ports on an address: if another
  one (for example an Apache installed by hand) is listening, the page says so, and NimVor refuses to start Nginx while another web
  server holds a port, with a message naming it.
- **Engines:** Nginx, Apache HTTP Server and OpenLiteSpeed, each with installed, running, version and memory. Apache and OpenLiteSpeed
  are **only detected**: NimVor does not install, configure or start them in this version, and no website configuration is ever
  written for them. There is no switch yet.
- **Engines, continued:** below the cards, a checklist of the conditions for switching the web server (Apache installed; its
  configuration passes its own test; every enabled website translates without losing a setting; NimVor's own site is served
  by Apache the same way; every staged website answers like it does on Nginx; certificate renewal, webmail/database-tool/stream
  proxies, protection and real-IP carried over; the Nginx configuration backed up; automatic rollback), and a table of what each
  engine does with each feature: native, translated, not translated yet, not integrated or not available. The evidence behind
  the checklist is saved by *Stage* and *Compare with Nginx*. Several conditions are not built yet, so switching stays unavailable.
- **Switching the web server.** The Engines tab has one button: *Switch to Apache* while Nginx serves, *Switch to Nginx* while Apache does.
  Nothing is installed, staged or compared by hand: the switch is one background task that goes through numbered steps (`Step n of 10`
  in the job log, each with ✓ or the reason it stopped) and **stops at the first step that fails**. Steps 1 to 8 leave the web server as it
  was: install Apache if missing; prepare SELinux on the RHEL family (`semanage port -a -t http_port_t` for the ports Apache uses and
  `httpd_can_network_connect`); write every website and the panel for a private Apache on `127.0.0.1` (staging ports 8088, 8445 and 8444 for
  the panel's site) and test it; start it and check it **keeps running** (when it exits at once the job shows the service's own log, and
  anything else holding a staging port is named); compare what it and Nginx answer; check the remaining conditions (certificate renewal,
  the host-name site, the way later changes reach Apache, the backup); write the live instance; archive Nginx. Steps 9 and 10 are the cut-over.
  The task writes and tests NimVor's own Apache instance
 (`/etc/nimvor-apache-live`, service
  `nimvor-apache.service`, on the real ports; nothing of the distribution's Apache configuration is used and its service stays off)
  while Nginx keeps serving; asks Nginx what every website and the panel answer; archives all of `/etc/nginx` under
  `<state>/webserver-switch/`; writes a marker; stops Nginx, starts Apache and waits until it owns the ports; asks the same questions
  again; and only if every answer matches saves the choice, enables Apache at boot and stops Nginx from starting at boot. Any failure
  after Nginx was stopped (Apache does not start, does not own the ports, or answers differently) starts Nginx again and checks that it
  owns its ports. Nginx's configuration and service are never touched, so going back is a restart. If the agent or the server is
  interrupted mid-switch, the marker is still there when the agent starts and Nginx is started again. Certificate renewal: the hook certbot runs after a renewal reloads NimVor's Apache as well (staging the websites rewrites it); during the switch a `certbot renew --dry-run` is made on Nginx and again on Apache, and the switch is undone if it worked on Nginx and fails on Apache. While Apache is the web server, every change that writes Nginx files (streams, database tools, webmail, the real visitor address, a website's protection, a website itself) also refreshes the live Apache instance from the saved websites and the services' own state, tests it and reloads it; a change Apache refuses is undone like any other, and a setting that has no Apache translation is written down and shown as a warning on the Overview tab instead of silently doing nothing. *Go back to Nginx* does the
  same in the other direction, first writing Nginx's configuration again for every saved website (so websites created while Apache served exist for Nginx), with the same comparison, and is refused while Nginx's configuration is invalid. The panel may be
  unreachable for a few seconds during the cut-over.
- **Websites:** each website, the web server serving it and its runtime (PHP-FPM version, reverse-proxy target or static files).
- **Migration preview:** *Preview the Apache translation* shows, for every website, the Apache virtual host it would get (Event MPM,
  PHP through PHP-FPM with `proxy_fcgi` on the website's own socket, redirects, HTTPS with the redirect that leaves certificate checks
  alone, reverse proxies with WebSocket support) and the modules it needs, and lists what cannot be carried over. Translated (checked
  on a real Apache): the website's security-header policy, browser-cache rules, allow and deny lists (allow wins, the most specific
  network decides; refused visitors get 403), password, hotlink and WordPress protection, and ModSecurity (the same rule files run in
  Apache's `mod_security2`; reported as lost when that module is not installed). Traffic limits run as ModSecurity rules (a per-address counter that drains at the limit's rate; only the limit's path is refused;
  needs Apache's ModSecurity module; 444 answers 429). Country restrictions run the same way, from a file of the countries' networks (no GeoIP module). Also translated: the Nginx tuning (read, send, body and keep-alive timeouts, download rate, compression), the bandwidth-limit page
  (503 instead of 509, which Apache does not know) and the response-time log. Reported as *Not translated*: the page cache, the FastCGI
  buffer size and free-form Nginx directives. The server-wide TLS
  policy is reported for review. Nothing is dropped silently. The preview only renders text: nothing is written, installed or
  switched, and your websites keep running on Nginx (agent action `sites.apache_preview`, read-only).
- **Known differences between Nginx and Apache** (the same requests made to both on a real server; the switch's comparison covers
  each website's home page and the panel, so these are listed here and do not block it):
  - *Error pages* have each server's own look: a refused request, a limit's 429, a 404 and the "plain HTTP sent to a TLS port" 400
    carry the same status with a different page.
  - *`OPTIONS /`* on a path with no PHP script: Nginx answers 405, Apache 200 (the server answers it itself). `OPTIONS` on a PHP
    script is 200 on both.
  - *`PATH_INFO`*: for `/index.php/extra/path` Nginx's front controller rule gives PHP an empty `PATH_INFO`; Apache gives
    `/extra/path`. Applications that read `PATH_INFO` see the standard PHP value on Apache.
  - *Encoded traversal and NUL bytes*: `/..%2f..%2fetc/passwd` and `/index.php%00.txt` are 400 on Nginx and 404 on Apache
    (`/%2e%2e/…` is 400 on both). Neither reaches a file outside the website.
  - *Traffic limits* are counted by ModSecurity: they need Apache's ModSecurity module and a website ModSecurity mode other than
    *detect only*; the counters are kept in `/var/lib/nimvor-apache-live/modsec-data`.
  - The same on both (checked): the home page, dot files and settings files (403), a path below a static file (served by the front
    controller), a body over the upload limit (413), ModSecurity blocks, traffic limits and country restrictions.
- **Apache staging instance:** a private Apache of NimVor's own for checking the translation for real. The switch installs the
  program and its modules only (`apache2-bin` on Debian and Ubuntu, `httpd`, `mod_ssl` and `mod_http2` on AlmaLinux and Rocky), starts
  nothing and switches off any Apache service of the distribution, so it cannot take port 80 or 443. Staging writes each
  enabled website's virtual host to `/etc/nimvor-apache/sites/`, tests it with Apache's own configuration test and puts the previous
  files back if it is refused. *Start* runs `nimvor-apache-stage.service`, which listens on `127.0.0.1:8088` and `127.0.0.1:8445`
  only. NimVor's own HTTPS site (the panel, `nimvor-panel.conf`) is staged too, on `127.0.0.1:8444`: TLS with the same certificate, the panel and the web terminal WebSocket forwarded as Nginx does, and the visitor's own `X-Forwarded-For` header removed before proxying, because the panel trusts the proxy's. The database-tools and radio-stream snippets are staged in Apache form under `/etc/nimvor-apache/panel.d/` and included by the staged panel site (only the front PHP files of a tool run, every other `.php` answers 404, dot files and settings are refused; each `/radio/<token>` is forwarded to its loopback port unbuffered). The real visitor address behind Cloudflare is staged globally as `realip.conf` (`mod_remoteip`, trusting the header only from the listed networks). Webmail and the mail names are staged beside them as `nimvor-ext-*.conf`. Any directive the translation does not know is reported, never dropped. *Compare with Nginx* requests each website's home page from both servers on the loopback address (no redirects followed) and
  shows where the status codes differ. *Remove staging* stops it and deletes its files. Nginx serves every website throughout; none of
  your websites' configuration is touched. Agent actions: `webserver.apache_install`, `webserver.stage_status`, `webserver.stage_apply`,
  `webserver.stage_control`, `webserver.stage_remove`, `webserver.stage_probe`.
- **Java (Tomcat):** Tomcat is an application runtime of its own, behind the web server as a reverse proxy. The page shows whether it is
  installed and running, the connector it found (`http://127.0.0.1:8080`) and warns when a connector is reachable from other hosts
  (it should listen on `127.0.0.1` only). Create a website of the reverse-proxy kind that points at the connector to publish an
  application. *Install Tomcat* installs the distribution's package (Tomcat 10, or 9 where 10 is not offered; `tomcat` on the Red Hat
  family) as a job and sets every connector in `server.xml` to `127.0.0.1` before Tomcat is started; the package may start it on all
  addresses for the moment before that, so on a server where that matters block 8080 until the job has finished. *Listen on
  127.0.0.1 only* does the same for a Tomcat that is already running and reachable from outside: the file is checked as XML,
  changed in one step (owner and mode kept, commented-out connectors untouched), Tomcat is restarted, and the previous file is put
  back if it does not come up. Nothing else in Tomcat's configuration is changed; start, stop and restart are on Services.

Agent actions: `webserver.status` and `tomcat.status` (read-only); `tomcat.install` and `tomcat.restrict_to_loopback` (write). Nginx's configuration test, reload and tuning stay on the Nginx
page, and start, stop and restart on Services, with the same validation as before.

## Streaming servers

*Hosting → Streaming* runs internet-radio servers for website accounts. It has
one tab per server software:

- **Icecast** is installed from the distribution's packages (`icecast2`; on
  AlmaLinux, Rocky Linux and RHEL the `icecast` package from EPEL).
- **SHOUTcast DNAS** is proprietary software that is not in any distribution.
  *Install SHOUTcast Server* downloads it from `shoutcast.com` over HTTPS,
  refuses any other host (redirects included), caps the size, unpacks only
  the `sc_serv` program into `/opt/nimvor-shoutcast` and shows its SHA-256
  (shoutcast.com publishes no checksum to compare with). It asks you to
  accept SHOUTcast's licence first. The download could not be tried from the
  development environment, so report it if it fails on your network.

A **stream** is one systemd service, `nimvor-stream-<id>.service`, that runs as
the website account with the same sandbox as NimVor's other per-account
services (no new privileges, private `/tmp`, read-only system, write access
to its own folder only) and inside the account's resource-limit slice. It gets
a port of its own from 8100 to 8998 (SHOUTcast uses the next port too),
generated broadcaster and administration passwords, a listener limit and its
own log folder `/var/lib/nimvor-streams/<id>`. The configuration file in
`/etc/nimvor-streams` is written by NimVor, root-owned and readable by the
account only, because it holds the passwords. An account may have two streams.

### Radio services: administrators and customers

*Hosting → Streaming* (administrators) shows what is running at a glance:
cards for the number of services (SHOUTcast, Icecast), how many have a
broadcaster connected, the listeners now and the traffic of the month, and a
table of every stream with its customer, server type, host, port, mount,
format, bitrate, listeners, traffic and status. It can be searched, sorted and
filtered by server type, account and status. Per stream, administrators start,
stop (with a confirmation) and restart it, show its passwords (each view is in
the audit log), give it new passwords and delete it (configuration, logs,
settings and history go). The row shows Details and Start or Stop; the rest is
in the menu at its end. **The firewall follows the stream:** its port is opened
in the firewall when the stream is created and closed when it is deleted. The
change is kept at once (the two-minute confirmation exists for changes that
could lock an administrator out) and only the rule NimVor made for that stream
is ever removed, never one of your own. *Open port again* repeats it if the rule
was removed or the firewall was installed later. A stream whose server starts
and stops again is reported with what the service logged, and is not left
behind. Deleting a website does not delete its streams: remove them here.

*Radio* (customers; the plan feature *Internet radio*) lists the streams of the
customer's own accounts and nothing else; every request is checked against the
accounts of the customer's websites. A stream's page shows the listeners now,
the peak of the last 24 hours, the bitrate and format, how long it has been on
air, the traffic of the month and a 24-hour listener chart, and lets the
customer start, stop and restart it, change its name, format and declared
bitrate, show the **source password** for their broadcasting software (the
administration password stays with the administrator; each view is audited),
and read the last lines of the server's own log (listener addresses are never
part of it). The maximum number of listeners, the mount and the port are the
administrator's.

**Plan limits and alerts.** A plan has two radio limits (0 = unlimited): the most
listeners one stream may allow, which an administrator cannot exceed when they
create or change a stream for that customer, and the traffic the customer's
radio streams may send in a month. The customer's stream page shows the traffic
against the limit as a ring; at 80% and at 100% a notification is raised (once a
month). The limit warns, it does not stop the streams. Notifications are also
raised when a stream's service stops and when its broadcaster disconnects (once
an hour per stream), so a customer finds out without watching the page.

**Host names, ports and plan permissions.** A stream gets a port from 8100 to 8998
(an administrator may choose one; the range is the only restriction, and NimVor never
binds a stream to one address, so a broadcaster can connect from outside as well as
from the server). A stream may have its own host name, such as `radio.example.com`:
NimVor looks the name up and gives it out in the connection details only when it
points at this server; otherwise the server's own host name is used and the page
says which address the name has and which it should have, or that the record is
missing. The details (host, port, mount, listen and HTTPS addresses, the source
address without the password) and the DNS and firewall requirements are on the
stream's page for administrators and customers. A customer may only use a domain or
subdomain of one of their own websites. What a customer may do is set by the plan:
the features *Radio: create and delete own streams*, *start, stop and restart*, *change stream settings*,
*connection details and source password* and *player settings and embed code*, and the limit *Radio: streams*
(a customer cannot create more than the plan allows). Customers see only streams of
their own accounts; administrators have everything. Billing, upgrade and support
links are not part of the streaming pages. Port 8100 and the others stay open for
broadcasters: the firewall rule is made when a stream is created and removed when
it is deleted; a firewall at the hosting provider must allow the port too.

**Mountpoints and logos.** An Icecast stream has one main mountpoint, which has the
HTTPS address and the player, and up to four extra ones (set by the
administrator) that broadcasters can feed separately; their listeners and
traffic count for the station. The player can show a station logo: an https
address of an image the owner hosts (the image is loaded from there by the
listener's browser).

**Dashboard.** Beside the totals, each server software has a card with its
number of streams, listeners now, traffic today and how the listeners compare
with the day before, and *Start all* / *Stop all* for its streams. A *Listen*
button next to a station that is on air plays it in the panel.

**Figures are real or "Unavailable".** The page reads what the streaming server
itself reports (Icecast's statistics, SHOUTcast's statistics document). A
figure a server does not report is shown as *Unavailable*, never as a made-up
number. Traffic is how far the stream's sent-bytes counter moved between
samples, added up for the month; a stream that reports no counter has no
traffic figure. Samples are taken on every scheduler pass (a few minutes) and,
for a page that is open, at most once a minute (20 seconds for a stream's own
page, 15 for the public player), so any number of viewers costs the streaming
server one question per interval. History is kept for 62 days.

**Stream URL and the HTTPS address.** A browser blocks audio from
`http://host:8100` on an HTTPS page, so with the panel served by Nginx
(`install.sh --public-https`; an existing installation gets it when the first
stream is created) each stream also has an HTTPS address,
`https://panel-address/radio/<token>`, that Nginx forwards to the stream. The
token is random and public; it is not the stream id and gives no other access.
The agent writes the forwarding rules into `/etc/nginx/nimvor-streams.d`,
checks Nginx's configuration and restores the previous files if it is
rejected. Without Nginx, listeners connect to `http://host:port/mount` and the
embeddable player cannot play.

**Player and embed code.** On a stream's *Player and embed* tab the customer
sets the player's title, theme (dark or light), width and height and whether it
shows the station name, listener count, bitrate and volume control; the page
shows a preview and an iframe to copy:

```html
<iframe src="https://panel-address/player/<token>" width="100%" height="120"
        frameborder="0" allow="autoplay" loading="lazy" title="My Radio"></iframe>
```

`/player/<token>` is a public page that needs no sign-in and can be framed by
any website. It shows the station name, whether it is on air, the listener
count and bitrate (when the owner chose to), a play/pause button and volume.
It never starts by itself (browsers block sound that starts without a click),
shows a loading indicator, and says so when the station is off air or the
stream cannot be reached. It loads only the panel's own script and the stream;
it exposes no account, path or password. Each client is limited per minute
(60 page loads, 30 status requests) and the status document is built from
stored samples. A live stream has no playback progress and the streaming
servers send no album artwork, so those options are not offered.

Customers do not see the *Streaming* page.

## Web terminal

A shell in the browser, on the website's **Terminal** page (and a tile on
customers' website pages). It is available when:

- the panel is served by Nginx over HTTPS (`install.sh --public-https`),
  which proxies `/terminal/ws` to the agent's loopback listener
  (`terminal_listen` in `/etc/nimvor/agent.json`, `127.0.0.1:8091`); with
  only the SSH tunnel to the panel there is no web terminal;
- the agent is in write mode;
- the website's account has shell access (jailed or normal, above) with
  its SSH/SFTP login on, and the owner's plan includes "SSH shell & web
  terminal".

**Sign-in.** A website's terminal signs in as that website's Linux
account (for example `shop`) with the account's own password: the one in
`/etc/shadow`, which is also its SSH and SFTP password (set on the FTP /
SFTP page, *Also allow password login*). There is no separate terminal or
SFTP password: NimVor hashes the password into `/etc/shadow` with
`chpasswd -e` and never stores it, and a password changed on the server
(`passwd`) works too.

1. The panel checks who may open which account (website owner, plan
   feature "SSH shell & web terminal", shell access jailed or normal,
   account not suspended) and asks the agent for a single-use ticket,
   valid for a minute and bound to the browser's address.
2. The browser opens the WebSocket (its Origin must be the panel's own
   host) and sends the ticket with the password. The password goes to the
   agent only; the panel never receives, stores or logs it.
3. The agent checks the password with PAM's `unix_chkpwd` (password on
   standard input, never in a command line), then that the account has
   not expired. Locked (password login off) or suspended accounts are
   refused.
4. Wrong passwords: three tries per ticket, then the connection closes.
   Five wrong passwords within 15 minutes, per account or per address,
   block sign-in for 15 minutes. Each wrong password waits a second, and
   the agent's log records the account and address, never the password.

Changing the account's password, turning its password login or shell
access off, changing its shell mode, or suspending it ends its open
terminals. An account that belongs to a privileged group (`sudo`,
`wheel`, `adm`, `shadow`, `docker`, `lxd`, `disk`, `systemd-journal`,
`root`…) gets no terminal until it is removed from the group.

Each session is its own systemd unit (`nimvor-term-<id>.service`) as the
account, with the sandbox of other commands run as the account
(no_new_privs, no capabilities, read-only system folders), in its
resource limits slice, with at most 512 processes. A jailed account gets
its bubblewrap jail; a normal one bash. At most 3 sessions per account and
20 in all. A session closes when the shell exits, the tab closes, after
the idle time without input (Settings → Security, default 15 minutes), at
the maximum duration (default 8 hours), when its sign-in signs out, or
from *Server → Web terminal*, where administrators see every open session
(account, who opened it, address, times, traffic) and can close it. The
panel's audit log records confirmations and openings, the agent's log
starts and ends; keystrokes are not recorded, since they include
passwords typed at prompts.

**Turning it on and off.** The terminal is on after a normal HTTPS install
(`install.sh --public-https`); root shells stay off. Administrators turn
either under *Server → Web terminal → Terminal* (the terminal icon at the top
of the panel opens it): the page asks for the administrator's password (and
authenticator code) before it saves. Turning the terminal off closes every
open session; turning root shells off closes the root ones. The choice is
kept in the agent's state folder (`terminal.json`), so it survives restarts,
and it can only turn off or on what `terminal_listen` makes possible.

**Root shells.** A root shell in the browser means that whoever takes over
an administrator's sign-in controls the server, which is why each one asks
for the administrator's panel password (and authenticator code) again, no
matter how long ago they signed in. Without the switch, `"terminal_root":
true` in `/etc/nimvor/agent.json` is the starting value. The page *Server →
Web terminal* has two tabs: **Open sessions** (every session, with a button
to close it) and **Terminal** (the switches and the root shell). The root
shell has no sandbox and, since root usually has no password, asks for the
panel password again instead; hosting accounts can never open it.

**What a website account's session gets** (checked by the real-host
tests): its own UID and groups, `NoNewPrivs: 1` and every capability set
(`CapInh`, `CapPrm`, `CapEff`, `CapBnd`, `CapAmb`) empty, so `sudo` and
`su` cannot raise privileges; its account's resource limits slice and at
most 512 processes; the normal filesystem permissions (other accounts'
website folders are `0710`, their files unreadable) or, jailed, only its
own website folder and a read-only system.

The terminal page allows style elements that carry a per-response nonce
(xterm.js sets colours and sizes that way); scripts stay `'self'` only.

## ModSecurity (web application firewall)

*Security → ModSecurity* (administrators). It needs the Nginx connector
(libmodsecurity 3 with the ModSecurity-nginx module) and the OWASP Core
Rule Set.

**What is installed is detected by what it does, not by package name.**
The connector is *missing*, *installed but not usable* (not loaded, a
library missing, built for another Nginx — the page says which) or
*working*, whether it came from a package, an rpm, a module built from
source or a file copied by hand. NimVor reads `nginx -V` (version,
modules folder, `--with-compat`, modules built in), the active
configuration's `load_module` lines, resolves the module's libraries like
the dynamic linker (RUNPATH, `/etc/ld.so.conf`) and test-loads a module that
is present but not loaded with a throwaway configuration. The same applies
to the Brotli module and to programs such as FFmpeg on the Packages page;
a package is never installed for something that already works.

**Brotli compression.** Brotli is **on by default**, for the whole server and
for every website, and works while the Nginx Brotli module is loaded
(Packages → “Brotli compression for Nginx”; Ubuntu 22.04 does not offer the
package). Browsers that send `Accept-Encoding: br` then get Brotli (level 5, the
same content types as gzip, `text/html` always); other browsers still get gzip,
and images or other already-compressed files are left alone.

* **Server-wide:** Server → Nginx → Tuning has the *Brotli compression* switch
  next to gzip. The directives are part of the managed `conf.d` drop-in,
  validated with `nginx -t` and rolled back if invalid. Without the module
  nothing about Brotli is written (Nginx stays valid) and the page says it is not
  active yet. After installing the module, press *Apply* on that page once to
  start using it.
* **Per website:** *Headers & cache → Cache rules* has a *Brotli compression*
  switch, on by default. Turning it off writes `brotli off;` in that website's
  server block (only while the module is loaded), so one website can opt out
  while the others keep Brotli. It never turns Brotli on when the server-wide
  switch is off.
* If the module is later removed from the server by hand while Brotli is in the
  configuration, Nginx refuses to start or reload: the Nginx page warns about it,
  and turning Brotli off there (and pressing *Apply*) repairs it.

Verify with `curl -sI -H 'Accept-Encoding: br' https://example.com/style.css`
(look for `content-encoding: br`).

**Install ModSecurity** (one background job, one transaction):

1. Detects the OS, Nginx and an existing connector. A working connector is
   left alone (*Upgrade connector* replaces one NimVor built; a packaged one
   is updated with the package manager).
2. Before any change, copies `/etc/nginx`, `/etc/modsecurity`, the CRS
   setup folder, `/etc/ld.so.conf(.d)`, `/usr/share/nginx/modules` and
   NimVor's ModSecurity state into the transaction's folder
   (`/var/lib/nimvor-agent/transactions/modsec/<id>/snapshot`), and records
   Nginx's version and build options, package versions and every file it
   will change.
3. Uses the distribution's package when a dry run (`apt-get -s` /
   `dnf --assumeno`) shows it would not remove or replace Nginx itself
   (for example with nginx.org's Nginx it would, so it is not used).
   Otherwise it builds the official connector (1.0.4) for the exact
   installed Nginx: from that version's own source — the distribution's
   signed source package (apt or dnf), or for an Nginx no package
   installed, nginx.org's release checked against a SHA-256 you enter —
   with libmodsecurity from its package or built from the pinned 3.0.14
   release (both releases SHA-256 verified). Compilers and development
   packages are installed; the build runs as a temporary unprivileged
   account (`nimvor-build`), removed afterwards. Nginx must be built with
   `--with-compat`. **The Nginx binary is never installed, replaced or
   upgraded.**
4. Installs new, versioned files only
   (`/usr/local/lib/nimvor/nginx-modules/`,
   `/usr/local/lib/nimvor/modsecurity/<version>/`), checks that the
   module's libraries resolve and that Nginx loads it, then switches the
   `load_module` line (`modules-enabled/50-nimvor-modsecurity.conf`, the
   folder nginx.conf includes; nginx.conf only gets an include line when it
   has no module folder), runs `nginx -t`, reloads, and checks again.
5. If **any** step fails — dependencies, download, build, libraries, module
   load, `nginx -t`, reload — everything is rolled back: files restored
   byte for byte with owner and mode, new files removed, packages it added
   removed, the build account removed, the previous configuration
   reloaded. The previous module and configuration are never deleted
   before the new ones have passed. If the agent stops in the middle, the
   next start rolls the unfinished installation back. Running it again is
   safe.

*Installation* on the page lists every installation and rollback with its
sources, versions and errors. **Roll back** undoes the installation in
effect (the newest; roll back in order) as a transaction of its own: its
files are put back, packages it added removed, then `nginx -t` and a
reload; if Nginx would not accept the result (for example while
ModSecurity is on and the connector would go), nothing changes. From the
command line: `nimvor modsec:installs` and `nimvor modsec:rollback <id>`.
Records are kept for *Settings → ModSecurity installation backups*
(default 30 days); the one in effect is always kept. If a rollback itself
was incomplete, the page names the snapshot folder for manual recovery.

**Install Core Rule Set** (separately, also a transaction): the
distribution's `modsecurity-crs` package, or the pinned CRS 4.18.0
release (SHA-256 verified; only rule and data files are unpacked, into
`/usr/local/lib/nimvor/coreruleset/<version>/`). It is turned on in
**detection only**: websites set to *On* only log what they would block
until you turn *Detection only* off in the server-wide settings. New
installations start in detection only; configurations from before this
setting keep blocking.

- **Server-wide:** ModSecurity on/off; the Core Rule Set with its paranoia
  level (1–4) and inbound/outbound anomaly thresholds; custom rules on/off.
  The rules are loaded once at the http level
  (`nimvor-00-modsecurity.conf`, `/etc/nginx/nimvor-modsec/`) with
  `modsecurity off`, so nothing is filtered until a website turns it on.
- **Rule vendors:** the OWASP Core Rule Set (IDs 900000–999999, updated
  with its package: *Update rules* runs the package update, checks Nginx
  and, if the new rules do not load, turns the Core Rule Set off so
  websites keep working) and **custom rules** (IDs 10000–99999). Custom
  rules may use only rule directives (`SecRule`, `SecAction`,
  `SecMarker`, `SecRuleRemove…`, `SecRuleUpdate…`); `exec`, file operators
  and includes are refused. Commercial rule sets need their vendor's
  licence and are not bundled.
- **Per website:** off, detection only (log, do not block) or on (block
  with 403); which vendors apply (a vendor is left out by removing its ID
  range); single rules turned off. The website's vhost includes
  `/etc/nginx/nimvor-modsec/sites/<domain>.conf` through a glob, which
  matches nothing while ModSecurity is off for it; existing vhosts get
  the include line when ModSecurity is first turned on.
- **Events:** blocked and detected requests from the audit log
  (`/var/log/nginx/nimvor-modsec-audit.json`, parts `ABHZ`: no request or
  response bodies; the panel shows only time, host, address, request line,
  result and matched rules). From an event an administrator can turn a
  rule off for that website. The scheduler keeps the log under 50 MiB.

Every change is checked with `nginx -t` and rolled back if Nginx refuses
it or does not reload. A website's owner sees its **Web firewall** page and
may switch it between on, detection only and off; vendors, rules and the
server-wide settings stay with administrators.

## WordPress Toolkit

*WordPress* in the sidebar lists the installations in the websites you
manage; each website has a **WordPress** page. Hosting plans turn it off
with the **WordPress Toolkit** feature (Feature Manager).

- **Finding installations:** *Scan* looks for WordPress (a folder with
  `wp-settings.php` and `wp-includes/version.php`) up to four levels
  below each website folder. It runs PHP as the website account and only
  reads `version.php` and `wp-config.php` as text: WordPress is not
  loaded and the database password is never read. An installation is
  listed under the website whose document root holds it, including
  subdomains. The scan also asks WordPress.org for the current release,
  so *Updates available* lists outdated installations.
- **Overview and checks:** version, PHP, address, database (name, tables,
  size), administrators, plugins and themes with their updates. The
  security and health checks cover:
  - outdated core, plugins or themes, and an unsupported PHP version;
  - debugging on, or the dashboard file editor on;
  - `wp-config.php` readable by others, or a user called `admin`;
  - no HTTPS, or an `http://` site address;
  - automatic updates off, inactive plugins, maintenance mode, hidden
    from search engines;
  - WordPress.org not reachable.

  Most checks have a *Fix* button.
- **Management:**
  - core, plugin and theme updates (background jobs, notified when done);
  - plugins: activate, deactivate, automatic updates on or off;
  - themes: activate, automatic updates on or off;
  - automatic core updates: security releases, all releases or off;
  - maintenance mode;
  - hardening: file editor off, debugging off, `wp-config.php` to 0600;
  - search-engine visibility;
  - core file verification against WordPress.org checksums.
- **Log in to WordPress:** a one-time sign-in link for a chosen
  administrator. The agent writes a random 128-bit-named file into the
  installation, as the account, mode 0600. It works for one minute,
  deletes itself on first use, and the agent removes it if unused. The
  link is built from the website's own domain (never from WordPress's
  settings) and needs HTTPS on the website.

The installation page is organised like other WordPress toolkits:
a header with the version, security, vulnerability and update status and a
tool strip (**File Manager** opened at the installation's folder,
**Database** in the database browser, **Logs**, **Clone**, **Sync**,
**Security**, **Back up**, **Restore points**), then tabs:

- **Dashboard** switches: search engine indexing, **debugging** (WP_DEBUG,
  WP_DEBUG_LOG, WP_DEBUG_DISPLAY, SCRIPT_DEBUG, SAVEQUERIES each),
  maintenance mode, **password protection** (HTTP authentication for the
  installation's address; the password is stored only as a SHA-512 crypt
  hash; certificate renewal keeps working), **take over wp-cron.php**
  (DISABLE_WP_CRON plus a cron job every 5 minutes running `wp cron event
  run --due-now` as the website account, listed under Cron jobs),
  **hotlink protection** (images, video, audio and PDF only served to the
  website's own pages, direct visits and allowed sites) and
  **vulnerability protection** (below). **Change administrator password**
  sets a WordPress administrator's password and signs out their other
  sessions.
- **Security:** twelve hardening measures, each applied and **rolled back**
  on its own; *Secure (recommended)* applies nine at once. Web server rules
  (Nginx, checked with `nginx -t`, rolled back on failure):
  - sensitive files blocked (wp-config.php, readme.html, license.txt, the
    installer, dumps and logs);
  - xmlrpc.php blocked (not in the recommended set: Jetpack and mobile
    apps use it);
  - author scans blocked;
  - no PHP in wp-content/uploads or wp-includes;
  - known attack tools refused.

  WordPress settings, for which the toolkit records the value it replaced
  and puts it back exactly on rollback:
  - file editor off, pingbacks off, script concatenation off, debugging off;
  - wp-config.php 0600;
  - new security keys (these cannot be rolled back).

  **Vulnerabilities** compares WordPress, the plugins and the themes with
  the public WPVulnerability database (only names and versions are sent;
  answers cached for 12 hours). *Vulnerability protection* puts the
  website behind ModSecurity with the OWASP Core Rule Set in blocking mode
  (ModSecurity must be installed and on; while *Detection only* is on
  server-wide it only logs) and checks the installation every day,
  notifying new findings.
- **Database:** name, size, *Open in database browser* and *Change database
  password* (a new random password set by the database user itself and
  written to wp-config.php in one step; shown once; the panel's stored copy
  is updated).
- **Staging & restore:** *Clone* copies files and database to another
  website of the same owner (for example a staging subdomain), with a new
  database, the addresses replaced and search engines discouraged. *Sync*
  copies files and/or the database from one installation to another of the
  same owner (the target keeps its wp-config.php and address): open the
  staging copy and sync it to the live site to publish. Before anything is
  replaced a **restore point** (files and database) is saved in
  `/var/backups/nimvor/wordpress/<domain>/`; the newest five are kept and
  can be put back from the tab. Databases are always the panel's records
  of the owner's databases, never what a wp-config.php names.
- **Logs:** the end of WordPress's debug log, with a link to the website's
  web server and PHP logs.

**Automatic hardening:** *Settings → Security → Harden new WordPress
installations automatically* (on by default) applies the recommended
measures to WordPress installed with the app installer, once its
installation job has finished.

How commands run:
- **WP-CLI:** commands use WP-CLI 2.12.0. The agent downloads it once from
  GitHub, verifies it against a SHA-512 written into the agent, and keeps it
  at `/usr/local/lib/nimvor/wp-cli.phar` (root-owned, 0644). A changed copy is
  not used.
- **Where they run:** as the website account in its slice, with the site's
  plugins and themes not loaded (`--skip-plugins --skip-themes`), so their
  code does not run in these commands. Plugin names are validated and
  never passed as options.
- **Who may change what:** owners and administrators see the website's
  installations; changes need *Create, change and delete websites*. A
  suspended account's WordPress can be viewed but not changed. Every
  change and sign-in link is recorded in the audit log (without the
  link).

## Sending reputation

*Email → Sending reputation* (server administrators, once email is set up) answers "will other mail servers
accept our mail?" for the server itself. It looks up, with DNS from this server:

- **Reverse name** of the server's public IPv4 address. It should be the mail host name; without one, or
  with a different one, many receivers reject or junk the mail. Only the provider of the address can set
  it, so the page says what to ask for.
- **Mail host name points here:** the host name's A record must be the server's address.
- **Blocklists:** Spamhaus ZEN, Barracuda, SpamCop and SORBS. A listing shows the answer and a link to the
  list's own lookup and removal page. Some lists refuse lookups that come through a public resolver; that
  is shown as *Unknown* (look the address up on the list's site), never as clean.

The server's address is the *default IPv4 address for DNS* in Settings, or the first public address of
the server. The SPF, DKIM and DMARC records of each domain are checked on that domain's email page.

## Email filters, autoresponders and routing

- **Filters and autoresponder** (Email → domain → the funnel button of a
  mailbox): NimVor renders them to the mailbox's personal Sieve script
  `<vmail>/<domain>/<mailbox>/.dovecot.sieve` (owned by vmail) and compiles
  it with `sievec`. The first save adds
  `/etc/dovecot/conf.d/99-nimvor-sieve.conf`, which turns on personal Sieve
  scripts for Dovecot 2.3 (`sieve = file:~/sieve;active=~/.dovecot.sieve`)
  and 2.4 (`sieve_script personal`), validated with `doveconf -n` and
  followed by a Dovecot reload. The spam filter's script runs first.
- **Routing** (Email → domain → Mail routing): *local* delivers to the
  mailboxes here; *backup* removes the domain from local delivery and lists
  it in `/etc/nimvor-mail/relay_domains` (Postfix `relay_domains`), so this
  server queues its mail for the primary MX; *remote* removes it from local
  delivery and from the alias map, so mail sent from this server to the
  domain goes to the domain's MX.

## Email administration

Email → Email administration (administrators with server permissions).

- **Mail server**: state, start-at-boot and version of Postfix, Dovecot,
  OpenDKIM and Rspamd, with start / reload / restart (the services
  permission); the results of `postfix check` and `doveconf -n`; the latest
  100 mail log lines. The settings form covers a fixed list of Postfix
  parameters (set with `postconf -e`) and Dovecot settings (written to
  `/etc/dovecot/conf.d/99-nimvor-tuning.conf`). Only changed Postfix values
  are sent. Postfix values are checked with `postfix check` and Dovecot's
  with `doveconf -n` before either service reloads; a refusal or failed
  reload restores the previous values. The settings are kept in
  `/etc/nimvor-mail/mail.json`, so setting up email again keeps them. There
  is no free-form configuration editing.
- **Greylisting**: NimVor's policy service is the agent binary in its
  `greylist-policy` mode, run by `nimvor-greylist.service` as a dynamic
  unprivileged user without capabilities and started by
  `nimvor-greylist.socket` (`<queue_directory>/private/nimvor-greylist`,
  owned by postfix, mode 0600). Its configuration
  (`/etc/nimvor-mail/greylist.json`, root 0600) reaches it as a systemd
  credential; changing it restarts the service (the socket keeps Postfix's
  requests waiting). Triplets are kept in `/var/lib/nimvor-greylist`
  (at most 200,000; expired ones are removed hourly). The agent reads the
  report over `/run/nimvor-greylist/control` (0600). Postfix gets
  `check_policy_service { unix:private/nimvor-greylist, default_action=DUNNO }`
  at the end of `smtpd_recipient_restrictions`, after
  `permit_mynetworks`, `permit_sasl_authenticated` and
  `reject_unauth_destination`: authenticated users and local mail are
  never greylisted, and if the service is down Postfix accepts mail rather
  than deferring it. The reply to a new triplet is `DEFER_IF_PERMIT 4.7.1`
  (a later rejection still wins). The SPF bypass follows RFC 7208 (ten
  DNS lookups; `ptr` never matches). Provider ranges come from each
  provider's SPF record (`ip4`, `ip6`, `a`, `mx`, `include`, `redirect`).
  Not verified yet: SELinux on AlmaLinux (Postfix's smtpd connecting to the
  socket); a denial there shows as Postfix warnings, and mail is accepted.
- **Tools**: the troubleshooter follows NimVor's mail data (domains,
  routing, mailboxes, forwarders, catch-all) and, for other domains, their
  MX records or the smart host. The permission repair walks each domain's
  folder under the mailbox storage with directory file descriptors
  (`openat` with `O_NOFOLLOW`), sets the owner to vmail and removes access
  for others on the open descriptor, so a link placed in a mailbox cannot
  redirect it; the SELinux label `mail_spool_t` is applied again after.
  Mailbox conversion does not apply: every mailbox is Maildir.
- **Email authentication checker** (on each mail domain's page): runs in
  the agent (public DNS lookups). The server's address is the default IPv4
  address from the DNS settings, else its first public IPv4 address.
- **Mail queue**: `postqueue -j`; headers via `postcat -h -q`; deliver
  now, hold, release and delete via `postsuper` (queue IDs are validated).
- **Delivery reports and statistics**: parsed from the journal (mail
  facility) or `/var/log/mail.log`, `maillog` or `postfix.log`.

## FFmpeg

The agent's `ffmpeg.access` sets the members of the group `nimvor-ffmpeg`
(exactly the list the panel sends, with `gpasswd --members`) and gives
`/usr/bin/ffmpeg` and `/usr/bin/ffprobe` to `root:nimvor-ffmpeg` with mode
0750 (opened with `O_NOFOLLOW`; a link at those paths is refused). On
Debian and Ubuntu `dpkg-statoverride` keeps these modes through package
updates; on RHEL-family systems the agent applies them again after every
package install or update it runs, and the panel's scheduler checks every
five minutes. The allowed accounts are the system accounts of websites
owned by administrators, or by accounts whose plan has FFmpeg (and whose
reseller's plan has it too), not suspended; an account shared with an
owner without FFmpeg is left out. Members removed from the group get the
PHP-FPM service of their websites' PHP version reloaded, so no running
worker keeps the group. Limitation: this controls the server's FFmpeg; a
user who uploads a program of their own can run it (NimVor does not mount
website folders `noexec`). Uninstalling NimVor gives the programs back to
root with mode 0755 and removes the group.

## Website files: disk usage, directory listing, permissions

- **Disk usage** (`sites.disk_usage`) is an agent job: it measures each
  folder directly inside the website folder (or the chosen folder below
  it) without following links, for up to 30 minutes, and at the top level
  adds the domain's mailboxes. The panel keeps the five latest results per
  folder (`disk_usage_scans`).
- **Directory listing** writes `autoindex on;` into the website's nginx
  server block; the setting is only sent to the agent when on.
- **Permission repair** (`sites.permissions`, `dry_run` for the check)
  walks the website folder with directory descriptors (`openat` with
  `O_NOFOLLOW`, one filesystem) and changes the open descriptor, so links
  are never followed. Owner: the website's account; group: the account's
  or the web server's (a foreign group becomes the web server's inside the
  document root, the account's elsewhere); `o+w` and set-ID bits on files
  are removed; the owner gets read (and enter, for folders). Nothing else
  is changed. The SELinux context is restored after a repair.

## PHP versions and settings

*PHP* lists the installed versions; each has a **Settings** page with three
tabs (permission: manage PHP).

- **Extensions:** install, remove, switch on or off. Install and remove use
  the package manager as a job; before removing, NimVor simulates it and
  refuses when other packages would be removed with it. Switching uses
  `phpenmod`/`phpdismod` (Debian, Ubuntu) or comments the module's line in
  `php.d` (RHEL family), for PHP-FPM and the command line alike. Extensions
  the panel itself needs are protected on the PHP version the panel runs on.
- **php.ini:** a form for common settings and a text editor for the same
  file. Settings are written to NimVor's own `99-nimvor.ini` (in `conf.d` of
  PHP-FPM and the command line, or in `php.d`), loaded after the
  distribution's `php.ini`, which is never changed. Only listed settings are
  accepted (no `extension`, `auto_prepend_file`, `open_basedir`,
  `disable_functions` and similar); values are type-checked. Settings each
  website sets itself (memory limit, upload size, …) stay per website.
- **PHP-FPM:** server-wide settings (emergency restart, process control
  timeout, `process.max`, log level) in `nimvor-global.conf` in the pool
  folder. **Profiles** (Small, Standard, High) fill these in from what the
  server has: the agent reports the memory and CPU cores, the website pools of
  the version and the average resident memory of its running workers (`php.fpm_get`
  → `detected`; a worker is assumed to use 50 MB when none is running). The
  ceiling on all PHP processes (`process.max`) is the share of memory the
  profile lets PHP use (15 %, 35 %, 55 %) divided by one worker's size, between 8
  and 2000, so a traffic spike cannot push the server into swap. The page shows
  what was detected, the recommended profile (Small under 2 GB, High from 16 GB),
  which profile is in use and **Customized** once a value differs. Applying a
  profile works the values out again on the server and uses the same validated
  `php.fpm_set`.
  **Per website** (administrators; *Website → PHP & settings → Process profile*):
  Low traffic (`ondemand`), Balanced (`dynamic`, with a few idle processes
  ready) and High traffic (`static`, at most six processes per core). The number
  of processes is the website's fair share of the version's `process.max` (or
  35 % of memory when none is set) over the website pools of that version, held
  to 80 % of the account's plan memory limit where it has one, divided by a
  worker's size, never fewer than 2. Applying changes only the process-manager
  fields through the normal validated website update (pool checked, put back on
  failure); a website shows **Customized** once its fields no longer match.

Every change is checked with `php-fpm -t` (PHP's warnings count as errors)
and applied with a reload; a change that fails is undone. Each website's
own pool (process manager `ondemand`/`dynamic`/`static`, process counts,
idle timeout, requests per process, request timeout, slow log) is under
Website → *PHP & settings* → *Advanced PHP-FPM*; the defaults are unchanged.

## File manager

*Website → Files* opens a full-screen file manager: a folder tree, a
sortable list with multi-select (Ctrl/Shift-click, checkboxes), a context
menu, keyboard shortcuts (Delete, F2, Enter, Backspace, Ctrl+A),
drag-and-drop uploads of files and folders, a full-page code editor
(see below), permissions, copy/move, and zip/tar.gz compress and extract. Everything is
confined to the website's folder by the agent; extraction skips links,
device files and entries that would leave the target folder, drops set-id
bits, is limited to 50,000 entries and 8 GiB, and keeps existing files
unless *Replace files that already exist* is ticked.

**Trash.** Deleting moves files and folders into the website's trash
(`.nimvor-trash` in the website folder, owned by the website's account),
unless *Delete permanently instead* is ticked. *Trash* in the toolbar lists
what was deleted, from where and when; *Restore* puts items back where they
were (as "name (restored).ext" when that name is taken, recreating missing
folders), *Delete permanently* and *Empty trash* remove them for good after
a confirmation. Items are deleted automatically after the number of days in
*Settings → File Manager trash* (default 30; 0 keeps them until the trash is
emptied), checked daily after 03:00. Trashed files still count towards the
account's disk space, are not included in backups and cannot be reached
from the web (they are outside the document root). The file manager itself
never shows or accepts paths inside `.nimvor-*` folders, and restores
re-check the recorded location, which must stay inside the website folder.

## Email

*Email* hosts mailboxes on this server with Postfix (SMTP), Dovecot (IMAP)
and OpenDKIM. An administrator installs the packages and sets email up once
with the mail server's host name (the name MX records point to; its reverse
DNS should match). Setting up changes Postfix's `main.cf` and `master.cf`
with `postconf` and turns off Dovecot's sign-in for system accounts (only
NimVor mailboxes can sign in), after confirmation and with backups; NimVor's
own Dovecot settings are a drop-in file and OpenDKIM runs from NimVor's own
unit and configuration. Postfix is checked with `postfix check`, Dovecot
with `doveconf`, the services are restarted and ports 25, 587 and 993 must
answer, otherwise everything is restored. A Let's Encrypt certificate for
the host name is used when present, otherwise a self-signed one.

For a domain (customers: their own websites' domains) NimVor creates a DKIM
key and lists the DNS records to publish — MX, SPF, DKIM and DMARC — which
can be added to the domain's zone on this panel with one click. Mailboxes
have a password (stored as a SHA-512 crypt hash; a generated one is shown
once) and an optional quota; aliases forward to one or more addresses, and
`*` catches all other addresses of the domain. Deleting a mailbox moves its
mail to `/var/vmail/.nimvor-trash` (deleted websites' files go to
`.nimvor-trash` in the websites folder): root-only folders on the same disk
as the data, emptied by the administrator.

Mail apps use the full address as user name, IMAP on port 993 (TLS) and
SMTP submission on port 587 (STARTTLS, sign-in required). Port 25 accepts
mail for hosted domains only and offers no sign-in; only this machine may
relay. Signed-in users can send only as their own address or an alias that
delivers to them. Outgoing mail is DKIM-signed.

**Sending on port 465.** Some office, hotel and mobile networks block port 587.
*Email → Port 465* (administrators) turns on a second submission service on
port 465 (TLS from the first byte, same sign-in and sender rules as 587). NimVor
adds the service to Postfix's `master.cf` with `postconf`, checks it
(`postfix check`), reloads Postfix, opens the port in the firewall and tries a
TLS connection; if any step fails the previous `master.cf` is put back. Turning
it off removes the service again. The Email page and each domain's *Mail app
settings* then show port 465 next to 587.

**Spam filter:** *Email → Spam filter* installs and turns on Rspamd as a
milter in front of Postfix. Mail scoring above the *Junk* score gets
`X-Spam: Yes` and is filed into the mailbox's Junk folder by a Sieve rule
that runs before personal filters; mail above the *Refuse* score is
rejected while the sender is connected, so it bounces rather than
disappearing. Senders cannot set the spam header themselves. NimVor writes
only its own files in `/etc/rspamd/local.d` (existing files there are
replaced only after confirmation), validates with `rspamadm configtest`
and restores everything if Rspamd or Postfix does not come back.

*Refuse forged mail from my own domains* (in the same dialog) adds a rule for
a common abuse: mail that claims to come from a domain hosted on this server
but was sent by someone else. Such a message scores 8 points (symbol
`NIMVOR_OWN_DOMAIN_SPOOF`), so with the default scores it is filed into Junk
and a second hit from another rule refuses it. It is never applied to mail
sent by a signed-in user, mail sent from this server itself, or mail carrying a
valid DKIM signature of the sender's domain (or a subdomain of it), so
newsletters and forwarding services that sign as your domain keep working.
Only domains delivered here count; a domain set to *remote* or *backup*
routing is left out. The rule is `/etc/rspamd/local.d/rspamd.lua` and the
list of domains `nimvor-own-domains.map`, which follows domains you add or
remove without restarting Rspamd. If a `rspamd.lua` of your own exists, the
switch asks before replacing it; switching it off empties NimVor's rule and
leaves a file that is not NimVor's alone.

**Webmail:** *Email → Webmail* installs Roundcube from the distribution's
packages (its own database setup is skipped) and turns it on for a host
name, e.g. `webmail.example.com` or the mail host name; point its DNS at
this server. Users sign in with their full address and mailbox password;
Roundcube reads mail from Dovecot (993) and sends through Postfix's
submission port (587) as the signed-in user, so the usual sender checks
and DKIM signing apply. NimVor does not edit Roundcube's package files: its
configuration lives in `/etc/nimvor-webmail` (read through
`ROUNDCUBE_CONFIG_DIR`), its SQLite database and temporary files in
`/var/lib/nimvor-webmail`, and it runs in its own PHP-FPM pool under its own
account (`nimvor-webmail`), restricted with `open_basedir`. The Nginx site
(`nimvor-webmail.conf`) serves only Roundcube's public folder over HTTPS and
runs only `index.php`. A Let's Encrypt certificate for the host name is used
when one exists, otherwise a self-signed one; issue the certificate and save
again to switch. Every change is checked with `nginx -t` and `php-fpm -t`,
the database is created or upgraded (after a Roundcube update, save again),
and the sign-in page is loaded before the change is kept; otherwise the
previous configuration is restored. Turning webmail off removes the site
and the pool but keeps users' settings and address books. The domain page
lists the settings for mail apps (IMAP 993, SMTP 587) and the webmail
address. Roundcube 1.6.11 as packaged in Ubuntu 26.04 declares its own
`array_first()`, which PHP 8.5 has built in; on PHP 8.5 and later NimVor
turns the built-in off for Roundcube's pool only (`disable_functions`), so
Roundcube's own, equivalent function is used. Websites' PHP is not changed.

**A domain's own mail names:** by default every domain uses the server's host
name for IMAP, SMTP and (if on) the one webmail address, all with the
server's certificate. Turning on *mail names* for a domain gives it
`mail.<domain>` (IMAP and SMTP) and `webmail.<domain>` with a Let's Encrypt
certificate of their own, so mail apps and browsers see the customer's own
name with no certificate warning. The agent actions are `mail.names_status`,
`mail.names_enable` (a job) and `mail.names_disable`:

- **Automatic:** the names turn on by themselves (setting *Mail names for
  email domains*, on by default, under SSL). When an email domain is added
  and its DNS zone is hosted on this panel, the two A records are added to the
  zone at once; otherwise the scheduler (`nimvor schedule:run`, every 5
  minutes) looks at each domain without names and asks for the certificate as
  soon as `mail.<domain>` and `webmail.<domain>` both resolve to this server
  (the same test AutoSSL uses), for up to 7 days; existing domains get a fresh
  7 days after the upgrade. A refused certificate request is retried (4 tries).
  A domain whose names an administrator turned off is never turned on again by
  the job; the Mail names card shows what the job is waiting for.
- Both names must already point at this server (DNS records created first).
  An Nginx site (`nimvor-mail-names.conf`) answers the Let's Encrypt
  challenge on port 80 for them; one certificate (`mail.<domain>`) covers both.
- Dovecot serves it by SNI (a `local_name` block in `99-nimvor-names.conf`)
  and Postfix by SNI too (`tls_server_sni_maps`, needs Postfix 3.4 or later;
  one file per certificate in `/etc/nimvor-mail/sni`, holding the key and the
  chain, rewritten by certbot's deploy hook after every renewal). The
  server's own certificate and host name are unchanged and remain the default
  and the MX.
- `webmail.<domain>` is served by Roundcube through its own HTTPS server block
  with that certificate when webmail is on.
- A website that already answers for one of the names blocks the change.
  Nothing is kept if the certificate is not issued or a service does not
  reload; turning the names off removes the SNI entries and the Nginx site but
  keeps the certificate (certbot keeps renewing it until it is deleted).

 Dovecot 2.3 (Ubuntu 22.04 and 24.04) and 2.4
(Ubuntu 26.04) are supported; NimVor writes the matching configuration
syntax, and mail is stored the same way (Maildir, INBOX at its root).

## DNS

*DNS* serves zones from this server's nameserver (BIND until another is chosen, see below). An administrator installs BIND
and sets it up once: NimVor adds a single `include` line for its own zone
list to BIND's configuration (`/etc/bind/named.conf.local`, after
confirmation, with a backup), validates with `named-checkconf`, starts
BIND and opens port 53 when the firewall is on. Set *DNS name servers*
(and optionally the hostmaster address and the default IPv4 for new
zones) under *Settings*.

### Nameserver selection and DNSSEC

NimVor can serve the zones with **PowerDNS**, **NSD**, **Knot DNS** or **BIND**
(Server → DNS → *Nameserver selection*, administrators). All four serve the
same zone files, written by the agent into the zone folder, so switching
keeps every zone; only the daemon and its configuration change. BIND stays
the default until another is chosen.

| | PowerDNS | NSD | Knot DNS | BIND |
|---|---|---|---|---|
| How NimVor wires its zones in | a drop-in (`pdns.d/nimvor.conf`; on RHEL a marked block in `pdns.conf`) pointing the BIND backend at NimVor's zone list | a drop-in (`nsd.conf.d/nimvor.conf`; on RHEL a marked block in `nsd.conf`) that includes NimVor's zone list | takes over `knot.conf` (the original is kept as `knot.conf.pre-nimvor`) | one `include` line in the package file |
| Checked with | `pdns_server --config=check`, `pdnsutil check-zone` | `nsd-checkconf`, `nsd-checkzone` | `knotc conf-check`, `kzonecheck` | `named-checkconf`, `named-checkzone` |
| A changed zone | `pdns_control bind-reload-now` | reload | `knotc zone-reload` | `rndc reload` |
| A new or removed zone | `pdns_control reload` | restart | `knotc reload` | `rndc reconfig` |
| DNSSEC | yes | no | yes | yes (BIND 9.16 or newer) |

Choosing a nameserver is a job: it installs the packages when needed, writes
the new daemon's configuration for the existing zone files and checks it
with the daemon's own checker, then stops the previous nameserver, starts
the new one and asks it for every zone (up to ten). Anything failing puts
the previous nameserver back with the same zones, and the new
configuration is removed. Nothing is recorded until the new nameserver
answers. The page asks for confirmation when a package file is changed or
taken over, and when zones are signed (see below).

Details worth knowing: PowerDNS and Knot listen on IPv6 only where the machine has
it (they refuse to start otherwise); where `systemd-resolved`'s stub holds
`127.0.0.53:53` (Ubuntu's default) NSD, Knot and PowerDNS bind this machine's own
addresses instead of all of them (they cannot start otherwise; BIND binds one
address at a time and carries on) — if the server's addresses change, set the
DNS server up again to refresh them; a zone's secondaries are PowerDNS
metadata (`ALLOW-AXFR-FROM`, `ALSO-NOTIFY`) rather than lines in the list;
Knot is told not to keep a journal of the zone (it reloads the file whole,
and a journal that ran ahead of the file would be served instead of it).

**DNSSEC** (zone page → *DNSSEC*, or Server → DNS) signs a zone with the
nameserver in use and shows the **DS records** to publish at the domain's
registrar; until they are published the signatures are not validated. PowerDNS signs with
`pdnsutil secure-zone` (one ECDSA P-256 key); Knot with a `dnssec-policy` (ECDSA P-256, automatic
rollover of the zone-signing key); BIND with `dnssec-policy` and inline signing (the zone file stays
unsigned and the signed copy is BIND's; on systems with AppArmor NimVor adds one line to
`/etc/apparmor.d/local/usr.sbin.named` so BIND may write next to the zone files). NSD cannot
sign zones, so the page says so. Turning DNSSEC off keeps the keys; **remove the DS record at
the registrar first**, or validating resolvers stop resolving the domain. Switching the nameserver
cannot move keys: signed zones are signed again with new keys (PowerDNS, Knot, BIND) or become unsigned
(NSD), and the DS record at the registrar must be replaced; the page asks for confirmation first.
A signed zone may be served with a higher serial than the zone file (signing raises it); NimVor
accepts that when it checks that the nameserver serves the change.

Tested on Ubuntu 24.04 with the real daemons (BIND 9.18, NSD 4.8, Knot 3.3,
PowerDNS 4.8, with and without a resolver stub on 127.0.0.53; by hand, `go test -tags realhost -run TestBackendsOnRealDaemons ./internal/dnsmgr`): switching through all four, changing a zone on each, and
signing on PowerDNS, Knot and BIND. The Red Hat family's package paths
(`/etc/pdns/pdns.conf`, `/etc/nsd/nsd.conf`, SELinux for BIND signing) are
written from the packages' documentation and not yet tried.

A zone belongs to a website (customers create zones only for their own
websites' domains) or, for administrators, stands alone. The usual records
can be added on creation (@ and www to the server, SPF, CAA for Let's
Encrypt). Supported types: A, AAAA, CNAME, MX, TXT (long values split
automatically), NS, SRV, CAA and, in reverse zones (`.in-addr.arpa` /
`.ip6.arpa`) only, PTR; secondary servers can be allowed to transfer the
zone and are notified of changes.

The zone page lists the records with search, a type filter and sorting by
name, type, value or TTL. Records are added and edited in one form that
shows the fields of the chosen type: SRV from service, protocol, priority,
weight, port and target; CAA from flags (0 or 128), tag (`issue`,
`issuewild`, `iodef`) and value. Common records (A, `www` CNAME, MX, SPF,
CAA for Let's Encrypt) are one click away. Before anything reaches BIND the
panel refuses a CNAME next to other records of the same name, a CNAME at @
and duplicates. It also warns about common mistakes without refusing them: fewer
than two NS records at @; an MX, NS or SRV target that is a CNAME; a target
without the final dot that names nothing in the zone; private or reserved
addresses; TTLs under five minutes; several SPF records; mail (MX) without
SPF; and an SPF record ending in `+all`.

Records can be turned off without being deleted: a turned-off record stays
in the list but is left out of the served zone. Several selected records
can be turned on, turned off or deleted at once (with confirmation).
*Export* downloads the zone file as served (BIND format). *Import* takes a
zone file (pasted or uploaded, up to 1 MB) as most DNS hosts export it; the
agent parses it (`$ORIGIN`, `$TTL`, parentheses and quoted strings are
understood; `$INCLUDE` and `$GENERATE` are not). Records that are not in
the zone yet are added. The SOA and the name servers at @ stay as NimVor
manages them. Lines that are unsupported, outside the zone, invalid or in
conflict with the zone's records are listed with the reason and left out.

Every change sends the complete zone to the agent, which writes it with a
higher serial (YYYYMMDDnn), checks it with `named-checkzone` and
`named-checkconf`, loads it with `rndc` and queries BIND until it serves
the new serial. If any step fails the previous zone comes back and the
panel keeps its previous records. Zones defined elsewhere in BIND are
refused. Deleting a website keeps its zone; delete the zone separately.

## IP addresses

*Server → IP addresses* (server administrators) manages the addresses
websites listen on. A website listens on every address of the server
unless it is bound to addresses from the pool (the website's *Advanced*
page, *IP addresses*). Its Nginx configuration then listens on those
addresses only, and is checked with `nginx -t` before the reload.
Certificates are unaffected: HTTPS is served by name.

NimVor does not change the operating system's network configuration
(netplan, NetworkManager, ifcfg), because a mistake there can cut the
server off and providers set it up in different ways. An IPv4 address
must already be configured on an interface before it is added to the
pool; the agent checks that. A website bound to an address the server
does not have is refused before anything is written.

- **Addresses and usage**: the pool with each address's family,
  assignment (*shared* by several websites or *dedicated* to one), whether
  it is *reserved* (with a reason; reserved addresses cannot be
  assigned), the websites and accounts using it, and whether the server
  still has it. It can be searched and filtered. Unused addresses can be
  removed from the pool; the server keeps them. The server's addresses
  that are not in the pool are listed and can be added with one click.
  *Rebuild pool* adds the server's addresses and those websites use that
  are missing, and re-applies the IPv6 ranges. It removes nothing:
  addresses the server no longer has are listed.
- **IPv6 ranges**: a range the provider *routes* to the server (not the
  on-link prefix of its interface), /48 to /128. NimVor makes its addresses
  local with a local route on the loopback interface, kept at boot by
  `nimvor-ipv6-ranges.service`. It refuses ranges that overlap an
  interface's prefix or contain a gateway, since such a route would cut
  the server off from its network. Addresses are allocated from a range
  (the next free one from `::10`, or one given), optionally straight to a
  website with its AAAA records. A range can be removed only when none
  of its addresses is in use.
- **Migration wizard**: choose the address to move from and the one to move
  to, then review the websites (and, if chosen, every DNS record pointing to
  the old address and the default IPv4 for new zones) that change. Confirm,
  and each website is moved on its own, with the results listed per
  website and zone.

When a website's addresses change and *Update DNS* is on, its A (and AAAA)
records in its zone follow: records that pointed to its previous address
(the default IPv4 for new zones when it listened on every address) point to
the new one. Other records, such as SPF, are not changed. If the DNS server
refuses the zone, the website goes back to its previous addresses.

## SSL/TLS

Each website's *SSL* page issues a Let's Encrypt certificate, installs an
uploaded one, renews it, and sets HTTPS redirection and HSTS. *AutoSSL*
(Settings → SSL/TLS) issues certificates for new websites once their domain
points to this server. For server administrators, *SSL* also opens the
SSL/TLS section:

- **SSL hosts**: every host name Nginx serves, whether it has HTTPS and
  redirects to it, and the certificate that answers for it. It flags
  certificates that expire within the warning period, have expired, or do
  not cover the name. It also shows whether Let's Encrypt renewals are
  scheduled, and links to each website's SSL page.
- **AutoSSL**:
  - The provider (Let's Encrypt), the next scheduler check, and the
    renewal timer's state.
  - **Run AutoSSL for all websites:** websites without HTTPS, and those
    whose certificate has expired, expires within 7 days without being
    renewed, does not cover the domain or is self-signed, are queued. The
    first three are handled at once, the rest by the scheduler (every 5
    minutes).
  - **Automatic replacement:** with *Replace expired or invalid
    certificates* on (Settings → SSL/TLS), the same check runs every 6
    hours.
  - **Logs:** the websites still waiting, the AutoSSL log of every attempt,
    and certbot's renewal log (`/var/log/letsencrypt`, the relevant lines).
- **Certificates**: every certificate on the server (Let's Encrypt, the ones
  installed through NimVor, and those other Nginx configurations use, shown
  read only) with names, issuer, validity, SHA-256 fingerprint, chain length
  and the Nginx files that use it. Unused Let's Encrypt and NimVor
  certificates can be deleted. A private key readable by everyone is
  flagged.
- **Keys and CSRs**: a private key (ECDSA P-256 by default, or P-384, RSA
  2048/3072/4096) and a certificate signing request for up to 100 names
  (wildcards allowed), with organization, city, state, country and email.
  Optionally a self-signed certificate (1–825 days) is made from the same
  key. The key is made and kept on the server (root only, mode 0600) and
  is never shown or downloaded; the CSR can be copied or downloaded. When
  the certificate authority sends the certificate, paste it (with the
  intermediate certificates) under *Install on a website*. The key is taken
  from the server. Deleting a key removes it without keeping a copy in the
  configuration backups.
- **TLS configuration**: the protocol versions (TLS 1.2 and 1.3, or TLS 1.3
  only), the TLS 1.2 ciphers (Nginx's default, or Mozilla's
  "intermediate" list), and session tickets for every NimVor website and
  webmail. They live in one Nginx snippet (`/etc/nginx/nimvor-tls.conf`) that
  each of those virtual hosts includes. A change is checked with `nginx -t`
  and reloaded, and restored if either step fails. Website configurations
  written by earlier versions carry their own TLS lines; the first change
  moves them to the snippet. OCSP stapling is not offered (Let's Encrypt no
  longer runs OCSP). The panel's own HTTPS follows this configuration once
  a certificate is chosen for it under *Services*. The snippet stays when
  NimVor is uninstalled, because the websites still use it.
- **Services**: the certificates of NimVor's own services.
  - **Host name:** a Let's Encrypt certificate for the server's host name,
    as a job whose window shows certbot's output. Nginx answers the
    challenge on port 80 when no website uses the name.
  - **Panel and mail server:** each can use any Let's Encrypt certificate,
    or go back to the one it used before.
    - The panel's Nginx site is checked with `nginx -t` and reloaded.
    - For the mail server, Postfix and Dovecot are checked with
      `postfix check` and `doveconf -n`, then reloaded.
    - Anything that fails is restored.
  - **Mail server TLS:** the protocols (TLS 1.2 and 1.3, or TLS 1.3 only)
    and ciphers for IMAP and submission. Port 25 keeps accepting what
    sending servers offer.
  - **Kept and renewed:** both choices survive *Set up email* again.
    Renewals reload Postfix and Dovecot as well as Nginx.
  - **cPanel equivalents:**
    - "Apache SSL ciphers" is the TLS configuration (Nginx serves every
      website).
    - "Web Services" is the panel.
    - NimVor has no Web Disk (WebDAV) service.

Renewal: Let's Encrypt certificates are renewed by certbot's timer
(`certbot.timer` on Debian/Ubuntu, `certbot-renew.timer` from EPEL, which
the package leaves off). NimVor turns the timer on after issuing a
certificate and when the agent starts with certificates present. *SSL
hosts* also offers a *Turn on renewal* button.

Before any certificate is installed (uploaded or for a stored key), it is
checked: the key matches, the certificate is valid now (not expired, not
valid only in the future), each certificate in the chain is signed by the
next, and it covers the website's domain.

## FTP and SFTP

*Server → FTP server* installs pure-ftpd and runs it from NimVor's own unit
(`nimvor-ftpd.service`) and configuration (`/etc/nimvor-ftp`); the
distribution's pure-ftpd configuration is never edited. If another FTP
server (the distribution's pure-ftpd, vsftpd or ProFTPD) is running, NimVor
stops and disables it only after you confirm. TLS is required by default
(a self-signed certificate is created; clients check its SHA-256
fingerprint, shown in the panel); plain FTP can be allowed explicitly. With
the firewall on, port 21 and the passive range are opened. The service is
restarted, checked to answer on port 21 and rolled back otherwise.

On a website's *FTP / SFTP* tab, its owner adds FTP accounts named
`<name>@<domain>`, each confined (chroot) to the website folder or a
sub-folder, optionally with a quota. Files are created as the website's
user. Passwords are stored as SHA-512 crypt hashes; a generated password is
shown once. Accounts are removed with the website.

*SFTP access* lets the website's own system user in over SSH for file
transfer only: OpenSSH confines it to the websites folder (made `0711`, so
other websites cannot be listed) starting in its own folder, with no shell,
forwarding or TTY. Public keys are kept in root-owned files outside the
website; password login is optional. The SSH configuration is validated
with `sshd -t`, and NimVor verifies with `sshd -T` that the change applies to
that user only before reloading; otherwise it is rolled back.

## Database server

*Databases → Database server* (server administrators) shows the MariaDB or
MySQL server: version and uptime, connections in use and their peak,
queries per second, slow queries and failed logins, data size and the
numbers of databases and users, the InnoDB buffer pool (use and hit rate),
temporary tables written to disk, open tables and traffic. It also shows
where clients connect (socket, port, listening address, data directory, error log,
TLS). Where the server listens is left to the distribution's option files;
NimVor does not open the database server to the network.

*Settings* lists a fixed set of options: connections and timeouts, the
largest packet, thread cache, host name lookups, InnoDB buffer pool, redo
log size and flush at commit, temporary and heap table sizes, open tables
cache, InnoDB I/O capacity (and its maximum), read and write threads and
statistics on metadata queries, slow query log and time, and the default
character set and collation. Values are checked (types, ranges, a collation that belongs
to the character set) and written to NimVor's own option file
(`zz-nimvor.cnf` in `/etc/mysql/mariadb.conf.d`, `/etc/mysql/mysql.conf.d`
or `/etc/my.cnf.d`, read after the distribution's files). Then the server
program itself reads all option files (`mariadbd --help --verbose`); if
it reports an error, the previous file comes back. Options marked *now* are
applied at once with `SET GLOBAL` (if the server refuses one, the file and
the values applied before it are restored); the others take effect at the
next restart. An empty field removes NimVor's value, so the server's own
applies again.

**Performance profiles.** *Small* (about 2–4 GB of memory), *Standard* (about
8 GB) and *High performance* (16 GB or more) fill the form with starting values
calculated from this server's detected memory (`MemTotal`) and its open files
limit. The InnoDB buffer pool is kept in a range per profile and never above
55 % of the memory or the memory minus 1.5 GB (the reserve for the system,
PHP-FPM, Nginx, Redis and mail): *Small* 25 % within 512 MB–1 GB, *Standard*
35 % within 2–4 GB, *High performance* 40 % at 16 GB growing to 55 % at 64 GB and
more. The redo log is 256 MB, 512 MB, 1 GB (2 GB from 32 GB), at most half the
pool. Maximum connections (100/200/400) are limited to one per 16 MB of memory,
temporary and heap tables (32/64/128 MB) to 1/64 of the memory, the thread cache
(16/32/64) to the connections, and the open tables cache (1000/2000/4000) to
what the open files limit allows. I/O capacity is 400/800, 1000/2000 and
2000/4000, I/O threads 4, 8 and 16, and *statistics on metadata* is off. The
profile that fits the memory is marked *Recommended here*; one meant for more
memory than the server has shows a warning. A profile never saves anything: it
only fills the form. The page shows which profile is selected, marks every field
that differs from it as *customized*, and shows the profile's value and the value
in use next to each field. It does not touch the listening address, character set,
logging or how safely commits are written.

**Workload check.** Shows the server's version, detected memory and uptime, and
keeps two kinds of numbers apart: *cumulative counters* (peak connections,
buffer-pool read miss ratio = `Innodb_buffer_pool_reads` ÷
`Innodb_buffer_pool_read_requests`, slow queries, temporary tables written to
disk) count from the last start and reset when MariaDB restarts; *snapshots*
(`Threads_running`, `Threads_connected`) are the moment the page was loaded. The
miss ratio is a cache miss ratio, not disk utilisation. Until the server has run
for 24 hours the page says it is too early to judge and recommends no change.

**Saving safely.** The form is never trusted: the agent accepts only the
settings it lists, checks every value (numbers and ranges, sizes written as
`512M` or `512 MB`, on/off, listed choices) and compares with the file it wrote
itself. An empty field keeps the saved value; *Reset to the server's own value*
(or choosing the server's value in a list) is the explicit way back. Also
checked: the maximum I/O capacity is not below the I/O capacity, the buffer
pool is at most 85 % of the memory, and the open tables cache fits the open files
limit (`(open_files_limit - 10 - max_connections) / 2`, MariaDB's own rule).
Settings that need a restart are marked *needs restart* and listed as you edit;
risky values (commits flushed less often than every commit, a buffer pool above
60 % of the memory, fewer connections than now, skipping host name lookups, a
restart) are explained and confirmed before saving. Nothing is applied before
the new option file passes the server's own check, and a failed restart brings
the previous file back (below).
Agent action `db.server_status` also returns `ram_bytes` and `profiles`
(`agent/internal/dbmgr/profiles.go`, `limits.go`); the advice is `DbTuningAdvisor`.

*Restart* first checks the option files (it is refused while they have an
error), restarts the service and waits up to 90 seconds for the server to
answer. When settings are saved with a restart and the server does not come
back, the previous option file is restored and the server is restarted with
it. *Reload privileges*, *Reopen logs* and *Unblock hosts* run `FLUSH
PRIVILEGES`, `FLUSH LOGS` and `FLUSH HOSTS`.

*Connections* lists every client connection with its user, host, database,
command, time and statement; a statement can be stopped (`KILL QUERY`) or
the connection ended (`KILL CONNECTION`), after confirmation. The server's
own threads cannot be ended. Every change is recorded in the audit log.

## Database tools: phpMyAdmin and Adminer

NimVor's own database browser (below) needs nothing installed. For people who prefer them, an administrator can also
install **phpMyAdmin** and **Adminer** under *Databases → Database tools*. Users then see their name next to
*Browse* on each database.

- The agent downloads them from the vendor (phpMyAdmin's latest all-languages archive against its published SHA-256;
  Adminer's release file against the SHA-256 GitHub reports), puts them in `/var/lib/nimvor-dbtools/www/dbtools/<tool>`
  (owned by root, read-only to everything else) and generates phpMyAdmin's `config.inc.php` with its own cookie
  secret. phpMyAdmin may only connect to this server (`AllowArbitraryServer` off); Adminer's front page fixes the
  server to `localhost`.
- They run in a PHP-FPM pool of their own (`nimvor-dbtools`, its own account, `open_basedir` limited to the tools and
  their temporary folder, shell functions disabled) and are served on the **panel's own HTTPS address** at
  `/dbtools/phpmyadmin/` and `/dbtools/adminer/`. Only the tools' front PHP files run; their libraries, settings and
  temporary folders are not served. The panel's Nginx site includes `/etc/nginx/nimvor-dbtools.d/*.conf`, a line the
  installer writes and the agent adds to an existing site when the first tool is installed. This needs the panel to be
  served by NimVor's own Nginx site (`install.sh --public-https`).
- Everything is validated with `nginx -t` and `php-fpm -t`, checked by loading the page, and rolled back if it fails.
  Installing a tool again replaces it with the current release; *Remove* deletes it (the last removal also removes the
  pool and the snippet). The agent actions are `dbtools.status`, `dbtools.install` (a job) and `dbtools.remove`.
- **One-click sign-in:** the tool's name next to a database opens it already signed in to that database. NimVor's
  agent prepares a sign-in account for that database only (`nimvor_t_<hash>@localhost`, privileges on that database,
  a fresh random password each time) and a one-time link token that only the tools' account can read and that works
  once, within a minute (`/dbtools/<tool>/nimvor-signon.php?t=…`). The page claims the token and starts the tool's
  session: phpMyAdmin through its documented *signon* authentication (server 2 in its configuration; server 1 stays
  the normal sign-in), Adminer by posting its own sign-in form. The panel's scheduler locks the account again after two
  hours (`dbtools.signon_sweep`), and removing the last tool locks all of them. Opening the tool again from the same
  database gives a new password and ends the earlier window's session. Only databases the user may manage in NimVor can
  be opened; the tools never get the database server's root account.
- **PostgreSQL in Adminer.** Adminer also opens the databases of **this server's own PostgreSQL** (the one NimVor
  manages, see *PostgreSQL*): next to *Browse*, *SQL* and *Backups* on the PostgreSQL page a database's row has an
  *Open Adminer* button (for people who manage the database; it opens in a new browser tab). phpMyAdmin is MySQL and MariaDB only and is
  never offered for PostgreSQL. MySQL and MariaDB behave exactly as before.
  - *Requirement:* Adminer's PHP version needs the **PostgreSQL extension** (`pgsql`). NimVor does not install anything
    for this: turn on *PostgreSQL (pgsql, PDO)* for that PHP version under *PHP → version → Extensions*. The *Database
    tools* page says whether Adminer can open PostgreSQL (`dbtools.status` → `postgres.supported`, with the reason
    when not), and the button only appears when it can.
  - *The sign-in role:* like the MySQL account, a role of its own per database, `nimvor_t_<hash>`, created or
    refreshed at each sign-in with a fresh random password, `LOGIN`, `VALID UNTIL` two hours ahead (so it expires even if
    the scheduler never runs) and at most six connections; the scheduler locks it (`NOLOGIN`, new password, sessions
    ended) after two hours. It is not a superuser and has no createdb, createrole, replication or bypassrls right. It
    may connect to **that one database only**: `CONNECT` is granted on it alone, so another database - even one of
    the same owner - is refused. Inside that database it **acts as the database's owner**: it is a member of the owner
    without inheriting its rights (`INHERIT FALSE, SET TRUE`) and `ALTER ROLE … IN DATABASE … SET role` starts each
    session as the owner, so what Adminer creates belongs to the owner, as if the owner had created it. It cannot become
    another role, create roles, run server programs or read server files. The password is never the owner's and never
    NimVor's provisioning role; the one-time link token and Adminer's session work as for MySQL, and the audit log
    records the database and that it was PostgreSQL, never the token.
  - *Refused:* a maintenance database (`postgres`, `template0`, `template1`), a database whose owner is a superuser,
    has createdb, createrole, replication or bypassrls, belongs to one of PostgreSQL's server roles
    (`pg_read_server_files`, `pg_execute_server_program` …) or is a NimVor role: such an identity must not be borrowed.
    Use the built-in browser for those. A database on a **registered remote server** is not opened in Adminer either (the
    tool is fixed to this machine); use the built-in browser.
  - *Agent:* `dbtools.signon` takes `engine` (`mysql`, the default, or `postgres`); `pgmgr.ToolSignon` and
    `pgmgr.LockToolAccount` prepare and end the role. The sign-in roles are hidden from the role lists and from the list of
    users who may connect to a database. *Not verified:* Adminer itself (its PostgreSQL driver and sign-in form) was not
    run against a real server in this change; the page, the role and the sign-in token were tested.
- The tools' Nginx snippet and PHP-FPM pool are kept up to date by the scheduler's sweep: when a release changes what
  NimVor writes for them, the next sweep (within minutes of an update) rewrites them, validated and rolled back on
  failure, so a tool does not have to be installed again.
- Without that link, users sign in to the tool with a database user's own name and password. Because the tools share the panel's address,
  treat them like any third-party program next to the panel: install them only when somebody needs them, and remove
  them when not.

## Database browser

*Databases → Browse* opens a full-page browser for one database: tables
and views with sizes, rows (sort by any column, filter, pages of up to 500,
CSV export), a row editor (NULL, defaults and binary values as
hexadecimal), insert and multi-row delete, the table structure with its
indexes and `CREATE` statement, and an SQL console that runs several
statements and shows each result. Customers can browse the databases of
their own websites; administrators can also open databases NimVor does not
manage.

**PostgreSQL** has the same kind of built-in browser (*PostgreSQL → Browse / SQL*): the databases and their owners, tables,
partitioned tables, views, materialized views and foreign tables (views and foreign tables are browse-only), columns,
indexes, constraints and triggers, sequences and routines, rows with sort, filter, paging and CSV export, row insert,
update and delete on tables with a primary key, a SQL console with cancel, structure changes with a preview, backups, and
database, user (role) and access-level management. It is separate from the MySQL browser and from Adminer.

Rows can also be searched in every column at once (the text is matched
literally). The side bar shows the database's size, character set and
collation, and creates tables. The *Structure* tab shows the table's status
(engine, row count, data, index and free size, next auto-increment value,
row format, collation, dates) and changes the structure from forms, never
from typed SQL:

- columns: add, change (name, type from a fixed list, length or ENUM/SET
  values, unsigned, NULL, default, auto-increment, on-update timestamp,
  comment, position) and drop;
- indexes: index, unique, full text and primary key; add and drop;
- foreign keys (InnoDB): add, with ON DELETE / ON UPDATE rules, and drop;
- the table: rename, optimize, analyze, check, repair, empty and drop.

Each form can show the SQL it will run before running it. Emptying and
dropping ask for confirmation (dropping asks for the table's name).

*Export CSV* writes the table, or the rows matching the current filter and
search, as CSV (up to 200,000 rows; NULL as `\N`, binary values as `0x…`).
*Import CSV* reads a file of up to 16 MB (comma, semicolon or tab). Each
of its columns is mapped to a table column or skipped, and duplicates of a
unique key can stop the import, be skipped or replace the existing rows.
The rows are inserted in one transaction: either all of them or none.

The SQL console highlights the SQL, keeps the last 30 statements run for
each database (in this browser only, in its local storage; *Clear history*
removes them), shows results 100 rows per page and exports each result as
CSV. The whole database is exported and imported as SQL on the
*Databases* page.

Nothing runs as the database root user. Each database has its own browser
account (`nimvor_b_…@localhost`) with privileges on that database only; it
is locked between requests and gets a new random password for each one, so
SQL typed in the console cannot read other databases, change server
settings or read files. Statements are limited to 30 seconds and results to
1,000 rows. Rows can be edited in tables that have a primary or unique key.
Views and routines created from the console are owned by the browser
account, which is removed together with the database. Changes (SQL, saved
and deleted rows, structure changes, CSV imports) are recorded in the
audit log with the statement or the column names, never the row values.

## Redis and Memcached

*Redis → Browse keys* scans a database with a glob pattern and shows every
type (strings up to 1 MiB, the first 500 elements of collections, recent
stream entries); keys and values can be created, edited, given a TTL,
renamed and deleted. Binary data is shown as base64 and not edited. On a
website, *Redis* opens the same browser limited to that website's key
prefix (`<account>:`), which is also what its Redis ACL user may access.

RHEL 10, AlmaLinux 10 and Rocky Linux 10 ship Valkey instead of Redis
(package `valkey`, `valkey.service`, `/etc/valkey/valkey.conf`). It speaks
the same protocol, so NimVor manages it on the *Redis* pages and websites
use it like Redis. On Redis before 6.2 (Ubuntu 22.04) ACL users cannot be
limited to Pub/Sub channels; NimVor says so when it creates one.

*Memcached* installs the package, shows hits, memory, items, evictions and
connections, flushes the cache, and changes memory, connection limit and
listen addresses. The configuration file belongs to the package, so NimVor
edits it only after you tick the confirmation; it keeps a backup, restarts
Memcached, checks it answers and otherwise restores the old file. Only
loopback addresses are accepted: Memcached has no authentication.

## Backup destinations

*Backups* has five tabs for administrators: **Website backups**, **Server
configuration**, **Remote storage**, **Account backups** and **Remote
fetched files**. Forms open in windows: back up the server configuration,
the server backup schedule, add or edit a storage, back up an account,
upload an account file, fetch a remote file, and download or import the
backup key.

The **Backup schedule** window backs up either the server configuration or
**every website**. A schedule for every website gives each website its own
backup (files and databases, encrypted), websites added later included.
Two run at a time, and the next one starts when one finishes. The number
kept applies to each website, and the schedule's last run says how many
were backed up and how many failed.

*Backups → Remote storage → Add storage* keeps copies off the server. Each
storage is tested (upload, list and delete of a probe file) before it is
saved; credentials are stored encrypted with the panel key.

**Checking the copy off the server.** The **Check** button on a website backup reads the copy on this
server end to end. A backup that was sent to remote storage also has **Check off-server copy**: it
downloads the stored copy (the one still on this server is not used), verifies checksums, decrypts
and reads every archive and database dump to its end, then deletes the download. Nothing on the
website is changed. NimVor does this by itself about once a week for the newest backup of every
website that has a remote copy, and sends a notification when a copy is missing or damaged, so a
broken off-server copy is found before the day it is needed.

Several storages can be connected:

- **On or off.** Only storages that are turned on are offered for new
  backups and schedules. A storage can be turned on only when its last
  test passed.
- **Test.** Runs the probe again. A failed test turns the storage off and
  shows the error.
- **Schedules.** A schedule whose storage was turned off keeps its backups
  on this server only, and its log says so.
- **Turning off does not delete.** Backups already in the storage stay
  restorable.
- **Edit.** Changes the name, the sub-folder and the settings; secret
  fields left empty keep their value. The changed settings are tested
  before they are saved.
- **What edit cannot change.** The host and port of an SFTP or FTP storage
  stay fixed, because its key was confirmed for that server: add a new
  storage instead. A Google Drive storage changes only its name and
  sub-folder.

| Type | Notes |
|------|-------|
| S3-compatible | AWS S3, Backblaze B2, Wasabi, Cloudflare R2, MinIO… Use keys limited to the bucket. |
| SFTP | Password or unencrypted private key. On the first connection NimVor shows the server's host key fingerprint; after you confirm it the key is pinned and backups refuse any other key. |
| FTP | Explicit TLS (FTPS) by default, implicit TLS on port 990, or plain FTP only when chosen explicitly. Certificates are verified; a self-signed certificate is shown for confirmation and its public key is pinned. |
| Google Drive | Needs the panel on `https://` (set *Public panel URL*) and an OAuth client (*Web application*) with the Drive API enabled and `https://<panel>/backups/storages/google/callback` as redirect URI. NimVor asks only for the `drive.file` scope (files it created) and stores backups in a "NimVor backups" folder. |
| Local folder | `/backups`, `/backup`, `/srv/backup(s)` or a folder in them: created when missing (root only, mode 0700) when the storage is tested. Or a folder of a mounted disk or NAS share under `/mnt` or `/media`, which must exist: NimVor never creates one there, so backups do not fill the system disk while that disk is not mounted. Owned by root, not world-writable, no symbolic links. A folder on the server's own disk is not off the server. |

The optional sub-folder separates servers that share one destination.

Backups and restores keep 512 MiB free on every disk they write to: a
backup or download stops (and removes its partial files) before the disk
gets fuller than that, and a restore checks first that the website's and
MySQL's disks have room for the restored data (estimated from the sizes
before compression, which backups record since 1.0.0), changing nothing
otherwise.

Server backups contain `/etc/nimvor` (agent token, panel key) and TLS
private keys, so they are always encrypted with the backup key, also when
kept only on this server. Without that key they cannot be restored: keep a
copy off the server. Server backups made unencrypted by earlier versions
can still be restored.

### The backup key

*Backups → Server configuration → Encryption key*:

- **Download the key.** Administrators only. Re-enter your panel password
  and choose a passphrase of at least 12 characters. You get
  `nimvor-backup-key-<id>.json`: the key encrypted with the passphrase by
  the agent (PBKDF2-SHA256 with 600,000 iterations, AES-256-GCM). The
  file alone decrypts nothing.
- **Keep them apart.** Keep the file and the passphrase in separate safe
  places.
- **Audit.** Every download, and every refused attempt, is in the audit
  log.
- **Import a key.** On a new server, before restoring backups made
  elsewhere: the key file and its passphrase. A server that already has a
  different key keeps its own, because its own encrypted backups need it.

**Security trade-off.** Before this, the key never left the agent. Now an
administrator session can obtain the key file. The protections:

- administrator role only, the panel password again, and a passphrase the
  agent applies;
- the key itself never passes the panel unencrypted;
- every download is audited.

Still, anyone who controls an administrator session and knows the panel
password can download the key file with a passphrase of their choosing.
Treat the panel password accordingly, and use two-factor sign-in for
administrators.

### Remote fetched files

*Backups → Remote fetched files → Fetch a remote file* copies one file from
an SFTP or FTPS server onto this server, for example a backup made
elsewhere. The window asks for the protocol, host, port, user name and
password (for SFTP a private key can be used instead), and the file: its
path on the remote server (absolute, or relative to the login folder) or
its full address (`sftp://user@host:22/path/file`, `ftp://` or `ftps://`;
the address decides protocol, host, port and path, and a password in it is
ignored). *Save as* is optional.

The transfer is made safe in these ways:

- **The server's key is confirmed first.** *Check the server* asks it for its
  SSH host key (SFTP) or certificate key (FTPS) and shows it; only after you
  confirm it does *Fetch file* send the login, and the agent connects only to
  a server with exactly that key. Changing the host, port or encryption throws
  the confirmation away.
- **The login is used once and never kept.** It goes to the agent for that
  transfer, over the agent's own channel, and is not stored, logged or put in
  the audit log (which records the server, user name and path only).
- **FTPS only, no plain FTP.** Explicit or implicit TLS is required, because
  plain FTP would send the login and the file unprotected.
- **The file lands in one folder.** Fetched files are written to
  `<backup folder>/fetched` (`/var/backups/nimvor/fetched` by default), as
  root-only files, under a name made of letters, digits and `. _ -`. A name
  already taken gets a number added, so a file is never overwritten. The
  remote side only chooses which file is read, never where it is written.
- **Disk space is protected.** A fetch stops, and removes the partial file,
  before the disk falls below the 512 MiB the agent keeps free. An empty or
  missing remote file is an error.

The fetch is a job: the list shows *Fetching…*, then *Completed* with the
size and SHA-256, or *Failed* with the reason. Each row has a **delete**
button, and ticking rows enables **Delete selected**; both ask for
confirmation first, then delete the file and its record (a fetch that is
still running is left alone, and a file the agent cannot delete keeps its
record). Administrators only.

### Account backups

*Backups → Account backups → Back up an account* writes one
`.nimvor-account` file per hosting account. It holds:

- every website's files and databases, as encrypted website backups;
- the account's description: profile, plan, reseller, websites
  (subdomains and addon domains with their parents), databases, database
  users and their grants, DNS zones and cron jobs.

The description is authenticated with the backup key. Files are listed
from three places:

- the account backups made on this server;
- uploaded files (**Upload a backup file**, sent in 4 MiB parts);
- `/backup`, `/backups`, `/srv/backup(s)`, `/mnt` and `/media`, two folder
  levels deep (copy files there with `scp`, for example).

They can be downloaded, and the ones made or uploaded here can be deleted.

**Restore…** shows what the file holds and what restoring does here
(created, already in the account, or belonging to someone else and
skipped). Then:

1. **Check and import.** Type the account name. The agent checks the file:
   it must be made with this server's backup key (on another server,
   import that key first), with an authenticated description, and every
   website manifest and every part checksum must match. Only then does it
   put the website backups in place. A changed or foreign file is
   refused, and nothing is left behind.
2. **Recreate the account and restore its websites.** This creates:
   - the account, with a new panel password shown once and never stored,
     its plan when one with that name exists here, and its reseller when
     that reseller exists;
   - its websites, main websites first;
   - its databases, and its database users with new passwords (shown
     once; update the websites' configuration);
   - its DNS zones (records not there yet are added) and its cron jobs.

   Then each website's files and databases are restored by jobs.
   Websites, databases or zones that belong to another account are
   skipped and reported. The report stays on the restore page.

This works after the account was terminated, and on another server.

Not in account backups: email (mailboxes and messages), SSL certificates
(AutoSSL issues them again once the domains point to the server) and FTP
accounts. Restoring an account needs *Create, edit, suspend and terminate
users*.

## Restoring server configuration

*Backups → server backup → Restore* (needs *Reboot, update and configure
the server*) restores selected parts: Nginx, PHP, MySQL/MariaDB settings,
Redis, certificates, Fail2ban and system cron jobs. The backup's checksum is
verified, a safety backup of the current configuration is taken, each part
replaces its folder as a whole, Nginx and PHP-FPM are validated before
anything reloads, and the previous folders come back if validation or a
service restart fails. Firewall, SSH, systemd units and `/etc/nimvor` are
never restored automatically; *Extract for review only* unpacks the whole
backup into `/var/lib/nimvor-agent/restore/` (root only) to copy from by
hand.

**Recovering on a new server.** Keep a copy of the backup key off the
server (*Download the key*, or `/var/lib/nimvor-agent/backup.key` as root):
nothing can be recovered without it.

1. Install the same (or a newer) NimVor version with `--enable-writes`.
2. Before making any backup there, import the old key (*Backups → Server
   configuration → Import a key*), or copy it to
   `/var/lib/nimvor-agent/backup.key` (owner root, mode 0600). Account
   backup files can then be restored directly (*Account backups*).
3. Add the same remote storage (same sub-folder) and press **Find
   backups** on it. NimVor lists the storage and adds the backups it can
   trust; it says which it skipped and why.
4. Restore the server backup (configuration) if you want it, then create
   each website again (same domain) and press **Find backups** once more:
   website backups are added for websites that exist. Restore them from the
   website's *Backups* tab.

Only backups encrypted with this key and made by NimVor 1.0.0 or later are
added: their manifest is authenticated with the key, so someone who can
write to the storage cannot plant a backup, move one to another website or
change its files. Unencrypted backups and older ones are listed as
skipped.

## Importing existing websites

Discovery lists websites NimVor did not create. With the *Import existing
websites* permission, open one and choose **Import into NimVor**. The preview
shows every step, blockers, warnings and both Nginx configurations. The
import:

1. creates a NimVor website and account and copies the files (links that
   point outside the website are skipped, set-uid and world-writable bits
   are dropped);
2. disables the old configuration — removes the `sites-enabled` link, or
   moves a `conf.d` file into the agent's state directory — and enables the
   new one in a single `nginx -t`-validated reload; on any error the old
   configuration is put back;
3. registers the application's database if it finds one in `wp-config.php`
   or `.env` (the database itself is not changed).

The original files and configuration file are kept. **Undo import** on the
website's overview restores the old configuration and removes the NimVor
copy. Imports are refused when the configuration file also serves other
domains, the site is a catch-all, or the account or folder already exists.

## Top bar, processes and server tools

For server administrators, the top bar shows:
- the host name, the operating system and the NimVor version;
- the load averages for 1, 5 and 15 minutes, refreshed every 5 seconds (on the dashboard, with its Load card).
  Clicking them opens *Monitoring → Live*.

The dashboard's *Server* card has three buttons:

- **Restart all services** (needs *Manage services*):
  - Restarts every running service NimVor manages, in this order:
    1. databases and caches;
    2. PHP-FPM;
    3. mail, DNS and FTP;
    4. Nginx, only after `nginx -t` passes;
    5. the agent and the panel.
  - SSH is never restarted.
  - The job's output shows which service failed, if any.
- **Restart the server** (needs *Manage server*): type the host name to
  confirm. A scheduled restart can be cancelled on the Server page.
- **Update** (needs *Manage server*), shown only when a newer version
  exists:
  - **Finding updates:** the installer records its source folder in
    `/etc/nimvor/source.json`. Every six hours the scheduler asks GitHub for
    the newest commit of the checkout's branch. A private repository or a
    remote outside GitHub shows "unknown", never "up to date".
  - **When the panel runs the update:** *NimVor updates* runs
    the same update as `sudo nimvor update` in its own unit (`nimvor-update.service`; output in
    `/var/log/nimvor-update.log`), after a recent password confirmation.
  - **Ownership check:** it runs only when root owns the checkout, its
    `.git`, `installer` folder and scripts, and no other account can write
    to them, because the script runs as root. Otherwise the page shows the
    command to run over SSH.

**Monitoring → Processes** lists every process with its owner, priority
(nice), CPU (share of one CPU over half a second) and memory use, running
time and command line.
- **What you can do:**
  - **Trace** shows the program, folders, status and open files and
    connections, plus five seconds of system calls when `strace` is
    installed (Packages → System call tracer).
  - **Stop** sends TERM; **Kill** sends KILL.
  - **End all processes of an account** never accepts root or NimVor's own
    account.
  - PID 1, kernel threads and the agent itself cannot be signalled.
  - A signal is sent only if the process still has the start time the
    page showed, so a reused process number is never hit.
- **Suspicious processes** are highlighted:
  - names of known cryptocurrency miners or backdoors, and mining pools;
  - programs deleted from disk after they started. A program replaced by
    an update (the same path exists again) is shown as a note to restart
    the process instead;
  - programs run from `/tmp`, `/var/tmp`, `/dev/shm` or hidden folders;
  - scripts started from those folders;
  - user programs that call themselves kernel threads;
  - shells and interpreters of website accounts listening on a port.
- **How other accounts' processes are read:** reading another account's
  program, folder and open files needs `CAP_SYS_PTRACE`, which the agent
  does not hold. For those details the agent runs its own binary in a
  read-only scan mode (`nimvor-agent -proc-scan` / `-proc-detail <pid>`), or
  `strace -p <pid>`. Each runs as a transient unit with only
  `CAP_SYS_PTRACE` and `CAP_DAC_READ_SEARCH`, and only with exactly those
  arguments.

**Server → Graphical login screen**:
- Turns GDM, LightDM or SDDM off: the server boots to the text console and
  GNOME Shell no longer runs. It can be turned on again; nothing is
  uninstalled.
- The panel and SSH are not affected.

## Customer panel themes

*Settings → Customer panel themes* controls how the panel looks for hosting customers. Customers choose under
*Account menu → Appearance*: a theme, light or dark (or follow the device) and an accent colour, with a preview before
anything is saved and *Restore default* to go back.

* **Themes offered**: NimVor Modern (always), Classic (tools grouped in a grid), Workspace (sidebar and website cards),
  Simple (large shortcuts, phone friendly) and Compact (dense lists). All of them have every feature, the same
  permissions and the same security checks; a theme only changes the layout and look. Switching a theme changes no
  website, setting or hosting data.
* **Default theme**: used for customers who have not chosen one. It must be an enabled theme; new installations use
  NimVor Modern.
* **Customers may choose their theme**: off, and every customer sees the default theme (light or dark and the accent
  colour can still be chosen).
* **Default appearance** and **default accent colour**, and which **accent colours** customers can pick.

Administrators and resellers keep the server-management layout; their light/dark mode and accent colour follow the same
choices. To build another theme, see `docs/development/themes.md`.


## Site health

**Websites → Site health** shows, for every website you manage, what needs
attention, worst first, and links each problem to its fix:

| Check | Problem when |
|---|---|
| Switched off | the website is disabled |
| HTTPS | HTTPS is off (or only not forced) |
| Backups | there is no completed backup, or the latest is over 7 days old |
| Malware | the latest scan found infected files |
| PHP version | the website uses PHP older than 8.1 |
| Email DNS | MX, SPF, DKIM or DMARC is missing, duplicated, out of date (DKIM key differs from the one the server signs with) or too permissive (`+all`) |

Missing email records of a domain whose zone is hosted on this panel are added
with **Add records** (only records that are not there yet; nothing is
replaced). Domains whose DNS is elsewhere are not checked: the panel cannot read
their records. The administrator dashboard shows the counts per kind in a
"Websites needing attention" card.
## Disk usage

**Server → Disk usage** shows where the disk space goes:

- **Overview:** each data filesystem with its space and inode (file count)
  use, and, after a scan, the size of the places that usually fill a server:
  websites, mailboxes, NimVor's backups, logs, databases, caches and
  temporary files.
- **Websites:** each website's size and its share of the websites folder,
  with a link to the folder view of that website.
- **Large files:** the biggest files from the size you chose (10 MB to 1 GB).
  Tick files and press **Delete selected**.

*Scan the disk* starts a background job (a big server can take several
minutes); the page shows the result when it is done. Deleting is limited to a
website's folder, NimVor's backups, `/var/log` and `/tmp`, `/var/tmp`:
mailboxes, databases and system files cannot be selected. The panel only
accepts files listed in the latest scan and the agent checks each path again
(a regular file inside an allowed place, no link leading out). An active log
file is emptied rather than removed, so its service keeps writing to it.
Every removal is recorded in the audit log.


## Pictures of the websites' home pages

The website cards (Websites, grid view) and each website's page show a picture
of its home page instead of the first letter of its name. The refresh icon on
the picture takes a new one (at most one every 30 seconds per website).

An administrator installs the browser once: on the Websites page, **Install the
browser** adds Google's signed Chrome repository (the key is fetched over TLS
and trusted for that repository only) and installs `google-chrome-stable`
(about 300 MB; 64-bit Intel/AMD servers only, because that is what Google
offers). The browser runs as the website's own account in a sandboxed service
unit, opens only the website's address (mapped to this server) and is stopped
after 80 seconds. If a picture cannot be taken, the refresh icon says why and the
letter stays.

See also: [Changing the SSH port](ssh-port.md) and [PHP configuration files](php-config.md).

**Removing an installed application** (website → *Applications* → *Installations*, from 2.31.0). The trash button asks for the
website's name, takes a backup of the website's files and databases first (a failed backup cancels the removal and nothing is
changed), then moves the application's files to the website's trash, drops its database and database user (unless another
installation uses them), and removes a service the installer created for it. The folder itself stays. To undo it, restore the
files from the file manager's trash or the whole website from the backup shown in *Backups*.

**Installed applications** (Websites → *Installed apps*, from 2.32.0). Lists every application the installer put on the websites
you can see: the website, folder, version, database, install date and status. A customer sees only their own websites, a reseller
their customers', an administrator all of them. *Manage* opens the website's Applications page, where an installation can be removed.

**Webhooks** (Administration → *Webhooks*, from 2.33.0). Sends account events to a billing system or other automation. Add an
https address (a name that points to a private or loopback address is refused), tick the events you want (none = all) and copy the
secret shown once. NimVor posts JSON like

```json
{"id": "9f2c…", "event": "account.suspend", "created_at": "2026-12-09T10:00:00+00:00",
 "data": {"target_type": "user", "target_id": "7", "details": {…}}}
```

with the headers `X-NimVor-Event`, `X-NimVor-Delivery`, `X-NimVor-Timestamp` and `X-NimVor-Signature: sha256=<hex>`, where the
signature is the HMAC-SHA256 of `<timestamp>.<body>` with the secret. Check it, and reject a timestamp more than a few minutes old.
Answer with any 2xx; otherwise NimVor retries after 1 minute, 5 minutes, 30 minutes, 2 hours and 6 hours, then gives up (the Recent
deliveries table shows each). Events: `account.create`, `account.suspend`, `account.unsuspend`, `account.plan_change`,
`account.terminate`, `user.create`, `user.delete`, `website.create`, `website.delete`. To act on NimVor (create, suspend, change the
plan of, delete accounts) use the REST API (`/api/v1/users`).

**Staging copy** (website → *Staging*, from 2.33.0). For PHP and static websites that have no database of their own: *Make staging
copy* creates `staging.<domain>` under the same account and copies the website's files into it. Change things there, then open the
copy's Staging page and *Push to the live website* (type the live name; a restore point of the live files is saved first, in the
backup folder under `clones/<domain>/`, the newest five kept). *Refresh staging* copies the live files over the copy again. Files
with the same name are replaced; files that exist only on the other side stay. A website whose files hold database settings
(`wp-config.php`, `.env`, `configuration.php`, `settings.php`, `config.php` and similar with database words in them) is refused,
because its copy would keep using the live database; WordPress has its own staging tool on the WordPress page.

**Website pages as tabs** (from 2.34.0). The website menu has one entry for each group of related pages, and a tab strip at the top of
every page of the group: *Security* (Security, Web firewall, Traffic protection, IP, browser & URL lists, Country restrictions,
Security headers), *Settings* (Settings, Manual settings) and *Cache manager* (Redis, Memcached, Cache settings). The tab links are
shown only for pages the signed-in person may open. In the Cache manager, *Redis* shows the connection details, creates the
website's own Redis user (limited to the keys that start with the account name and a colon; the password is shown once, a lost one is
replaced with a new one) and opens the Redis browser; *Memcached* shows the shared server's details (no password); *Cache settings* holds
the browser-cache and page-cache rules.

**Check for updates** (top bar, administrators, from 2.34.0). The cloud icon opens a window with the installed version, whether a newer
one exists, a *Check again* button and, when the installation can update itself, *Update now* (after a confirmation); the update's output
is shown while it runs and the page can be reloaded when it finishes. *Submit feedback* and *View change logs* are in its footer.

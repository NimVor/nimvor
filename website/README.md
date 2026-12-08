# NimVor website

The public website for NimVor: home, features, resources (documentation, blog,
community and source, build services, sponsors, about), support (contact, privacy
policy) and a sign-in area with a **client dashboard** and an **administrator
dashboard with reports**.

It is separate from the control panel (`panel/`) and shares no code with it.

**Stack:** PHP 8.3, MySQL or MariaDB, and Redis or Memcached (or a file cache on a
server with neither). No framework, no build step, no external fonts or scripts.

## Forms are checked

Sign in, register, contact and build-services ask a question before they are accepted (signed-in people are not asked). The default, `CAPTCHA_PROVIDER=builtin`, is a small question the site checks itself: nothing goes to a third party, no cookie is set, it works without JavaScript, each question is signed, expires, can be tried once and is refused if answered faster than a person could. It stops simple scripts; a site under real attack should use `CAPTCHA_PROVIDER=turnstile` (Cloudflare Turnstile) or `hcaptcha`, with `CAPTCHA_SITE_KEY` and `CAPTCHA_SECRET_KEY`; the Content-Security-Policy then also allows that provider and nothing else, and a form that cannot be checked is refused. `off` disables the check. A provider without both keys falls back to the built-in question. Hidden-field and per-address rate limits stay in place either way.

## Telemetry

`POST /api/v1/telemetry/{register,heartbeat,inventory,features,health,unregister}` receives the opt-in reports of NimVor installations, and **Admin → Telemetry** shows them (versions, systems, hardware, software and feature adoption, health, upgrade success; filters; CSV export; "N/A" when there is nothing). The contract, what is collected and what never is: `docs/telemetry/README.md`. Run `php bin/site telemetry:maintain` daily from cron: it removes registrations that never sent a first heartbeat after 14 days, the security log (it holds the addresses of abusive requests) after 14 days and the older detail by the retention periods, prints a summary and can be repeated safely. Sites without a terminal import `database/sql/0007_telemetry.sql` and `database/sql/0010_telemetry_confirmation.sql`.
## Tickets

The contact form, and **Account → Tickets**, open tickets. Each has a number (`NV-XXXXXXXX`), a category, a priority, a status (open, answered, on hold, resolved, closed) and a thread of messages. Administrators work them under **Admin → Tickets**: filters and search, bulk actions, owner, internal notes that customers never see, canned replies, and first-response statistics. A visitor without an account follows a ticket through a private link (`/support/tickets/NV-…/token`) shown after sending; a closed ticket can be reopened by answering within 30 days; resolved tickets close themselves after 7 days without an answer (`php bin/site tickets:maintain`, run daily from cron, optionally `--purge-days=730`). Set `MAIL_FROM` (and `MAIL_NOTIFY`, a comma-separated list of team addresses) so answers and new tickets are also emailed with PHP's `mail()`; without it everything works in the browser only. Attachments are not supported.

## What is in it

| Area | What it does |
|------|--------------|
| Public pages | Server-rendered, original dark design (deep navy background, violet accent, glass-style cards, oversized headlines, hairline rules), works on phones. Fonts (Inter, Inter Tight, IBM Plex Mono, SIL OFL) are served from `public/assets/fonts`, with their licences. Pages that do not depend on who you are are cacheable and set no cookie. |
| Guides | One Markdown file per service, feature, application and add-on in `content/guides/<kind>/<slug>.md` (102 files), shown at `/services/<slug>`, `/features/<slug>`, `/apps/<slug>` and `/addons/<slug>` with a left menu, an on-page table of contents, breadcrumbs, previous/next, related guides, FAQ and structured data. See *Writing a guide* below. |
| Questions and answers | `/resources/community`: a knowledge base of the entries in `content/qa/<category>.php` (14 categories listed in `content/qa/categories.php`). Instant search with highlighting, category navigation, animated accordion, popular questions, related pages, version and system notes, FAQ structured data and a "Was this helpful?" vote that needs no account (`POST /api/v1/qa/feedback`, stored in `qa_feedback`, read under **Admin → Q&A votes**). See *Writing a question and answer* below. |
| Search | `/docs/search?q=` searches the guides and the synced project documentation together, results grouped by Services, Features, Apps, Add-ons and Documentation. |
| Blog | Posts in the database, written under Admin, drafts, a small safe text format (headings, lists, bold, code, https links). |
| Step-by-step guides | Blog posts with screenshots of the panel for each step (DNS, SSL, email, WordPress, backups, firewall, ModSecurity, runtimes, cron and workers, components, server management, migrations, accounts and websites). They ship with the site in `content/blog/` and load by themselves the first time the blog is opened after a deploy (new or changed guides only; posts written or edited under Admin are never replaced). `php bin/site blog:import` and **Admin → Blog → Load the guides** do the same on demand. |
| Contact and build services | Forms stored in the database, with a hidden field for bots and a per-address limit. |
| Sponsors | Added and removed by an administrator. |
| Accounts | Register, sign in, sign out, change name and password. Argon2id, sign-in throttling, session id renewed at sign-in. |
| Client dashboard | Only the signed-in client's own build requests and messages. |
| Videos | A public Videos page (`/resources/videos`) of walkthroughs, grouped by category, one page per video. Each is a **YouTube link** (played from `youtube-nocookie.com`) or a **file uploaded under Admin → Videos**. |
| Releases | The site's own release history (`/resources/releases`, one page per version at `/resources/releases/<version>`): the notes come from the project's `CHANGELOG.md`, the downloads from the GitHub releases. Read at most every fifteen minutes; the last good copy is shown (marked as old) when GitHub cannot be reached. |
| Admin dashboard | Overview, reports (sign-ups, visits, status counts, most visited pages), users (deactivate and reactivate), messages and build requests (set status), blog, videos, sponsors, CSV exports. |

## Security

- Sessions, rate limits and cached pages live in the cache (Redis, Memcached or files); the session id is 256 bits, `HttpOnly`, `SameSite=Lax` and `Secure` over HTTPS. A session is only created when something needs one.
- Every `POST` needs a CSRF token. Every query is a prepared statement. Every printed value is escaped.
- A strict Content-Security-Policy (`script-src 'self'`, `style-src 'self'`, no inline script or style) plus `X-Frame-Options`, `nosniff`, a referrer and permissions policy and HSTS over HTTPS. A test fails the build if a template contains an inline script, style or event handler.
- Admin routes need the `admin` role (checked in the route table, not in each page). Client pages are scoped to the signed-in user's id.
- CSV exports prefix cells that a spreadsheet could read as a formula.
- Visits are counted per page and day only. No address, cookie or other identifier is stored.
- No secret is in the repository: settings come from environment variables or a file outside the web root.

## Run it locally

```bash
cd website
composer install                      # only needed for the tests
export DB_NAME=nimvor_site DB_USER=nimvor_site DB_PASS=...   # an empty database you created
export CACHE_DRIVER=file              # or redis / memcached
php bin/site migrate                  # creates the tables
php bin/site seed                     # adds the first blog post (once)
php bin/site user:create you@example.com "Your Name" --role=admin
php -S 127.0.0.1:8099 -t public public/index.php
```

## Settings

| Variable | Default | Meaning |
|----------|---------|---------|
| `SITE_URL` | `https://nimvor.com` | Public address (canonical links, sitemap) |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` | `127.0.0.1`, `3306`, `nimvor_site`, `nimvor_site`, empty | MySQL or MariaDB |
| `CACHE_DRIVER` | `redis` | `redis`, `memcached` or `file` |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD` | `127.0.0.1`, `6379`, none | Redis (needs `ext-redis`) |
| `MEMCACHED_HOST`, `MEMCACHED_PORT` | `127.0.0.1`, `11211` | Memcached (needs `ext-memcached`) |
| `CACHE_DIR` | `storage/cache` | Where the file driver writes |
| `CACHE_PREFIX` | `nimsite:` | Prefix for every key, so several sites can share one Redis |
| `SESSION_TTL` | `7200` | Seconds a session lasts |
| `TRUSTED_PROXY` | `127.0.0.1` | The only address whose `X-Forwarded-For` and `X-Forwarded-Proto` are believed |
| `SITE_CONFIG` | none | A PHP file (outside the web root) returning an array that overrides the settings |

## Guides in the blog

The blog can show pictures. A post puts one on a line of its own, `![what it shows](/assets/blog/<folder>/<name>.jpg)`, and only files in the site's own `public/assets/blog/` folder are accepted (never another site: the Content-Security-Policy would block it, and the text formatter refuses it first). Each picture is shown with its description as a caption.

The step-by-step guides live in `content/blog/*.md`, one file per post, starting with a small header:

```
---
title: Configure the firewall
slug: configure-the-firewall
excerpt: One sentence for the blog list and search results.
date: 2026-11-10
---
```

`php bin/site blog:import` (or **Admin → Blog → Load the guides**, for a site without a terminal) adds the posts that are missing and updates the ones whose file changed. A post you wrote or edited under Admin is never overwritten (`--replace` does that on purpose). The pictures are screenshots of the panel on a demo server with sample data; to retake them, run the panel in development mode (`scripts/dev.sh`) and replace the files, keeping their names. A site upgraded without a terminal imports `database/sql/0004_post_source.sql`.

## Videos

**Admin → Videos** adds a video in one of two ways, and shows it on `/resources/videos` (grouped by category, ordered by the number you give) when it is published. A draft is only visible to administrators.

- **YouTube.** Paste the link (watch, `youtu.be`, embed, shorts and live links work). Only the 11-character id is stored. The page embeds it with `youtube-nocookie.com`, so YouTube only learns about a visitor when the player is on the page; the Content-Security-Policy allows exactly that one frame host (`frame-src https://www.youtube-nocookie.com`) and nothing else. No thumbnail is fetched from YouTube for the list.
- **Upload.** An MP4 (H.264/AAC plays everywhere) or WebM, with an optional JPEG, PNG or WebP cover picture. The file's first bytes are checked, not its name or the type the browser sent, and it is stored under a random name in `storage/videos/` (outside the web root, never listed). `/media/videos/<name>` serves it only while it belongs to a published video (to an administrator also while it is a draft), with HTTP range support so players can seek.

| Variable | Default | Meaning |
|---|---|---|
| `VIDEO_DIR` | `storage/videos` | Where uploaded files are kept (must be writable by the web server user) |
| `VIDEO_MAX_MB` | `500` | Largest video the site accepts |

PHP has its own limits: raise `upload_max_filesize` and `post_max_size` to at least `VIDEO_MAX_MB`, and on Nginx `client_max_body_size` (see `deploy/nginx.conf`). Admin → Videos shows the limit PHP has now and says so when a file is refused for it. Deleting a video deletes its files. Back up `storage/videos/` together with the database. A site upgraded without a terminal imports `database/sql/0003_videos.sql`.

## Releases

`/resources/releases` shows every version with its date, kind (major, minor, patch or pre-release), a summary, what was added, changed, fixed and secured, and the downloads. It has no content of its own: it reads `CHANGELOG.md` from the repository (the [Keep a Changelog](https://keepachangelog.com/) layout the project already uses: `## [1.8.1] — 2026-11-17`, a summary paragraph, then `### Added`, `### Changed`, `### Fixed`, `### Security` lists) and the repository's published GitHub releases (for the download files; only links on `github.com` are kept). Write the changelog entry as part of a release and the page follows. A version in the changelog with no GitHub release is shown as "included in the next release"; `## [Unreleased]` appears as "Coming next" while it has entries.

The list shows one line per change; each version's own page shows every change in full, its downloads, an install command for that exact version and a link to the code changes since the previous release. The Features page announces the latest release. Change text is escaped, links are limited to `http(s)` and files in the repository.

## Documentation, problems, sponsors and statistics

These pages read from GitHub on the server (visitors' browsers never contact GitHub):

- **Documentation** (`/docs`): the repository's `docs/**/*.md` plus `CONTRIBUTING.md`, `CODE_OF_CONDUCT.md`, `SECURITY.md` and `CHANGELOG.md` are fetched and shown in the site's design, with a sidebar, an "On this page" list, search and links rewritten to stay on the site. Which files are published, and how they are grouped, is `app/Services/DocsCatalog.php`. The first visit fetches them; after that they are refreshed after the answer is sent when they are older than six hours (`DOCS_AUTO_SYNC=0` turns that off), or at once with **Admin → Docs and stats → Sync documentation now**. If GitHub cannot be reached the stored pages keep being served.
- **Problems** (`/resources/problems`): the repository's issues (not pull requests), read at most every ten minutes. Closed = resolved; open with an assignee or a label such as "in progress"/"confirmed" = in progress; other open = reported. If GitHub fails, the last good list is shown marked as old. Reporting happens on GitHub.
- **Sponsors** (`/resources/sponsors`): sponsors you add under Admin → Sponsors (edit, hide or remove them there), the public ones from GitHub Sponsors copied in by **Sync from GitHub now**, and the active patrons from Patreon copied in by **Sync from Patreon now**. Admin → Sponsors also has switches for which of the three sources the public page shows, and the Patreon page address for the "Support on Patreon" button. Patreon needs `PATREON_ACCESS_TOKEN` (the creator's access token from the Patreon creator portal, scopes `campaigns` and `campaigns.members`; `PATREON_CAMPAIGN_ID` is optional and found by itself when empty); only the name, the public Patreon profile link and the monthly pledge are read, no email address, and the token is only ever sent to `www.patreon.com`. A site upgraded without a terminal imports `database/sql/0005_patreon_sponsors.sql`. GitHub only shows sponsors to a signed-in maintainer, so this needs `GITHUB_TOKEN` (a token that can read the organisation's sponsors; `GITHUB_SPONSORABLE` names the organisation or user, default `NimVor`). Tiers follow the monthly amount (silver from $25, gold from $100). The token is only ever sent to `api.github.com`.
- **Install page** (`/get-started`): the one-line installer, an **install command builder** (profile, PHP versions, host name, administrator, ports, options; also read-only and agent-only) and every option, with where things are installed. The builder is `public/assets/js/install-builder.js` (no inline script: the Content-Security-Policy only allows files). The command is pasted into a root shell, so nothing the visitor types is copied into it unless it matches the pattern the installer itself accepts; `tests/js/install-builder.test.js` checks that (run `node --test 'tests/js/*.test.js'`), and `PagesTest` checks the options and folders on the page against the installer scripts. Without JavaScript the page shows the full recommended command.
- **Statistics** (`/resources/stats`, the home page strip, Admin → Telemetry): **telemetry-confirmed installations** only: an installation that opted in, registered and sent its first heartbeat with its own token (*confirmed*), and, of those, the ones with a heartbeat in the last 30 days (*active*). A registration alone is *pending*: never public, deleted after 14 days. A server with telemetry off is unknown here. The numbers are a lower bound and are labelled so; they are cached for ten minutes. The anonymous reports of older installers (`POST /api/v1/installs`) are still accepted and stored but are not added to anything; the page names how many exist. See `docs/telemetry/README.md`.

| Variable | Default | Meaning |
|---|---|---|
| `GITHUB_REPO` / `GITHUB_BRANCH` | `NimVor/nimvor` / `main` | Where the documentation and issues come from |
| `GITHUB_TOKEN` | none | Needed for sponsors; also lifts GitHub's anonymous rate limit |
| `GITHUB_SPONSORABLE` | `NimVor` | The organisation or user whose sponsors are shown |
| `PATREON_ACCESS_TOKEN` | none | Needed to list Patreon patrons (creator access token) |
| `PATREON_CAMPAIGN_ID` | found by itself | The Patreon campaign's number |
| `DOCS_AUTO_SYNC` | `1` | Refresh the documentation when a visitor finds it older than six hours |

## Deploy without a terminal

You do not need a command line, and you do not need Composer: the site loads its own
classes, and `composer.json` is only used to run the tests.

1. Upload the site's files (a zip of this folder, without `vendor/` and `tests/`) with your host's file manager and extract them, for example into `/var/www/nimvor-site`. Make **only the `public/` folder** the web root. The folders `config/` and `storage/` must be writable by the web server user.
2. Create an empty MySQL or MariaDB database and a database user for it.
3. In the file manager, create the file `storage/setup.key` and put one secret line in it (at least 16 random characters).
4. Open `https://your-site/` in a browser. It sends you to the setup page: enter the setup key, the database details, the cache (choose "Files" if you have neither Redis nor Memcached), the public address and your administrator account.
5. When it says "The site is set up", the tables exist, the key file is deleted, your settings are in `config/local.php` (private, mode 0600) and the setup page is gone. Log in at `/login`.

If the site is configured with environment variables or `SITE_CONFIG` instead, the setup page never appears.

**Apache.** The files include the Apache rules: `public/.htaccess` sends every request that is not a real file to `index.php`, and `.htaccess` in the site's own folder does the same if you cannot change the web root, while answering 403 or 404 for `config/`, `storage/`, `app/` and the other private folders. They need `mod_rewrite` and `AllowOverride All` for the site's folder (see `deploy/apache.conf`). If you see Apache's own "Not Found" page for `/setup`, those rules are not being applied: the web root is probably not `public/` or `.htaccess` files are ignored. On Nginx use `deploy/nginx.conf`.

## Deploy

1. A web server user with PHP 8.3 (`pdo_mysql`, `mbstring`, `sodium`, and `redis` or `memcached`), a database and a database user with rights on that database only.
2. Put `website/` somewhere such as `/var/www/nimvor-site` and make **only `public/`** the web root. See `deploy/nginx.conf`.
3. Put the settings in `/etc/nimvor-site/config.php` (readable by the PHP user only) and set `SITE_CONFIG` in the PHP-FPM pool.
4. Run `php bin/site migrate`, then `php bin/site seed`, then create the first administrator with `php bin/site user:create`.
5. Check `https://your-site/health` (`ok`, or `503` if the database or cache is down).

Updating: pull the new code and run `php bin/site migrate`. **Without a terminal**, upload the new files, then import the SQL file for each migration the site has not had yet (in order) with phpMyAdmin or your host's database tool: `database/sql/0002_docs_problems_stats.sql` upgrades a site set up before the documentation, sponsors and statistics pages. Each file runs once, records itself in the `migrations` table, and says so at its top; `tests/Unit/MigrationSqlTest.php` keeps it identical to the PHP migration. `database/sql/0006_tickets.sql` adds the ticket system and moves the old contact messages into it. To load the documentation without waiting for a first visit: `php bin/site docs:sync`; to copy the sponsors: `php bin/site sponsors:sync`.

## Tests

```bash
cd website
composer install
DB_NAME=nimvor_site_test DB_USER=... DB_PASS=... vendor/bin/phpunit --no-coverage
```

The tests run the whole application in-process against a **real database and a real
cache** and **empty the tables of the database they are given**: never point them at
real data. `TEST_CACHE=file` runs them without Redis. The Memcached driver is only
exercised on a machine that has `ext-memcached` and a Memcached server (the test says
so when it skips).

## Not built yet

- Password reset by email (there is no mail sending in the site). An administrator can reset a password on the server with `php bin/site user:password EMAIL`.
- Email notifications for new messages and requests: they appear in the admin area.
- Two-factor sign-in.

## Feature and service pages, credits

- `content/features.php` lists the feature groups (shown on `/features`); `content/feature-details.php` holds what each group's own page
  (`/features/{slug}`) says: how it works, benefits, options and related features. Add both when a feature is added.
- `content/services.php` lists the software NimVor works with (`/services`, `/services/{slug}`). Each entry has a `status`: `integrated`
  (managed from the panel), `optional` (only installed on request) or `host` (used, not managed). Only claim what the code does today;
  never add a version number the agent does not install.
- `content/credits.php` lists where the logos and icons come from (`/credits`). Add a line, with the author and link exactly as the
  source gives them, for every asset you add; Flaticon icons need their author's credit. Logos in `public/assets/img/services/` are only
  those whose licence allows it.
- The Releases page shows one expandable row per version, with the changelog headings under the names readers look for (New features,
  Improvements, Bug fixes, Security updates, Performance improvements).

## Writing a guide

Create or edit `content/guides/<kind>/<slug>.md` (`kind` is `services`, `features`, `apps` or `addons`; the slug must exist in `content/*.php`). The file starts with a header:

```
---
title: Nginx with NimVor
summary: One or two sentences, used as the page description.
updated: 2.16.1
applies: Ubuntu 22.04 and 24.04 · AlmaLinux, Rocky Linux and RHEL 9
status: verified        # or partial
review: What is not yet verified; second note   # shown on partial guides
related: apache, php
---
```

Then Markdown. Besides the usual elements the renderer understands `:::steps`, `:::tabs` (sections start with `== Label`), `:::faq` (`### Question` then the answer; also emitted as FAQ structured data), callouts (`> [!NOTE]`, `TIP`, `WARNING`, `DANGER`), code fences highlighted for bash, nginx, apache, ini, php, json, yaml, sql and diff (a first line `# file: /path` labels the file; terminal lines start with `$ `), and screenshots (`![alt](/assets/docs/panel-x.jpg)`, only files under `/assets/docs/` or `/assets/img/screens/`).

Rules for content: every path, command and menu label must come from the code, never from memory; mark anything unchecked as `status: partial` with a `review:` note; only real screenshots of the panel, never mock-ups. Run `vendor/bin/phpunit tests/Http/GuideLinksTest.php` (links resolve, unique titles and descriptions, one `h1`, breadcrumbs, alt text, sitemap coverage). Rendered guides are cached by file time, so a saved file shows at once.

## Writing a question and answer

Each category file in `content/qa/` returns a list of entries:

```php
[
    'id' => 'fix-502-bad-gateway',      // unique, kebab-case, stable: it is the link #fix-502-bad-gateway
    'q' => 'Why do I get 502 Bad Gateway?',
    'a' => <<<'MD'
Markdown: paragraphs, `code`, fenced blocks (shell lines start with "$ "), > [!NOTE] / [!WARNING] callouts,
and a :::steps block with a numbered list. Keep short answers short.
MD,
    'related' => [['Nginx guide', '/services/nginx']],   // internal pages that exist
    'since' => '2.16.0', 'min' => '2.16.0',               // only from the CHANGELOG
    'os' => '', 'limits' => '',                           // system-specific notes and known limitations
    'popular' => false, 'keywords' => 'error text, synonyms',
    'check' => '',                                        // say exactly what could not be verified; empty when everything was
],
```

Every path, command, menu label and default must come from the code (`panel/`, `agent/`, `installer/`, `bin/nimvor`, `docs/`, `CHANGELOG.md`), never from memory. An answer with a `check` note is shown with "Not fully checked" and is left out of the FAQ structured data. `tests/Http/QaTest.php` guards unique ids and questions, that no original question disappears, links, markup and the feedback endpoint.

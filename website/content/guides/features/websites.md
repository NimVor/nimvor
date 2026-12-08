---
title: Websites and domains in NimVor
summary: Create PHP, static, Node.js, Python and reverse-proxy websites from one wizard, add aliases, subdomains, addon domains and redirects, and switch a site off, re-apply it or delete it safely.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: The wizard, the website menu and the Advanced page were checked against the panel code, but a real create, import and undo run was not repeated on a live server for this guide; What the Overview page of a website shows was not read line by line; Apache and Tomcat sites are only mentioned, see their own guides
related: php, dns-ssl, protection, migration, files
---
A **website** is the unit NimVor manages: one domain, one system user, one folder, one web server configuration and, for PHP sites, one PHP-FPM pool. Everything else you do for that domain (files, databases, email, DNS, SSL, cron, backups) hangs off its page.

## Overview

| Term | Meaning in NimVor |
|---|---|
| Website | One primary domain plus its aliases, owned by a customer or by the administrators. |
| Type | PHP application, Static site, Node.js, Python or Reverse proxy. |
| System user | The Linux account the site's PHP, cron jobs, workers and deployments run as. |
| Site root | `<sites root>/<domain>`. The sites root is reported by the agent; the default is `/home/nimvor`. |
| Document root | The folder the web server serves. For a new site this is `<site root>/public_html`. |
| Subdomain / addon domain | A further website under the same account, created from the parent's page. |

The panel never edits web server files itself. It asks the agent to generate the configuration, test it and reload, and the previous working file is kept if a test fails. The details of that cycle are in the [Nginx guide](/services/nginx).

## Create a website

Open **Websites** (sidebar group *Hosting*) and press **Add site**. The wizard has four steps: **Type**, **Domain**, **Settings** and **Review**.

![The Websites list (NimVor panel)](/assets/docs/panel-websites.jpg)

:::steps
1. **Type.** Pick one card: **PHP application** (WordPress, Laravel and other PHP apps, with PHP-FPM and a database), **Static site** (HTML, CSS and JavaScript served directly by Nginx), **Node.js** (an app kept running as a service behind Nginx), **Python** (Django, Flask or FastAPI kept running as a service) or **Reverse proxy** (send a domain to an app already running on a local port or another server). A card is not shown when that type is switched off for your account.
2. **Domain.** Enter the **Domain** (for example `example.com`; it cannot be changed later) and optional **Aliases**, one per line, such as `www.example.com`. Point their DNS records at this server. Administrators also choose the **Website owner**: **Existing customer**, **New customer account** (customer email and login name; the account is created with the website on the default plan and its generated password is shown once) or **No customer (administrators only)**.
3. **Settings.** What is asked depends on the type: the **PHP version** for PHP sites, the **Upstream address** (placeholder `http://127.0.0.1:3000`) for a reverse proxy, or the **Node.js version** or **Python version**, the **App port** (1024 to 65535) and an optional **Start command** for the two app types. The **Document root** is a folder below the site root (`public_html` by default; for Laravel use `public_html/public`).
4. **Review.** Check the summary. For PHP and static sites you can tick **Open the app installer afterwards** (see [Applications](/features/apps)). Press **Create website**.
:::

If something fails while the site is being created, NimVor removes the website again instead of leaving a half-built one.

> [!NOTE]
> A hosting plan can limit how many websites an account may own (a limit of 0 means unlimited). When the limit is reached, creating another site is refused with a message naming the plan.

## The website page

Each website has its own menu. The entries you will use most often, with their real labels:

| Entry | What it is for |
|---|---|
| Overview | Status, address and shortcuts. |
| File manager, Disk usage, FTP / SFTP, Terminal | Reaching the files, see [Files and access](/features/files). |
| Databases, Email, DNS, SSL / HTTPS, Backups | The services of this domain. |
| Applications, WordPress, Git deployment | Installing and deploying software. |
| Cron jobs, Workers, Logs, Statistics | Running and watching the site. |
| PHP settings | PHP version and limits (PHP sites only), see [PHP Manager](/features/php). |
| Redirects, Subdomains, Addon domains | Addresses of the site (below). |
| Settings, Advanced | The form of the site and its controls (below). |

![A website's overview page (NimVor panel)](/assets/docs/panel-site.jpg)

## Settings

**Settings** shows the domain (read-only), the aliases, the type and its options, the document root, a **Max request body (MB)** field (default 64, accepted range 1 to 4096) and, for administrators, the **System user**. Press **Save and apply**. NimVor regenerates the server configuration, tests it and reloads only if the test passes.

![A website's Settings page (NimVor panel)](/assets/docs/panel-siteset.jpg)

## Aliases, subdomains and addon domains

- **Aliases** are extra names for the same website. Add them in **Settings**, one per line.
- **Subdomains** (website menu): **Create subdomain** asks for the name (for example `blog`) and offers **Add an A record for it to this domain's DNS zone**. A subdomain is a website of its own (own folder, PHP, SSL, databases) that runs under the parent's account.
- **Addon domains**: **Add addon domain** takes another domain you own and has the option **Also answer on www.**. It is also a separate website under the same account. Point its DNS at this server.
- An addon domain can be turned into an account of its own with **Convert to account**. Nothing is copied: its folder is re-owned in place and its databases, DNS zone, mail domain, cron jobs, workers and FTP accounts move with it. This needs the permission to manage users.

Both kinds are managed like any other website and are deleted from their own **Advanced** page. Primary sites and addon domains count toward the plan's website limit.

![The Subdomains page (NimVor panel)](/assets/docs/panel-subdomains.jpg)

## Redirects

Open **Redirects** and press **Add redirect**. Choose the **Type** (**Permanent (301)** or **Temporary (302)**), the address to redirect (for example `/old-page`; use `/` for the home page) and where it goes (a full address or a path on this website). A redirect matches that exact address; to redirect a whole folder, add one per address.

![The Redirects page (NimVor panel)](/assets/docs/panel-redirects.jpg)

## Sitemap

Open **Sitemap** and press **Generate now** to write `sitemap.xml` in the website's document root, or turn on **Generate the sitemap automatically** and choose every day or every week. NimVor reads the website's files to build the list, so nothing visits your website: traffic limits, country restrictions and the firewall cannot block it, and your visitors are not slowed down.

Pages with `noindex`, pages your `robots.txt` disallows, hidden and system folders (`wp-admin`, `wp-includes`, `vendor`, `node_modules` and similar) and the folders you list under **Leave out** are not listed. Turn on **List PHP scripts as pages** if your pages are separate `.php` files, and use **Add addresses that are not files** for pages a script creates, such as a shop. **Tell search engines where it is** adds a `Sitemap:` line to `robots.txt` and changes nothing else in it.

**By visiting its pages.** WordPress and most frameworks make their pages with a script, so there is no file per page and the file-based list holds only the home page. Choose **By visiting its pages** under **How the list is built**: NimVor opens your website's pages from the server itself, follows their links and lists what it finds. It goes one page at a time, waits when a traffic limit answers "too many requests" instead of failing, and stays on your website. Pages with `noindex`, pages your `robots.txt` disallows and links with `rel="nofollow"` are left out. Set **Most pages to visit** for a large website; it says when it stopped at the limit. It runs as a task you can follow, and the result appears on the Sitemap page when it has finished.

If your website already serves its own sitemap (a WordPress sitemap plugin, a framework route), NimVor will not write a file over it: the file would hide the real one. Turn on **Replace a sitemap.xml that NimVor did not create** only if you want NimVor's list instead.

A website with more than 50,000 pages gets an index (`sitemap.xml`) and numbered files (`sitemap-1.xml` and so on). A `sitemap.xml` made by a plugin or by hand is kept: generating reports it instead of replacing it, unless you turn on **Replace a sitemap.xml that NimVor did not create**.

## Advanced: disable, re-apply, delete

The **Advanced** page shows the site's type, PHP settings, system user, site root, document root, disk usage and the last time the configuration was applied, plus the generated server configuration and recent tasks.

| Control | What it does |
|---|---|
| **Disable** / **Enable** (*Disable website*) | Visitors can no longer reach the site. Files, databases and settings are kept. **Enable** serves it again. |
| **Reload PHP** | Restarts this website's PHP processes, for example after changing files PHP caches. |
| **Re-apply** (*Re-apply configuration*) | Writes the site's server configuration again from the panel's settings. Use it if the file is missing or was edited by hand. |
| **Uptime checks** | Switches uptime monitoring for this site on or off. |
| **Directory listing** | Switches directory listing on or off. |
| **File permissions: Check, Repair** | Finds files that do not belong to the account, can be written by anyone, carry set-ID bits or cannot be read by their owner, then repairs them as listed. |
| **IP addresses** | Administrators can pin the IPv4 and IPv6 address the site listens on (default: every address of the server), chosen from the IP pool under **Server → IP addresses**. |
| **Delete website…** | See below. |

> [!WARNING]
> **Delete website** removes the site's server and PHP configuration, its databases and database users, its email domain with all mailboxes and aliases, and its cron jobs, workers and statistics. You must type the domain to confirm. Two options are offered: **Move the website files to the trash** (the trash folder is `/var/lib/nimvor-agent/trash`) and **Remove the system user** if no other website uses it. Take a backup first (see [Backups](/features/backups)).

## Taking over a site that already runs

NimVor never edits configuration it did not create. **Server → Discovery** (and the **Import existing** button on **Websites**) lists sites found on the server. The import page shows a plan first: it creates the account and website folder, copies the files, disables the old configuration (the old file is kept) and enables the new NimVor one, which is tested with `nginx -t` before the reload. If anything fails the old configuration is put back. You must tick **I reviewed the plan and the new configuration.** and press **Import website**. Afterwards the website's overview shows **Undo import**, which makes the original configuration serve the domain again. The original files and configuration are kept. Moving sites from another server is a different job, see [Migration](/features/migration).

## Where the files are

| Item | Ubuntu | AlmaLinux, Rocky, RHEL |
|---|---|---|
| Site folder | `/home/nimvor/<domain>` (default sites root) | same |
| Document root (new sites) | `/home/nimvor/<domain>/public_html` | same |
| Nginx configuration | `/etc/nginx/sites-available/nimvor-<domain>.conf`, linked in `sites-enabled/` | `/etc/nginx/nimvor-available/nimvor-<domain>.conf`, linked in `conf.d/` |
| PHP-FPM socket | `/run/php/nimvor-<domain>.sock` | under `/run/php-fpm/` |
| Deleted sites (trash) | `/var/lib/nimvor-agent/trash` | same |

The `nimvor-*` files are overwritten whenever the site is saved, so do not edit them by hand.

## Troubleshooting

:::faq
### The wizard says a limit has been reached
Your plan allows a fixed number of websites. Ask the administrator to raise the plan's limit, or delete a site you no longer need.

### I saved a change and nothing happened
NimVor only reloads the web server after the generated configuration passes its test. Read the message on the page, and check **Logs → Web server**. If the site's file is missing, use **Re-apply** on the **Advanced** page.

### The domain shows the wrong site
Check that the domain's DNS points at this server and that it is the primary domain or an alias of the site you expect. See [DNS and SSL](/features/dns-ssl).

### I cannot delete a site
A site disabled by the administrator cannot be deleted from its own page; contact your hosting provider.
:::

## Frequently asked questions

:::faq
### Can I take over a site that already runs?
Yes, through the import described above. Files are copied, Nginx switches in one validated step and the import can be undone.

### Does every site get its own PHP?
Every PHP website gets its own system user and its own PHP-FPM pool, with the PHP version you choose. See [PHP Manager](/features/php).

### Can I change the primary domain?
No. Create a new website for the new domain and move the content.

### Which web server is used?
Nginx by default. The server can also be switched to Apache; see the [Apache guide](/services/apache).
:::

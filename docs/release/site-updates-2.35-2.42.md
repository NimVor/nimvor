# Content for nimvor.com (the nimvor-site repository), 2.35.0 – 2.42.0

These are ready-to-paste texts for the website's pages, written from what the code of each release does. The site's repository was not
reachable from the session that built these releases, so nothing here has been applied there. Where a page already exists, change its
text; where it does not, it is a new page or section.

## 1. Licence, trademark and "Free forever" (footer, /license, /about, README badge)

Footer line: **NimVor is free and open source under the Apache License 2.0.**

Page /license:

> NimVor is released under the [Apache License 2.0](https://github.com/NimVor/nimvor/blob/main/LICENSE). You can use it for personal and
> commercial projects, install it on as many servers as you like, change it, fork it and redistribute it. Releases up to 2.34.x were
> published under the MIT licence, and you keep the right to use those copies under it.
>
> **Free forever, in practice.** No mandatory licence fees. No server limits. No paid feature tiers: every feature is in the open-source
> code. Donations and sponsorships are optional and never unlock anything. This is the project's commitment; the licence guarantees the
> code you already have. If the project's terms ever change, the change is announced in the changelog and a release before it takes
> effect, copies already released keep their licence, and it is done in the open, in the repository.
>
> **Name and logo.** The Apache licence covers the code, not the NimVor name or logos. You may say you use NimVor and write about it. A
> modified version must use its own name and say it is based on NimVor. See the
> [Trademark and Branding Policy](https://github.com/NimVor/nimvor/blob/main/TRADEMARKS.md).
>
> **Contributing.** There is no CLA. Contributions are licensed under Apache 2.0 as its section 5 says, with its patent grant in section 3.
> See [CONTRIBUTING.md](https://github.com/NimVor/nimvor/blob/main/CONTRIBUTING.md).

Also change every "MIT" mention (home page badge, FAQ, "Is NimVor really free?", install page) to "Apache 2.0".

## 2. Commands page (install / update / maintain)

Replace any `installer/…sh` path with the short command:

| Command | What it does |
|---|---|
| `curl -fsSL https://nimvor.com/install \| sudo bash` | first install |
| `sudo nimvor update` | update to the newest release (a backup is made first) |
| `sudo nimvor update --check` | say whether a newer release exists |
| `sudo nimvor rollback` | undo the last update: version, settings and panel database as they were |
| `sudo nimvor snapshots` | list the backups made before updates (the last three are kept) |
| `sudo nimvor reinstall [options]` | run the installer again with other options, e.g. `--public-https` |
| `sudo nimvor uninstall [--purge]` | remove NimVor (`--purge` also removes its configuration and data) |

## 3. Feature pages / release notes

**2.35.0 – Installation queue.** A count beside the logo shows the installs waiting or running; click it for the queue on the left and the
output on the right. Components, system updates, PHP extensions and versions, the mail server, spam filter, Memcached, Icecast, FTP and BIND
join one queue and run one after another instead of opening a window each.

**2.37.0 – Updates in the queue.** PHP updates, "Check for updates" and "Repair packages" take their turn in the queue.

**2.38.0 – Undo an update.** Every update backs up the installed panel, agent, services, settings and database first. `sudo nimvor rollback`
or **Undo last update** in the top-bar update window restores them after verification.

**2.39.0 – Off-server backup copies are checked.** A backup in remote storage (S3, SFTP, FTPS, Google Drive, mounted disk) can be
downloaded again and read end to end (**Check off-server copy**); NimVor does it weekly and notifies you if a copy fails.

**2.40.0 – Queue history.** 30 days of finished installs with their output, and a Copy output button.

**2.41.0 – Bulk actions.** Tick websites on the list, then back them all up or renew all their certificates.

**2.42.0 – Sending reputation.** Reverse name, host name and blocklist checks for the server's mail address.

## 4. Documentation pages (docs section)

Copy from the repository's docs, they are the source of truth:

- Installation queue → `docs/administration/README.md`, section "Installation queue"
- Updating, undoing an update → `docs/installation/README.md`, "Undoing an update"
- Backups, checking the off-server copy → `docs/administration/README.md`, "Checking the copy off the server"
- Doing one thing for several websites → `docs/administration/README.md`
- Sending reputation → `docs/administration/README.md`

## 5. Checklist for the site's repository

- [ ] Licence wording everywhere (footer, /license, FAQ, install page, JSON-LD `license` field → `https://www.apache.org/licenses/LICENSE-2.0`)
- [ ] `/install` script text and any "installer/install.sh" examples → `sudo nimvor …`
- [ ] Releases page: entries for 2.35.0 – 2.42.0 (section 3)
- [ ] Docs pages updated from the sections named in section 4
- [ ] Sitemap and search index rebuilt

# Container management redesign: report

Branch `claude/sleepy-ptolemy-bdv6ib`. Nothing is merged, tagged or released. The audit this follows is
[container-management-ux-audit.md](container-management-ux-audit.md).

## Before and after

| Original page | New location | Action taken | Functionality preserved |
|---|---|---|---|
| Containers | Containers → Dashboard, Applications tab | Redesigned | Yes |
| (new) | Dashboard, Containers tab | Single and application containers in one list | Yes |
| Create container | Button on the Containers tab | Removed from the sidebar; wizard kept, image window added | Yes |
| Catalog (deploy) | "Create application" on the dashboard | Removed from the sidebar | Yes |
| Applications | Dashboard, Applications tab | `/containers/compose` redirects to `/containers` | Yes |
| One application (administrator) | Application dashboard with tabs | Rewritten | Yes |
| One container | Unchanged page, reached from the Containers tab | Retained | Yes |
| Images, Volumes, Networks, History | Dashboard tabs | Regrouped | Yes |
| Runtime | Settings → Runtime | Regrouped | Yes |
| Catalog settings | Settings → Catalog | Cards, search, filters, pages, tabbed editor; add, duplicate, edit and delete applications | Yes |
| Backup destinations, Account backups | Settings tabs; each application's Backups tab | Regrouped | Yes |
| Recovery | Settings → Recovery | Regrouped | Yes |
| Plan allocations | Hosting plans → Container hosting tab | Page removed, address redirects to `/plans` | Yes |
| Accounts | The user's account page, Containers section | Integrated | Yes |
| My Containers | Customer dashboard with application cards | Redesigned | Yes |
| My application | Header, actions, Storage and Backups tabs added | Updated | Yes |
| Local domains | Add website and the Websites list | Removed from the sidebar; page kept | Yes |

## Sidebar

**Before:** Containers → Containers, Create container, Catalog, Applications, Accounts, Account backups, Backup
destinations, Recovery, Catalog settings, Plan allocations, Images, Volumes, Networks, History, Runtime. Server →
Local domains. Customers: My Containers.

**After:** Containers → Dashboard, Settings. Customers: My Containers. The removed pages stay findable in *Search
tools*.

## Reused, not rebuilt

Compose and container services, the agent's container actions, the catalog policy, plan limits and quota, account
backups and remote storage, website publishing and SSL, the job log and install queue, the local CA and local DNS.

One new table (`container_templates`, the applications an administrator adds), one new column
(`websites.is_local`) and one new agent action (`localca.install`, mutating). The other new routes read data or wrap an
existing service: dashboard usage, storage and backup panels, image lookup, catalog offer/withdraw, a local website's
certificate, container settings, and deploying for an account.

## Without a full page load

Start, stop, restart and other forms (the panel's existing background submit), tabs, search, filters and pages,
storage and backup panels, live usage, logs, image search and download with the job's own output.

## Tables, menus and windows

* Applications, containers, images, volumes and networks are sorted and paged on the server, with a choice of page size.
* Application cards and the application header have a *More* menu.
* Adding a domain, making and scheduling a backup, environment variables and an account's limits open in windows.
* Logs can be narrowed to errors, or warnings and errors, by the words in each line.

## Plans, accounts and local domains

* A plan's **Container hosting** tab holds the allocation and allowed applications. Accounts also need a feature
  list with *Containers*; saving a plan without one now says so.
* The account page lists the account's applications, use against the plan and backup space; an administrator deploys
  for the account, changes an application's limits, suspends, resumes and opens its backups there.
* Add website asks before treating a local ending as a local domain. Only administrators may create one; this is
  enforced on the server. No public certificate is requested for a local website.

## Limitations

* **Settings tabs** *Images* and *Advanced* from the request were not made: the panel has no setting of that kind to
  apply. *Defaults*, *Networking* and *Storage* hold only the settings listed there.
* **Catalog:** built-in applications cannot be edited or deleted (duplicate one instead). An added application is one
  form (wording and compose file), not the tabbed editor; it has no approved-version list, its questions are derived
  from the file's variables with generated labels, and it cannot be given its own logo.
* **Log level** is guessed from the text of a line; containers do not report one.
* **Activity** entries keep the result recorded when the action was asked for (often *queued*).
* **Volumes** cannot be expanded (the runtime does not support it).
* **Images** that need a registry login are not supported, and only Docker Hub is searched.

## How it was checked

* Panel tests, run per file, `make lint` and `make smoke`. The agent did not change after its last race-detector run.
* **Against a real Docker server** (Docker 29.10 on Ubuntu 24.04, a disposable container without systemd), driving
  the pages in Chromium: an image search and download in the image window; adding a catalog application and deploying
  it; offering it and deploying it for a customer from the account page, with the memory and CPU limits confirmed on
  the container; logs; a backup; changing limits; stop and start from the dashboard; the sorted tables. No browser
  console error. This found, and led to fixing, finished deployments still shown as *Deploying* and a *Backups* link
  where there were no backups.
* The new screens had no sideways scrolling at 390 px. Dark theme was checked on the earlier screens only.
* **Not tested:** restoring a backup or copying it off the server in this run, publishing a domain, a local domain
  with its certificate, Podman, AlmaLinux or Rocky with this interface, and browsers other than Chromium.

Existing tests that used `.test` names for customers' public websites now use `.tld`, because customers can no
longer use local endings. **This also applies to existing installations:** a customer's existing website under such
a name keeps running, but a customer cannot create a new one or add a new alias there.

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
| Catalog settings | Settings → Catalog | Cards, search, filters, pages, tabbed editor | Yes |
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

No new tables. One new column (`websites.is_local`) and one new agent action (`localca.install`, mutating). New
routes only read data or wrap an existing service: dashboard usage, storage and backup panels, image lookup,
catalog offer/withdraw, a local website's certificate.

## Without a full page load

Start, stop, restart and other forms (the panel's existing background submit), tabs, search, filters and pages,
storage and backup panels, live usage, logs, image search and download with the job's own output.

## Plans, accounts and local domains

* A plan's **Container hosting** tab holds the allocation and allowed applications. Accounts also need a feature
  list with *Containers*; saving a plan without one now says so.
* The account page lists the account's applications, use against the plan, suspend, resume and backups.
* Add website asks before treating a local ending as a local domain. Only administrators may create one; this is
  enforced on the server. No public certificate is requested for a local website.

## Limitations

Not done, or only partly:

* **Settings tabs** Images, Networking, Storage, Defaults and Advanced from the request were not made: the backend
  has no settings to put in them beyond default runtime and the over-storage rule.
* **Catalog:** templates are part of NimVor, so they cannot be added, duplicated or deleted from the panel, and
  their images, volumes and environment are shown, not edited.
* **Tables:** applications, containers and activity have server-side pages; applications and containers also have
  search and a filter. There is no column sorting or page-size choice, and images, volumes and networks are not paged.
* **Action menus:** actions are buttons; there is no "More" menu.
* **Modals:** used for confirmation, job progress, image choice and container details (a drawer). Adding a domain,
  making a backup and changing settings are forms on their tab, not windows.
* **Account page:** deploying for a customer is "Log in as"; limits are changed on the application's Resources tab;
  backup space used is not shown there.
* **Logs:** service choice, line filter, live following and download. No level filter.
* **Volumes** cannot be expanded (the runtime does not support it).
* **Images** that need a registry login are not supported, and only Docker Hub is searched.
* **Recent backups** on the overview shows the last backup time and schedule, not a list.

## How it was checked

* Panel tests, run per file, the agent's Go tests with the race detector, `make lint` and `make smoke`.
* The pages were opened in Chromium (desktop, dark theme and a 390 px phone width) against the development panel
  with **sample container data** from a stand-in agent: no error in the browser console and no sideways scrolling
  on the pages opened.
* **Not tested:** against a real Docker server with this interface, a real image download through the new window,
  a real local domain with its certificate, and browsers other than Chromium.

Existing tests that used `.test` names for customers' public websites now use `.tld`, because customers can no
longer use local endings. **This also applies to existing installations:** a customer's existing website under such
a name keeps running, but a customer cannot create a new one or add a new alias there.

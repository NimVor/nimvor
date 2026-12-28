# Container management and local domains: UX audit

State of NimVor 2.54.0, and what each page becomes. Nothing is removed: every old address keeps working, only
the way to reach it changes.

## What is already there to reuse

| Need | Existing piece |
|---|---|
| Actions without a page reload | `nimvor.js` already submits every page form in the background and swaps the content (`swapPage`), with loading state, notifications, session-expiry and confirm handling |
| Tabs | `.nim-subtabs` and `data-nim-hash-tabs` |
| Confirmation and job progress windows | `partials/confirm_modal`, `partials/job_modal`, install queue |
| Charts | `containers/_chart` |
| Remote storage, schedules, retention | Backups module; container copies already point at it |
| Domains and certificates | `ContainerSiteService` publishes through Websites and SSL |
| Updates and version notices | Catalog policy and `ContainerCatalogPolicy::announceReleases` |
| Alerts | Monitoring notifications |

So the work is regrouping, shared tab bars and richer dashboards. No new tables are expected.

## Findings

1. The Containers menu has fifteen entries, most of them one table each.
2. `/containers` counts only single containers. With one Compose application running it shows two containers in
   the summary and "No containers yet" below (the reported screenshot).
3. There are two "application" pages: administrators get `compose_show` (one long page), customers get `my_show`
   (tabbed). They should share one layout.
4. Plan allocations repeat the plan list on a second page.
5. Accounts repeats the list of applications, grouped by owner, away from the Users module.
6. Local domains are a separate page that must be visited before creating the website.

## Every page

| Page | Today | Becomes | Kind |
|---|---|---|---|
| Containers `/containers` | list + summary strip | **Dashboard**, Applications tab (default) | Redesigned |
| (new) `/containers/all` | – | Dashboard, Containers tab: single and application containers | Tab |
| Create container | wizard page, own menu entry | Button on the Containers tab; wizard page stays | Removed from navigation |
| Catalog `/containers/templates` | own menu entry | "Create application" button on the dashboard | Removed from navigation |
| Applications `/containers/compose` | list | Dashboard, Applications tab | Integrated |
| Application `/containers/compose/{id}` | one long page | Application dashboard with tabs | Redesigned |
| Container `/containers/{id}` | page | Stays; reached from the Containers tab | Retained |
| Images | own menu entry | Dashboard, Images tab | Tab |
| Volumes | own menu entry | Dashboard, Volumes tab | Tab |
| Networks | own menu entry | Dashboard, Networks tab | Tab |
| History | own menu entry | Dashboard, Activity tab | Tab |
| Runtime | own menu entry | **Settings**, Runtime tab | Tab |
| Catalog settings | own menu entry | Settings, Catalog tab | Tab |
| Catalog entry editor | page | Stays, inside the Catalog tab | Retained |
| Backup destinations | own menu entry | Settings, Backups tab (storages are still added under Backups) | Tab |
| Account backups | own menu entry | Settings, Backups tab, and each application's Backups tab | Tab |
| Recovery | own menu entry | Settings, Recovery tab | Tab |
| Plan allocations | own page | **Hosting plans**, Container hosting section of New and Edit plan | Integrated |
| Accounts | own page | **Users** account page, Containers section; the owner filter of the dashboard | Integrated |
| My Containers `/my-containers` | list | Customer dashboard with application cards | Redesigned |
| My application | tabbed | Same application layout as administrators | Redesigned |
| My domains, storage, usage, backups, history | separate pages | Tabs of the customer dashboard | Tab |
| Local domains `/server/local-domains` | own menu entry | Website wizard (create) and Websites filter (manage) | Integrated, removed from navigation |

## Navigation

Before: Containers → 15 entries. Server → Local domains.

After: Containers → **Dashboard**, **Settings**. Customers: **My Containers**.

## Limits decided up front

- Features the backend does not have (registry search across unapproved registries, volume expansion, per
  download percentage from the runtime) are not drawn as controls.
- Local domain creation stays administrator-only and is checked on the server.

---
title: Hosting, plans and teams in NimVor
summary: Run NimVor for customers. Create accounts with a plan, set quotas and CPU or memory limits, decide which features each plan sees, work with roles and resellers, and choose the themes customers may use.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Menu names, plan fields, built-in role names and the account and bandwidth pages were checked against the panel code; the exact permission list of each built-in role and what a reseller's panel hides were not compared line by line; Screenshots of the Plans, Roles and Create account pages are still to be added
related: security, streaming, api, websites
---
NimVor can run for yourself alone or for many customers. The pieces are **plans** (what an account may use), **roles** (what a person may do), **accounts** (a customer with a login, a system user and websites) and **themes** (how the customer panel looks).

## Overview

| Piece | What it does | Where |
|---|---|---|
| Plan | Quotas (disk, bandwidth, number of sites, databases, email, FTP, cron, workers) and CPU/memory limits | **Administration → Plans** |
| Feature list | Which panel features a plan's accounts may use | **Manage feature lists** on the Plans page |
| Role | Which permissions a person has | **Administration → Roles** |
| Account | A customer or reseller login with a plan | **Administration → Users → Create account** |
| Theme | Look and menu layout of the customer panel | **Settings → Customer panel themes** |

A user without a plan is unlimited. A limit of `0` always means unlimited. Customers only see their own websites and data; a reseller sees its own customers.

## Roles

![The Roles page with the five built-in roles (NimVor panel, version 2.16.1)](/assets/docs/panel-roles.jpg)

The built-in roles are **Administrator**, **Operator**, **Viewer**, **Reseller** and **Hosting customer**. The Administrator role has every permission. Under **Roles** you can open a built-in role to see what it allows (its name, label and description stay fixed), and press **New role** to create your own with the permissions you choose. A role's permissions are listed by menu page, so what you tick matches what the person will see.

## Create plans

![The Hosting plans page, before any plan exists (NimVor panel, version 2.16.1)](/assets/docs/panel-plans.jpg)

:::steps
1. Open **Administration → Plans** and press **New plan**.
2. Enter a **Name** (up to 60 characters) and an optional **Description**.
3. Set the quotas. The plan has these limits: **Disk space quota (MB)**, **Monthly bandwidth (MB)**, **Websites**, **Subdomains**, **Parked domains (aliases)**, **Addon domains**, **SQL databases**, **FTP accounts**, **Email accounts**, **Max quota per email address (MB)**, **Cron jobs**, **Workers (applications)**, and, for administrators, **Customers (resellers)**. Radio plans add **Radio: streams**, **Radio: listeners per stream** and **Radio: monthly traffic (MB)**.
4. Optionally set **Resource limits (CPU, memory)**: **CPU** (10 to 12800, where 100 is one core), **Memory** (MB), **Processes and threads**, **Disk reads** and **Disk writes** (MB/s). `0` means no limit. They are applied with cgroups to all of an account's PHP websites, cron jobs and workers together and to its SSH/SFTP logins, and changes apply at once.
5. Optionally tick **FFmpeg (audio and video processing)** and choose a **Feature list** (default: **All features**).
6. Press **Create plan**.
:::

The Plans table lists each plan with its Websites, Databases, Cron, Workers, Customers, Disk, Bandwidth, Email, FTP, CPU / memory and number of users. Disk use is measured hourly.

> [!NOTE]
> A reseller's plan also caps the total used by the reseller and all of their customers together. A customer's own plan limits what that customer owns.

### Feature lists

On **Plans**, **Manage feature lists** opens the Feature Manager. A feature list names the panel features a plan's accounts may use. A feature that is off is refused by the server, not only hidden from the menu. A reseller's customers get only the features that both their own plan and the reseller's plan include. Plans without a list have every feature, and some features are off by default and must be switched on in the list.

## Create an account

![The Create a new account page: domain and login, package, mail, reseller and DNS settings (NimVor panel, version 2.16.1)](/assets/docs/panel-account-new.jpg)

Open **Administration → Users** and press **Create account** (the dashboard and the search palette also offer it). The form is *Create a new account*: a hosting account with its first website, DNS, email and SSL.

:::steps
1. Fill **Domain** (optional: the first website, with www), **Username** (for signing in; it is also the website's system account, at most 31 characters), **Password** (or **Generate**), **Confirm password** and **Contact email** (also used for Let's Encrypt expiry notices).
2. Choose the **PHP version** and the **Hosting plan** (or **No plan (unlimited)**).
3. Pick the **Mail routing**; the first choice, automatic detection, is the recommended one.
4. If allowed, switch on **Make the account a reseller**. Resellers create and manage their own hosting customers and plans; their plan caps them and their customers together.
5. Review the **DNS settings** section and submit the form.
:::

From **Users** you can also change an account's plan, suspend and unsuspend it, and terminate selected accounts. **Suspend** takes the websites offline and stops email logins, databases, FTP/SFTP, cron jobs and workers until you unsuspend; nothing is deleted.

### Basic WebHost Settings and Tweak Settings

- **Administration → Basic WebHost Settings** has four tabs: **Contact information**, **Basic configuration**, **Name servers** and **New accounts** (the defaults for new accounts).
- **Administration → Tweak Settings** lists every panel setting by tab. Each shows its default, and has **Search settings**, an option to show only settings changed from the default, and a reset to the default.

## Bandwidth and resource limits

- **Administration → Bandwidth Limits** shows the monthly bandwidth of accounts that have a limit, with the views **Over the limit** and **All with a limit**. An account over its limit is blocked: its websites answer "509 Bandwidth limit exceeded" until the month ends or you reset its usage. Usage is counted from the access logs every few minutes.
- **Administration → Resource limits** shows the CPU, memory, process and disk I/O limits that are desired and applied per account.

## Customer panel themes

Open **Settings** and the **Customer panel themes** page. NimVor Modern is always on. You can offer **Classic**, **Workspace**, **Simple** and **Compact** as well, choose the **Default theme**, the default appearance (light, dark or the visitor's device) and the default accent colour, and decide which accent colours customers can pick. A theme changes how the panel looks and how its menus are arranged; every theme has the same features, permissions and security checks. A customer's own choice of light or dark mode and accent colour wins over the default. The setting **Customers may choose their theme** turns the choice off, so every customer sees the default theme.

## Troubleshooting

:::faq
### A customer says a menu entry is missing
Check the plan's **Feature list** and the customer's role. A reseller's customers only get features that both plans include.

### The customer cannot create another website
The plan's limit has been reached. Edit the plan on **Plans** or move the account to another plan.

### Websites answer "509 Bandwidth limit exceeded"
The account passed its monthly bandwidth limit. Raise the plan, or use the reset on **Bandwidth Limits**.

### I want to try a setting without hunting for it
Use **Tweak Settings** and its search box; every setting shows its default.
:::

## Frequently asked questions

:::faq
### Can I limit what customers do?
Yes. Plans set quotas and resource limits, feature lists switch panel features on or off, and roles set permissions.

### Do customers see each other's sites?
No. A customer only sees the websites and data they own.

### What does `0` mean in a plan?
Unlimited. Users without a plan are also unlimited.

### Can a reseller create its own plans?
Yes. A reseller manages its own hosting customers and plans, and its plan caps the total used by the reseller and all its customers.
:::

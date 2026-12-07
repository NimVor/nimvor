---
title: Git with NimVor
summary: Deploy a website from a Git repository with a per-site deploy key, optional commands after each deployment, a deployment history and a signed push webhook.
updated: 2.16.1
applies: Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9 (the git program from your distribution)
status: partial
review: The page, routes, validation and webhook rules were checked against the code; a live deployment against a real Git host was not repeated for this guide; the screenshot shows the connect form only (no deploy key, webhook or history yet)
related: nginx, php
---
NimVor uses the `git` program on the server to deploy a repository into a website's folder. You connect a repository to a website, add a read-only deploy key to your Git host, and deploy from the panel or automatically when you push. NimVor does not host repositories and does not configure Git itself.

## Overview

- **Per website.** Each website has at most one connected repository, one branch and one target folder.
- **Runs as the website's account**, never as root: key creation, clone, fetch and the commands after each deployment.
- **Deploy key.** Each website gets its own ed25519 key. You add the public part to the repository as a read-only deploy key.
- **Webhook.** A signed push webhook can start the deployment for you.
- **History.** Every deployment is listed with its commit, who or what started it, its status and its log.

## Install Git

Git is needed on the server. NimVor's bootstrap installer installs it when it is missing. If you need to install it yourself, open **Server → Packages**, where it appears as **Git (deployments)**, or install it with your package manager.

```bash
$ sudo apt install git     # Ubuntu, Debian
$ sudo dnf install git     # AlmaLinux, Rocky, RHEL
```

The agent runs only `/usr/bin/git`, and tells Git to refuse the `file://` and `ext::` transports and to ignore system configuration and repository hooks.

## Connect a repository

You need the permission **Manage Git deployments**. Open **Websites**, choose the website, then **Git deployment** in the site menu.

![The Git deployment page of a website, before a repository is connected (NimVor panel, version 2.16.1)](/assets/docs/panel-git.jpg)

:::steps
1. Under **Connect a repository** enter the **Repository URL**: an `https://` URL for a public repository, or an SSH address such as `git@github.com:owner/repo.git` (`ssh://git@host/path` also works).
2. Enter the **Branch** (default `main`) and the **Folder in the website** (default `app`). The folder must be empty on the first deployment, and cannot be the site root, `logs`, `tmp`, `backups` or `.ssh`.
3. Optionally list **Commands after each deployment**, one per line, for example `composer install --no-dev --optimize-autoloader` and `php artisan migrate --force`. They run in order inside the deployed folder as the website's account, and the deployment stops at the first command that fails. At most 20 commands of up to 2000 characters each.
4. Switch on **Deploy automatically when the webhook receives a push to this branch** if you want push-to-deploy.
5. Press **Save**. The page now shows the **Deployment**, **History**, **Deploy key** and **Webhook** sections.
:::

> [!NOTE]
> The deployed folder is inside the website, but the website is served from its document root. If they differ, the page tells you; set the document root to the deployed folder (for example `app/public`) in the website's **Settings**.

## Add the deploy key (private repositories)

The **Deploy key** card shows the website's public key with a **Copy** button. Add it as a read-only deploy key in your repository settings (GitHub: Settings → Deploy keys; GitLab: Settings → Repository → Deploy keys). The key pair lives in the website's `.ssh` folder:

```bash
# file: <site root>/.ssh/nimvor_deploy_ed25519.pub
ssh-ed25519 AAAA... nimvor-deploy@example.com
```

Git connects with that key only (`IdentitiesOnly`), never asks a question (`BatchMode`) and records the host key of a new Git host the first time it connects (`StrictHostKeyChecking=accept-new`) in the site's `.ssh/known_hosts`.

## Deploy

Press **Deploy now**. NimVor starts a background job, shown in **History**; press the terminal icon of a row to read its log. The agent does the following:

:::steps
1. If the folder is not yet a checkout: `git clone --branch <branch> --single-branch`. If the folder is not empty and not a Git checkout it refuses and tells you to choose an empty folder.
2. If it is a checkout: `git fetch --prune origin <branch>`, `git checkout -B <branch> origin/<branch>` and `git reset --hard origin/<branch>`.
3. It reads the latest commit hash and message, then runs your commands.
:::

> [!WARNING]
> Every deployment ends with `git reset --hard`. Changes made by hand inside the deployed folder are lost. Keep uploads, environment files and caches outside the folder, or in files that Git ignores.

## The webhook

The **Webhook** card shows the **Payload URL** (`<panel address>/hooks/deploy/<token>`) and the **Secret**. Create a push webhook on your Git host with content type `application/json`:

- **GitHub, Gitea, Forgejo:** put the secret in the webhook's secret field. NimVor checks the `X-Hub-Signature-256` header (HMAC-SHA256 of the body).
- **GitLab:** put the secret in **Secret token**. NimVor compares the `X-Gitlab-Token` header.

The address uses the **Public panel URL** from the panel settings when set, otherwise the address you are browsing. Set it if you reach the panel through a different public name than the Git host can use.

How a delivery is treated:

| Situation | Answer |
|---|---|
| Missing or wrong signature | 401, audited, and a notification (at most one per hour) |
| GitHub `ping` event | 200 `pong` |
| Push to another branch | 202, ignored |
| **Deploy automatically** is off | 202, ignored |
| Same body delivered twice | 409, refused, so a replayed request cannot deploy again |
| Accepted | 202, a deployment starts |

**Regenerate** creates a new URL and secret and invalidates the old ones. Do it if you suspect the URL leaked, then update your Git host. **Disconnect repository** removes the connection; the deployed files stay in place.

## Where things are

| What | Where |
|---|---|
| Git program | `/usr/bin/git` |
| Deploy key | `<site root>/.ssh/nimvor_deploy_ed25519` (and `.pub`) |
| Known hosts | `<site root>/.ssh/known_hosts` |
| Deployed code | `<site root>/<folder>` (the folder you chose) |
| Deployment history | in the panel's database; the log of each is its background job |
| Webhook endpoint | `POST /hooks/deploy/<token>` on the panel |

## Security

- Deploy keys should be read-only. A key with write access is more than a deployment needs.
- Webhook secrets are stored encrypted in the panel and shown only to people who may manage Git deployments.
- Commands after each deployment run in a shell as the website's account, so they have that account's rights and nothing more. Use only commands you would run yourself.
- Only `https://` and SSH repository addresses are accepted.
- Deployments, webhook refusals and configuration changes are in the audit log.

## Troubleshooting

:::faq
### "git clone failed (check the URL, the branch and that the deploy key has access)"
Check the address and branch, and that the deploy key is added to the repository. Open the deployment's log from **History**.

### "... is not empty and is not a Git checkout; choose an empty folder"
The folder already has files. Choose another folder or empty this one first.

### The webhook returns 401
The secret does not match. Copy the secret again from the **Webhook** card, or press **Regenerate** and update your Git host.

### The webhook returns 202 but nothing deploys
The push was to a different branch, or **Deploy automatically** is off.

### The deploy key could not be created
The card shows the reason. Check that `ssh-keygen` is installed and the website's account is usable.

### The site shows the old content after deploying
The document root may not point at the deployed folder. See the note under "Connect a repository".
:::

## Frequently asked questions

:::faq
### What does a push do?
With automatic deployment on, the webhook starts a deployment. You see it in **History** like any other.

### Which pushes deploy?
Only pushes to the branch you entered (the webhook compares the push's `ref` with `refs/heads/<branch>`). Branch names may use letters, digits, `.`, `_`, `/` and `-`.

### Does NimVor update Git?
No. Git comes from your operating system's updates.

### Can two websites use one repository?
Yes, each website has its own connection, deploy key and webhook.
:::

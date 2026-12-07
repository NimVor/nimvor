---
title: Node.js with NimVor
summary: Install several Node.js versions side by side, host a Node.js app as a supervised service behind Nginx, choose its version, port and start command, and read its logs.
updated: 2.16.1
applies: Node.js runtimes from nodejs.org on Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: verified
related: python, nginx, mongodb
---
NimVor can run Node.js apps for your websites. The administrator installs one or more Node.js versions; each Node.js website then runs its app as a managed background service under the site's own Linux account, and the web server forwards the domain to it.

## Overview

- **Several versions side by side:** official builds from nodejs.org are installed under `/opt/nimvor/runtimes/node/<version>`. The system's own packages are not touched.
- **A service per app:** the app runs as a systemd service as the website's user, restarted automatically if it stops.
- **A reverse proxy in front:** Nginx (or Apache, if that is your web server) serves the domain over HTTPS and passes requests to your app on a local port.
- **Pick the version per site:** change it later from the site's **Runtime** page.

## How NimVor integrates it

A Node.js website is a reverse-proxy website with an app runtime attached. NimVor stores the runtime (for example `node:20.17.0`) with the site and sets the upstream address to `http://127.0.0.1:<port>`. The app itself runs as a **worker**, a service named `nimvor-worker-<slug>.service`, as the website's account (the slug is built from the domain and the worker name, for example `shop-app`).

The web server configuration for such a site forwards requests to the app with the usual headers (`Host`, `X-Real-IP`, `X-Forwarded-For`, `X-Forwarded-Proto`), supports WebSocket upgrades, and waits up to 300 seconds for a response by default.

Your start command is saved in a launcher script under `/var/lib/nimvor-workers/`, readable only by the site's account. The launcher puts the chosen runtime's `bin` folder first in `PATH`, exports your environment variables, changes into the app's folder and runs the command. The service is sandboxed: no privilege escalation, a private `/tmp`, and read-only system directories.

## Install Node.js versions

![The Runtimes page: Install Node.js and Install Python, and the interpreters already on the system (NimVor panel, version 2.16.1)](/assets/docs/panel-runtimes.jpg)

Only administrators can install runtimes.

:::steps
1. Open **Runtimes** in the **Server** section of the menu. The **Installed runtimes** list shows what NimVor manages; **On the system** shows any interpreter the operating system already has.
2. Click **Install Node.js**. The dialog lists the stable versions: the newest release of each of the four newest LTS lines, plus the newest Current release when it is not an LTS one. Versions already installed are ticked and disabled.
3. Tick the versions you want and click **Install selected**. Each is downloaded from nodejs.org, checked against the release's published checksum and unpacked. It runs as a background job.
:::

If the list cannot be loaded, the dialog says so; check that the server can reach the internet. A server whose CPU architecture has no Node.js build is told that as well. Remove a version with the trash button in **Installed runtimes**; workers that use it will not start until you change their version.

```bash
$ /opt/nimvor/runtimes/node/20.17.0/bin/node --version
v20.17.0
```

## Create a Node.js website

:::steps
1. Open **Websites** and create a new website. In step 1 (**Type**) choose **Node.js**.
2. Enter the domain in step 2. In step 3 (**Settings**) choose the **Node.js version**, the **App port** (1024 to 65535, `3000` by default) and, optionally, the **Start command**, for example `node server.js`.
3. Review and click **Create website**.
:::

If you gave a start command, NimVor creates the worker called `app` for you with `PORT` set to the app port. If you did not, the site's **Runtime** page offers **Start your app (Workers)**. Your app must listen on that port, on `127.0.0.1`.

```js
// file: server.js
const http = require('http');
const port = process.env.PORT || 3000;
http.createServer((req, res) => res.end('Hello from Node.js\n')).listen(port, '127.0.0.1');
```

The Node.js card only appears for accounts whose plan includes that website type.

## The site's Runtime page

**Websites → (site) → Runtime** (shown only for Node.js sites) has two cards:

- **Node.js version:** choose another installed version and click **Change**. The app restarts on it.
- **Your app:** the command, the runtime and whether the service is enabled, with a button to edit the command, environment variables and restart on the **Workers** page.

## Workers: command, environment, restarts

**Websites → (site) → Workers** lists the services with their state. **Add worker** and **Edit** let you set the command, the **Working folder** (relative to the website root), the **Environment variables** (`KEY=value`, one per line, up to 50), the **Restart** policy (**Always**, **On failure** or **Never**), a memory limit per copy and the number of **Copies** (up to 20). Buttons restart, disable or remove a worker, and the log icon opens its journal. Workers stop while the website is disabled.

## Where the files are

| What | Path |
|---|---|
| Installed Node.js versions | `/opt/nimvor/runtimes/node/<version>/` |
| Interpreter of a version | `/opt/nimvor/runtimes/node/<version>/bin/node` |
| Worker launcher scripts | `/var/lib/nimvor-workers/<slug>.sh` |
| Worker services | `nimvor-worker-<slug>.service` |
| Your app | in the website folder, for example `/home/nimvor/<domain>/` |

## Service management and logs

Restart, stop and read logs from the site's **Workers** page. From a terminal:

```bash
$ systemctl status nimvor-worker-<slug>.service --no-pager
$ journalctl -u nimvor-worker-<slug>.service -n 50 --no-pager
```

Use the unit name shown under the worker's name on the Workers page.

## Security

- The app runs as the website's own account, so one site cannot read another's files.
- Keep the app listening on `127.0.0.1`. Nginx is the only thing that should face the internet.
- Put secrets in the worker's environment variables rather than in the code. They are stored in a launcher script readable only by the site's account.
- Install runtimes only from the Runtimes page: downloads are verified against published checksums.

## Troubleshooting

:::faq
### The site shows 502 Bad Gateway
Nothing listens on the app port. Check that the worker is running on the Workers page, that the app uses the port from the **Runtime** page (the `PORT` variable), and that it listens on `127.0.0.1`. Read the worker's log for the error.

### "None installed — ask your provider" in the version list
No Node.js runtime is installed yet. An administrator must install one under **Runtimes**.

### The worker keeps restarting
The command exits right away. Open the log from the Workers page. Typical causes: a wrong folder, a missing `npm install`, or a port already in use. systemd stops retrying after ten failures in a minute.

### I changed the Node.js version and the app broke
The app was built for another version. Change back, or reinstall its dependencies for the new version.

### Node.js is missing from the website type choices
Your hosting plan does not include that website type. Ask your provider.
:::

## Frequently asked questions

:::faq
### Does it restart if it crashes?
Yes. With the restart policy **Always**, which is the default for the app created with the site, systemd starts it again after five seconds.

### Which versions can I install?
The ones the Runtimes dialog offers: the newest release of each of the four newest LTS lines, plus the newest Current release.

### Can two sites use different versions?
Yes. Each site stores its own runtime.

### Can I use the system's Node.js?
Workers can use the system runtime (choose **System default** in the worker's **Runtime** field), but Node.js websites choose from the versions NimVor manages.
:::

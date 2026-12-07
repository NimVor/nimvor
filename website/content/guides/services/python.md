---
title: Python with NimVor
summary: Install several Python versions, host Django, Flask or FastAPI as a supervised service behind Nginx, use a virtual environment, and fix common start-up problems.
updated: 2.16.1
applies: Python runtimes on Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: verified
related: nodejs, nginx, mongodb
---
NimVor can run Python applications for your websites. The administrator installs one or more Python versions; a Python website then runs its app as a managed background service under the site's own Linux account, and the web server forwards the domain to it. The application installer can also set up Django and FastAPI for you.

## Overview

- **Several versions side by side:** stable CPython builds are installed under `/opt/nimvor/runtimes/python/<version>`, next to the system's own Python, which is never changed.
- **A service per app:** the app runs as a systemd service as the website's user and is restarted if it stops.
- **A reverse proxy in front:** the web server serves the domain over HTTPS and passes requests to your app on a local port.
- **Virtual environments:** applications from the installer get a virtual environment of their own in the website folder.

## How NimVor integrates it

A Python website is a reverse-proxy website with a Python runtime attached (for example `python:3.12.7`). NimVor sets the upstream address to `http://127.0.0.1:<port>`; the default port in the form is `8000`. The app runs as a **worker**, a service named `nimvor-worker-<slug>.service`, as the website's account.

The launcher script for the service lives under `/var/lib/nimvor-workers/`, readable only by the site's account. It puts the chosen runtime's `bin` folder first in `PATH`, exports your environment variables, changes into the app's folder and runs your start command. The service is sandboxed: no privilege escalation, a private `/tmp` and read-only system directories. The web server passes the usual proxy headers, supports WebSocket upgrades and waits up to 300 seconds for a response by default.

## Install Python versions

![The Runtimes page: Install Python and the interpreters already on the system (NimVor panel, version 2.16.1)](/assets/docs/panel-runtimes.jpg)

Only administrators can install runtimes.

:::steps
1. Open **Runtimes** in the **Server** section of the menu. **Installed runtimes** lists what NimVor manages. **On the system** lists the interpreters the operating system already has (`/usr/bin/python3.8` and newer, if present).
2. Click **Install Python**. The dialog lists the stable versions from the python-build-standalone project, Python 3.9 and newer.
3. Tick the versions you want and click **Install selected**. Each is downloaded, checked against its published checksum and unpacked as a background job.
:::

If the list cannot be loaded, the dialog tells you; check the server's internet access. Remove a version with the trash button; workers that use it will fail to start until you change their version. A site can also use one of the system's own interpreters (for example `python:3.10`) when it is present in `/usr/bin` or `/usr/local/bin`.

```bash
$ /opt/nimvor/runtimes/python/3.12.7/bin/python3 --version
Python 3.12.7
```

## Create a Python website

:::steps
1. Open **Websites** and create a new website. In step 1 (**Type**) choose **Python**.
2. Enter the domain in step 2. In step 3 (**Settings**) choose the **Python version**, the **App port** (1024 to 65535, `8000` by default) and, optionally, the **Start command**, for example `gunicorn app:app --bind 127.0.0.1:$PORT`.
3. Review and click **Create website**.
:::

If you gave a start command, NimVor creates the worker `app` with `PORT` set to the app port. Otherwise the site's **Runtime** page offers **Start your app (Workers)**. Your app must listen on that port on `127.0.0.1`.

A minimal app to test the setup, using only the standard library:

```python
# file: app.py
import os
from http.server import BaseHTTPRequestHandler, HTTPServer

class Hello(BaseHTTPRequestHandler):
    def do_GET(self):
        self.send_response(200)
        self.end_headers()
        self.wfile.write(b"Hello from Python\n")

HTTPServer(("127.0.0.1", int(os.environ.get("PORT", "8000"))), Hello).serve_forever()
```

The start command for it is `python3 app.py`. The Python card only appears for accounts whose plan includes that website type.

## Django and FastAPI from the installer

On a Python website, open **Applications** and choose **Django** or **FastAPI**, then **Review what it will do** and **Install**. The installer works in an empty folder only.

| | Django | FastAPI |
|---|---|---|
| Needs Python | 3.12 or newer | 3.10 or newer |
| Packages | Django, Gunicorn, WhiteNoise | FastAPI, Uvicorn |
| Server command | `gunicorn config.wsgi:application`, 2 workers | `uvicorn main:app` with proxy headers |
| Database | SQLite (needs SQLite 3.37 or newer in that Python) | none |
| Health check | `/admin/login/` | `/healthz` |

Both get a virtual environment in `venv/` inside the folder, with packages pinned to the versions current at install time and written to `requirements.lock`. The installer creates the service for you and removes it again if the app does not answer within 90 seconds. Django also gets production settings (`DEBUG = False`, `ALLOWED_HOSTS` set to the domain), a secret key kept in `.env` readable only by the site's account, and an administrator account. See the [Django](/apps/django) and [FastAPI](/apps/fastapi) guides.

## The site's Runtime page and Workers

**Websites → (site) → Runtime** shows two cards: **Python version** (choose another installed version and click **Change**; the app restarts on it) and **Your app** (command, runtime and state, with a button to the **Workers** page).

On **Workers** you can **Add worker** or **Edit** one: the command, the **Working folder** (relative to the website root), the **Environment variables** (`KEY=value`, one per line), the **Restart** policy (**Always**, **On failure** or **Never**), a memory limit per copy and the number of **Copies** (up to 20). You can restart, disable or remove a worker and open its log.

## Where the files are

| What | Path |
|---|---|
| Installed Python versions | `/opt/nimvor/runtimes/python/<version>/` |
| Interpreter of a version | `/opt/nimvor/runtimes/python/<version>/bin/python3` |
| System interpreters | `/usr/bin/python3.x` |
| Worker launcher scripts | `/var/lib/nimvor-workers/<slug>.sh` |
| Worker services | `nimvor-worker-<slug>.service` |
| Virtual environment of an installed app | `venv/` in the app's folder |
| Installed package list | `requirements.lock` in the app's folder |

## Service management and logs

Use the **Workers** page to restart and to open the log. From a terminal:

```bash
$ systemctl status nimvor-worker-<slug>.service --no-pager
$ journalctl -u nimvor-worker-<slug>.service -n 50 --no-pager
```

Use the unit name shown under the worker's name on the Workers page.

To add packages to an installed app, use its own virtual environment, as the website's user:

```bash
$ cd /home/nimvor/example.com/app
$ venv/bin/pip install some-package
```

## Security

- The app runs as the website's own account, so one site cannot read another's files.
- Keep the app on `127.0.0.1`. The web server is the only thing that should face the internet.
- Never run a development server in production; use Gunicorn or Uvicorn as the installer does.
- Keep secrets in environment variables or in a file only the site's account can read, as Django's `.env` is.
- Runtimes are downloaded only from the Runtimes page and verified against published checksums.

## Troubleshooting

:::faq
### 502 Bad Gateway
Nothing answers on the app port. Check on the Workers page that the worker runs, that the app uses the `PORT` value and listens on `127.0.0.1`, and read the worker's log.

### "the python3-venv package is probably missing"
On Debian and Ubuntu, the system Python needs its `venv` package to create virtual environments. Install it under **Packages**, or choose a Python version installed from **Runtimes**.

### Django says it needs a newer SQLite
Django needs SQLite 3.37 or newer in the Python you chose. Use a distribution with a newer SQLite, or a Python installed from **Runtimes**.

### "None installed — ask your provider" in the version list
No Python runtime is installed yet. An administrator must install one under **Runtimes**.

### The app installer says the version is too old
Django needs Python 3.12 or newer and FastAPI 3.10 or newer. Change the site's version on the Runtime page first.

### ModuleNotFoundError
The package is not in the environment the app runs in. Install it into `venv/` with `venv/bin/pip install`, and make sure the start command uses `venv/bin/...`.
:::

## Frequently asked questions

:::faq
### Can I install Django or FastAPI quickly?
Yes. The application installer offers both, in a virtual environment, on a Python website.

### Which Python versions can I install?
Stable CPython releases 3.9 and newer, as listed in the Runtimes dialog.

### Does it restart if it crashes?
Yes. With the restart policy **Always**, systemd starts the service again after five seconds.

### Can two sites use different versions?
Yes. Each site stores its own runtime.

### Does NimVor change the system Python?
No. Runtimes live under `/opt/nimvor/runtimes`, and the system's Python is left alone.
:::

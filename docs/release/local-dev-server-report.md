# Local development server work: what was built and what was proven

Phases 0 to 7 of `docs/development/local-dev-server-plan.md`. This report says,
for each part, **where it was actually run**. "Unit" means a test with a fake
host; "real host" means the real tool on a real operating system.

Test host for everything marked *real host*: Ubuntu 24.04 x86_64, root, no
systemd (a container-like sandbox). The CI virtual-machine matrix (Ubuntu
22.04/24.04/26.04, AlmaLinux and Rocky Linux 9/10, Debian 12/13 as an
experiment) has **not** been run for this work.

| Phase / feature | Unit | Real host (Ubuntu 24.04 x86_64) | Other distributions | Notes |
|---|---|---|---|---|
| 0 Trust-store adapters (Debian and RHEL families) | yes | trust tools in distribution userlands (containers) | Debian, Ubuntu, AlmaLinux, Rocky, UBI images (userland only) | no VM |
| 1 Local CA, certificates, trust, rotation, revocation | yes | OpenSSL, curl and Chromium trust checks | as above | CA key never returned by any action |
| 2 Network modes (localhost, LAN, public) | yes | real Nginx: modes, rollback, DHCP follow, firewall rule | not run | LAN guard instead of one-address bind (found with real Nginx) |
| 3 Local domains (`.test`, wildcard) | yes | real `/etc/hosts`, `getent`, real dnsmasq process | not run | wildcard only through an existing local dnsmasq; never faked in the hosts file |
| 4 Mail inbox (capture, never delivered) | yes | real PHP `mail()` through NimVor's sendmail | not run | off until turned on |
| 5 Git checkout tools, Python environments | yes | real account, real git, real venv and pip (local wheel) | not run | a successful fetch/pull against a real remote is unit-only |
| 6 Sleep detection, opt-in recovery, Local environment card | yes | real wall-clock step seen by the real watcher | not run | a real laptop suspend was not tested; systemd simulated |
| 7 Installation profiles | yes (shell, Go) | `nginx -t` on every site form; interactive prompt through a pseudo-terminal; installer options | not run | no full install with a profile on a real systemd host |

## What was *not* proven

- Any of the above on AlmaLinux, Rocky Linux, RHEL, Debian or aarch64 with the
  real services (only trust-store userlands were exercised there).
- A full `install.sh --install-profile=…` on a virtual machine with systemd.
  The installer's pieces are tested (the site it writes is checked by real
  `nginx -t` and read back by the agent's own parser), but the installer was
  not run end to end with a profile.
- A real suspend/resume of a laptop; applications talking to a real mail
  server through capture mode; successful fetch/pull from a reachable remote.
- Debian: the installer still refuses it without `--force-unsupported`, and
  the two Debian entries of the CI matrix have never run. Nothing here claims
  Debian support.

## Behaviour that was deliberately left unchanged

- An installation with no network-mode state keeps the way it was installed.
- Without `--install-profile` the installer keeps earlier defaults (a desktop
  still gets the panel on the local network) and says what it would suggest.
- A reinstall keeps who can reach the panel.
- Recovery, the mail inbox and the dashboard card are off until turned on.

## Things only you can decide

- Whether to support Debian (the CI entries are an experiment).
- Whether new desktop installs should default to `desktop-dev` instead of the
  earlier local-network default; this release keeps the earlier default.
- Mail capture (built-in inbox, taken as default) versus Mailpit.

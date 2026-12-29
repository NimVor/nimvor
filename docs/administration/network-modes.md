# Network access modes

**Server → Network access** (admin only) chooses who can reach the panel's
HTTPS address. It exists mainly for desktop and laptop installs, where the
panel should not be open to the network by accident.

| Mode | Who can reach the panel |
|---|---|
| `localhost` | Only this computer. Nginx listens on `127.0.0.1` and `[::1]`. |
| `lan` | This computer and one chosen network (the private subnet of the chosen interface). |
| `public` | Every address, exactly as the installer writes the panel's site. |

The panel's own PHP server always stays on `127.0.0.1:8090`; only the Nginx
site in front of it changes. Websites are never touched.

## Existing installs are never changed

An install that has never chosen a mode has no `netmode.json` state. The page
then says "No mode has been chosen" and NimVor changes nothing until an
administrator applies one.

## How a change is applied

Detect → plan (blockers and warnings, shown as a preview) → back up the panel
site → `nginx -t` → firewall rule → reload → verify → on any failure restore
the site, remove the firewall rules this change added and restore the state.

Verification probes from the agent itself: the panel answers on the intended
address with the right certificate, and on every IPv4 address of the computer
(virtual interfaces included) localhost mode is refused and LAN mode answers
403 or is refused.

### Why a change takes two reloads

Nginx cannot switch a `listen` between "all addresses" and "one address" on
the same port in a single reload: the new socket conflicts with the old one
and Nginx keeps the old binding. When the change needs it, NimVor writes a
stub site, reloads to release the port, waits until it is free, then writes
the final site and reloads again. The panel is unreachable for a moment;
websites are unaffected.

### LAN mode and the guard

LAN mode does not bind to one address (that makes `nginx -t` fail with
"Cannot assign requested address" whenever DHCP changes the address, which
would block every website change). It listens like public mode and adds:

- a `geo` block that is true for loopback and the chosen subnet
  (`# nimvor-netmode: lan <subnet>`), and
- a server-level rule returning 403 to everything else, evaluated before any
  location;
- a firewall rule restricted to that subnet as a second wall.

The guard covers IPv4 networks only.

### Following DHCP

The scheduler calls `netmode.reconcile` on each pass. In LAN mode, if the
chosen interface's private address changed, NimVor follows it: the address in
the same network as the old one, else the only private address the interface
has. It then updates the guard subnet, the firewall rule and (for a local-CA
certificate) the certificate names. If the interface has several private
addresses and none is in the chosen network, the panel stays as it is and the
result says why, because moving it to an arbitrary one could expose it on a
network nobody chose. It does nothing in other modes, when the address is
unchanged, or when the interface is down.

## Firewall

UFW and firewalld are supported (`allow from <subnet>` rules and rich rules).
NimVor only removes rules it recorded itself. Without an active firewall it
warns and changes nothing.

## Certificates

The certificate can be kept, or a certificate from the [local CA](local-ca.md)
can be issued for the chosen addresses (tick "create the local CA" if none
exists). A leaf still used by the site is never deleted; superseded ones are
removed after success. Local-CA certificates are refused in public mode.

## Name resolution

If Avahi (mDNS) is missing, the page says so; NimVor never installs it.

## Limits

- Nginx only; with Apache as the active web server the page refuses.
- IPv4 networks only for the LAN guard.
- Ports below 1024 are refused.
- Tested on a real host with real Nginx on Ubuntu 24.04 x86_64
  (`go test -tags realhost ./internal/netmode`), and in the project's CI on
  Ubuntu 22.04, 24.04 and 26.04, AlmaLinux 9 and 10 and Rocky Linux 9 and 10
  virtual machines (the firewall rule is checked where the machine has an active
  UFW or firewalld). Debian 13 is a
  preview system and Debian 12 is not supported; this feature is not separately
  verified on either. aarch64 is untested.

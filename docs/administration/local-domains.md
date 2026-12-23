# Local domains

**Server → Local domains** (admin only) makes names such as `project.test` open
this computer, so a website created with that name can be tried in a browser
without touching public DNS. Pair it with the [local CA](local-ca.md) for HTTPS.

## What it does

- **Exact names** (`project.test`, `api.project.test`) go into a marked block of
  `/etc/hosts` (`# BEGIN NimVor local domains` … `# END`). Every other line of
  the file is left as it was.
- **Wildcards** (`*.shop.test`: everything below a name) cannot be written in
  `/etc/hosts`, which has no wildcards, so NimVor never pretends they can. They
  need a resolver that understands them. NimVor supports a **dnsmasq that already
  runs on this computer as its resolver** (the first nameserver in
  `/etc/resolv.conf` is `127.0.0.1`): it writes
  `/etc/dnsmasq.d/nimvor-local.conf` with one `address=/zone/ip` line per
  wildcard, tests it with `dnsmasq --test`, and restarts dnsmasq.
  With systemd-resolved (Ubuntu and Debian desktops) or another resolver the
  page says that wildcards are not available and why; you can add each name
  separately instead. NimVor never installs a resolver and never edits
  `resolv.conf`, systemd-resolved or NetworkManager.
- **Certificates:** "Create" asks the local CA for a certificate covering the
  name (and `*.name` for a wildcard); choose it for the website under SSL/TLS.

## Safety

- Only names under `.test`, `.localhost`, `.internal`, `.lan`, `.example` and
  `.home.arpa` are accepted by default. Another name (even a real domain you
  want to override on this computer) needs the explicit "allow" box and shows a
  warning; `.local` is warned about because mDNS uses it.
- A name must point at this computer or a private address, never a public one.
- Refused: a name already given an address in `/etc/hosts` by something other
  than NimVor, this computer's own host name, a duplicate that would change
  another entry silently, more than 200 names.
- Every change is backed up, validated, applied and **checked by looking the
  name up** (through `getent`, as other programs would, and through dnsmasq for
  a wildcard). If the check fails the previous files are restored.
- Removing a name removes only that name; other names and websites are not
  touched. Only names NimVor added can be removed.

## Limits

- Only this computer sees these names. Other devices on the network need their
  own DNS entry or a resolver that serves them.
- Browsers with their own DNS-over-HTTPS setting can bypass `/etc/hosts`.
- NimVor does not create the website or its Nginx site: create the website with
  the local name as usual. The page shows whether the name resolves and whether
  it has a certificate.
- Names under `.localhost` already open this computer in most browsers and need
  no entry.
- Tested on a real host (real `/etc/hosts`, real resolver, real dnsmasq) on
  Ubuntu 24.04 x86_64. RHEL-family, Debian, aarch64, NetworkManager's dnsmasq
  and systemd-resolved wildcard setups are not covered.

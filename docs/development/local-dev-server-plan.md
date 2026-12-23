# Local development server and cross-distribution plan

Status of the "NimVor as a local development server" work, kept honest: a
phase is **done** only when it is implemented and tested.

Target distributions: Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL, on
x86_64 and aarch64. CI's real-host matrix today covers Ubuntu 22.04, 24.04,
26.04 and AlmaLinux and Rocky Linux 9 and 10. **Debian 12 and 13 were added to the matrix (unverified: Debian is not a supported platform, the installer refuses it without `--force-unsupported`). RHEL itself is not in the VM matrix (only its rebuilds); the real-host test was also run on Red Hat UBI images.**

## Phase 0 — distribution adapter (done, unit-tested; not run on a real host)

`platform.Managed.Trust` (trust-store mechanism per family: anchor file,
update command and arguments, bundles to verify, package) and
`OSInfo.Arch` (`x86_64` / `aarch64`). The two command IDs
`update-ca-certificates` and `update-ca-trust` are allowlisted with fixed
arguments. Still to add in later phases: resolver, mDNS, firewall backend and
service-name detection in the same adapters.

## Phase 1 — local CA (done; validated on real distribution userlands, see local-ca-validation.md; the CI VM runs are still to come)

See `docs/administration/local-ca.md`. Tests: CA generation and key mode,
SAN validation and verification against the CA, name-constraint refusals,
expiry (certificate capped at the CA, expired CA refuses to issue),
trust detection and install/remove on Debian and RHEL layouts, refusal to
claim trust when the bundle lacks the CA, rotation with reissue and archive,
revocation and CRL signature, import validation, destroy, key never returned
by any action, write policy, argument allowlist, log redaction, and the panel
pages and permissions. Real-host validation (real trust tools, openssl, curl, TLS server; Chromium) is in `local-ca-validation.md`. Not yet run: the CI VM matrix (full virtual machines).

## Phase 2 — networking modes (done on Ubuntu 24.04 x86_64 with real Nginx; other distributions unit-tested only)

See `docs/administration/network-modes.md`. Unit tests cover legacy installs,
every mode, rollback, DHCP follow and the Nginx reload quirk. The real-host
test (`-tags realhost`) ran real Nginx on Ubuntu 24.04. Not yet run: RHEL
family, Debian, aarch64, ufw/firewalld real rules, the CI VM matrix.
## Phase 3 — local domains and name resolution (done on Ubuntu 24.04 x86_64; other distributions unit-tested only)

See `docs/administration/local-domains.md`. Exact names through a marked
`/etc/hosts` block; wildcards only through an existing local dnsmasq (the
wildcard decision: no resolver is installed or reconfigured; with
systemd-resolved the page explains why wildcards are unavailable). Real-host
test: real `/etc/hosts`, `getent`, and a real dnsmasq process on a private
port. Not covered: automatic website/vhost creation from the page (the website
flow is unchanged), NetworkManager's dnsmasq, systemd-resolved wildcard
routing, RHEL family, Debian, aarch64, other devices' DNS.
## Phase 4 — local email capture (done on Ubuntu 24.04 x86_64; other distributions unit-tested only)

See `docs/administration/mail-inbox.md`. Decision (the open question was never
answered, so this is the default taken): a **built-in SMTP sink in the agent**
rather than Mailpit (no extra download or service; it cannot relay by
construction). Per-website capture mode via PHP's sendmail_path; fails closed
when the inbox is off. Real-host test: real PHP `mail()` into the real inbox.
Not covered: other distributions, applications using TLS-only SMTP, a
non-loopback listener, per-user inboxes.
## Phase 5 — developer tooling gaps: Python venv/pip, Git status and branches (done on Ubuntu 24.04 x86_64; other distributions unit-tested only)

See `docs/administration/developer-tools.md`. Audit first: Node runtimes,
Composer, PHP versions/pools/extensions, deployment (clone, key, webhook,
rollback) and workers already existed; missing were Python virtual
environments/pip and Git status/branches. Added `pyenv.*` and `git.*` actions
and the two panel cards. Not covered: a successful fetch/pull against a real
remote, per-project npm management, other distributions, aarch64.
## Phase 6 — dashboard, resource monitoring, sleep/resume recovery (done on Ubuntu 24.04 x86_64; real laptop suspend untested)

See `docs/administration/sleep-and-recovery.md`. Audit: CPU/RAM/disk/network
tiles, history, alerts and the Server → Health page already existed. Added: a
resume detector (wall vs monotonic clock), opt-in narrow recovery of failed
managed services, the Sleep and recovery page and a "Local environment"
dashboard widget (hidden by default). Not covered: a real suspend/resume of a
laptop, non-systemd hosts, other distributions.
## Phase 7 — installation profiles, Debian in CI, release documentation (done in part: see the report)

`install.sh --install-profile=…` (see `docs/installation/README.md`), the panel's
Nginx site written by one function shared with the agent's network modes
(`installer/lib/profiles.sh`, round-tripped by `netmode` tests and real
`nginx -t`), the install profile shown on the dashboard, and
`docs/release/local-dev-server-report.md` with what was and was not proven.
**Debian:** unchanged and unproven; the CI entries remain an experiment and the
installer still refuses Debian without `--force-unsupported`. Not run: a full
installation with a profile on a VM.

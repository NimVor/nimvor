# Local CA: validation report (phases 0 and 1)

What was run, on what, and what was not. Nothing here is a claim about a
distribution or architecture that was not run.

## How it was tested

| Layer | What it proves | Where it runs |
|---|---|---|
| Unit tests (`agent/internal/localca`, `platform`, `execx`, `logging`, `modules`) | Logic, validation, refusal paths, key never returned, write policy, argument allowlist | Every `go test` and CI |
| Real-host test `TestRealHostLocalCA` | The real file system, the distribution's own trust tools and bundle, a real TLS server, and the system's own `openssl` and `curl` | The CI VM matrix (`realhost-vm`), `tests/localca/containers.sh`, and directly on a host |
| `tests/localca/containers.sh` | The same real-host test inside the real userland of each distribution, x86_64 and (emulated) aarch64 | Any machine with Docker |
| `TestBrowserTrustChromium` (opt-in) | What a real browser does with the CA, separately from the system store | A machine with Node, Playwright's Chromium and `certutil` |

The real-host test (all steps on the real file system, with the distribution's
trust tool):

1. creates the CA; checks the key is root-owned mode 0600 and that nothing is trusted yet;
2. issues a certificate for `localhost`, `127.0.0.1`, `::1`, `project.test`, `api.project.test`, `*.shop.test`;
3. proves it is **refused** by Go's TLS client (reading the real bundle), `openssl s_client` and `curl` before trust;
4. installs the CA (refused without confirmation), then proves all of them **accept** every name, and refuse a name not in the certificate and a public name;
5. renews, then replaces the CA: the old CA leaves the bundle, the new one is in it, a certificate from before the replacement no longer verifies;
6. revokes: the CRL is signed by the CA and lists the serial, the key file is deleted;
7. removes trust: the CA leaves the bundle, consumers refuse again;
8. injects a failing trust tool and a tool that "succeeds" without changing the bundle: the install fails, the anchor file is removed, the bundle is unchanged; a failing removal leaves the CA trusted;
9. destroys the CA: the anchor, the key and the certificates are gone;
10. a certificate NimVor did not install, at NimVor's own anchor path, is never overwritten or removed;
11. throughout: an unrelated trust entry placed beforehand is still in the bundle, and `/etc/letsencrypt`, `/etc/nginx` and the private-key folders are byte-for-byte unchanged; at the end the bundle is back to its original size.

## Results (2026-12-22, branch `claude/local-ca`)

`TestRealHostLocalCA` on the real userland of each distribution. "Consumers" are
the programs that verified the certificate against the system store besides the
Go client: o = `openssl s_client` and `openssl verify`, c = `curl`.

| Distribution | x86_64 | aarch64 (emulated) | Consumers |
|---|---|---|---|
| Ubuntu 24.04 (the host itself, no container) | PASS | n/a | o c |
| Ubuntu 22.04 | PASS | PASS | o c |
| Ubuntu 24.04 (container) | PASS | PASS | o c |
| Debian 12 | PASS | PASS | o c |
| Debian 13 | PASS | PASS | o c |
| AlmaLinux 9.9 | PASS | PASS | o c |
| AlmaLinux 10.3 | PASS | PASS | c |
| Rocky Linux 9.9 | PASS | PASS | o c |
| Rocky Linux 10.3 | PASS | PASS | c |
| RHEL 9.9 (UBI) | PASS | PASS | o c |
| RHEL 10.3 (UBI) | PASS | PASS | c |

On Ubuntu and Debian the minimal image has no trust tool: the test is run
first as it is (the "tool missing" path: status `tool_missing`, install refused,
nothing written), then again after `ca-certificates` is installed (the full
flow). Both passed everywhere. The aarch64 runs predate the last test step
(a foreign certificate at NimVor's anchor path is never overwritten); that step
was run on every x86_64 image and on the host, and is plain file logic with no
architecture dependence.

Not tested: **Ubuntu 26.04** (no container image used; it is in the CI VM
matrix), **real virtual machines of any distribution**, **native ARM hardware**,
a **subscribed RHEL host**, **IPv6 sockets** (no IPv6 loopback in the test
environment; `::1` was checked with `openssl verify -verify_ip` and the SAN
list), **Firefox, Safari, Edge**, and the real installer on Debian (the installer
refuses Debian without `--force-unsupported`; the new Debian VM runs in CI are
unverified).

### Browser (Chromium, Playwright build, x86_64, Ubuntu 24.04 host)

| Step | localhost | 127.0.0.1 | project.test | api.project.test | other.test |
|---|---|---|---|---|---|
| CA in the **system** store only | refused (`ERR_CERT_AUTHORITY_INVALID`) | refused | refused | refused | refused |
| CA also in Chromium's NSS database | accepted | accepted | accepted | accepted | refused (`ERR_CERT_COMMON_NAME_INVALID`) |
| CA removed from the NSS database | refused | refused | refused | refused | refused |

This is the evidence that **system trust is not browser trust**: with the CA in
the system bundle, the same Chromium still refused the certificate until the CA
was imported into its own database.

### Other suites (this branch, this host)

| Suite | Result |
|---|---|
| `make lint` | pass |
| Agent `go vet` and `go test -race ./...` (incl. realhost vet) | pass |
| Plugin signer `go vet` and `go test -race` | pass |
| Panel PHPUnit, whole suite (1595 tests, 25774 assertions) | pass |
| `make smoke` (smoke + desktop) | pass |
| Upgrade test from the **v2.50.0 release** (`UPGRADE_FROM=v2.50.0`) and from the previous migration | pass: data intact, migration, health checks, rollback, snapshot rollback |
| `cli-wrapper`, `prune`, `update-pinned`, `telemetry` integration scripts | pass |
| Browser e2e (Playwright), 33 files | 28 pass (incl. the new `localca.js`), 4 fail (not this branch, see below), 1 skipped |

Browser e2e failures, none caused by this branch: `backups.js` expected the old
tab list and failed because of the *Remote fetched files* tab added in 2.50.0
(fixed here); `packagesqueue.js`, `servertools.js` and `sitedashboard.js` fail
identically on `main` (2.50.0) in this environment; `sqlimport.js` needs the
`sqlite3` command, absent here; `redisbrowser.js` skips without `redis-server`.

Not run here: `tests/integration/postinstall.sh`, `public-https.sh` and the
installer end-to-end (they need an installed server; they run in the CI VM
matrix), and the CI VM matrix itself.

## Known limits of this validation

- The container runs are **not virtual machines**: the kernel is the host's,
  there is no systemd and no SELinux enforcement. Full VM runs happen in the CI
  matrix (`realhost-vm`), which could not be run from here.
- aarch64 ran under qemu user-mode emulation, not on ARM hardware.
- RHEL is tested through Red Hat's UBI images (RHEL userland), not a registered
  RHEL host. AlmaLinux and Rocky Linux are tested with their own images.
- `::1` could not be reached over a socket in the test environment (no IPv6
  loopback), so `::1` was verified with `openssl verify -verify_ip` and in the
  certificate's SAN list, not with a live IPv6 connection.
- Chromium (Playwright's build) was tested; Firefox, Safari and Edge were not.

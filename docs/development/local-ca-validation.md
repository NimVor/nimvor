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

## Results

See the table in the final report of the validation (distribution by
distribution and architecture by architecture). Run `tests/localca/containers.sh`
to reproduce.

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

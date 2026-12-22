# Local certificate authority (SSL/TLS → Local CA)

The local CA gives a development machine HTTPS that browsers accept without
warnings, with no public domain, no internet connection and no Let's Encrypt.
It signs certificates for `localhost`, `127.0.0.1`, `::1`, private addresses
and local development names such as `project.test`, `api.project.test` and
`*.shop.test`.

It is for **development and private networks**. For public websites keep using
the public certificate tabs (Let's Encrypt, ZeroSSL, Buypass, custom
certificates); nothing there changed. A plain self-signed certificate is never
shown as trusted: a certificate is called trusted only after NimVor has read
the system's certificate bundle and found the CA in it.

Server administrators only (a reseller or customer cannot see the tab).

## What you can do

| Action | What happens |
|---|---|
| Create CA | Generates a root CA (ECDSA P-256 by default, 10 years). The private key is created on the server, kept root-only (mode 0600) and is never returned by the panel or the API. |
| Issue a certificate | Up to 50 names or addresses, 1–825 days. Wildcards (`*.shop.test`) are allowed as the first label. |
| Renew | New key and validity under the same id. |
| Revoke | The serial goes on the CA's revocation list and the certificate's key is deleted. Browsers do not fetch a local CA's list; to invalidate everything, replace the CA. |
| Replace (rotate) | Archives the old CA (root-only), creates a new one, reissues every certificate, and, if the server trusted the old CA, replaces it in the trust store. Browsers and devices must trust the new CA again. |
| Export / import | Download the CA's public certificate (never the key). Import an existing CA certificate and unencrypted key (PEM); the pair is checked first. |
| Delete | Removes the CA from the trust store and deletes the CA, its certificates and its archive. |

### Name limits

By default the CA carries **critical name constraints**: it can sign only
names under `localhost`, `test`, `local`, `lan`, `internal`, `home.arpa`,
`localdomain` and `example`, and loopback and private addresses. A leaked CA
key therefore cannot be used to impersonate a public website to a browser that
trusts the CA, and an attempt to issue `google.com` or `8.8.8.8` is refused with
an explanation. You can choose other domains when creating the CA, or turn the
limits off (not recommended).

## Trust

"Trust on this server" (needs a confirmation, it changes what the whole
server accepts):

1. writes the CA's public certificate to one file, `nimvor-local-ca.crt`, in
   the distribution's anchors folder;
2. runs the distribution's own tool with fixed arguments;
3. **reads the system bundle and looks for the CA**. Only then is the CA
   reported as trusted. If the tool fails, or finishes without the CA in the
   bundle, the change is undone and the page says so.

| Distribution | Anchor file | Tool | Bundle read for verification |
|---|---|---|---|
| Ubuntu, Debian | `/usr/local/share/ca-certificates/nimvor-local-ca.crt` | `update-ca-certificates` | `/etc/ssl/certs/ca-certificates.crt` |
| AlmaLinux, Rocky Linux, RHEL | `/etc/pki/ca-trust/source/anchors/nimvor-local-ca.crt` | `update-ca-trust extract` | `/etc/pki/tls/certs/ca-bundle.crt` |

The system store covers command-line tools on this server (curl, wget, git,
Python, Go). **Browsers keep their own lists**: Firefox and the Chromium family
on Linux do not read it, and phones and other computers have their own. The
page shows the steps for Firefox, Chrome/Chromium/Edge on Linux, Windows,
macOS, Android and iPhone/iPad; download the CA certificate there.

## Limits of revocation

Revoking a certificate records its serial number in the CA's revocation list
(`localca.crl`, downloadable from the page) and deletes the certificate's
private key from this server. That is all it can do:

- **Browsers and operating systems do not fetch a local CA's list.** There is
  no public URL in the certificate for them to ask (NimVor adds no CRL or OCSP
  address), so a revoked certificate is still accepted by anything that holds a
  copy of its key and certificate, until it expires.
- Revocation therefore protects against *this server* redeploying the
  certificate, not against a copy that already left it.
- To make every certificate stop working at once, **replace the CA** and trust
  the new one; certificates from the old CA are then rejected everywhere the
  old CA is no longer trusted.
- Use short validity (the default is 365 days, the maximum 825) for
  certificates that leave the server.

## Existing trust-store entries

NimVor writes exactly one file to the system anchors folder
(`nimvor-local-ca.crt`) and never touches any other certificate there or in
the bundle. If a file it did not install is already at that path, NimVor
refuses to overwrite or delete it. It remembers the fingerprints of the CA
certificates it installed; only those are replaced (when the CA is rotated) or
removed. Removing NimVor's CA does not remove other entries from the bundle.

## Security notes

- The CA key is written directly (not through a configuration change set), so
  it is never copied into configuration backups. The archived key of a
  replaced CA is also root-only.
- A PEM private key in a message or log line is redacted by the agent's log
  redaction. The panel does not keep, flash or audit an imported key.
- The agent can run `update-ca-certificates` (no argument, or `--fresh`) and
  `update-ca-trust extract` only, and can write only the one anchor file.
- Every action is audited.

## API / agent actions

`localca.status`, `localca.create`, `localca.rotate`, `localca.import`,
`localca.export`, `localca.destroy`, `localca.issue`, `localca.certs`,
`localca.cert`, `localca.renew`, `localca.revoke`, `localca.crl`,
`localca.cert_delete`, `localca.trust_install`, `localca.trust_remove`. The
mutating ones are behind the agent's write gate.

## Not part of this release

Wiring the certificates into Nginx for local websites, networking modes
(localhost / LAN / public), `.test` name resolution and local email capture are
later phases of the local development server work; see
`docs/development/local-dev-server-plan.md`.

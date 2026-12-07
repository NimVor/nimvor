---
title: Let's Encrypt certificates with NimVor
summary: Issue, renew and use free HTTPS certificates for websites, the panel and the mail server, and fix the usual validation problems.
updated: 2.16.1
applies: Ubuntu, Debian · AlmaLinux, Rocky Linux and RHEL 9 · certbot
status: verified
related: nginx, apache, email, firewall
---
HTTPS needs a certificate. NimVor gets free certificates from Let's Encrypt through `certbot`, installs them for the websites that need them, renews them automatically and reloads the web server that is running. This guide shows how to issue one, how renewal works, and what to check when it fails.

## Overview

- **What issues the certificate:** certbot, using the *webroot* method: it proves control of the domain by placing a file on the site's port 80.
- **Where the proof is served:** `/var/www/nimvor-acme`. Every website's configuration serves `/.well-known/acme-challenge/` from there, whatever other rules the site has, so renewal keeps working.
- **Where certificates live:** `/etc/letsencrypt` (the usual certbot layout, with `live/<name>/`).
- **Providers:** the ACME account can be registered with Let's Encrypt, ZeroSSL or Buypass (ZeroSSL needs External Account Binding details).
- **What else it covers:** the panel's own HTTPS site and the mail server (Postfix and Dovecot) can use a Let's Encrypt certificate; the server's host name can get one too.

## Requirements

- The domain's DNS `A` (and `AAAA`) record points at this server.
- Port 80 is reachable from the internet (open it in the [firewall](/services/firewall) and your provider's network rules).
- The website already exists in NimVor and answers on port 80.

## Issue a certificate for a website

:::steps
1. Open **Websites → (site) → SSL / HTTPS**.
2. Choose the domain names to include (the domain and its aliases such as `www`).
3. Press the issue button. NimVor runs certbot as a job; follow the job log.
4. When it succeeds, NimVor adds the HTTPS `server` block to the website's configuration, tests it and reloads the web server.
5. Open `https://your-domain/` and check the padlock.
:::

![A website's SSL / HTTPS page (NimVor panel)](/assets/docs/panel-ssl.jpg)

Check from the command line:

```bash
$ sudo certbot certificates
$ curl -I https://example.com/
$ echo | openssl s_client -connect example.com:443 -servername example.com 2>/dev/null | openssl x509 -noout -dates
```

## Renewal

certbot renews certificates by itself with a systemd timer: `certbot.timer` on Debian and Ubuntu, `certbot-renew.timer` when certbot comes from EPEL, and `snap.certbot.renew.timer` for the snap. NimVor looks for whichever is installed and shows the result of the last renewal on the SSL pages.

```bash
$ systemctl list-timers | grep -i certbot
$ sudo certbot renew --dry-run
```

- A renewal reloads the web server that is running, **only after its own configuration test passes**. This is true whether Nginx or Apache serves.
- To renew now, use the renew button on the website's SSL page (`ssl.renew`), which also reloads the web server.
- A certificate that no NimVor website uses any more can be deleted from the SSL page.

> [!TIP]
> Renewal is never blocked by a traffic limit, an access list or a country rule. Certificate validation is exempt from every rule NimVor writes.

## The panel, the mail server and the host name

![SSL/TLS, Services SSL tab: certificate authority account, the panel's certificate and the mail server (NimVor panel, version 2.16.1)](/assets/docs/panel-ssl-services.jpg)

Open **SSL/TLS** in the panel (the services page):

- **The panel's HTTPS site and the mail server** can switch to a Let's Encrypt certificate and back. Each change is checked (`nginx -t`, `postfix check`, Dovecot's check) and rolled back if it fails.
- **The server's host name** can get a certificate as a job. An Nginx site answers the validation on port 80 when no website uses that name.
- **Mail TLS:** protocol versions (TLS 1.2 and 1.3, or TLS 1.3 only) and the cipher choice for IMAP and submission, checked and reloaded with a rollback on failure.
- **A TLS audit** probes the server's own TLS endpoints and reports weak protocols or ciphers and certificate problems. It is read-only.

## Keys, CSRs and self-signed certificates

If you need a certificate from another authority, NimVor can create a private key (which stays on the server and is never shown) and a certificate signing request, and optionally a self-signed certificate from the same key. Certificates you install keep their own copy of the key, so deleting a stored key does not break them.

## Security

- Turn on **Redirect HTTP to HTTPS** once HTTPS works. It is a switch on the website's **SSL / HTTPS** page, next to **HSTS** (browsers then refuse plain HTTP for a year, so turn it on only when you are sure HTTPS works) and the security headers.
- Private keys are never returned by NimVor's API or shown in the panel.
- Do not copy the contents of `/etc/letsencrypt` to other machines or into backups you do not encrypt. NimVor's own backups are encrypted.

## Troubleshooting

:::faq
### "Challenge failed" or "Timeout during connect"
Let's Encrypt could not reach port 80 of the domain. Check the DNS record, the [firewall](/services/firewall) and your provider's firewall, and that nothing else owns port 80 (**Server → Web Server → Overview** shows who does).

### "Unauthorized" or a 404 for the challenge file
Another server block or a redirect is answering `/.well-known/acme-challenge/` before NimVor's. NimVor's generated sites serve it from `/var/www/nimvor-acme`; check any hand-written Nginx files with `sudo nginx -T | grep -n acme`.

### "Too many certificates already issued"
Let's Encrypt limits how often a domain can be issued. Wait for the limit window to pass; use the dry run (`certbot renew --dry-run`) to test instead of issuing again.

### The certificate is valid but the browser shows a warning
The site may still serve HTTP or an old certificate. Open the website's SSL page, confirm the certificate covers the exact host name (including `www`), and reload the web server.

### Renewal worked but the site still shows the old certificate
The web server was not reloaded. Use the renew button on the SSL page, or `sudo systemctl reload nginx`.

### Issuing for a domain behind a CDN or proxy
Validation must reach this server on port 80. Turn the proxy off for the validation, or use a method your CDN supports; NimVor's website issuance uses the webroot method.
:::

## Frequently asked questions

:::faq
### Are the certificates free?
Yes. Let's Encrypt certificates are free; NimVor adds no charge.

### How often are they renewed?
certbot's timer checks regularly and renews certificates that are close to expiry. NimVor shows when each expires.

### Does it work with Apache?
Yes. Renewal reloads whichever server is running, after its configuration test.

### Can I issue a wildcard certificate?
NimVor's website issuance uses the webroot method, which cannot validate a wildcard. Use certbot with a DNS method yourself if you need one, then install the certificate.

### Where is the certificate stored?
In `/etc/letsencrypt/live/<name>/`. Do not edit those files by hand.
:::

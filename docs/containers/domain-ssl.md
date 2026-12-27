# Domains and SSL

A published application gets an ordinary reverse-proxy website for the account, so SSL, redirects, access rules and
logs work as for any website. WebSocket upgrades are passed through. The application itself stays on `127.0.0.1`.

- Choose the domain while deploying, or later on the application's page. To change it, unpublish and publish again
  (the old website stays until deleted).
- HTTPS uses Let's Encrypt; the domain's DNS must already point at the server. If issuing fails, the site works over
  HTTP, the owner is told, and it can be retried from the website's SSL page.
- Applications with an address setting are told their address. Nextcloud learns it only at deployment.

Verified with a local certificate authority (Pebble). **Not verified with Let's Encrypt on a public domain, nor a
renewal.**

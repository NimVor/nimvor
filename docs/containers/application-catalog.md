# Application catalog

Templates are reviewed code with pinned versions. An administrator cannot add or edit templates in the panel; they set
availability, resources, approved versions and text.

**Can be offered to hosting accounts:** WordPress, Nextcloud, Ghost, Gitea, BookStack, Joomla, Drupal, Matomo,
Wiki.js, Paperless-ngx, n8n, Uptime Kuma, Grafana, Jellyfin, Vaultwarden, Metabase.

**Administrators only:** PostgreSQL, MariaDB, MySQL, Redis, MongoDB, Adminer, phpMyAdmin, Prometheus, Node-RED,
RabbitMQ. The reason for each is shown under Catalog settings.

Several let the first visitor create the administrator; open them as soon as they are published. BookStack's published
default administrator is replaced with the one chosen at deployment before the web application first starts.

**Not in the catalog:** Forgejo and Mealie (their images could not be downloaded and verified in the build
environment), Home Assistant (needs the host's network, which tenant applications are not given), MinIO (no verifiable
pinned image).

## Managing the catalog

**Containers → Settings → Catalog** lists the templates with search, filters and sorting. **Offer** and **Withdraw** change whether accounts may deploy one. **Settings** has tabs for wording, approved versions and resources, and shows the template's images, volumes, ports, health checks and settings. The templates are part of NimVor: they cannot be added, duplicated or deleted from the panel.

# Architecture

- The **panel** (PHP) never runs commands. It keeps plans, the catalog, and one record per application, and asks the
  agent for named actions (`compose.*`, `container*.*`).
- The **agent** (Go) runs only allowlisted programs. A tenant application is a Compose project under
  `/var/lib/nimvor-containers/compose/<name>/` with `tenant.json` (owner, limits, ports, suspended).

## What keeps accounts apart

- Both the panel and the agent check the owner on every request; another account's application is "not found".
- Accounts choose a catalog template and its fields. They cannot choose images, files, volumes, networks or ports.
- The agent checks the resolved Compose file against a list of what is allowed, adds CPU, memory, process and log
  limits and `no-new-privileges` to every service, and publishes only on `127.0.0.1`.
- nftables rules let only the web server and root reach an application's local port. They are loaded before the
  container runtimes start (`nimvor-tenant-ports.service`) and kept in place by the agent.

Containers run under a root-owned runtime: a kernel or runtime escape would affect the whole server.

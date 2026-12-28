# Administrator guide

1. Install the runtime: **Containers → Runtime**. Applications need Docker with a current Compose
   ([operating systems](os-compatibility.md)).
2. **Plans → Feature Manager:** turn on *Containers* in the plan's feature list.
3. **Containers → Plan allocations:** containers, running containers, CPU, memory, storage, domains, backup space,
   updates, and which applications. 0 containers or 0 memory means none. The same page decides whether an account over
   its storage is only told, or also has its applications stopped.
4. **Containers → Catalog settings:** offer applications; set the least CPU and memory each container gets, approved
   versions and text.
5. **Containers → Backup destinations:** where backups are copied ([backup and recovery](backup-recovery.md)).

Day to day: **Containers → Accounts** (search, filter, usage, suspend, resume, transfer, change limits),
**Account backups**, **Recovery**, **History**. The pages are described in
[Containers](../administration/containers.md).

## Alerts and new releases

Monitoring raises an alert when Docker or Podman is set to start with the server but does not answer. An expiring
certificate on a published application is covered by the usual certificate alert. *Containers → Catalog settings* marks an
application whose project has a newer release than the newest approved version; add it to the approved versions after
checking it. Database servers, phpMyAdmin and Drupal are not checked.

## Adding your own catalog application

*Containers → Settings → Catalog → Add application* (or *More → Duplicate* on any application). Give a short name, a
name, a category and a Compose file. `${NAME}` in the file is asked for at deployment: a name ending in `PASSWORD` or
`SECRET` is generated, one ending in `PORT` gets a free local port (the first is what a domain points at), anything
else is a text field, with `${NAME:-default}` as its default. The file must pass the same check as any Compose
application, when it is saved and again at every deployment. It is not offered to accounts until you choose so. An
application that is in use cannot be deleted, and built-in ones cannot be changed.

## Deploying for an account

On the account's page (*Users → the account → Change plan*), the Containers section has *Deploy for …*, *Limits*,
*Suspend* and *Backups*. Generated passwords are shown to you once: pass them on to the account's owner.

## Defaults

*Settings → Defaults* sets the restart policy and start-after-create for a new single container; *Networking* its
default network. Existing containers are not changed.

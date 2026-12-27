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

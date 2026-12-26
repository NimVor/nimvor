# Resources and limits

| Limit | Enforced |
|---|---|
| Containers, running containers, CPU, memory | reserved in one database transaction before anything is made; a reseller's plan also bounds their customers together |
| Per-container CPU and memory | set on every container by the agent; at least the catalog's figure |
| Domains | at deployment and publishing |
| Backup space | when a backup is taken |
| Storage | **not a hard limit.** The runtimes cannot cap a volume. Volumes are measured daily; new deployments are refused when the plan is used up, owners are warned at 70/85/95/100%, and an administrator may have applications stopped while over |
| Bandwidth | not measured or limited per application |

Changing limits keeps the larger of old and new reserved until the server says which applies. A service that runs once
while an application starts (BookStack's setup) still counts. Nothing is ever deleted to enforce a limit.

There is no separate "expand storage": raise the plan's figure.

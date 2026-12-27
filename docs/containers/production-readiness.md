# Container hosting: production readiness

Against the completion programme's 19 areas. **PASS**: built and covered by an automated test or a stated run.
**FAIL**: required and not built. **NOT TESTED**: built, never run that way. **BLOCKED**: could not be done here,
with the reason. Nothing here has been merged or released.

## Verdict

**Not ready to be called production-ready.** The data-safety and isolation items are in place and tested. Before
offering it to paying customers, at least: recover application backups onto a
second server; publish with Let's Encrypt on a public domain; and reboot an installed server.

## 1–3. Audit, backups and disaster recovery, operating systems

| Requirement | Result | Evidence or gap |
|---|---|---|
| Repository audit | PASS | [implementation-audit.md](implementation-audit.md) |
| Copies to a mounted-folder destination; encrypt, read back, list, retention, tamper refusal, owner isolation | PASS | agent tests; real-Docker back up and recover |
| S3-compatible and SFTP destinations | PASS | real versitygw and OpenSSH servers, back up and recover ([what was tested](backup-recovery.md#what-disaster-recovery-was-tested-with)) |
| Amazon S3, R2, B2, Wasabi themselves | NOT TESTED | no accounts |
| Several destinations, retention, retries (3), manual "copy again", failure notification, restore from storage | PASS | agent and panel tests |
| Recovery onto a server that lost the application | PASS on one machine; NOT TESTED on a second real server | |
| Customer view, restore, delete, download (the last two set by the administrator) | PASS | panel tests |
| Scheduled backups over real time | NOT TESTED | |
| Domain configuration in the backup | FAIL | publish again after recovery |
| Upload/download progress percentage | FAIL | stages only |
| Database-aware backup | PASS by stopping the application; no online dumps | |
| Ubuntu 22.04, 24.04, 26.04 x86_64 | PASS | CI virtual machines |
| AlmaLinux/Rocky 9 applications, Docker from Docker's repository | PASS | CI virtual machines |
| AlmaLinux/Rocky 10 applications, Docker from Docker's repository | NOT TESTED | Docker did not start in the first runs (missing kernel module, then firewalld); fixed, virtual-machine run pending |
| Debian 12/13 applications, Docker from Docker's repository | PASS | CI virtual machines |
| RHEL 9/10 | NOT TESTED | no subscription |
| ARM64 | NOT TESTED | no ARM64 machine |
| Podman Compose | FAIL | [why](runtime-management.md) |

## 4–8. Resources, catalog, wizard, admin and customer panels

| Requirement | Result | Gap |
|---|---|---|
| Choose CPU and memory, change later, within the plan | PASS | containers, storage and bandwidth are not chosen per application |
| Simultaneous requests cannot pass quotas or share a port | PASS | separate-process test |
| Bandwidth limits | PASS | a published application's traffic is its website's, counted and limited like any website; not measured with real traffic through a container |
| Administrator enables apps, resources, versions, text, deprecation, package restrictions | PASS | |
| Administrator creates or edits templates, icons, categories, variables, volumes, health checks, ports | FAIL | templates are reviewed code |
| Catalog applications | PASS for 16 offerable; BookStack added and run on real Docker | Forgejo, Mealie BLOCKED (their registries are not reachable from the build environment); Home Assistant FAIL (needs host network) |
| Wizard: configuration, resources, domain with SSL, review | PASS | no domain ownership check beyond the panel's website rules |
| Named progress stages | FAIL | the job's real log |
| Administrator actions on an account's application | PASS | start, stop, restart, update images, edit and redeploy (keeps owner and limits), logs, publish, delete on its page; resources, suspend, resume, transfer under Accounts |
| Administrator navigation | PARTIAL | every area has a page; "Deployment History" is named History, and permissions are set under Plan allocations and Catalog settings |
| Customer "My Containers" sections and application tabs | PASS | panel tests; Storage and Backups open their own pages from the tab bar; not checked in a browser |

## 9–12. Configuration, storage, updates, domains

| Requirement | Result | Gap |
|---|---|---|
| Change address-type settings and resources with rollback | PASS | restart policy, health checks, ports not editable |
| Volume create/attach/expand/delete by accounts | FAIL | volumes come from the template |
| Storage warnings 70/85/95/100%, optional stop, never delete | PASS | hard volume quotas are not possible with these runtimes |
| Update to approved versions with safety backup and rollback | PASS | database migrations are undone only by the restored data |
| Newer-release notice in catalog settings (the existing update check) | PASS | not for database servers, phpMyAdmin or Drupal |
| Automatic update policies, release notes, update history page | FAIL | |
| Publish, unpublish, HTTPS redirect, WebSocket | PASS with a local CA | |
| Let's Encrypt on a public domain; renewal | BLOCKED | needs a public server and domain |
| Nextcloud domain | PASS when chosen at deployment; FAIL for adding one later | |

## 13–16. Reliability, monitoring, isolation, lists

| Requirement | Result | Gap |
|---|---|---|
| Port rules before the runtime starts | NOT TESTED on a reboot | unit and file checked; the file loads on an empty network namespace |
| Power loss, runtime failure | NOT TESTED | |
| Alerts: stopped, unhealthy, restarting, memory, CPU, storage, failed job (backup), runtime not answering, expiring certificate | PASS | thresholds are not configurable |
| Owner checks in panel and agent, no runtime or host access, audit without secrets | PASS | route-sweep test; no review by anyone but the author |
| Server-side search, filter and pages | PASS on Containers and Accounts | FAIL on other lists; no sorting |
| Usage charts | PASS (CPU, memory) | |

## 17–19. Tests and documents

| Requirement | Result |
|---|---|
| PHP and Go tests; real Docker lifecycle | PASS |
| Real Podman for applications | FAIL (not supported) |
| Reboot, public SSL tests | NOT TESTED |
| Documents | PASS: [overview](overview.md) |

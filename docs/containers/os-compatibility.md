# Operating systems

Hosting accounts' applications:

| System | x86_64 | ARM64 |
|---|---|---|
| Ubuntu 22.04, 24.04, 26.04 | supported (tested on CI virtual machines) | not tested |
| Debian 12 and 13 | supported with Docker from Docker's repository, installed under *Containers → Runtime* (tested on CI virtual machines) | not tested |
| AlmaLinux / Rocky 9 | supported the same way (tested on CI virtual machines) | not tested |
| AlmaLinux / Rocky 10 | built the same way; **not yet verified** | not tested |
| RHEL 9 and 10 | built the same way; **not tested** | not tested |

Container management (without Compose) is tested on the nine systems of the CI matrix. An unsupported server says
so under *My Containers* and deploys nothing.

# Operating systems

Hosting accounts' applications:

| System | x86_64 | ARM64 |
|---|---|---|
| Ubuntu 22.04, 24.04, 26.04 | supported (tested on CI virtual machines) | not tested |
| Debian 12 | **not supported**: no Compose 2 package | not tested |
| Debian 13 | **not supported**: its Compose 2.26 is too old | not tested |
| AlmaLinux / Rocky 9 and 10 | supported with Docker from Docker's repository, installed under *Containers → Runtime* | not tested |
| RHEL 9 and 10 | built the same way; **not tested** | not tested |

Container management (without Compose) is tested on the nine systems of the CI matrix. Docker's own packages may make
Debian work; NimVor does not install them there and this has not been tested. An unsupported server says
so under *My Containers* and deploys nothing.

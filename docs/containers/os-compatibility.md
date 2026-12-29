# Operating systems

Hosting accounts' applications:

| System | x86_64 | ARM64 |
|---|---|---|
| Ubuntu 22.04, 24.04, 26.04 | supported (tested on CI virtual machines) | not tested |
| Debian 13 (**preview** system) | with Docker from Docker's repository, installed under *Containers → Runtime* (tested on CI virtual machines) | not tested |
| Debian 12 (**not a supported** system) | technically works with Docker from Docker's repository; no support | not tested |
| AlmaLinux / Rocky 9 and 10 | supported the same way (tested on CI virtual machines) | not tested |
| RHEL 9 and 10 | built the same way; **not tested** | not tested |

On AlmaLinux and Rocky 10 the installation also adds the running kernel's extra modules and `iptables-nft`, and restarts
firewalld once if it still refuses Docker's rules; a restart drops firewall rules that were never saved.

Container management (without Compose) is tested on the nine systems of the CI matrix. An unsupported server says
so under *My Containers* and deploys nothing.

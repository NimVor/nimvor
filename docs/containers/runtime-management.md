# Runtimes

**Containers → Runtime** detects Docker and Podman, installs the distribution's packages, and starts, stops and
restarts the service. See [the runtime page](../administration/containers-runtime.md).

| | Docker | Podman |
|---|---|---|
| Single containers, images, volumes, networks | yes | yes |
| Volume backup and restore | yes | rootful only |
| Compose applications, catalog, hosting accounts | yes, with a current Compose plugin | **no** |

Podman Compose is not supported: NimVor checks what Compose resolved a file to before running it, and has no such
check for podman-compose.

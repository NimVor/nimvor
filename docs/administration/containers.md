# Containers

**Containers** lists the containers created through NimVor and lets you create, start, stop,
restart, pause, rename and remove them, and read their log. It works with Docker or Podman
(see [the runtime page](containers-runtime.md)).

## Who can use it

Server administrators. Other people need the **View containers** and **Create, start, stop and
remove containers** permissions, which no role has by default and which only roles with access to
the whole server can be given. Customers and resellers cannot be given them: a container is
infrastructure, not part of a hosting plan (website-owner access comes with the website
integration, a later phase).

Every container has an owner. A person sees and changes only containers they own; people with
whole-server access see all of them.

## Creating a container

Choose the runtime, a name and an image with a version tag, then add what the program needs:

- **Ports** (`8080:80`): published on `127.0.0.1`, so only this computer can reach them. To
  publish on every address, tick both boxes under the ports field. NimVor then says so on the
  container's page. Docker may open published ports in the firewall by itself, so prefer
  `127.0.0.1` and put a website in front.
- **Environment** (`NAME=value`): handed to the container once, through a root-only file that is
  deleted right after. The values are not stored, not shown again, and not in the audit log; only
  the names are.
- **Storage** (`volume:/path`, or `data:folder:/path` for a folder NimVor keeps under
  `/var/lib/nimvor-containers/data`): kept when the container is removed.
- **Advanced**: CPU and memory limits, network, user, working folder, entrypoint, command, health
  check, and whether programs inside may gain privileges (off by default).

The image is downloaded if needed, which can take minutes, so creation runs as a job; the
container's page shows when it is ready or why it failed. If a container is created but does not
start, it is kept so its log can be read.

## What a container cannot do

NimVor refuses, whatever is typed: privileged mode, added capabilities, host devices, the host's
network, process or IPC namespace, other security options, storage from other containers, mounting
any host folder other than NimVor's own data folders, and mounting the runtime's socket. NimVor
only shows and changes containers it created (they carry the label `nimvor.managed=true`); other
containers on the server are left alone.

## Removing

Removing a container does **not** remove its volumes or data folders. A running container needs
the "stop it and remove it" box. A record whose creation failed is removed without touching the
runtime.

## Not in this phase yet

Duplicate, recreate and update-image, live CPU and memory graphs, volume and network pages,
Compose, templates, and attaching a container to a website come in the next phases.

## Images

**Containers → Images** shows what the runtime has downloaded and which of your containers use each image.

- **Download** an image by name and tag, or search the registry (Docker Hub by default) and download from the results. Anyone can publish an image: prefer official ones. Downloading changes nothing that is running; a container keeps the image it was created from.
- **Remove** an image no NimVor container uses. If a container NimVor did not create still uses it, the runtime refuses and NimVor says so. Images are never removed by force.
- **Clean up unnamed images** removes only images that have no name and no container (what a re-downloaded tag leaves behind). Named images are never removed this way.

Images are shared by the whole server, so this page is for people with whole-server access. Not available yet: private registries that need a login, listing a repository's tags, importing and exporting images, and updating a container to a newer image with rollback (that needs recreating containers, which comes with the creation wizard).

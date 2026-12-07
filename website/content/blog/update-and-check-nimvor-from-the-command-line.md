---
title: Update and check NimVor from the command line
slug: update-and-check-nimvor-from-the-command-line
excerpt: The short nimvor command: update to the newest release, see the panel's address, run the doctor and reset a password.
date: 2026-12-07
---
The installer puts a short command, `nimvor`, next to the agent. It runs the panel's own tool as the panel's account with the panel's configuration; it adds no commands and takes no other privileges.

## Update

```
sudo nimvor update
```

It fetches the newest release, runs the installer's reinstall (dependencies, the agent, the panel files, the database migrations and the services) and keeps your configuration. Add `--check` to only learn whether a newer release exists, `--version X.Y.Z` to install one release, or `--branch NAME` to follow a branch.

## The panel's address

```
sudo nimvor url
```

Prints the address to open, using the computer's current local IP address, and lists the others when it has several. Useful after DHCP gives a new address.

## Check the installation

```
sudo nimvor doctor
```

Checks the installation and exits with an error code when something is wrong. Read its messages; each names the check and what to do.

## Reset a password or two-factor

```
sudo nimvor user:password admin
sudo nimvor user:2fa-reset admin
```

## "command not found" with sudo

On some systems (AlmaLinux among them) sudo does not search `/usr/local/bin`. Run `sudo /usr/local/bin/nimvor update`, or add that folder to sudo's `secure_path`.

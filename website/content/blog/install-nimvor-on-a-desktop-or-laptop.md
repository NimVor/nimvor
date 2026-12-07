---
title: Install NimVor on a desktop or laptop
slug: install-nimvor-on-a-desktop-or-laptop
excerpt: How the installer treats Ubuntu Desktop and other computers somebody signs in to, what it leaves alone, and how to open the panel at the computer's local address.
date: 2026-12-07
---
NimVor is built for servers, but many people try it first on a laptop or a desktop PC at home. Since release 2.16 the installer knows the difference and installs gently, so the graphical login keeps working.

## How NimVor decides it is a desktop

The installer looks for a display manager (GDM, LightDM or SDDM) that is running or is the boot default. A server that has a desktop installed but boots to the text console is treated as a server. If the guess is wrong for you, `--as-server` makes the installer treat the computer as a server.

## What it does differently on a desktop

- **No server profile.** On a server the installer can set up a whole hosting stack, the firewall and extra hardening. On a desktop it installs NimVor and nothing else. A `--profile=…` option is refused unless you add `--as-server`.
- **A check before every package installation.** The installer asks the package manager to simulate the installation first. If it would remove a package, or upgrade or replace one the graphical session stands on (the C library, systemd, D-Bus, PAM, GNOME and GTK, Wayland and Xorg, graphics drivers, the kernel, NetworkManager), nothing is installed and you are told which package. The Components page uses the same check later.
- **Hardening that suits a server is not applied.** Shell Fork Bomb Protection (a process cap for every account), SMTP restrictions, root-only compilers, automatic upgrades and the firewall steps are left off. You can turn each on yourself after reading what it does.
- **Your network and graphics are not touched.** NimVor does not change the network configuration, the display manager, the boot target, the kernel or the drivers.

## Open the panel at the computer's address

On a desktop the panel is served at the computer's local address, for example `https://192.168.1.100:8443/`, so you can also open it from another computer on the same network. The installer picks the interface that routes to the internet and skips Docker, bridges, virtual machines and VPNs. The certificate is self-signed, so the browser warns once.

Addresses change with DHCP or a different network. Run:

```
sudo nimvor url
```

It reads the address again, lists the others when the computer has several, and falls back to `https://127.0.0.1:8443/` when there is no network. To keep the panel on this computer only, install with `--local-only`.

## If an older install broke the login

Releases before 2.16 could turn on Shell Fork Bomb Protection on a desktop. It limits every account from UID 1000 to 300 processes and threads, and a desktop session needs more, so after the next sign-in GNOME showed "Oh no! Something has gone wrong". From a text console (Ctrl+Alt+F3) run:

```
sudo mv /etc/security/limits.d/90-nimvor-forkbomb.conf /root/
sudo reboot
```

Then update with `sudo nimvor update`. Installing or updating 2.16 sets that file aside on a desktop by itself.

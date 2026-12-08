<?php

return [
    [
        'id' => 'install-on-desktop-or-laptop',
        'q' => 'Can I install NimVor on Ubuntu Desktop or a laptop?',
        'a' => <<<'MD'
Yes, from NimVor 2.16.0. The installer detects a desktop (a display manager that runs, or is the boot default) and installs gently: no server profile, no change to the graphical session, the firewall or the network configuration, and a check before every package installation.

On Ubuntu that check simulates the installation first and stops, installing nothing, if it would remove a package or upgrade or replace one the graphical session stands on (the C library, systemd, D-Bus, PAM, GNOME and GTK, Wayland and Xorg, graphics drivers, the kernel, NetworkManager). Later installs from Server, Components use the same check.

> [!WARNING]
> NimVor 2.15.7 and older had no desktop detection. Installing one of them on a desktop with the full profile could break the graphical login; see the question on "Oh no! Something has gone wrong" below.
MD,
        'related' => [['Install on a desktop or laptop', '/resources/blog/install-nimvor-on-a-desktop-or-laptop'], ['Installation guide', '/docs/installation']],
        'since' => '2.16.0',
        'min' => '2.16.0',
        'os' => 'The package check before each installation runs on Ubuntu (apt). On AlmaLinux, Rocky Linux and RHEL desktops the other protections apply, but the installer and agent do not simulate dnf installs first.',
        'popular' => true,
        'keywords' => 'ubuntu desktop laptop gnome home lab testing workstation',
        'check' => '',
    ],
    [
        'id' => 'how-desktop-is-detected',
        'q' => 'How does NimVor decide a computer is a desktop?',
        'a' => <<<'MD'
It looks for a display manager (GDM, LightDM, SDDM, LXDM or XDM) and then asks whether somebody can sign in on the screen: the computer counts as a desktop when the display manager is running, or when the boot target is `graphical.target`.

A server that has a desktop installed but boots to the text console, with the display manager stopped, is treated as a server. You can see and change this on the Server page under "Graphical login screen" (Turn off or Turn on). Turning it off signs out anyone on the screen; nothing is uninstalled.

You can check what the installer will see with these commands:

```bash
$ systemctl get-default
$ systemctl is-active gdm3
```
MD,
        'related' => [['Install on a desktop or laptop', '/resources/blog/install-nimvor-on-a-desktop-or-laptop']],
        'since' => '2.16.0',
        'min' => '2.16.0',
        'keywords' => 'display manager gdm lightdm sddm graphical.target detection',
        'check' => '',
    ],
    [
        'id' => 'desktop-gnome-oh-no',
        'q' => 'Why did GNOME show "Oh no! Something has gone wrong" after an older install?',
        'a' => <<<'MD'
Releases before 2.16 could turn on Shell Fork Bomb Protection on a desktop. It limits every account from UID 1000 to 300 processes and threads (`/etc/security/limits.d/90-nimvor-forkbomb.conf`, 200 soft and 300 hard), and a desktop session needs more, so after the next sign-in its services could not start.

To recover, switch to a text console (Ctrl+Alt+F3) or the recovery menu, sign in and run:

```bash
$ sudo mv /etc/security/limits.d/90-nimvor-forkbomb.conf /root/
$ sudo reboot
```

Then update with `sudo nimvor update`.
MD,
        'related' => [['Troubleshooting', '/docs/troubleshooting'], ['Install on a desktop or laptop', '/resources/blog/install-nimvor-on-a-desktop-or-laptop']],
        'since' => '2.16.0',
        'min' => '2.16.0',
        'keywords' => 'gdm login loop black screen fork bomb nproc limits.d resource temporarily unavailable',
        'popular' => true,
        'check' => '',
    ],
    [
        'id' => 'desktop-repair-older-install',
        'q' => 'How do I repair a desktop that an older NimVor install affected?',
        'a' => <<<'MD'
Once you can sign in again (or if you can still reach a text console), update to 2.16.0 or newer. Installing or updating on a desktop sets an existing NimVor process cap aside by itself: the file is renamed to `/etc/security/limits.d/90-nimvor-forkbomb.conf.disabled-by-nimvor`, but only when it begins with the "Managed by NimVor" comment, so a file you wrote yourself is left alone. The change takes effect at the next sign-in.

:::steps
1. Get to a text console (Ctrl+Alt+F3) and move the file away, as in the "Oh no!" answer above.
2. Restart the computer and sign in.
3. Run `sudo nimvor update`.
4. Check that the file is gone: `ls /etc/security/limits.d/`.
:::

If that file is not there, a server profile may have changed something else. These are the places to look: `/etc/sysctl.d/90-nimvor-hardening.conf`, `sudo nft list ruleset`, `ufw status`, and the Firewall page. Switching a setting off from the Security pages undoes what it did.
MD,
        'related' => [['Troubleshooting', '/docs/troubleshooting']],
        'since' => '2.16.0',
        'min' => '2.16.0',
        'keywords' => 'repair fix recover disabled-by-nimvor nproc',
        'check' => 'The tip that switching a setting off from the Security pages undoes what a profile did is general (Security, Overview, Security settings) and was not tested step by step for each hardening item on a desktop.',
    ],
    [
        'id' => 'desktop-not-applied',
        'q' => 'Will NimVor change my firewall or my network on a desktop?',
        'a' => <<<'MD'
No. On a desktop the installer applies no server profile and does not touch the firewall, the network configuration, the display manager, the boot target, the kernel or the graphics drivers.

Server hardening that could break the graphical session or your own programs is left off:

- Shell Fork Bomb Protection (a process cap for every account from UID 1000).
- SMTP restrictions (only the mail server may open outgoing mail connections).
- Root-only compilers.
- Automatic upgrades, kernel settings and the firewall steps of the setup wizard.

The agent refuses the first three on a desktop with an explanation, and the setup wizard skips the others, saying why. They can be turned on later one by one from the panel after you read what each does. The agent's `allow_desktop` option overrides the refusal; use it only on a computer nobody signs in to on its screen.
MD,
        'related' => [['Install on a desktop or laptop', '/resources/blog/install-nimvor-on-a-desktop-or-laptop']],
        'since' => '2.16.0',
        'min' => '2.16.0',
        'keywords' => 'hardening allow_desktop fork bomb smtp compilers automatic upgrades',
        'check' => 'The wording "turn them on from the panel" for firewall and automatic upgrades follows the installer text; which exact panel page asks for allow_desktop on the three refused settings was not verified.',
    ],
    [
        'id' => 'desktop-as-server',
        'q' => 'How do I install NimVor on a computer with a desktop as a server?',
        'a' => <<<'MD'
Add `--as-server` to the installer. It tells the installer to treat the computer as a server even though a display manager runs, which allows a server profile (`--profile=…`) and the hardening that goes with it.

```bash
$ curl -fsSL https://nimvor.com/install | sudo bash -s -- --as-server --profile=web
```

Without `--as-server`, `--profile=full|web|minimal` on a desktop is refused with an explanation.

> [!WARNING]
> A profile can turn on the firewall, automatic upgrades, mail restrictions and a process cap for every account, which can break a graphical login. Use `--as-server` only when nobody signs in on this screen. A better choice for a real server is to turn the graphical login screen off first (Server page, Graphical login screen).
MD,
        'related' => [['Install on a desktop or laptop', '/resources/blog/install-nimvor-on-a-desktop-or-laptop'], ['Server profiles', '/resources/blog/what-the-server-profiles-set-up']],
        'since' => '2.16.0',
        'min' => '2.16.0',
        'keywords' => 'as-server override profile desktop',
        'check' => '',
    ],
    [
        'id' => 'desktop-address',
        'q' => 'Which address do I open on a desktop?',
        'a' => <<<'MD'
The computer's local address, for example `https://192.168.1.100:8443/` (the first free port from 8443 to 8450). The same address works from another computer on the network. The certificate is self-signed, so the browser warns once.

Local addresses change with DHCP or a different network. Ask for the current one:

```bash
$ sudo nimvor url
https://192.168.1.100:8443/
```

When the computer has several addresses it lists the others, with the one in use first; Docker, bridges, VMs and VPN interfaces are not offered. With no network at all it prints `https://127.0.0.1:8443/`.

The installer also puts every local address and `127.0.0.1` into the certificate, so the warning does not repeat when DHCP gives a new address.
MD,
        'related' => [['Install on a desktop or laptop', '/resources/blog/install-nimvor-on-a-desktop-or-laptop']],
        'since' => '2.16.0',
        'min' => '2.16.0',
        'keywords' => 'lan ip dhcp 127.0.0.1 localhost nimvor url 8443 certificate warning',
        'check' => '',
    ],
    [
        'id' => 'desktop-local-only',
        'q' => 'Can I keep the panel to this computer only?',
        'a' => <<<'MD'
Yes, install with `--local-only`. The panel then listens on `127.0.0.1` only and is opened on this computer at `http://127.0.0.1:8090/` (the port is 8090 unless you chose another with `--port`).

```bash
$ curl -fsSL https://nimvor.com/install | sudo bash -s -- --local-only
```

Without a network address to share, `sudo nimvor url` then prints the `127.0.0.1` address and says how to serve the panel on the network. To open it at the computer's address later, run the installer again with `--reinstall --public-https`.
MD,
        'related' => [['Install on a desktop or laptop', '/resources/blog/install-nimvor-on-a-desktop-or-laptop']],
        'since' => '2.16.0',
        'min' => '2.16.0',
        'keywords' => 'loopback private only this computer 127.0.0.1 8090',
        'check' => '',
    ],
    [
        'id' => 'desktop-reboot-display-manager',
        'q' => 'Will installing NimVor restart my computer or the login screen?',
        'a' => <<<'MD'
No. On a desktop the installer leaves the display manager, the boot target and the kernel alone, and it does not restart the login screen. NimVor's own services (`nimvor-agent`, `nimvor-panel`, `nimvor-scheduler.timer`) are started.

Two things can still call for a restart that you decide on:

- A system update you run yourself (the package check may stop an installation and ask you to run `sudo apt update && sudo apt upgrade` and restart first, because it would upgrade a package the desktop stands on).
- Recovering from an old install: the process cap is lifted at the next sign-in.

Do not use the Server page's "Graphical login screen, Turn off" on a computer you are using: it signs out everyone on the screen.
MD,
        'related' => [['Install on a desktop or laptop', '/resources/blog/install-nimvor-on-a-desktop-or-laptop']],
        'since' => '2.16.0',
        'min' => '2.16.0',
        'os' => 'The package check that asks for an update and restart first applies on Ubuntu.',
        'keywords' => 'reboot restart gdm login screen',
        'check' => '',
    ],
    [
        'id' => 'desktop-uninstall',
        'q' => 'How do I uninstall NimVor from a desktop?',
        'a' => <<<'MD'
Use the uninstaller from the source checkout (`/usr/local/src/nimvor` when installed with the one-line installer):

```bash
$ cd /usr/local/src/nimvor
$ sudo ./installer/uninstall.sh          # keep configuration and data
$ sudo ./installer/uninstall.sh --purge  # also remove /etc/nimvor, /var/lib/nimvor and /var/log/nimvor
```

It removes NimVor's program files, services and the `nimvor` command, the panel's Nginx site and certificate (if you used `--public-https`), and NimVor's own nftables tables. It does not remove packages or what NimVor created for websites. Even with `--purge`, `/var/lib/nimvor-agent` (the backup encryption key) and `/var/backups/nimvor` are kept.

The uninstaller leaves the firewall rule for the panel's port alone: remove it yourself (for example `sudo ufw delete allow 8443/tcp`) if one was added.
MD,
        'related' => [['Installation guide', '/docs/installation']],
        'keywords' => 'remove uninstall purge',
        'check' => 'Whether a firewall rule exists on a desktop was not verified (the installer opens the port only when UFW or firewalld is active); the ufw command is the example from the uninstaller comments.',
    ],
];

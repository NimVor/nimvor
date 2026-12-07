---
title: Secure Kernel and live patching add-on for NimVor
summary: See whether the running kernel is the newest one, whether a restart is required, optional or not needed and why, and the state of Canonical Livepatch, KernelCare or kpatch. NimVor never installs those clients and never restarts the server for you.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: The provider panels (Canonical Livepatch, KernelCare, kpatch) were checked in the code only, not against live subscriptions; several Provider information fields are shown as "Not reported by NimVor yet" because NimVor has not verified how to read them from the vendors; a screenshot of the Secure Kernel page is still to be added
related: web-terminal, anti-intrusion
---
Kernel security fixes normally need a restart to take effect. A live patching service applies many of them to the running kernel without one. The **Secure Kernel** page tells you which kernel is running, whether a newer one is installed or waiting, whether a restart is needed and why, and whether a live patching service covers the running kernel.

## Overview

- Open **Server → Secure Kernel** (the page needs permission to view the server; changing live patching needs permission to manage it).
- It reads the state; it never restarts the server. "NimVor never restarts the server by itself."
- It never installs, downloads or removes a live patching client. You install the provider's own client, and NimVor then shows its state and can hand it your token or key.

## How NimVor integrates it

NimVor looks for three providers and reports each one it finds:

| Provider | Client NimVor looks for | What NimVor can do |
|---|---|---|
| Canonical Livepatch (Ubuntu) | `canonical-livepatch` | read `canonical-livepatch status`; hand it an Ubuntu Pro token (`canonical-livepatch enable <token>`) |
| KernelCare (TuxCare) | `kcarectl` | read `kcarectl --info`; register a licence key (`kcarectl --register <key>`); fetch patches now (`kcarectl --update`) |
| kpatch (Red Hat family) | `kpatch` | read `kpatch list`; no credential is handled |

The token or key is handed to the client once and is not stored or written to logs by NimVor; it is removed from any output NimVor shows or records.

## The Kernel and restart tab

![The Secure Kernel page: running kernel, updates waiting and the restart note (NimVor panel, version 2.16.1)](/assets/docs/panel-kernel.jpg)

The first tab shows:

- **Running kernel** and **Newest installed kernel**, with badges "not running" when a newer kernel is installed but not in use, and "unconfirmed" when the package database could not confirm the kernels and the answer comes from `/boot`.
- **Kernel updates waiting**: the pending kernel packages, "none", or "not known (the update list could not be read)".
- A restart notice with one of three results:
  - **A restart is required**, with the reasons.
  - **A restart is optional**: only the kernel asks for it, and a live patching provider confirms patches for the running kernel. The new kernel is used after the next restart.
  - **No restart is needed.**
- When this server cannot report every reason for a restart, the page says so and lists the caveats instead of claiming there is none.
- If a restart is scheduled, the page shows its time (UTC) and points you to **Server → Server settings**.

To restart the server, use **Server → Server settings → Restart**.

## The Live patching tab

The tab shows a badge, "active" when a provider's patches cover the running kernel and "not active" otherwise. If no service is found it says: "No live kernel patching service was found on this server. NimVor does not install one."

Each provider that is installed shows one of nine states, with a short explanation:

| State | Meaning |
|---|---|
| Not installed | The provider's client is not on this server. |
| Installed but disabled | The client is switched off, so no patches are applied. |
| Enabled but not registered | No accepted token or licence key yet. |
| Registered but disconnected | Registered, but cannot reach the provider, so new patches are not arriving. |
| Connected and operational | Working and connected; no applied patch confirmed for the running kernel yet. |
| Patch available | A patch for the running kernel is waiting to be applied. |
| Patch applied | Patches for the running kernel are applied, as the provider itself reports. |
| Unsupported kernel | The provider has no patches for this kernel version. |
| Provider error | The client reported an error. |

Only **Patch applied** counts as protection. If NimVor cannot read a confirmed status, it says "Installed; status not confirmed by the provider" and does not claim patching is active. A **Provider information** section lists client version, patches built for kernel, connection, last check, last patch and CVEs. Fields NimVor does not read yet show "Not reported by NimVor yet" rather than "none".

## Enable live patching

:::steps
1. Install the provider's own client following its official instructions. The page links the documentation when the client is missing.
2. Open **Server → Secure Kernel → Live patching**.
3. For Canonical Livepatch paste your **Ubuntu Pro token** and press **Enable**. For KernelCare paste your **KernelCare licence key** and press **Register key**. The field is a password field.
4. Wait for the job, then reload. The state should move toward "Connected and operational" or "Patch applied".
5. For KernelCare, **Update patches now** asks the client to fetch its newest patches right away.
:::

> [!NOTE]
> KernelCare is a paid TuxCare service, and Canonical Livepatch needs an Ubuntu Pro token. NimVor does not sell or provide either.

## Files and commands

NimVor keeps no configuration of its own for live patching. Use the provider's tools to look deeper:

```bash
$ uname -r
$ canonical-livepatch status
$ sudo kcarectl --info
$ kpatch list
```

The installed kernels come from the package database, with the files in `/boot` as a fallback.

## Security

- A token or key is a credential. The page reports how each provider's client receives it (some clients take it as a command-line argument), and notes when other accounts on the server can read a command's arguments while it runs.
- Live patching closes many kernel security holes without a restart, but not all of them. "Optional" restart means optional, not never.
- Plan restarts in a quiet period; an unrestarted server keeps running the old kernel for anything the patch service does not cover.

## Troubleshooting

:::faq
### The page says the kernel information is not available
The agent did not answer, or it is older than the page expects. Try again in a moment, or update NimVor.

### "A restart is required" although I use live patching
Either something other than the kernel asks for it, or no provider confirms patches for the running kernel. The page lists the reasons; read them.

### "Unsupported kernel"
The provider has no patches for this kernel version. Boot a kernel the provider supports.

### The Enable or Register button is missing
It is offered only when the client is installed and not yet active, and when you may manage the server.

### I see "Not reported by NimVor yet"
NimVor has not verified how to read that field from the provider, so it does not guess.
:::

## Frequently asked questions

:::faq
### Does NimVor sell live patching?
No. It shows and enables the services you already have from your provider.

### Does NimVor restart the server?
Never by itself. You restart it from **Server → Server settings**.

### Can I use it without any provider?
Yes. You still see running and installed kernels, waiting updates and whether a restart is needed.
:::

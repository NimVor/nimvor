---
title: Secure Kernel and live patching add-on for NimVor
summary: See whether the running kernel is current, and manage live patching. The Secure Kernel page shows the running and installed kernels, pending kernel updates, whether a restart is needed and why, and the state of a live patching service.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Command-line examples and file locations for this add-on are not documented here yet and need to be verified against a live server; Screenshots of this add-on's pages are still to be added
related: web-terminal, anti-intrusion
---
The Secure Kernel page shows the running and installed kernels, pending kernel updates, whether a restart is needed and why, and the state of a live patching service.

## Purpose and benefits

Kernel security fixes normally need a restart. Live patching applies many of them without one, and you need to know what covers the running kernel.

## How it integrates with NimVor

NimVor reads Canonical Livepatch, KernelCare and kpatch where they are installed. It never installs or removes their clients; it hands a token or key to the client you installed, and never logs it.

## What it adds

- Running and installed kernels
- Restart required, optional or not needed, and why
- Live patching status in nine states
- Enable Livepatch or KernelCare with your token or key
- Credentials never logged

![The Server page (NimVor panel, version 2.16.1)](/assets/docs/panel-overview.jpg)

## Requirements and installation

Depends on the provider. It is installed or switched on from the NimVor panel, as the steps below show; nothing is installed until an administrator asks for it.

## How to use it

:::steps
1. Install the provider's own client.
2. Open Secure Kernel and enter the token or key.
3. Check that the running kernel is covered.
:::

## Who it is for

- Servers that cannot restart often
- Administrators who audit kernel status

## Compatibility

- One honest view of kernel status
- Credentials handled carefully

**Limits**

- Live patching services have their own cost and coverage

## Frequently asked questions

:::faq
### Does NimVor sell live patching?
No. It shows and enables the services you already have from your provider.

:::

---
title: Use the web terminal and the Secure Kernel page
slug: use-the-web-terminal-and-the-secure-kernel-page
excerpt: Switch the terminal and root shells on or off, and see whether the server needs a restart for a new kernel.
date: 2026-12-02
---
Two pages for administrators were reorganised: the web terminal and the kernel page.

## Step 1: The web terminal

![The Secure Kernel page of the NimVor panel with its two tabs, Kernel and restart and Live patching (NimVor panel)](/assets/blog/use-the-web-terminal-and-the-secure-kernel-page/01.jpg)

After an HTTPS install the web terminal is on; root shells stay off until you turn them on. The page has two tabs, *Open sessions* and *Terminal*, and switches for the terminal and for root shells. A change is saved after you confirm your password, and turning a switch off closes the sessions that depend on it. A terminal icon at the top of the panel opens it.

## Step 2: Secure Kernel

**Server → Secure Kernel** is a page of its own. The tab *Kernel and restart* shows the running kernel against the newest installed kernel, the kernel updates waiting, and whether a restart is required, optional or not needed, with the reasons. When NimVor cannot fully tell, it says so instead of showing a confident green "no restart needed".

## Step 3: Live patching

The tab *Live patching* shows the providers and their status. NimVor does not install KernelCare, Canonical Livepatch or kpatch: you install the client with the provider's own instructions, and NimVor detects it, reads its status and hands it a token or key. Live patching never replaces a restart in what the page says.

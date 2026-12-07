---
title: SHOUTcast with NimVor
summary: The SHOUTcast DNAS server, installed on request. SHOUTcast DNAS is a proprietary streaming server that many broadcasters already use.
updated: 2.16.1
applies: Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Configuration file locations, command-line examples and log paths are not documented here yet and need to be verified against a live server before they are added; Screenshots of this component's pages are still to be added
related: icecast, firewall
---
SHOUTcast DNAS is a proprietary streaming server that many broadcasters already use.

## Overview

Some broadcasters and directories expect it.

## How NimVor integrates it

It is not shipped with NimVor: the Streaming page downloads it from its publisher after you accept its licence, then runs each stream as its own service with its own port and firewall rule.

## What you can do

- MP3 and AAC
- Per-stream port and firewall rule
- Listener and traffic recording where the server provides statistics

## How it works

:::steps
1. Create a stream account.
2. NimVor runs the SHOUTcast server for it.
3. Share the player with listeners.
:::

## Installation and enablement

This service is installed on request: open **Server → Components**, find it, review the plan and install. Nothing is installed by a setup profile you did not choose. Installation runs as a background job whose log you can follow, and the installer checks that nothing the desktop or the server stands on is removed or replaced.

## Supported versions

The version the publisher offers when you install it.

## Management and monitoring

Start, stop, restart and enable at boot from **Server → Services**. The **Components** page shows the state of what is installed, and **Server → Logs** has the system logs with a live tail. Removing it is a planned, confirmed step that keeps its data on disk.

## Who it is for

- Stations that use the SHOUTcast protocol

## Advantages and things to know

**Advantages**

- Compatible with SHOUTcast clients

**Things to know**

- Proprietary; subject to its publisher's licence

## Frequently asked questions

:::faq
### Is SHOUTcast included in NimVor?
NimVor manages the server where you install it; the software itself comes from its owner.

:::

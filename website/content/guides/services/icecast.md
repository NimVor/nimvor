---
title: Icecast with NimVor
summary: Internet-radio servers for your customers. Icecast is an open-source streaming media server for internet radio.
updated: 2.16.1
applies: Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Configuration file locations, command-line examples and log paths are not documented here yet and need to be verified against a live server before they are added; Screenshots of this component's pages are still to be added
related: shoutcast, firewall
---
Icecast is an open-source streaming media server for internet radio.

## Overview

It lets you host stations next to websites, one isolated service per account.

## How NimVor integrates it

Install it from the Streaming page. Each stream gets its own configuration, systemd service, port (8100 to 8998) and firewall rule; an optional own domain is used once its DNS points at the server.

## What you can do

- MP3, AAC, Ogg and Opus
- Up to four extra mountpoints
- Listeners and traffic recorded from the server's own statistics
- Public player and embed code

## How it works

:::steps
1. Create a stream account and choose its server.
2. NimVor writes the configuration and the player.
3. Give the station its own domain and port.
:::

## Installation and enablement

This service is installed on request: open **Server → Components**, find it, review the plan and install. Nothing is installed by a setup profile you did not choose. Installation runs as a background job whose log you can follow, and the installer checks that nothing the desktop or the server stands on is removed or replaced.

## Supported versions

The version your operating system's packages provide.

## Management and monitoring

Start, stop, restart and enable at boot from **Server → Services**. The **Components** page shows the state of what is installed, and **Server → Logs** has the system logs with a live tail. Removing it is a planned, confirmed step that keeps its data on disk.

## Who it is for

- Internet radio stations
- Churches and community radio
- Hosts selling streaming

## Advantages and things to know

**Advantages**

- Open source
- Several formats

**Things to know**

- Installed only on request

## Frequently asked questions

:::faq
### Can customers control their own station?
Yes, within the permissions the plan gives them.

### Is there a player page?
Yes, a public player and an embeddable player code.

:::

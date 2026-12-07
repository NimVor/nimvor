---
title: Internet radio in NimVor
summary: Icecast and SHOUTcast servers for your customers' stations, with a player they can put on their site. Install Icecast or SHOUTcast from the panel and run one radio server per website account, each as its own system service with its own port from 8100 to 8998.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Step-by-step screens and exact option names for this feature are not documented here yet and need to be verified against a live server; Screenshots of this feature's pages are still to be added
related: hosting, monitoring, security
---
Icecast and SHOUTcast servers for your customers' stations, with a player they can put on their site.

## Overview

This feature groups what NimVor does for **internet radio**. Everything below describes what NimVor does today.

## Capabilities

- Install Icecast or SHOUTcast from the panel and run one radio server per website account, each as its own system service with its own port from 8100 to 8998
- A stream can have its own domain or subdomain; it is given out only when its DNS points at the server, otherwise the server's host name is used and the page says why
- The firewall follows the stream: its port is opened when it is created and closed when it is deleted
- Listeners, traffic and history are recorded from the servers themselves, with plan limits and alerts at 80% and 100% of the traffic
- A public player and embed code per station, and plans that decide what customers may do with their own streams

## How it works

:::steps
1. You install Icecast or SHOUTcast from the Streaming page. SHOUTcast is downloaded from its publisher after you accept its licence.
2. Creating a stream writes its configuration and a systemd service for the website account, picks a free port from 8100 to 8998 and opens that port in the firewall.
3. The panel reads each server's own statistics to record listeners and traffic, and the public player shows what is playing.
:::

## Where to find it

In the panel: **Streaming and Radio**.

## Benefits

- Offer radio hosting next to websites
- Each station is isolated as its own service
- Customers see their own stations only, within their plan

## Configuration options

- Own domain or subdomain per stream (with a DNS check)
- Port per stream
- Format and bitrate
- Plan limits: streams, listeners per stream, monthly traffic
- Which stream actions a plan allows

## Who it is for

- Internet radio stations
- Hosts selling streaming

## Frequently asked questions

:::faq
### Which servers?
Icecast and SHOUTcast.

### Can each station have its own domain?
Yes, with its own host name and port.

:::

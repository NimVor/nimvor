---
title: Host an internet radio station with Icecast or SHOUTcast
slug: host-an-internet-radio-station-with-icecast-or-shoutcast
excerpt: Install a streaming server, create a station for a customer's account and start broadcasting.
date: 2026-12-02
---
NimVor can run internet-radio servers next to your websites. Each station is its own system service that runs as the customer's account, so one station never shares a process, a password or a port with another.

## Step 1: Install a streaming server

![The Streaming page of the NimVor panel: a card for each streaming server with an Install button, and the list of all streams (nothing installed yet on this demonstration server) (NimVor panel)](/assets/blog/host-an-internet-radio-station-with-icecast-or-shoutcast/01.jpg)

Open **Hosting → Streaming**. The page has two tabs, *Icecast Server* and *SHOUTcast Server*. Icecast is installed from your distribution's packages (from EPEL on AlmaLinux and Rocky Linux). SHOUTcast DNAS is proprietary software: NimVor downloads it from shoutcast.com only after you have accepted its licence, over HTTPS, and unpacks only the server program.

## Step 2: Create a stream

Choose the customer's account, give the station a name and pick the format and bitrate. Icecast takes MP3, AAC, Ogg and Opus; SHOUTcast takes MP3 and AAC. NimVor picks a free port from 8100 to 8998, writes the configuration and starts the service.

## Step 3: The firewall follows the stream

You do not open the port yourself. NimVor opens it in the server's firewall when the stream is created and closes it when the stream is deleted. If your hosting provider has a firewall of its own, the port must be allowed there too: NimVor cannot change that one.

## Step 4: Connect a broadcaster

The stream's page shows the host, port, mount and the address a broadcasting program connects to. The source password is shown only when you ask for it, and each time it is shown is recorded in the audit log. If a password has been shared by mistake, use **New passwords**.

## Step 5: Start, stop and look after it

Administrators can start, stop and restart a stream, change its listener limit, and delete it. Deleting a website does not delete its streams, so remove them here when a customer leaves.

---
title: Give a radio station its own domain and port
slug: give-a-radio-station-its-own-domain-and-port
excerpt: Use radio.example.com instead of the server's host name, and see what DNS and the firewall must allow.
date: 2026-12-02
---
A station is reached at a host name and a port. By default that is the server's own host name and the port NimVor picked. You can give a station its own domain or subdomain instead.

## Step 1: Choose the host name

![The Streaming page of the NimVor panel, where streams are created and their host name and port are set (demonstration server, no stream yet) (NimVor panel)](/assets/blog/give-a-radio-station-its-own-domain-and-port/01.jpg)

When you create or edit a stream, enter a domain such as `radio.example.com`. An administrator can use any domain; a customer can only use a domain or subdomain of one of their own websites.

## Step 2: Point DNS at the server

NimVor looks the name up. It gives the domain out in the connection details **only when the name points at this server**. Until then the server's host name is used as a fallback, and the stream page says what is wrong: which address the name has now, which address it should have, or that there is no record at all. Create an A (or AAAA) record for the name that points at the server's address.

## Step 3: Choose the port

An administrator can change a stream's port, from 8100 to 8998. The firewall rule moves with it: the new port is opened and the old one is closed. Broadcasters and listeners connect to the same port, and NimVor does not bind a station to a single address, so a broadcaster outside the server can connect as well as one on it.

## Step 4: Check the details

The stream page shows the host, port, mount, the listen address, the HTTPS address and the DNS and firewall requirements in one place, with a copy button for each. A firewall at your hosting provider must allow the port too.

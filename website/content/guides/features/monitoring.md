---
title: Monitoring and health in NimVor
summary: Know what the server is doing, and when something is wrong. An alert center: one open alert per problem, with severity, acknowledge and resolve, and the thresholds set in one place.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Step-by-step screens and exact option names for this feature are not documented here yet and need to be verified against a live server; Screenshots of this feature's pages are still to be added
related: dashboard, backups, server
---
Know what the server is doing, and when something is wrong.

## Overview

This feature groups what NimVor does for **monitoring and health**. Everything below describes what NimVor does today.

## Capabilities

- An alert center: one open alert per problem, with severity, acknowledge and resolve, and the thresholds set in one place
- Alerts for websites that stop answering or get slow, stale backups, security updates, a stuck mail queue and a disk that is filling up
- Metrics history, live statistics and a process list
- A health page that runs every check in one place, and notifications for what happened and what failed
- Resource limits (CPU, memory and disk) and monthly bandwidth limits per account

## How it works

:::steps
1. Checks run on the server and raise one open alert per problem.
2. You acknowledge or resolve alerts, and thresholds are set in one place.
3. Metrics history is drawn from what was recorded, with gaps shown as gaps.
:::

## Where to find it

In the panel: **Monitoring and Site health**.

![The Monitoring page (NimVor panel, version 2.16.1)](/assets/docs/panel-monitoring.jpg)

## Benefits

- Hear about a problem before customers do
- One place for every check
- Limits per account for resources and bandwidth

## Configuration options

- Alert thresholds
- Notification settings
- Resource and bandwidth limits per account

## Who it is for

- Anyone who wants to hear about problems first

## Frequently asked questions

:::faq
### What triggers an alert?
A site that stops answering or gets slow, a stale backup, pending security updates, a stuck mail queue, a filling disk.

:::

---
title: Python with NimVor
summary: A runtime for workers and Python applications. Python can be installed as a runtime, and native apps such as Django and FastAPI are offered by the application installer.
updated: 2.16.1
applies: Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Configuration file locations, command-line examples and log paths are not documented here yet and need to be verified against a live server before they are added; Screenshots of this component's pages are still to be added
related: nodejs, nginx
---
Python can be installed as a runtime, and native apps such as Django and FastAPI are offered by the application installer.

## Overview

It runs a wide range of web applications and scripts.

## How NimVor integrates it

The administrator picks the versions to install; the application installer sets up Django and FastAPI applications for a website.

## What you can do

- Install several versions
- Django and FastAPI installs
- Use for workers and cron jobs

![The website overview (NimVor panel, version 2.16.1)](/assets/docs/panel-overview.jpg)

## How it works

:::steps
1. Create a Python website.
2. Python applications from the installer get a virtual environment of their own.
3. The web server proxies the domain to the application.
:::

## Installation and enablement

Open **Server → Components** to see whether it is installed and running, and to install it. The web, full and minimal setup profiles install the components their profile needs; on a desktop or laptop no profile is applied. Installation runs as a background job whose log you can follow, and the installer checks that nothing the desktop or the server stands on is removed or replaced.

## Supported versions

Python 3.9 and newer, the releases offered on the Runtimes page when you install.

## Management and monitoring

Start, stop, restart and enable at boot from **Server → Services**. The **Components** page shows the state of what is installed, and **Server → Logs** has the system logs with a live tail. Removing it is a planned, confirmed step that keeps its data on disk.

## Who it is for

- Django and FastAPI projects
- Python APIs

## Advantages and things to know

**Advantages**

- Several versions side by side

**Things to know**

- Applications must match the version you pick

## Frequently asked questions

:::faq
### Can I install Django or FastAPI quickly?
Yes, the application installer offers both in a virtual environment.

:::

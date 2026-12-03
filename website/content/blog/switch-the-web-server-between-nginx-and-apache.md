---
title: Switch the web server between Nginx and Apache
slug: switch-the-web-server-between-nginx-and-apache
excerpt: Move your websites and the panel from Nginx to Apache, check every answer before and after, and go back automatically if anything differs.
date: 2026-12-03
---
Nginx is NimVor's default web server and it stays that way. If you or your applications prefer Apache, NimVor can run it instead, from a private Apache of its own, and put Nginx back by itself if anything goes wrong. This guide walks through the page, the checks and what to expect.

## Step 1: Open Server, Web Server

![The Web Server overview (NimVor panel)](/assets/blog/switch-the-web-server-between-nginx-and-apache/01.jpg)

The Overview tab shows which server is active, whether it runs, and which program owns ports 80 and 443. The other tabs are Engines, Websites, Migration preview, Java (Tomcat) and Logs. Apache is never started on the web ports until you switch: until then it is only a copy of the configuration that NimVor can test.

## Step 2: Preview the translation (optional)

The Migration preview tab turns each website's Nginx settings into Apache form and lists what cannot be carried over. Nothing is written, installed or switched by the preview. Translated today: virtual hosts, aliases, redirects, HTTPS and HTTP/2, security headers, browser caching, allow and deny lists, password protection, ModSecurity with the same rule files, traffic limits and country restrictions, and reverse proxies. Not translated, and reported as such: the page cache and free-form Nginx directives. Nothing is dropped silently.

## Step 3: Press one button

![The Engines tab with the one switch button (NimVor panel)](/assets/blog/switch-the-web-server-between-nginx-and-apache/02.jpg)

On the Engines tab there is a single button: **Switch to Apache** while Nginx serves, **Switch to Nginx** while Apache does. There is nothing to install, stage or compare by hand. The page lists the steps the button goes through, and the switch runs them one at a time.

## Step 4: Follow the steps

A window shows the job log. Switching to Apache has ten steps, each announced as `Step n of 10` and marked ✓ when it passes:

1. Install Apache if it is missing (its program and modules only; no Apache service takes port 80 or 443).
2. Prepare SELinux on AlmaLinux, Rocky Linux and RHEL: the ports Apache uses are allowed for web servers, and Apache may connect to the panel and applications.
3. Write every website and the panel for Apache and test the result, on a private copy that listens on 127.0.0.1 only.
4. Start that private copy and check that it keeps running. If it exits at once, the job stops and shows the service's own log.
5. Ask Apache and Nginx the same questions about every website and the panel, and compare the answers.
6. Check that nothing else blocks the switch (certificate renewal, the host-name site, the backup of Nginx's configuration).
7. Write the live Apache configuration, test it, and note what Nginx answers.
8. Archive Nginx's configuration.
9. Stop Nginx and start Apache.
10. Ask Apache the same questions. If any answer differs, Nginx is started again.

Steps 1 to 8 leave the web server untouched: **if any of them fails, the job stops there, says which step and why, and Nginx keeps serving.** Only steps 9 and 10 change what serves your websites, and a failure there puts Nginx back. Switching back to Nginx has four steps: bring Nginx's configuration up to date with the websites, note what Apache answers, stop Apache and start Nginx, and ask Nginx the same questions; if an answer differs, Apache is started again. The panel may be unreachable for a few seconds at the end.

## If the switch is interrupted

The switch leaves a marker until Apache has been verified. If the agent is stopped or the server restarts in the middle, the agent finds the marker when it starts and puts Nginx back. This was tried on a real server by stopping the agent right after Nginx stopped, and again right after Apache took the ports: both times Nginx was serving again within about three seconds of the agent restarting.

## After the switch

Websites you create or change are written for the active server. Certificate renewal reloads whichever server is running, only after its own configuration test. ModSecurity blocks, traffic limits and country restrictions answer the same way as on Nginx; only the look of the error pages differs. A few other answers differ slightly (for example `PATH_INFO` for `/index.php/extra/path`, and the status of an encoded path traversal); they are listed in the administration guide. To go back, use the same page and choose Nginx.

## Java applications: Tomcat

![The Java (Tomcat) tab (NimVor panel)](/assets/blog/switch-the-web-server-between-nginx-and-apache/03.jpg)

Tomcat is a separate Java runtime, not a third web server. Either Nginx or Apache reaches it as a reverse proxy: create a website of the reverse-proxy kind and point it at Tomcat's connector. NimVor keeps Tomcat's connectors on 127.0.0.1 and warns if one listens on the network. The Java tab also has a *Remove…* button; its web applications stay on disk.

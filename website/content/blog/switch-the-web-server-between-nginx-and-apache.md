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

## Step 2: Preview the translation

The preview turns each website's Nginx settings into Apache form and lists what cannot be carried over. Nothing is written, installed or switched by the preview. Translated today: virtual hosts, aliases, redirects, HTTPS and HTTP/2, security headers, browser caching, allow and deny lists, password protection, ModSecurity with the same rule files, traffic limits and country restrictions, and reverse proxies. Not translated, and reported as such: the page cache and free-form Nginx directives. Nothing is dropped silently.

## Step 3: Install and stage Apache

*Install Apache* installs the program and its modules only. *Stage the websites* writes each website to a staging instance that listens on the loopback address only, tests it with Apache's own configuration test, and puts the previous files back if it is refused. *Compare with Nginx* then requests each website's home page from both servers and shows where the answers differ.

## Step 4: The switch checklist

![The engines and the switch conditions (NimVor panel)](/assets/blog/switch-the-web-server-between-nginx-and-apache/02.jpg)

The switch only runs when every condition on the Engines tab is met (for example that Apache and its modules are installed and that certificate renewal will reload the right server). Each condition that is not met is listed, so you can see what is missing.

## Step 5: Switch

When you confirm, NimVor writes and tests the live Apache configuration while Nginx keeps serving, asks Nginx what every website and the panel answer, archives Nginx's configuration, stops Nginx, starts Apache and asks the same questions again. If the answers match, Apache stays. If any answer differs, or Apache does not take the ports, Nginx is started again and the archive is not needed. The panel may be unreachable for a few seconds during the cut-over.

## If the switch is interrupted

The switch leaves a marker until Apache has been verified. If the agent is stopped or the server restarts in the middle, the agent finds the marker when it starts and puts Nginx back. This was tried on a real server by stopping the agent right after Nginx stopped, and again right after Apache took the ports: both times Nginx was serving again within about three seconds of the agent restarting.

## After the switch

Websites you create or change are written for the active server. Certificate renewal reloads whichever server is running, only after its own configuration test. ModSecurity blocks, traffic limits and country restrictions answer the same way as on Nginx; only the look of the error pages differs. A few other answers differ slightly (for example `PATH_INFO` for `/index.php/extra/path`, and the status of an encoded path traversal); they are listed in the administration guide. To go back, use the same page and choose Nginx.

## Java applications: Tomcat

![The Java (Tomcat) tab (NimVor panel)](/assets/blog/switch-the-web-server-between-nginx-and-apache/03.jpg)

Tomcat is a separate Java runtime, not a third web server. Either Nginx or Apache reaches it as a reverse proxy: create a website of the reverse-proxy kind and point it at Tomcat's connector. NimVor keeps Tomcat's connectors on 127.0.0.1 and warns if one listens on the network. The Java tab also has a *Remove…* button; its web applications stay on disk.

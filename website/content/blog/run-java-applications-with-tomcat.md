---
title: Run Java applications with Tomcat
slug: run-java-applications-with-tomcat
excerpt: Install Tomcat from the Web Server page, keep it on the loopback address, put Nginx or Apache in front, and remove it again without losing your applications.
date: 2026-12-07
---
Tomcat is a Java runtime, not a third web server. NimVor installs it on request and puts the web server in front as a reverse proxy, so one HTTPS front serves everything.

## Install it

Open Server, Web Server and the Java tab, and choose Install. NimVor uses your operating system's packages (Tomcat 10 or 9, whichever it offers).

## Keep it private

NimVor keeps Tomcat's connectors on 127.0.0.1 only. The change to `server.xml` is validated and rolled back if it fails, and the panel warns if a connector ever listens on the network.

## Put your site in front

Create a website of the reverse-proxy kind and point it at Tomcat's connector. Nginx or Apache then answers HTTPS for your domain and passes the requests on. The certificate, redirects and protections of the website apply as for any site.

## Remove it again

The Java tab and the Components page have a Remove button. Removal first shows a plan; the web applications stay on disk, and nothing else is removed with Tomcat.

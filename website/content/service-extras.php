<?php

/**
 * What the product page of a service shows beyond content/services.php: how it works in three steps, who it suits and
 * the questions people ask. Keyed by the service's slug. Describes today's behaviour only.
 */
return [
    'nginx' => [
        'steps' => ['Create a website; NimVor writes its virtual host.', 'Every change is generated and tested with `nginx -t`.', 'Only a passing test is reloaded; the old file is kept for rollback.'],
        'audience' => ['Hosting servers with many sites', 'Teams that want a tested configuration, never a hand-edited one', 'Anyone adopting existing Nginx sites'],
        'faq' => [['Does NimVor change my existing Nginx sites?', 'Not unless you adopt them. NimVor only edits files it created itself, named nimvor-*.'], ['What if a change breaks the configuration?', 'It is tested before the reload. A change that fails the test is not applied and the previous working file stays.'], ['Can I use Apache instead?', 'Yes, see Apache. Nginx stays the default and you can return to it at any time.']]],
    'apache' => [
        'steps' => ['NimVor renders every website for Apache and starts a staging copy on the loopback address.', 'It compares each website and the panel with what Nginx answers.', 'One button switches; if anything differs or the switch is interrupted, Nginx is started again.'],
        'audience' => ['Applications that expect Apache', 'Teams used to its modules', 'Anyone who wants the option without risk'],
        'faq' => [['Do websites NimVor did not create keep working?', 'No: Apache\'s configuration is written only for the websites NimVor manages. The switch lists the others and asks for a confirmation first.'], ['Does it use the Apache that came with my system?', 'No. It runs a private instance of its own and leaves the distribution\'s Apache alone.'], ['What is different from Nginx?', 'A few answers differ and the page cache is not translated. The documentation lists them.']]],
    'tomcat' => [
        'steps' => ['Install Tomcat from Server, Web Server.', 'NimVor keeps its connectors on 127.0.0.1 only.', 'Nginx or Apache proxies your site to it.'],
        'audience' => ['Java servlet applications', 'Teams moving a Java site from another host'],
        'faq' => [['Is Tomcat reachable from the internet directly?', 'No. Its connectors are kept on 127.0.0.1 and NimVor warns if one listens on the network.'], ['Are my applications deleted if I remove it?', 'No. Removal keeps the web applications on disk.']]],
    'php' => [
        'steps' => ['Open PHP Manager and choose versions and extensions.', 'Review the whole change before it is applied.', 'PHP-FPM must start again, or the change is not kept.'],
        'audience' => ['Sites that need different PHP versions', 'Agencies running old and new applications side by side', 'Hosts selling a choice of PHP'],
        'faq' => [['Can two websites use different PHP versions?', 'Yes. Each website has its own PHP-FPM pool and version.'], ['Is the ionCube Loader supported?', 'Yes, as an extension of each version.'], ['Will an update break my site?', 'An update is only kept if PHP-FPM still starts afterwards.']]],
    'mysql' => [
        'steps' => ['Create a database and a user from the website\'s page or the Databases page.', 'Open it in phpMyAdmin or Adminer with one click.', 'Back it up on a schedule.'],
        'audience' => ['Most PHP applications', 'Hosting customers who manage their own data'],
        'faq' => [['Is MySQL or MariaDB used?', 'Whichever your operating system provides; NimVor manages both the same way.'], ['Can a customer reach another customer\'s data?', 'No. Databases and users are kept apart per customer.']]],
    'mariadb' => [
        'steps' => ['Install it from Components or with the setup profile.', 'Create databases and users per customer.', 'Browse them in phpMyAdmin or Adminer.'],
        'audience' => ['PHP applications such as WordPress', 'Hosts that want a MySQL-compatible server'],
        'faq' => [['Is it compatible with MySQL applications?', 'Yes, it is MySQL-compatible.'], ['Can I remove it again?', 'Yes, after a plan and a typed confirmation; databases stay on disk.']]],
    'postgresql' => [
        'steps' => ['Install it from Components.', 'Create databases and roles per customer.', 'Open them in Adminer, with a table browser and SQL editor.'],
        'audience' => ['Applications that need PostgreSQL', 'Analytics and data projects'],
        'faq' => [['Can I browse PostgreSQL in the panel?', 'Yes, with a table browser, an SQL editor with history and Adminer.'], ['Are backups included?', 'Yes, with schedules and retention.']]],
    'mongodb' => [
        'steps' => ['Install it from Components.', 'Create databases and users.', 'Browse collections in the panel.'],
        'audience' => ['Node.js applications', 'Document-oriented projects'],
        'faq' => [['Can I remove it?', 'Yes. A server that holds databases needs an accepted backup warning and a typed confirmation, and the data stays on disk.']]],
    'redis' => [
        'steps' => ['Install it from Components.', 'Give each site its own user.', 'Set the memory limit and browse keys in the panel.'],
        'audience' => ['WordPress and Laravel object caching', 'Queues and sessions'],
        'faq' => [['Can sites share data by accident?', 'Each site gets its own user, so keys are kept apart.']]],
    'memcached' => [
        'steps' => ['Install it from Components.', 'Point the application at it.', 'Watch its statistics in the panel.'],
        'audience' => ['Applications with a Memcached cache driver'],
        'faq' => [['Is it exposed to the network?', 'No more than you allow; check the Firewall page.']]],
    'nodejs' => [
        'steps' => ['Create a Node.js website or worker.', 'NimVor runs it as a service for the site\'s user.', 'The web server proxies your domain to it.'],
        'audience' => ['Node.js applications and workers', 'Developers who deploy from Git'],
        'faq' => [['Does it restart if it crashes?', 'Workers are run as managed services, so they are supervised.']]],
    'python' => [
        'steps' => ['Create a Python website.', 'Python applications from the installer get a virtual environment of their own.', 'The web server proxies the domain to the application.'],
        'audience' => ['Django and FastAPI projects', 'Python APIs'],
        'faq' => [['Can I install Django or FastAPI quickly?', 'Yes, the application installer offers both in a virtual environment.']]],
    'icecast' => [
        'steps' => ['Create a stream account and choose its server.', 'NimVor writes the configuration and the player.', 'Give the station its own domain and port.'],
        'audience' => ['Internet radio stations', 'Churches and community radio', 'Hosts selling streaming'],
        'faq' => [['Can customers control their own station?', 'Yes, within the permissions the plan gives them.'], ['Is there a player page?', 'Yes, a public player and an embeddable player code.']]],
    'shoutcast' => [
        'steps' => ['Create a stream account.', 'NimVor runs the SHOUTcast server for it.', 'Share the player with listeners.'],
        'audience' => ['Stations that use the SHOUTcast protocol'],
        'faq' => [['Is SHOUTcast included in NimVor?', 'NimVor manages the server where you install it; the software itself comes from its owner.']]],
    'firewall' => [
        'steps' => ['Review the rules and the ports your services need.', 'Turn the firewall on; SSH and the panel are opened first.', 'Confirm within the time limit or the change is undone.'],
        'audience' => ['Any server on the internet', 'Anyone afraid of locking themselves out'],
        'faq' => [['Can I lock myself out?', 'Every change rolls back unless you confirm it, and critical ports are checked first.'], ['UFW or firewalld?', 'NimVor uses UFW on Debian and Ubuntu and firewalld on the RHEL family.']]],
    'fail2ban' => [
        'steps' => ['Install it from Components.', 'NimVor enables jails for SSH, scanners and Nginx limits.', 'Offenders are banned for a time, repeat offenders for a week.'],
        'audience' => ['Servers with SSH exposed', 'Sites targeted by scanners'],
        'faq' => [['What triggers a ban?', 'Five failures in ten minutes, in the recommended setup; the ban lasts an hour.']]],
    'email' => [
        'steps' => ['Set up email for a domain; MX, SPF, DKIM and DMARC records are added.', 'Create mailboxes and aliases.', 'Mailbox owners use Roundcube or any mail program.'],
        'audience' => ['Small businesses with their own domain', 'Hosting providers'],
        'faq' => [['Does it need port 25?', 'Yes. Many providers block outgoing port 25; ask them to open it or relay through a smarthost.'], ['Is spoofing of my own domain blocked?', 'Yes, NimVor refuses forged mail claiming to come from your own domains.']]],
    'dns' => [
        'steps' => ['Create a zone for a domain.', 'Edit records; NimVor checks the zone before loading it.', 'Sign it with DNSSEC if you want.'],
        'audience' => ['Hosts running their own name servers', 'Domains that need one-click mail records'],
        'faq' => [['Which servers can it manage?', 'BIND, NSD, Knot DNS and PowerDNS, as authoritative servers.'], ['Is it a resolver?', 'No. It serves your zones only.']]],
    'letsencrypt' => [
        'steps' => ['Issue a certificate for a domain from its SSL page.', 'NimVor installs it and renews it on time.', 'Renewal reloads the web server that is running.'],
        'audience' => ['Every website that serves HTTPS'],
        'faq' => [['Do renewals still work if I switch to Apache?', 'Yes. Renewal reloads whichever web server is serving.'], ['Are wildcard certificates supported?', 'See the SSL page for the validation methods available on your server.']]],
    'git' => [
        'steps' => ['Connect a repository to a website.', 'Add the webhook to your Git host.', 'Every push deploys to the site.'],
        'audience' => ['Developers deploying from Git', 'Agencies with many client sites'],
        'faq' => [['What does a push do?', 'The webhook tells NimVor to deploy; you see each deployment in the panel.']]],
];

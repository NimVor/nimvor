<?php

return [
    [
        'id' => 'what-is-nimvor',
        'q' => 'What is NimVor?',
        'a' => <<<'MD'
A free, MIT-licensed control panel for Linux servers: websites, PHP, databases, email, DNS, backups, security and more, from one web page. The panel (PHP) never runs commands itself; it asks a small agent (Go) to carry out named actions.

It is built around one rule: a control panel has root-level consequences, so every privileged operation must be explicit, validated, audited and reversible.
MD,
        'related' => [['Features', '/features'], ['Get started', '/get-started']],
        'popular' => true,
        'keywords' => 'control panel hosting vps dedicated server open source',
        'check' => '',
    ],
    [
        'id' => 'is-it-free',
        'q' => 'Is it really free?',
        'a' => <<<'MD'
Yes. There are no licence fees, no paid tiers and no feature locks. The source is on GitHub under the MIT licence: [github.com/NimVor/nimvor](https://github.com/NimVor/nimvor).
MD,
        'related' => [['Source code', '/resources/community#source']],
        'popular' => true,
        'keywords' => 'price cost licence license mit open source',
        'check' => '',
    ],
    [
        'id' => 'panel-and-agent',
        'q' => 'What is the difference between the panel and the agent?',
        'a' => <<<'MD'
NimVor has two parts. The **panel** is the web application you sign in to (PHP with a SQLite database). The **agent** is a small Go service that runs on each managed server with the rights needed to change it.

The panel and the agent talk over an authenticated channel: a Unix socket on the same server (with a token and a check of the caller's user ID), or TLS 1.3 with a pinned certificate for a remote server. Together they are two systemd services on the server, `nimvor-panel` and `nimvor-agent`; a third unit, `nimvor-scheduler.timer`, runs the periodic jobs (monitoring samples, alerts and scheduled backups).
MD,
        'related' => [['Architecture', '/docs/architecture']],
        'keywords' => 'architecture nimvor-agent nimvor-panel socket token tls',
        'check' => '',
    ],
    [
        'id' => 'why-panel-never-runs-commands',
        'q' => 'Why does the panel never run commands?',
        'a' => <<<'MD'
Because a web application that can run shell commands is one bug away from owning the server. In NimVor the panel has no way to start a command at all. It can only ask the agent to run a **named action** (for example "create this website"), and the agent:

- accepts only actions it has registered, with arguments it validates;
- runs only an allowlist of programs with fixed argument shapes, never through a shell;
- confines every file path to what it is allowed to touch;
- keeps every action that changes something behind a write gate, which is off in the default install;
- validates a configuration (for example `nginx -t`) before reloading anything, keeps the previous version and rolls back on failure;
- keeps passwords, tokens and keys out of logs, responses and the audit record, and audits every privileged action.

A new capability in NimVor means a new named action, never a free-form command.
MD,
        'related' => [['Architecture', '/docs/architecture'], ['Security', '/docs/security']],
        'keywords' => 'shell root privilege escalation allowlist security model named actions write gate audit',
        'check' => '',
    ],
    [
        'id' => 'read-only-by-default',
        'q' => 'What is read-only by default?',
        'a' => <<<'MD'
The installer installs NimVor in read-only discovery mode unless you choose write mode (`--enable-writes`) or a server profile, which turns it on. In that mode the agent inventories the server (websites, PHP, certificates, databases, cron jobs, accounts, the firewall and sites made by other panels) and changes nothing, so it is safe to try next to an existing setup.

In write mode NimVor can manage websites, users, databases, certificates, the firewall and more, but it still only writes files it created and validates every change before applying it.
MD,
        'related' => [['Installation guide', '/docs/installation']],
        'keywords' => 'write mode discovery observe safe try allow_write_actions',
        'check' => '',
    ],
    [
        'id' => 'what-nimvor-manages',
        'q' => 'What does NimVor manage, and what does it leave alone?',
        'a' => <<<'MD'
It manages what it creates itself and what you hand to it. Files it writes are named `nimvor-*` or live in its own folders, so it can tell its own work from yours. It does not edit configuration it did not create, and it does not take over a website that already exists on the server until you import it (Websites, a discovered site, Import into NimVor); an import copies the files, switches Nginx in one validated reload, keeps the old configuration and can be undone.

Uninstalling NimVor also leaves what it created for you in place: websites, databases, certificates, mail and DNS keep running.
MD,
        'related' => [['Websites', '/features/websites'], ['Remove a service without losing data', '/resources/blog/remove-an-installed-service-without-losing-data']],
        'keywords' => 'discovery import existing websites take over other panel coexist nimvor-*',
        'check' => '',
    ],
    [
        'id' => 'scope-of-nimvor',
        'q' => 'What can NimVor do?',
        'a' => <<<'MD'
It is a hosting control panel for a VPS or dedicated server. The main areas are:

- websites with PHP versions per site, applications (WordPress and others), file manager, FTP and SFTP;
- MySQL or MariaDB, PostgreSQL, MongoDB, Redis and Memcached;
- email (Postfix, Dovecot, spam filtering, webmail) and authoritative DNS with DNSSEC;
- Let's Encrypt and custom certificates;
- encrypted backups with schedules and restore;
- the firewall, Fail2ban, ModSecurity, malware scans and other security tools;
- hosting plans with quotas, resellers and customers, and a REST API;
- server management: services, packages, cron jobs, monitoring and alerts, and several servers from one panel.

The [Features](/features) page lists everything in detail.
MD,
        'related' => [['Features', '/features']],
        'keywords' => 'features overview capabilities what does it do hosting panel scope',
        'check' => 'The list is a summary of the README feature table and the services/features guides; not every item was re-verified against the code.',
    ],
    [
        'id' => 'supported-architectures',
        'q' => 'Which processor architectures are supported?',
        'a' => <<<'MD'
x86_64 (also called amd64) and aarch64 (arm64). Release archives are published for both, and the installer builds or installs the agent for the machine it runs on. On any other architecture the installer warns that it is not tested.
MD,
        'related' => [['Installation guide', '/docs/installation']],
        'keywords' => 'arm raspberry pi amd64 arm64 x86 cpu',
        'check' => 'Release archive names (linux-amd64, linux-arm64) come from docs/installation; whether a given ARM board works was not verified.',
    ],
    [
        'id' => 'can-i-manage-several-servers',
        'q' => 'Can one panel manage more than one server?',
        'a' => <<<'MD'
Yes. Install the panel on one server, then install only the agent on each additional server (`--agent-only`, with `--remote-access` and `--allow-from` for the panel's address). The installer prints an address, a certificate pin and a token to enter under "All servers" in the panel. The panel refuses to send the token to a server whose key does not match the pin.
MD,
        'related' => [['Server management', '/features/server'], ['Installation guide', '/docs/installation']],
        'keywords' => 'multiple servers remote agent all servers agent-only remote-access',
        'check' => '',
    ],
];

# The security model

Read this page before you write a plugin, and before you install one.

## Plugins run inside the panel

A plugin is PHP code that the panel loads and runs **in its own process**, with the panel's rights. There is no sandbox.

An enabled plugin can therefore:

- read and change **everything in the panel's database**: users and their password hashes, API tokens, settings, backups' records, every other plugin's data;
- read the **agent's token** and call **any agent action** the panel can (see [the Agent API](agent-api.md)); if the agent is in write mode, that includes creating and deleting websites and changing services and the firewall;
- read any file the panel's account can read;
- make network requests from the server;
- do all this **without the permission system's involvement**.

> **Enabling a plugin means trusting its author with administrator-level access to the panel.** Roles and permissions decide who may open a plugin's *pages*. They do not limit what the plugin's *code* does.

Keep two ideas apart:

| | What it controls |
|---|---|
| **Plugin permissions** (`plugin.<name>.view`, …) | Which panel users may open the plugin's pages and press its buttons. |
| **The trust level of the plugin's PHP code** | What the plugin can do to the panel and the server. It is the panel's own level. |

## What NimVor does to protect you

| Protection | How |
|---|---|
| Not uploaded through the web | The panel has no upload for plugins. They arrive through the signed plugin store or by an administrator copying files as root. |
| Signed catalog | The store lists only plugins in a catalog signed by a key the server trusts. The secret key is kept offline by the maintainer and is never on the website. |
| Review | Every plugin in the store was read by a reviewer, with automatic checks that point at risky code (running commands, `eval`, network access, writes outside the plugin's folder, calls to the agent, database use). A review is a check, **not a guarantee**. |
| Integrity | The panel checks the file's checksum before and after download; the agent checks it again, unpacks only plain files and folders (no links, no hidden files, no `..`, size limits) and installs them root-owned, so the panel's account cannot change an installed plugin. |
| Files refused | A plugin with a symbolic link, or a file writable by group or others, is not loaded. |
| Off by default | An installed plugin does nothing until an administrator enables it. A licensed or paid plugin also stays off until authenticated. |
| Failures contained | A plugin that throws while loading is switched off for that request; a listener that throws is logged and ignored. |
| CSRF and permissions | Every plugin route is behind login, a permission and (for `POST`) a CSRF token, checked before your code runs. |
| Audit | Enabling, disabling, installing, removing and authenticating a plugin are written to the audit log. |
| No arbitrary commands | The documented agent API runs **named actions only**. A plugin cannot give the agent new actions or run a shell command through it. |

## What NimVor does not protect you from

- **A plugin that is malicious or careless.** It can steal tokens and password hashes, change data, or call destructive agent actions. Review is the only barrier.
- **Plugins reading each other's data** and settings.
- **PHP's own capabilities.** Your code is PHP: `exec()` and friends are not removed by NimVor. The statement that "plugins cannot execute arbitrary shell commands" is about the **agent API**, not about the PHP language: the store's automatic checks flag such calls for the reviewer, who asks why the plugin needs them.

## For administrators

- Install plugins from the store, or ones whose code you or someone you trust has read. Read what it asks for and who made it.
- Test new plugins on a copy of your setup first.
- Give a plugin's permissions only to the roles that need them. Leave them with administrators when in doubt.
- Disable and remove a plugin you do not use.

## For developers

- Be honest in the description about what the plugin reads, stores, and contacts.
- Ask for the least: do not call write actions you do not need, and do not read tables you do not need.
- Never store secrets in plain text without saying so; never log them. See [Settings](settings.md) and [Audit logging](audit.md).
- Escape output, use prepared statements and check input: [Best practices](best-practices.md).

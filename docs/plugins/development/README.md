# Plugin development guide

This guide is for PHP developers who want to build a plugin for the NimVor panel, test it, and publish it in the NimVor plugin store. It describes only what the source code of NimVor does today. Where something is **not** available, the page says so.

Every example in this guide is either a complete plugin you can copy from the repository (`plugins/example-status`, `plugins/example-backup-notifier`, `plugins/example-activity-log`, `plugins/example-licensed`) or a short fragment checked for syntax. The example plugins are installed, enabled and used in NimVor's own test suite, so they are known to work.

## What a plugin is

A NimVor plugin is a folder of PHP files that the panel loads **inside its own process**. It extends the panel; it is not a separate application.

A plugin can:

- add **pages** at `/plugins/<name>/…` that are drawn inside the panel's normal layout, with the panel's login, CSRF protection and permission checks;
- add **sidebar entries** (they are also found by the Ctrl+K search);
- declare its own **permissions**, which administrators assign to roles;
- **listen to panel events** such as a website being created or a backup failing;
- call the **agent's named actions** (`system.info`, …) exactly as the panel does;
- read and write the **panel database**, including tables of its own;
- keep **settings** and write **audit log** entries;
- ask the administrator to **authenticate** (for example with a licence key) before it can be switched on.

A plugin cannot:

- run shell commands, or give the agent new actions or new powers. The agent exposes named actions only, and a plugin can call only the ones that already exist;
- have its own administration URL or its own web server. Its pages live under the panel's address;
- be uploaded through the panel. It is installed from the plugin store, or by an administrator copying the files to the server as root;
- change how the panel itself works. Events are notifications: a listener cannot cancel or modify the operation that raised it.

> **Important.** An enabled plugin is PHP code running with the panel's rights. It can read the panel database and the agent token. NimVor's roles and permissions decide who may open a plugin's pages; they do **not** limit what the plugin's code can do. Read [the security model](security.md) before you write or install a plugin.

## Panel and agent

NimVor has two parts. The **panel** is a PHP web application that never runs shell commands. The **agent** is a separate Go program on the managed server that does the privileged work, and it exposes **named actions only** (no shell, no arbitrary files). A plugin lives in the panel, so it sees the world the way the panel does: through its database and through the agent's named actions. See [the Agent API](agent-api.md).

## Where to start

| If you want to… | Read |
|---|---|
| Build and test a first plugin in ten minutes | [Getting started](getting-started.md) |
| Understand the files and the lifecycle | [Architecture](architecture.md) |
| Know every `plugin.json` field | [The manifest](manifest.md) |
| Look up a method | [The PluginContext API](plugincontext.md) |
| Add pages | [Routes and pages](routes.md), [Views and UI](views.md), [Navigation](navigation.md) |
| Control access | [Permissions and roles](permissions.md) |
| React to the panel | [Events](events.md) |
| Talk to the server | [The Agent API](agent-api.md), [all agent actions](agent-actions.md) |
| Store data | [Database](database.md), [Settings](settings.md), [Audit logging](audit.md) |
| Sell or licence a plugin | [Authentication and licensing](licensing.md) |
| Copy complete plugins | [Complete examples](examples.md) |
| Ship it | [Packaging and publishing](publishing.md) |
| Quick lookup and the list of limits | [API reference](reference.md) |

The older, shorter page [Writing NimVor plugins](../README.md) stays as a quick overview and covers the plugin store from an administrator's point of view.

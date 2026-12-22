# Plugin architecture

## Where plugins live

On a server, plugins are installed in `/opt/nimvor/plugins/<name>/` (the panel's `plugins.path` setting; the installer uses this folder). One folder per plugin; the folder name is the plugin's name.

```
/opt/nimvor/plugins/my-plugin/
├── plugin.json        the manifest (required)
├── plugin.php         the code that registers pages, menu entries and listeners (required)
├── auth.php           the authentication function of a licensed plugin (only if plugin.json has "auth")
├── views/             the plugin's pages, one PHP file per page
│   ├── index.php
│   └── settings.php
└── …                  any other PHP files you load yourself
```

| File | Purpose |
|---|---|
| `plugin.json` | Name, title, version, permissions and store details. See [the manifest](manifest.md). |
| `plugin.php` | Must `return` a function that receives a [`PluginContext`](plugincontext.md). Everything the plugin adds goes through that object. |
| `auth.php` | Returns a function that checks the administrator's licence details. See [Authentication and licensing](licensing.md). |
| `views/<name>.php` | A page template rendered inside the panel layout with `$ctx->render('<name>', $data)`. See [Views and UI](views.md). |

There is no folder for static files (images, JavaScript, CSS) that the browser can fetch directly: the plugin folder is outside the web root. See [Views and UI](views.md) for what to use instead.

The files must not be writable by group or others and must not be symbolic links; the panel refuses to load a plugin that breaks either rule, and says which file.

## How the panel runs a plugin

1. The administrator enables the plugin on **Administration → Plugins**. Its permissions are registered and given to the administrator role.
2. On **every request** the panel builds its router, and at that moment it runs `plugin.php` of every enabled plugin. `plugin.php` therefore runs very often: it should only register things and must not do slow work.
3. The function you return is called with a `PluginContext`. You register routes, a menu entry and event listeners there.
4. When a request matches one of the plugin's routes, the panel has already checked the login, the CSRF token (for `POST`) and the route's permission, and then calls your handler.
5. If `plugin.php` throws, or does not return a function, the plugin's routes and menu entries are removed for that request, the error is shown on the Plugins page and logged, and the panel keeps working.

Plugins are loaded when the web router is built, and **from NimVor 2.49.0 also at the start of every scheduler pass** (`nimvor schedule:run`), so listeners hear the events the scheduler raises, such as `backup.completed` and `backup.failed`. In the scheduler there is no web page: the routes and menu entries a plugin adds go to a router nobody uses, and `plugin.php` runs once per pass. Other command-line jobs do not load plugins. On NimVor 2.48.x and older the scheduler did not load plugins at all. See [Events](events.md).

## The plugin lifecycle

| # | Stage | What happens |
|---|---|---|
| 1 | **Development** | You write the folder above and test it on your own NimVor installation. |
| 2 | **Packaging** | You pack the folder as `.tar.gz` (or `.zip`). See [Packaging and publishing](publishing.md). |
| 3 | **Submission** | You upload it at nimvor.com under **My plugins**, with an icon, screenshots and a "what is new" text. |
| 4 | **Review** | A reviewer reads the code. The site lists risky code patterns to help. |
| 5 | **Approval** | The reviewer approves it, or asks for changes. |
| 6 | **Signing** | The maintainer signs the catalog on their own computer. The secret key is never on the website. |
| 7 | **Publication** | The plugin appears on nimvor.com/plugins and in every panel's Plugin store. |
| 8 | **Installation** | An administrator presses **Install** in the store. The panel checks the signature and the checksum, and the agent unpacks the files as root-owned. The plugin is installed **switched off**. |
| 9 | **Activation** | The administrator enables it (a licensed plugin must be authenticated first). |
| 10 | **Execution** | From then on `plugin.php` runs inside the panel on every request. |

An update repeats stages 3 to 8. The store never replaces or removes a plugin that an administrator put on the server by hand.

## Panel functionality and agent functionality

| | Panel (your plugin runs here) | Agent |
|---|---|---|
| Language | PHP | Go |
| Runs as | the panel's account | root |
| Reaches | the panel database, settings, audit log, the agent through `$ctx->agent()` | the server: services, files, packages, websites |
| Extensible by plugins | **yes** | **no**: a plugin cannot add actions or run commands |

To do something on the server, a plugin calls an existing agent action. If no action does what you need, a plugin cannot do it: ask for a new action in the NimVor project.

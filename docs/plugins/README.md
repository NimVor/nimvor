# Writing NimVor plugins

A plugin adds pages, sidebar entries and event listeners to the panel. It
is PHP code that runs **inside the panel process**, so:

- plugins are installed on disk in `/opt/nimvor/plugins/<name>/`, either by
  an administrator as root, or from the [plugin store](#the-plugin-store),
  which only installs plugins from a catalog signed by a publisher the
  server trusts — they cannot be uploaded through the web interface;
- they run only after an administrator enables them under
  **Administration → Plugins**;
- files that are group- or world-writable, and symbolic links, are refused.

Plugins never get more power over the *server* than the panel has: they can
call the same named agent actions as the panel (see `agent/api/openapi.yaml`)
and nothing else. **Within the panel, however, an enabled plugin is fully
trusted:** it runs with the panel's rights, can read the panel database and
the agent token, and is not limited by roles and permissions. Treat enabling
a plugin like giving its author administrator access. Install only plugins
whose code you have reviewed.

## Layout

```
/opt/nimvor/plugins/my-plugin/
├── plugin.json      manifest
├── plugin.php       returns function (PluginContext $ctx): void
└── views/*.php      templates rendered inside the panel layout
```

`plugin.json`:

```json
{
  "name": "my-plugin",
  "title": "My plugin",
  "version": "1.0.0",
  "description": "What it does.",
  "author": "You",
  "license": "Apache-2.0",
  "permissions": {
    "plugin.my-plugin.view": "View my plugin"
  }
}
```

`name` must equal the folder name (2–40 lowercase letters, digits or
dashes). Permissions must be named `plugin.<name>.<something>`; they appear
in role management and are granted to administrators when the plugin is
enabled.

## The context

```php
return function (NimVor\Plugins\PluginContext $ctx): void {
    // A page at /plugins/my-plugin (GET or POST). Every route needs a
    // permission (the plugin's own or a core one) and gets the same
    // authentication and CSRF protection as core pages.
    $ctx->route('GET', '/', fn ($request) => $ctx->render('index', ['x' => 1]), 'plugin.my-plugin.view');

    // Sidebar entry under "Plugins".
    $ctx->nav('My plugin', 'puzzle', '/', 'plugin.my-plugin.view');

    // Events: website.created, website.updated, website.deleting,
    // website.deleted, backup.completed, backup.failed.
    $ctx->on('website.created', function (array $payload) use ($ctx): void { /* … */ });
};
```

| Method | Purpose |
|---|---|
| `route($method, $path, $handler, $permission)` | Register `GET`/`POST` `/plugins/<name><path>`; `$handler($request, ...$params)` returns a `Response` or HTML string. |
| `render($template, $data)` | Render `views/<template>.php` inside the layout (same helpers as core views: `e()`, `$this->csrfField()`, `$this->can()`, …). |
| `nav($label, $icon, $path, $permission)` | Sidebar entry ([Bootstrap Icons](https://icons.getbootstrap.com/) name). |
| `on($event, $listener)` | Event listener; exceptions are logged, never break the panel. |
| `agent()` | The agent client (`->call('system.info')`). |
| `db()` | The panel database connection. Create your own tables with a `plugin_<name>_` prefix. |
| `setting($key, $default)` / `setSetting($key, $value)` | Plugin-scoped settings. |
| `audit($action, $details)` | Write to the audit log as `plugin.<name>.<action>`. |

If `plugin.php` throws while loading, the plugin's routes are removed for
that request and the error is shown on the Plugins page; the panel keeps
working.

See `plugins/example-status` in the source tree for a complete example.

## The plugin store

**Administration → Plugins → Plugin store** lists plugins from a catalog and installs or updates one in
a click. Because a plugin is PHP that runs inside the panel with an administrator's power, the store
installs nothing that a trusted publisher has not signed:

1. The catalog is `catalog.json` with a detached Ed25519 signature `catalog.json.sig` (base64). The panel
   reads both from the catalog URL (default
   `https://nimvor.com/plugins/catalog.json`) and ignores the catalog unless the signature
   verifies with a **trusted key**: the project's key built into the panel (from 2.44.1, so the project's own catalog works on every install without setup), or a key (64 hex characters, one per line,
   `#` for comments) that root has put in `/etc/nimvor/plugin-keys`. **With no trusted key the store is closed**; the page says so (only when the built-in key has been removed and no other key is listed).
2. Each catalog entry names the plugin, its version, the GitHub address of its `.tar.gz`, its size and its SHA-256. An entry
   that is not HTTPS on `nimvor.com`, `github.com` or `*.githubusercontent.com`, or is malformed, is dropped.
3. The panel downloads the file, checks size and SHA-256, leaves it in a staging folder only it can write, and asks the
   agent (`plugins.install`, a write action) to install it. The agent checks the checksum again, unpacks only plain files and
   folders (no links, no hidden files, no `..` or absolute names, limits on size and number), checks that `plugin.json` names the
   plugin and has a version and that `plugin.php` exists, and moves it into place owned by root, so the panel account cannot
   change an installed plugin. A plugin put there by hand is never replaced or removed.
4. An installed plugin stays **off** until an administrator enables it, as for any plugin.

### The plugin store at nimvor.com

Developers submit a plugin (a `.tar.gz`) at nimvor.com under **My plugins**. The site checks the archive (size, names, no
links, a valid `plugin.json`) and lists the risky code patterns it finds; a maintainer reads the code and approves or rejects it.
Approval alone publishes nothing: the catalog only changes when the maintainer runs the offline signer on their own computer:

```bash
PLUGIN_SIGNER_TOKEN=<token set on the site> php scripts/plugin-catalog.php sync "/path/to/nimvor-plugins.secret"
```

`sync` downloads the approved list and each archive, checks size and SHA-256, shows every plugin (title, licence, file list)
and signs only after you type `yes`. The secret key never reaches the website, which stores only the signed result and
refuses a catalog whose signature or entries do not match an approved submission.

### Publishing a catalog by hand

```bash
php scripts/plugin-catalog.php keygen mycatalog                    # mycatalog.secret (keep private) and the public key
php scripts/plugin-catalog.php add catalog.json my-plugin-1.0.0.tar.gz \
    https://github.com/me/plugins/releases/download/my-plugin-1.0.0/my-plugin-1.0.0.tar.gz --min-nimvor=2.43.0
php scripts/plugin-catalog.php sign catalog.json mycatalog.secret   # writes catalog.json.sig
php scripts/plugin-catalog.php verify catalog.json <public key>
```

Publish `catalog.json` and `catalog.json.sig` next to each other, and add the public key to `/etc/nimvor/plugin-keys` on every
server that should trust the catalog. Anyone who holds the secret key can publish code that those servers will accept: guard it
like a root password.

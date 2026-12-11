# Writing NimVor plugins

> The complete developer guide, with every API, the events, four full examples and the known limits, is in [Plugin development](development/README.md). This page is the short version.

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

    // Events: website.created, website.updated, website.moved,
    // website.deleting, website.deleted, backup.completed, backup.failed.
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

## Store details, prices and authentication

A plugin tells the store more about itself in `plugin.json`. All of these are optional:

```json
{
  "category": "monitoring",
  "tags": ["uptime", "alerts"],
  "price_usd": 29,
  "auth": {
    "fields": [
      {"name": "license_key", "label": "Licence key", "type": "password", "required": true, "help": "From your purchase email."},
      {"name": "email", "label": "Account email", "type": "email", "required": false}
    ]
  }
}
```

- `category` is one of `monitoring`, `security`, `backup`, `performance`, `integration`, `developer`, `utility`, `other`. `tags`: at most five words of 2 to 20 lowercase letters, digits or dashes.
- `price_usd` is shown on the plugin's card and in its details in US dollars. It is `0` (free) or a price from 0.50 to 999.99 with at most two decimals. NimVor does not take payments: the developer sells the licence on their own site, and the plugin checks it (below).
- `auth` declares the inputs of an **authentication form** (at most six; `type` is `text`, `password`, `email` or `number`). A paid plugin must have one. A free plugin may have one too, for a licence from the developer's own site.

When a plugin has an `auth` form, the archive must contain **`auth.php`**, which returns the function that checks it:

```php
<?php
return static function (array $values): bool|string {
    // $values holds exactly the declared inputs, e.g. ['license_key' => '…', 'email' => '…'].
    $ok = my_licence_server_accepts($values['license_key']);   // curl to your own server, for example
    return $ok ? true : 'That licence key is not valid.';
};
```

Return `true` to accept, or a short message (shown to the administrator) to refuse. Give any network call a short timeout (a few seconds): the administrator waits for the answer. NimVor builds the form from the declared inputs, checks type and length, passes **only** the declared values to the function and does not keep them. A paid or licensed plugin **cannot be enabled** until its function has accepted the form; after that the plugin stays authenticated until it is removed, so updating does not ask again. Wrong attempts are limited (eight per ten minutes). `plugins/example-licensed` is a complete example (its demo key is `NIMVOR-DEMO`).

`auth.php` runs inside the panel with the administrator's rights, like `plugin.php`, when the administrator presses **Authenticate**, so a reviewer reads it as carefully as the rest of the code.

## The plugin store

**Administration → Plugins → Plugin store** lists plugins from a catalog and installs or updates one in
a click. Search is at the top, with filters (category, free or paid, installed, update available) and sorting (recently updated, name,
price). Every plugin is a card with its icon, a green **Installed** ribbon when it is on this server, its price in US dollars and an
**Update** marker when the catalog has a newer version. Hovering a card shows **View details**: a window with the plugin's screenshots (a
slider that moves by itself), description, what is new, category, tags, licence, size, the NimVor version it needs and its checksum, and at
the bottom **Install** (or **Update**, and **Uninstall** for a plugin the store installed). A paid plugin is installed switched off; its
window then shows the authentication form (see above). Screenshots and icons are loaded from nimvor.com by your browser on this page only. Because a plugin is PHP that runs inside the panel with an administrator's power, the store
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

### Publishing a plugin in the store (for developers)

1. Pack the plugin's folder: `tar czf my-plugin-1.0.0.tar.gz my-plugin`, or `zip -r my-plugin-1.0.0.zip my-plugin` (a plain `.tar` also works; `.tar.xz` is not accepted: the store cannot unpack it. A zip is converted to a `.tar.gz` and checked entry by entry: no links, devices, encryption, `..` or absolute paths, and it must unpack to the sizes it declares) (see [Layout](#layout); `plugin.json` needs `name`,
   `title`, `version`, `license`, `description` and `author`; the archive is at most 5 MB, 20 MB unpacked, 500 files).
2. Sign in at nimvor.com, open **Account → My plugins → Submit a plugin** and upload it. You can add:
   - an **icon** (square PNG, JPEG or WebP, 64 to 512 pixels, at most 150 KB),
   - up to four **screenshots** (400x250 to 3000x3000 pixels, at most 1 MB each) of the plugin in a real panel,
   - a **what is new** text (at most 2000 characters; required whenever you submit a newer version of a plugin),
   - a link to the code (https) and the lowest NimVor version it needs.
3. The site checks the archive with the same rules the agent applies when it installs (plain files and folders only, no links, hidden
   or `..` names, size limits, a valid `plugin.json` and `plugin.php`) and lists risky code patterns for the reviewer (running
   commands, `eval`, network access, writes outside its own folder, calls to the agent).
4. A reviewer reads the code and approves or rejects it with a note. You see the result under **My plugins**. A plugin name belongs
   to the developer who first submitted it; each new version must be higher than the last one submitted.
5. Approval alone publishes nothing. The maintainer then signs the catalog (below), and from then on the plugin, its icon, its
   screenshots and its text are public on nimvor.com/plugins and the plugin is offered in every panel's **Plugin store**.

### Signing the catalog (for the maintainer)

The secret signing key stays on the maintainer's own computer. The **NimVor plugin signer** is a small program for that computer
(Linux, macOS, Windows; it needs nothing installed). It opens a page **on your own computer** (`127.0.0.1`, protected by a one-time
code printed in the terminal), where you enter:

- the site (`https://nimvor.com`),
- the signer token (`PLUGIN_SIGNER_TOKEN` of the site: at least 32 random characters; it is kept in memory only),
- the path of the secret key file (remembered for next time; the key itself is read when you sign and never leaves the computer).

**Load approved plugins** downloads every approved archive and checks its size, its SHA-256 and the `plugin.json` inside against
what the reviewers approved; if anything differs, nothing can be signed. Each plugin is shown with its title, version, licence,
author, checksum, file list and what is new; **Save this archive to read its code** gives you the verified file. When you type
`yes` and press **Sign and publish**, the catalog is signed on your computer and only the signature goes to the site, which
accepts it only if the signature verifies with the project's public key and every entry is exactly an approved archive.

Build it with `make signer` (files appear in `dist/signer/`), or run it from source with `cd tools/plugin-signer && go run .`.
Use `-no-browser` to only print the address.

The same can be done on the command line (needs PHP with sodium):

```bash
PLUGIN_SIGNER_TOKEN=<token set on the site> php scripts/plugin-catalog.php sync "/path/to/nimvor-plugins.secret"
```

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

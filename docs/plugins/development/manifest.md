# The plugin manifest (`plugin.json`)

`plugin.json` sits at the top of the plugin folder. It tells the panel who the plugin is, which permissions it defines, and, for the plugin store, how to present and sell it.

```json
{
  "name": "my-plugin",
  "title": "My Plugin",
  "version": "1.0.0",
  "description": "Example NimVor plugin.",
  "author": "Developer Name",
  "license": "MIT",
  "permissions": {
    "plugin.my-plugin.view": "View plugin",
    "plugin.my-plugin.edit": "Edit plugin settings"
  }
}
```

## Fields

| Field | Required | Type | Rules |
|---|---|---|---|
| `name` | **yes** | string | 2 to 40 characters: lowercase letters, digits and dashes, starting with a letter (`^[a-z][a-z0-9-]{1,39}$`). **Must equal the folder name.** It is the plugin's identity: it is part of the URL (`/plugins/<name>`), the permission names, the audit actions and the settings keys. A name belongs to the developer who first submits it to the store. |
| `title` | **yes** | string | The name people read. The store shows at most 80 characters. |
| `version` | **yes** | string | The panel accepts any non-empty text; **the plugin store requires `X.Y.Z`** (for example `1.0.3`), and each submitted version must be higher than the previous one. |
| `description` | no (store: shown) | string | One or two sentences; the store shows at most 400 characters. Say honestly what the plugin does and what it contacts. |
| `author` | no | string | Shown in the store (at most 80 characters). |
| `license` | no for the panel, **required by the store** | string | An SPDX-style name such as `MIT` or `Apache-2.0` (at most 40 characters). |
| `permissions` | no | object | `{"<permission name>": "<label>"}`. See below. |
| `category` | no | string | One of `monitoring`, `security`, `backup`, `performance`, `integration`, `developer`, `utility`, `other`. The store refuses another value. |
| `tags` | no | list of strings | At most five, each 2 to 20 characters of lowercase letters, digits and dashes. |
| `price_usd` | no | number | `0` (free, the default) or a price from `0.50` to `999.99` with at most two decimals, in US dollars. A paid plugin must also have `auth` and an `auth.php`. NimVor does not take payments: see [Authentication and licensing](licensing.md). |
| `auth` | no | object | `{"fields": [ … ]}`: the form an administrator fills in before the plugin can be enabled. See [Authentication and licensing](licensing.md). |

The minimum NimVor version a plugin needs (`min_nimvor`) is **not** a `plugin.json` field: it is entered on the store's submission form.

Fields that the panel does not know are ignored.

## Permissions

```json
"permissions": {
  "plugin.my-plugin.view": "View plugin",
  "plugin.my-plugin.edit": "Edit plugin settings"
}
```

- A permission's name must start with `plugin.<name>.` and may contain only lowercase letters, digits, dots and dashes (at most 80 characters in all).
- The text on the right is the label shown in role management.
- Every route and menu entry of the plugin must name a permission: one of these, or one of the panel's own (`dashboard.view`, `websites.manage`, …, see [Permissions and roles](permissions.md)).

## `auth` fields

```json
"auth": {
  "fields": [
    {"name": "license_key", "label": "Licence key", "type": "password", "required": true, "help": "From your purchase email."},
    {"name": "email", "label": "Account email", "type": "email", "required": false}
  ]
}
```

| Key | Rules |
|---|---|
| `name` | `^[a-z][a-z0-9_]{1,30}$`, unique in the form. It is the key in the array that your `auth.php` receives. |
| `label` | The text above the input (at most 40 characters). |
| `type` | `text`, `password`, `email` or `number`. The panel checks the type (a valid address, a number). |
| `required` | `true` unless you write `false`. |
| `help` | A hint under the input (at most 200 characters). |

At most six inputs. An input that does not follow these rules is dropped by the panel, and the store refuses a plugin that has one.

## What validates the manifest

| Where | What it checks |
|---|---|
| The panel, when it lists and enables a plugin | `name`, `title`, `version` are non-empty text; `name` equals the folder name; permission names follow the rule above; `plugin.php` exists; no symbolic links; no file writable by group or others. Any problem is shown under the plugin and it cannot be enabled. |
| The plugin store site, when you submit | Everything above, plus: `version` is `X.Y.Z` and higher than your last one; a `license`; `category`, `tags`, `price_usd` and `auth` as described; for a plugin with `auth` or a price, an `auth.php`; at most 500 files and 20 MB unpacked; no hidden files, links, `..` or absolute paths. |

## Versioning

Raise `version` for every submission. Updates keep the plugin's settings, database tables and (for an authenticated plugin) its authentication; they replace the files.

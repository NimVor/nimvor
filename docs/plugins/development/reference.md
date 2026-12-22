# API reference

A one-page summary of everything a plugin can use, followed by the **limits**. Details and examples are on the page named in each row.

## `PluginContext`

| Member | Signature | Page |
|---|---|---|
| `$ctx->name` | `public readonly string` | [PluginContext](plugincontext.md) |
| `route` | `route(string $method, string $path, \Closure $handler, string $permission): string` | [Routes](routes.md) |
| `render` | `render(string $template, array $data = [], int $status = 200): NimVor\Http\Response` | [Views](views.md) |
| `nav` | `nav(string $label, string $icon, string $path, string $permission): void` | [Navigation](navigation.md) |
| `on` | `on(string $event, \Closure $listener): void` | [Events](events.md) |
| `agent` | `agent(): NimVor\Agent\AgentClient` | [Agent API](agent-api.md) |
| `db` | `db(): NimVor\Database\Connection` | [Database](database.md) |
| `setting` | `setting(string $key, ?string $default = null): ?string` | [Settings](settings.md) |
| `setSetting` | `setSetting(string $key, string $value): void` | [Settings](settings.md) |
| `audit` | `audit(string $action, array $details = []): void` | [Audit logging](audit.md) |

## Agent client (`$ctx->agent()`)

| Member | Signature |
|---|---|
| `call` | `call(string $action, array $params = [], ?int $timeoutSeconds = null): mixed` |
| `health` | `health(): array` |

Errors: `NimVor\Agent\AgentException` (`getMessage()`, `errorCode()`, `details()`, `reason()`, `remedy()`). All actions: [Agent actions](agent-actions.md).

## Database connection (`$ctx->db()`)

`run`, `fetch`, `fetchAll`, `scalar`, `lastInsertId`, `transaction`, `pdo`. See [Database](database.md).

## Request and response

| `NimVor\Http\Request` | `string`, `input`, `all`, `query`, `queryAll`, `method`, `path`, `header`, `attribute('user')`, `ip` |
|---|---|
| **`NimVor\Http\Response`** | `Response::html($body, $status)`, `Response::json($data, $status)`, `Response::redirect($path)`, `->withHeader($name, $value)`, `->status()`, `->body()` |

## View helpers

`e()`, `format_bytes()`, `format_duration()`, `time_ago()`, `$this->csrfField()`, `$this->csrfToken()`, `$this->can()`, `$this->statusBadge()`, `$this->hint()`, `$this->asset()`, `$this->url()`, `$this->start()` / `$this->end()` with the sections `title`, `subtitle`, `actions`, `scripts`. See [Views](views.md).

## Events

| Event | Payload | Page |
|---|---|---|
| `website.created` | `['website' => array]` | [Events](events.md) |
| `website.updated` | `['website' => array]` | |
| `website.moved` | `['website' => array]` | |
| `website.deleting` (before) | `['website' => array]` | |
| `website.deleted` | `['website' => array]` (as it was) | |
| `backup.completed` | `['backup' => array]` (after the result was saved; before it on 2.48.x and older) | |
| `backup.failed` | `['backup' => array]` (after the result was saved; before it on 2.48.x and older) | |

## `plugin.json` fields

`name`, `title`, `version`, `description`, `author`, `license`, `permissions`, `category`, `tags`, `price_usd`, `auth`. See [the manifest](manifest.md).

## Files

`plugin.json`, `plugin.php`, `auth.php` (when `auth` is declared), `views/<template>.php`. See [Architecture](architecture.md).

## Limits and things that are not available

These are not implemented in NimVor today. The guide never describes them as available.

**Loading and events**

- Plugins are loaded when the panel handles a web request and, from NimVor 2.49.0, at the start of every scheduler pass, so `backup.completed` and `backup.failed` reach listeners whichever process notices the result. **Other command-line jobs do not load plugins.** On 2.48.x and older the scheduler loaded none.
- The `backup.*` payload is the row after the result was saved from NimVor 2.49.0 (error text and final size included). On 2.48.x and older it was the row from before: read the row again if you support those versions.
- `database.created` and `deploy.completed` are named in a comment in the panel's source, but nothing raises them.
- No events for logins, users, SSL, DNS, email, cron, packages or plugin installation, and no way for a plugin to raise events for other plugins.
- Listeners cannot cancel or alter what raised the event.

**Pages and interface**

- Routes are `GET` and `POST` only, under `/plugins/<name>/`, with paths of `a-z 0-9 / { } _ -`.
- No hook to add something to a core page, the dashboard, the top bar or another plugin's page; only the sidebar group **Plugins**.
- No supported way to ship a plugin's own JavaScript, CSS or images (the plugin folder is not served, and the content policy forbids inline script and style).
- A plugin cannot add REST API endpoints (`/api/v1/...`); its routes are panel pages with a session and CSRF.

**Permissions**

- No `$ctx->can()` for use inside a handler: check permissions on the route, and use `$this->can()` in views.
- Disabling a plugin deletes its permissions and every role's grant of them.

**Data**

- No migration system and no install, enable, disable or uninstall hooks. Create tables lazily; data stays after removal.
- Settings are text, in plain text, with no secret store.
- A plugin cannot run work on a schedule (no cron or timer hook of its own).

**Agent**

- No new agent actions, no shell commands, no direct file access through the agent from a plugin.
- The agent's description file lists action names and whether they write, but **not their parameters or answers**; those are in the agent's source.

**Authentication**

- `auth.php` receives only the declared values: no `PluginContext`, no settings, no database.
- Authentication happens once; NimVor does not recheck a licence later. Updates do not ask again; removal forgets it.
- NimVor processes no payments.

**Archives**

- `.tar.xz` is not accepted; `.tar.gz`, `.zip` and plain `.tar` are.

# The PluginContext API

`plugin.php` returns a function. The panel calls it with one argument, a `NimVor\Plugins\PluginContext`. Everything a plugin adds goes through that object.

```php
<?php

declare(strict_types=1);

use NimVor\Plugins\PluginContext;

return function (PluginContext $ctx): void {
    // register routes, a menu entry and listeners here
};
```

The function must be a `Closure`. If `plugin.php` returns anything else, the plugin fails to load and the Plugins page says "plugin.php must return a function(PluginContext $ctx)".

These are all the public members of `PluginContext`. Nothing else is available to a plugin.

| Member | Signature | Page |
|---|---|---|
| `$ctx->name` | `public readonly string` | below |
| `route()` | `route(string $method, string $path, \Closure $handler, string $permission): string` | [Routes and pages](routes.md) |
| `render()` | `render(string $template, array $data = [], int $status = 200): Response` | [Views and UI](views.md) |
| `nav()` | `nav(string $label, string $icon, string $path, string $permission): void` | [Navigation](navigation.md) |
| `on()` | `on(string $event, \Closure $listener): void` | [Events](events.md) |
| `agent()` | `agent(): AgentClient` | [The Agent API](agent-api.md) |
| `db()` | `db(): Connection` | [Database](database.md) |
| `setting()` | `setting(string $key, ?string $default = null): ?string` | [Settings](settings.md) |
| `setSetting()` | `setSetting(string $key, string $value): void` | [Settings](settings.md) |
| `audit()` | `audit(string $action, array $details = []): void` | [Audit logging](audit.md) |

`rollback()` also exists but is internal (the panel uses it to undo a plugin that failed to load). Do not call it.

## `$ctx->name`

The plugin's name (from `plugin.json`). Use it instead of repeating the name in strings.

```php
$base = '/plugins/' . $ctx->name;
```

## `route()`

Registers a page or an action. Full details in [Routes and pages](routes.md).

| | |
|---|---|
| Parameters | `$method` `GET` or `POST` (any other value throws `InvalidArgumentException`). `$path` starts with `/` and uses only `a-z 0-9 / { } _ -`, no `..`. `$handler` a `Closure`. `$permission` a permission of the plugin or a core one, otherwise `InvalidArgumentException`. |
| Returns | The route's internal name, `plugin.<name>.<number>`. You rarely need it. |
| Security | The route requires a logged-in user holding `$permission`; `POST` requires a valid CSRF token. |

```php
$ctx->route('GET', '/', fn ($request) => $ctx->render('index'), 'plugin.my-plugin.view');
```

Common mistakes: a path with a dot (`/export.csv`) or an upper-case letter (rejected); a permission that is not declared in `plugin.json` (rejected: "declare it in plugin.json"); registering two routes with the same method and path (the first one wins).

## `render()`

Renders `views/<template>.php` of the plugin inside the panel layout and returns a `Response`.

| | |
|---|---|
| Parameters | `$template` lowercase letters, digits, `_` and `-` only (no path, no extension). `$data` variables made available to the view (`['events' => $rows]` gives `$events`). `$status` the HTTP status, 200 by default (use 422 for a form with errors). |
| Returns | `NimVor\Http\Response` (HTML). |
| Throws | `InvalidArgumentException` for a bad template name; `RuntimeException` if the file does not exist. |

```php
return $ctx->render('settings', ['url' => $url, 'error' => 'Not valid'], 422);
```

A variable `$plugin` (the plugin's name) is always added to `$data`.

## `nav()`

Adds an entry under **Plugins** in the sidebar. Details in [Navigation](navigation.md).

```php
$ctx->nav('Backup history', 'archive', '/', 'plugin.my-plugin.view');
```

## `on()`

Listens to a panel event. The listener receives the event's payload array. Details and the list of events in [Events](events.md).

```php
$ctx->on('website.created', function (array $payload) use ($ctx): void {
    $ctx->audit('seen', ['domain' => $payload['website']['domain'] ?? '']);
});
```

## `agent()`

Returns the panel's agent client. `->call($name, $params)` runs a named agent action and returns its data. Details in [The Agent API](agent-api.md).

```php
$info = $ctx->agent()->call('system.info');
```

## `db()`

Returns the panel's database connection (SQLite). Details in [Database](database.md).

```php
$rows = $ctx->db()->fetchAll('SELECT id, domain FROM websites ORDER BY domain');
```

## `setting()` and `setSetting()`

Plugin-scoped text settings. Details in [Settings](settings.md).

```php
$url = $ctx->setting('api_url', 'https://example.com');   // null only if you pass no default and nothing is saved
$ctx->setSetting('api_url', 'https://new.example.com');   // key: a-z 0-9 _ . -, at most 60 characters
```

## `audit()`

Writes an entry to the panel's audit log as `plugin.<name>.<action>`. Details in [Audit logging](audit.md).

```php
$ctx->audit('settings.update', ['field' => 'api_url']);
```

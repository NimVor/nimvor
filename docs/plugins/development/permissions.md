# Permissions and roles

## Naming

A plugin's permissions are named

```
plugin.<plugin-name>.<permission>
```

and declared in `plugin.json`:

```json
"permissions": {
  "plugin.my-plugin.view": "View the plugin's pages",
  "plugin.my-plugin.edit": "Change the plugin's settings",
  "plugin.my-plugin.export": "Download reports"
}
```

The last part may contain lowercase letters, digits, dots and dashes (80 characters in all). Use a small set that matches what people do: `view`, `edit` and, if useful, one per sensitive action.

## What the panel does with them

- **When the plugin is enabled** the permissions are registered (the label appears in **Roles**, grouped as "Plugin: my-plugin") and **granted to the administrator role**. No other role gets them automatically.
- **Roles.** An administrator gives them to other roles on the Roles page, like any permission.
- **When the plugin is disabled** its permission entries are deleted, **together with every role's grant of them**. Enabling the plugin again grants them to the administrator role only; other roles have to be given them again.

## The panel's own permissions

A route or a menu entry may also use one of the panel's permissions instead of its own, for example a page that only needs a user to see websites:

| | |
|---|---|
| Overview | `dashboard.view`, `monitoring.view`, `notifications.view` |
| Websites and hosting | `websites.view`, `websites.manage`, `php.view`, `php.manage`, `databases.view`, `databases.manage`, `ssl.view`, `ssl.manage`, `files.manage`, `logs.view`, `cron.view`, `cron.manage`, `workers.manage`, `deploy.manage`, `redis.manage`, `ftp.manage`, `dns.manage`, `mail.manage`, `backups.view`, `backups.manage`, `apps.install`, `streaming.manage`, `radio.use` |
| Server | `server.view`, `server.manage`, `services.view`, `services.manage`, `system_users.view`, `packages.manage`, `servers.manage`, `mongo.view`, `mongo.manage`, `postgres.manage`, `security.view`, `security.manage`, `discovery.run`, `import.run` |
| Administration | `users.view`, `users.manage`, `roles.manage`, `plans.manage`, `settings.view`, `settings.manage`, `audit.view`, `api.tokens`, `plugins.manage` |

These are the names in `NimVor\Security\Permissions::all()` today. Prefer your own permissions: a plugin that reuses `websites.manage` changes who can use the plugin whenever the panel's roles change.

## Checking permissions

**In a route.** The permission argument of `route()` is the check. For different rights on different actions, register separate routes:

```php
$ctx->route('GET',  '/',      $list,   'plugin.my-plugin.view');
$ctx->route('POST', '/clear', $clear,  'plugin.my-plugin.edit');   // a viewer gets 403
```

**In a view.** Use `$this->can()` to show or hide parts of the page:

```php
<?php if ($this->can('plugin.my-plugin.edit')): ?>
    <a class="btn btn-sm btn-outline-secondary" href="/plugins/my-plugin/settings">Settings</a>
<?php endif; ?>
```

`can()` returns whether the signed-in user holds the permission. It is for what to *show*; the route check is what *protects*.

**In a handler.** There is no `$ctx->can()` helper. Do not look for a role by name inside a handler to decide access; register another route with the right permission. The user is available as `$request->attribute('user')` (with `role_name`, `role_scope`) when you need to know who is asking.

## Security considerations

- **Permissions are about the panel's users, not about the plugin's code.** They decide who may open a page. Once enabled, the plugin's PHP runs with the panel's rights whatever the permissions say. See [the security model](security.md).
- **Scope.** The panel has hosting customers and resellers whose roles only see their own websites. A plugin page is not scoped automatically. If you give a customer role a plugin permission, the page must itself show only that customer's data (for example by filtering on `$request->attribute('user')['id']`). The safe default is to leave the permissions with administrators.
- **Check on the server.** Hiding a button is not access control; every `POST` route needs its own permission.

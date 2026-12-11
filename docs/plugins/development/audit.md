# Audit logging

The panel keeps an audit log of important actions (**Administration → Audit log**). A plugin adds its own entries with `$ctx->audit()`.

```php
$ctx->audit('settings.update', ['setting' => 'api_url']);
```

`audit(string $action, array $details = []): void`

## What is written

| Field | Value |
|---|---|
| action | `plugin.<plugin-name>.<action>`: with the example above, `plugin.my-plugin.settings.update`. |
| target | type `plugin`, id the plugin's name |
| result | `success` |
| who and where | the signed-in user, the client address and the browser, as for any panel action. Entries made while no user is signed in (a listener running for the scheduler, for example) have no user. |
| details | your array, stored as JSON. |

Keys whose names suggest a secret (`password`, `secret`, `token`, `api_key`, `authorization`, `cookie`, `private key`, `credential`) are **replaced with `[REDACTED]`** automatically, in your array and in nested arrays. Do not rely on that alone: do not put secrets in the details at all.

## Naming

Use short, lowercase actions with a verb: `settings.update`, `history.clear`, `license.activate`, `report.download`, `note.delete`. The dot groups them.

## What to log

Log what an administrator would want to know afterwards:

```php
// A configuration change (say which field, not the value, if it may be secret)
$ctx->audit('settings.update', ['field' => 'webhook']);

// A destructive operation, with the size of what was removed
$ctx->audit('history.clear', ['rows' => $rows]);

// A licence activation (never the licence key itself)
$ctx->audit('license.activate', ['licensee' => $licensee]);

// An important operation the plugin performed on the server
$ctx->audit('cache.purge', ['domain' => $domain]);
```

Do not log every page view; it fills the log and hides what matters.

A **failed** attempt cannot be recorded with `audit()`: it always records success. Log the failure under its own action name if you need it (`license.refused`).

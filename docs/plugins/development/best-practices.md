# Best practices

## Code

- Write modern PHP: `declare(strict_types=1);`, type declarations, `final` where you can, short functions. Follow **PSR-12** formatting, as the panel does.
- Keep `plugin.php` small. It runs on **every request** while the plugin is enabled: register routes and listeners there and nothing else. No network calls, no heavy file reads, no database work (except creating a table lazily when first needed).
- Put your logic in functions or classes in other files and `require` them from `plugin.php` **inside** the returned function, or only in the routes that need them. Use your own namespace; do not declare global functions with generic names (another plugin may do the same, and PHP stops with a fatal error on a redeclared function).
- Use no unnecessary dependencies. A plugin has no Composer step on install: if you need a library, include its files in the package and check its licence. The smaller the package, the faster the review.

## Input and output

- **Validate every input** (`$request->string()`, `->query()`): length, type, allowed values. The panel validates nothing for you. Return the form again with status 422 and a message.
- **Escape every output** with `e()`.
- **Use prepared statements** (`?` placeholders) for every value in SQL. Never build SQL from request data.
- **Use `POST` for anything that changes data**, with `<?= $this->csrfField() ?>` in the form. Use `GET` only to read.
- **Check permissions on the route**, with a permission as specific as the action (separate `view` and `edit`). Hiding a button is not enough.
- **Cast route parameters**: `{id}` arrives as a string; use `(int) $id` and look the record up, handling "not found".
- **Redirect after a successful `POST`** (`Response::redirect(...)`) so a refresh does not repeat the action.

## Secrets and credentials

- Prefer not to store credentials. If you must, store the least you can, validate before saving, never log them, and never show them again in full.
- Settings and your tables are not encrypted. See [Settings](settings.md).
- A webhook address often contains a secret: do not write it to the audit log.

## Events and performance

- Listeners run in the request that raised the event: keep them to a few milliseconds. Give every outgoing HTTP request a **short timeout** (a few seconds) and a restricted protocol (`CURLOPT_PROTOCOLS => CURLPROTO_HTTPS`).
- A listener must never assume the payload is complete: use `$payload['website']['domain'] ?? ''`.
- Read the settings you need once per request, not in a loop.
- Do not hold long database transactions.

## Errors

- Catch `NimVor\Agent\AgentException` around every agent call and show `getMessage()`; the agent can be down or in read-only mode.
- Let unexpected exceptions through: the panel shows its error page and logs them. Do not hide them with an empty `catch`.
- Log what matters to an administrator with `$ctx->audit()` ([Audit logging](audit.md)).

## Database

- Name tables `plugin_<name>_<what>` (dashes as underscores). Never change tables you did not create.
- Create tables with `CREATE TABLE IF NOT EXISTS` and change them with idempotent steps ([Database](database.md)).
- Keep tables small or prune them: delete old rows when you record history (for example keep the newest 1000).

## Compatibility and versions

- Use semantic versions (`1.4.2`) and raise `version` for every release.
- Write the lowest NimVor version you tested on in the store's **Needs NimVor** field. The panel refuses to install the plugin on an older one.
- Use only the APIs in this guide. Anything else in the panel's source (internal classes, table layouts, container services) can change in any release.
- Keep old data working: a new version must read what the previous one wrote.

## Avoiding conflicts

- Your name is your namespace: plugin name, route paths, permission names, setting keys and table names all start from it.
- Do not use another plugin's tables, settings or permissions.
- Do not declare global functions or constants; do not change PHP settings (`ini_set`, `error_reporting`, `set_time_limit`) globally, because that affects the whole panel request.

## Before you publish

- Run it with an administrator and with a user who has only your `view` permission: the second must not reach `POST` routes.
- Run it with the agent in read-only mode.
- Run it with empty tables and with nothing configured.
- Look at the panel log for warnings (`Undefined variable`, `Undefined array key`).
- Test in dark mode and on a narrow screen: the panel's classes handle both if you use them.

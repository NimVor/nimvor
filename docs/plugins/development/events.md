# Events and listeners

The panel announces some of what it does as **events**. A plugin listens with `$ctx->on()` and reacts. Events are notifications only: a listener **cannot cancel or change** the operation that raised the event, and its return value is ignored.

```php
$ctx->on('website.created', function (array $payload) use ($ctx): void {
    $site = $payload['website'];
    $ctx->audit('seen-site', ['domain' => $site['domain']]);
});
```

`on(string $event, \Closure $listener): void`. The listener receives one array, the payload. Listeners run **synchronously**, inside the request that raised the event, so a slow listener makes that request slow. Keep them fast (a database insert, a short HTTP call with a timeout of a few seconds).

## Errors in a listener

Every listener is wrapped by the panel: if it throws (any `Throwable`), the exception is **written to the panel log** (`plugin listener failed`, with the plugin's name, the event and the message) and the panel carries on, including with the other listeners. A broken listener never breaks the panel or the operation. It also means a mistake in your listener is silent for the user: look in the log. (A PHP fatal error, such as running out of memory, is not an exception and can still end the request.)

## The events that exist

These are every event the panel raises today. They were found by searching the source for dispatch calls.

| Event | When | Before or after | Payload |
|---|---|---|---|
| `website.created` | A website was created and applied to the server. | after | `['website' => <website>]` |
| `website.updated` | A website's settings were saved and applied (the full edit form, or a change made by another feature such as SSL or the PHP version). | after | `['website' => <website>]`, the row as it is now |
| `website.moved` | A website was moved to another system account or owner (for example an addon domain turned into its own account). | after | `['website' => <website>]`, as it is now |
| `website.deleting` | A website is about to be removed from the server. Nothing has been deleted yet. | **before** | `['website' => <website>]` |
| `website.deleted` | A website was removed. | after | `['website' => <website>]`, the row **as it was** before the deletion |
| `backup.completed` | The panel saw that a backup finished successfully. | after | `['backup' => <backup>]` (see the warning below) |
| `backup.failed` | The panel saw that a backup failed. | after | `['backup' => <backup>]` (see the warning below) |

The panel itself listens to the same events, for example to set up DNS for a new website and to clean up when one is deleted. Your listener is added to those.

### The `website` payload

An array: the `websites` table row, with these changes: `https`, `force_https`, `hsts`, `security_headers` and `enabled` are booleans; `php_settings`, `redirects`, `web_policy`, `nginx_settings` and `upstream` are decoded to arrays; `aliases` is a list of the website's other domain names; `owner_name` is the owner's username.

| Key | Type | Meaning |
|---|---|---|
| `id` | int | The website's id. |
| `server_id` | int | The server it is on. |
| `owner_id` | int or null | The hosting customer who owns it. |
| `owner_name` | string or null | That customer's username. |
| `domain` | string | The main domain name. |
| `aliases` | list of strings | The other domain names. |
| `system_user` | string | The server account it runs as. |
| `root`, `document_root` | string | The folder and the web root. |
| `kind` | string | The website's type (`php`, `static`, `proxy`, and so on). |
| `php_version` | string | Empty if the website does not use PHP. |
| `https`, `force_https`, `hsts`, `enabled` | bool | Settings. |
| `ssl_mode` | string | How its certificate is obtained. |
| `status`, `last_error` | string | The state of the last apply. |
| `created_at`, `updated_at`, `applied_at` | string | Times (ISO 8601; `applied_at` may be null). |
| `parent_id` | int or null | The website it is an addon of. |

The row has more keys than these; the others are internal and may change between versions. Rely on the keys above.

### The `backup` payload

The `backups` table row.

| Key | Type | Meaning |
|---|---|---|
| `id` | int | The backup's id in the panel. |
| `server_id` | int | |
| `website_id` | int or null | The website, or null for a server backup. |
| `kind` | string | What was backed up. |
| `domain` | string | The website's domain, or empty. |
| `label` | string | |
| `local` | int | 1 if it is kept on the server. |
| `status` | string | See the warning. |
| `job_id` | string | The agent job. |
| `created_at` | string | |

> **Note: how fresh the backup payload is depends on the NimVor version.** From **NimVor 2.49.0** the payload is the row *after* the result was saved: `status` is `failed` or `completed`, `error` holds the error text of a failed backup, and `size` and `finished_at` are filled in. On **2.48.x and older** it was the row from *before* the result was saved (`status` still `running`, `error` empty). A plugin that must work on both reads the row again with `$ctx->db()->fetch('SELECT error, size FROM backups WHERE id = ?', [$payload['backup']['id']])`, which is harmless on a newer panel. The `example-backup-notifier` plugin does this.

> **Note: who notices a finished backup.** The panel looks at a running backup's agent job when somebody opens the Backups page, calls the REST API, or when the background scheduler (`nimvor schedule:run`) runs. From **NimVor 2.49.0** plugins are loaded in the scheduler too, so a listener is called whichever of these notices first. On **2.48.x and older** plugins were not loaded in the scheduler, so a listener could miss an event the scheduler noticed first; do not build an alert that must never miss a failure on `backup.failed` alone if you support those versions.

## Listeners that cannot change anything

A listener returns nothing and cannot stop the operation. `website.deleting` is raised before the agent removes the website, but a listener cannot veto it. If you need to act on a website's data while it still exists (copy a record, say), do it in `website.deleting`; after `website.deleted` the row is gone from the database (the payload still holds it).

## Examples

### 1. Do something when a website is created

```php
$ctx->on('website.created', function (array $payload) use ($ctx): void {
    $site = $payload['website'];
    $ctx->audit('website-seen', ['domain' => $site['domain'], 'kind' => $site['kind']]);
    // Tell a chat room (a short timeout: the person creating the website waits for it).
    $url = (string) $ctx->setting('webhook_url', '');
    if (str_starts_with($url, 'https://')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['text' => 'New website: ' . $site['domain']]),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
        curl_exec($ch);
        curl_close($ch);
    }
});
```

### 2. Record a website's data when it is deleted

```php
$ctx->on('website.deleted', function (array $payload) use ($ctx): void {
    $site = $payload['website'];
    $ctx->db()->run(
        'INSERT INTO plugin_my_plugin_deleted (domain, owner, kind, deleted_at) VALUES (?, ?, ?, ?)',
        [$site['domain'], (string) ($site['owner_name'] ?? ''), $site['kind'], gmdate('c')]
    );
});
```

(The table must exist: see [Database](database.md) for how to create it.)

### 3. Send an external notification when a backup fails

```php
$ctx->on('backup.failed', function (array $payload) use ($ctx): void {
    $id = (int) $payload['backup']['id'];
    // The payload has no error text yet: read the row again.
    $row = $ctx->db()->fetch('SELECT domain, error FROM backups WHERE id = ?', [$id]) ?? [];
    $message = 'Backup of ' . (($row['domain'] ?? '') !== '' ? $row['domain'] : 'the server') . ' failed: ' . ($row['error'] ?? '');
    // … post $message to your webhook (see example 1) …
});
```

### 4. Record a successful backup

```php
$ctx->on('backup.completed', function (array $payload) use ($ctx): void {
    $id = (int) $payload['backup']['id'];
    $row = $ctx->db()->fetch('SELECT domain, size FROM backups WHERE id = ?', [$id]) ?? [];
    $ctx->db()->run(
        'INSERT INTO plugin_my_plugin_backups (backup_id, domain, size, created_at) VALUES (?, ?, ?, ?)',
        [$id, (string) ($row['domain'] ?? ''), (int) ($row['size'] ?? 0), gmdate('c')]
    );
});
```

Complete, tested versions of these are in `plugins/example-backup-notifier` and `plugins/example-activity-log` (see [Complete examples](examples.md)).

## Not implemented

- `database.created` and `deploy.completed` are mentioned in a comment in the panel's source but **no code raises them**: a listener for them is never called.
- There are no events for logins, users, SSL certificates, DNS, email, cron jobs, packages or plugin installs.
- A plugin cannot raise events of its own that other plugins can listen to (the dispatcher is not exposed).
- Events raised in background jobs that run without a web request are not delivered to plugins (see the warning above).

# Complete examples

Four complete plugins, in the repository's `plugins/` folder. Each has been installed, enabled and used by NimVor's automated tests, so the code below works as shown. This page is generated from those files: if you change an example, run `php scripts/plugin-docs.php`.

To try one on a test installation, copy its folder to `/opt/nimvor/plugins/` as root, make sure no file is writable by group or others (`chmod -R go-w`), and enable it on **Administration → Plugins**. To publish one under your own name, change `name` (and the folder), the permission names, the table names and the author. See [Packaging and publishing](publishing.md).

| Plugin | Shows |
|---|---|
| [A simple status plugin](#a-simple-status-plugin) | `plugins/example-status` |
| [A backup notification plugin](#a-backup-notification-plugin) | `plugins/example-backup-notifier` |
| [A website activity logger](#a-website-activity-logger) | `plugins/example-activity-log` |
| [A licensed (commercial) plugin](#a-licensed-commercial-plugin) | `plugins/example-licensed` |

## A simple status plugin

A dashboard page, a sidebar entry, the agent's `system.info` action and two permissions (view and edit). The page also saves a team note with a plugin setting and records the newest website created, using the `website.created` event.

```
/opt/nimvor/plugins/example-status/
├── plugin.json
├── plugin.php
├── views/index.php
```

### `plugin.json`

```json
{
  "name": "example-status",
  "title": "Example: status page",
  "version": "1.0.0",
  "description": "Shows the server's uptime and load and keeps a note. A starting point for writing plugins.",
  "author": "NimVor contributors",
  "license": "Apache-2.0",
  "permissions": {
    "plugin.example-status.view": "View the example status page",
    "plugin.example-status.edit": "Edit the example status note"
  }
}
```

### `plugin.php`

```php
<?php

declare(strict_types=1);

use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Plugins\PluginContext;

/*
 * Example NimVor plugin. plugin.php returns a function that receives the
 * plugin context; everything the plugin adds goes through it.
 */
return function (PluginContext $ctx): void {
    $ctx->route('GET', '/', function (Request $request) use ($ctx): Response {
        $info = null;
        try {
            $info = $ctx->agent()->call('system.info');
        } catch (\NimVor\Agent\AgentException) {
            // The page still renders without live data.
        }
        return $ctx->render('index', [
            'info' => $info,
            'note' => $ctx->setting('note', ''),
            'websites' => (int) $ctx->db()->scalar('SELECT COUNT(*) FROM websites'),
        ]);
    }, 'plugin.example-status.view');

    $ctx->route('POST', '/note', function (Request $request) use ($ctx): Response {
        $note = mb_substr(trim((string) $request->input('note', '')), 0, 500);
        $ctx->setSetting('note', $note);
        $ctx->audit('note.update', ['length' => mb_strlen($note)]);
        return Response::redirect('/plugins/example-status');
    }, 'plugin.example-status.edit');

    $ctx->nav('Status note', 'sticky', '/', 'plugin.example-status.view');

    // Plugins can react to panel events.
    $ctx->on('website.created', function (array $payload) use ($ctx): void {
        $ctx->setSetting('last_website', (string) ($payload['website']['domain'] ?? ''));
    });
};
```

### `views/index.php`

```php
<?php
/** @var \NimVor\View\View $this */
?>
<?php $this->start(); ?>Status note<?php $this->end('title'); ?>
<?php $this->start(); ?>Example plugin<?php $this->end('subtitle'); ?>
<div class="row g-3">
    <div class="col-lg-6">
        <div class="card"><div class="card-body">
            <dl class="nim-dl mb-0">
                <dt>Host</dt><dd><?= e($info['system']['hostname'] ?? 'agent unavailable') ?></dd>
                <dt>Uptime</dt><dd><?= isset($info['system']['uptime_seconds']) ? e(format_duration((float) $info['system']['uptime_seconds'])) : '—' ?></dd>
                <dt>Websites in NimVor</dt><dd><?= (int) $websites ?></dd>
            </dl>
        </div></div>
    </div>
    <div class="col-lg-6">
        <div class="card"><div class="card-body">
            <?php if ($this->can('plugin.example-status.edit')): ?>
                <form method="post" action="/plugins/example-status/note">
                    <?= $this->csrfField() ?>
                    <label class="form-label" for="note">Team note</label>
                    <textarea class="form-control mb-2" id="note" name="note" rows="4" maxlength="500"><?= e($note) ?></textarea>
                    <button class="btn btn-sm btn-primary">Save</button>
                </form>
            <?php else: ?>
                <p class="mb-0"><?= $note === '' ? '<span class="text-body-secondary">No note.</span>' : nl2br(e($note)) ?></p>
            <?php endif; ?>
        </div></div>
    </div>
</div>
```

## A backup notification plugin

Listens to `backup.failed` and `backup.completed`, keeps the history in a table of its own, shows it on a page, posts to a webhook when a backup fails, saves the webhook as a setting, and writes audit entries. Read [Events](events.md) first: backup events are only delivered when a web request notices the result, and their payload is the row *before* the result was saved, which is why the listener reads the row again.

```
/opt/nimvor/plugins/example-backup-notifier/
├── plugin.json
├── plugin.php
├── views/index.php
├── views/settings.php
```

### `plugin.json`

```json
{
  "name": "example-backup-notifier",
  "title": "Example: backup notifications",
  "version": "1.0.0",
  "description": "Keeps a history of completed and failed backups and can post a message to a webhook when a backup fails.",
  "author": "NimVor contributors",
  "license": "Apache-2.0",
  "category": "backup",
  "tags": ["backup", "alerts"],
  "permissions": {
    "plugin.example-backup-notifier.view": "View the backup history",
    "plugin.example-backup-notifier.edit": "Change the webhook and clear the history"
  }
}
```

### `plugin.php`

```php
<?php

declare(strict_types=1);

use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Plugins\PluginContext;

/*
 * Example: keep a history of backup results and post to a webhook when one fails.
 * Shows events, the plugin's own database table, settings, audit logging and permissions.
 */
return function (PluginContext $ctx): void {
    // The plugin's own table: "plugin_" + the plugin name with dashes as underscores.
    $table = 'plugin_example_backup_notifier_events';

    // Created the first time it is needed; running it again changes nothing.
    $ensureTable = static function () use ($ctx, $table): void {
        static $done = false;
        if ($done) {
            return;
        }
        $ctx->db()->run("CREATE TABLE IF NOT EXISTS {$table} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            backup_id INTEGER NOT NULL,
            domain TEXT NOT NULL DEFAULT '',
            outcome TEXT NOT NULL,
            detail TEXT NOT NULL DEFAULT '',
            notified INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL
        )");
        $done = true;
    };

    // Posts {"text": "..."} to the webhook set on the settings page. Returns whether it was accepted. Never throws.
    $notify = static function (string $text) use ($ctx): bool {
        $url = (string) $ctx->setting('webhook_url', '');
        if ($url === '' || !str_starts_with($url, 'https://')) {
            return false;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['text' => $text], JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,            // the panel waits for this: keep it short
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        curl_exec($ch);
        $ok = curl_getinfo($ch, CURLINFO_RESPONSE_CODE) >= 200 && curl_getinfo($ch, CURLINFO_RESPONSE_CODE) < 300;
        curl_close($ch);
        return $ok;
    };

    $listener = static function (string $outcome) use ($ctx, $ensureTable, $notify, $table): \Closure {
        return static function (array $payload) use ($outcome, $ctx, $ensureTable, $notify, $table): void {
            $ensureTable();
            $id = (int) ($payload['backup']['id'] ?? 0);
            // From NimVor 2.49.0 the event carries the saved row; before that it carried the row from before the result
            // was saved (no error message, no final size). Reading the row again works on every version.
            $row = $ctx->db()->fetch('SELECT domain, kind, error, size FROM backups WHERE id = ?', [$id]) ?? [];
            $domain = (string) ($row['domain'] ?? $payload['backup']['domain'] ?? '');
            $detail = $outcome === 'failed' ? (string) ($row['error'] ?? '') : (int) ($row['size'] ?? 0) . ' bytes';
            $sent = $outcome === 'failed' && $notify('NimVor: the backup of ' . ($domain !== '' ? $domain : 'the server') . ' failed. ' . $detail);
            $ctx->db()->run(
                "INSERT INTO {$table} (backup_id, domain, outcome, detail, notified, created_at) VALUES (?, ?, ?, ?, ?, ?)",
                [$id, $domain, $outcome, mb_substr($detail, 0, 500), $sent ? 1 : 0, gmdate('c')]
            );
        };
    };
    $ctx->on('backup.failed', $listener('failed'));
    $ctx->on('backup.completed', $listener('completed'));

    $ctx->route('GET', '/', function (Request $request) use ($ctx, $ensureTable, $table): Response {
        $ensureTable();
        return $ctx->render('index', [
            'events' => $ctx->db()->fetchAll("SELECT * FROM {$table} ORDER BY id DESC LIMIT 100"),
            'webhook' => (string) $ctx->setting('webhook_url', '') !== '',
        ]);
    }, 'plugin.example-backup-notifier.view');

    $ctx->route('GET', '/settings', function (Request $request) use ($ctx): Response {
        return $ctx->render('settings', ['url' => (string) $ctx->setting('webhook_url', '')]);
    }, 'plugin.example-backup-notifier.edit');

    $ctx->route('POST', '/settings', function (Request $request) use ($ctx): Response {
        $url = $request->string('webhook_url');
        if ($url !== '' && (!str_starts_with($url, 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false || strlen($url) > 500)) {
            return $ctx->render('settings', ['url' => $url, 'error' => 'The webhook address must be a valid https:// address.'], 422);
        }
        $ctx->setSetting('webhook_url', $url);
        // The address is not written to the audit log: webhook addresses often contain a secret.
        $ctx->audit('settings.update', ['webhook' => $url !== '' ? 'set' : 'cleared']);
        return Response::redirect('/plugins/example-backup-notifier');
    }, 'plugin.example-backup-notifier.edit');

    $ctx->route('POST', '/clear', function (Request $request) use ($ctx, $ensureTable, $table): Response {
        $ensureTable();
        $rows = (int) $ctx->db()->scalar("SELECT COUNT(*) FROM {$table}");
        $ctx->db()->run("DELETE FROM {$table}");
        $ctx->audit('history.clear', ['rows' => $rows]);
        return Response::redirect('/plugins/example-backup-notifier');
    }, 'plugin.example-backup-notifier.edit');

    $ctx->nav('Backup history', 'archive', '/', 'plugin.example-backup-notifier.view');
};
```

### `views/index.php`

```php
<?php
/** @var \NimVor\View\View $this */
/** @var list<array<string, mixed>> $events */
/** @var bool $webhook */
?>
<?php $this->start(); ?>Backup history<?php $this->end('title'); ?>
<?php $this->start(); ?>Example plugin<?php $this->end('subtitle'); ?>
<?php if ($this->can('plugin.example-backup-notifier.edit')): ?>
    <?php $this->start(); ?><a class="btn btn-sm btn-outline-secondary" href="/plugins/example-backup-notifier/settings"><i class="bi bi-gear me-1"></i>Webhook</a><?php $this->end('actions'); ?>
<?php endif; ?>
<div class="card">
    <?php if ($events === []): ?>
        <div class="card-body text-body-secondary">No backup has finished since this plugin was enabled.<?= $webhook ? '' : ' Set a webhook to be told when one fails.' ?></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>When</th><th>Website</th><th>Result</th><th>Detail</th><th>Webhook</th></tr></thead>
                <tbody>
                <?php foreach ($events as $ev): ?>
                    <tr>
                        <td title="<?= e($ev['created_at']) ?>"><?= e(time_ago($ev['created_at'])) ?></td>
                        <td><?= e($ev['domain'] !== '' ? $ev['domain'] : 'server') ?></td>
                        <td><?= $ev['outcome'] === 'failed' ? '<span class="badge text-bg-danger">failed</span>' : '<span class="badge text-bg-success">completed</span>' ?></td>
                        <td class="small"><?= e($ev['detail']) ?></td>
                        <td><?= (int) $ev['notified'] === 1 ? 'sent' : '–' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($this->can('plugin.example-backup-notifier.edit')): ?>
            <div class="card-footer">
                <form method="post" action="/plugins/example-backup-notifier/clear" data-nim-confirm="Clear the history?">
                    <?= $this->csrfField() ?><button class="btn btn-sm btn-outline-danger">Clear history</button>
                </form>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
```

### `views/settings.php`

```php
<?php
/** @var \NimVor\View\View $this */
/** @var string $url */
/** @var string|null $error */
$error ??= null;
?>
<?php $this->start(); ?>Backup webhook<?php $this->end('title'); ?>
<?php $this->start(); ?>Example plugin<?php $this->end('subtitle'); ?>
<?php if ($error !== null): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<div class="card"><div class="card-body">
    <form method="post" action="/plugins/example-backup-notifier/settings">
        <?= $this->csrfField() ?>
        <label class="form-label" for="webhook_url">Webhook address</label>
        <input class="form-control mb-2" id="webhook_url" name="webhook_url" type="url" maxlength="500" value="<?= e($url) ?>" placeholder="https://hooks.example.com/…">
        <div class="form-text mb-3">When a backup fails, a JSON message {"text": "…"} is posted here. Leave empty to turn it off.</div>
        <button class="btn btn-primary">Save</button>
        <a class="btn btn-outline-secondary" href="/plugins/example-backup-notifier">Back</a>
    </form>
</div></div>
```

## A website activity logger

Listens to the website lifecycle events (`website.created`, `.updated`, `.moved`, `.deleting`, `.deleted`), stores each in a table of its own, and shows the history with a filter taken from the address (`?event=…`) and a page for one website (`/site/{id}`).

```
/opt/nimvor/plugins/example-activity-log/
├── plugin.json
├── plugin.php
├── views/index.php
```

### `plugin.json`

```json
{
  "name": "example-activity-log",
  "title": "Example: website activity log",
  "version": "1.0.0",
  "description": "Records when websites are created, changed, moved and deleted, and shows the history.",
  "author": "NimVor contributors",
  "license": "Apache-2.0",
  "category": "utility",
  "tags": ["websites", "history"],
  "permissions": {
    "plugin.example-activity-log.view": "View the website activity log"
  }
}
```

### `plugin.php`

```php
<?php

declare(strict_types=1);

use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Plugins\PluginContext;

/*
 * Example: record the lifecycle events of websites in the plugin's own table and show them.
 * Shows several events, a database table, a filter taken from the query string and a read-only page.
 */
return function (PluginContext $ctx): void {
    $table = 'plugin_example_activity_log_events';
    $events = ['website.created', 'website.updated', 'website.moved', 'website.deleting', 'website.deleted'];

    $ensureTable = static function () use ($ctx, $table): void {
        static $done = false;
        if ($done) {
            return;
        }
        $ctx->db()->run("CREATE TABLE IF NOT EXISTS {$table} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            event TEXT NOT NULL,
            website_id INTEGER NOT NULL,
            domain TEXT NOT NULL,
            summary TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL
        )");
        $ctx->db()->run("CREATE INDEX IF NOT EXISTS {$table}_event ON {$table} (event, id)");
        $done = true;
    };

    foreach ($events as $event) {
        $ctx->on($event, static function (array $payload) use ($event, $ctx, $ensureTable, $table): void {
            $site = (array) ($payload['website'] ?? []);
            $ensureTable();
            $summary = sprintf('%s, PHP %s, %s', (string) ($site['kind'] ?? '?'), (string) (($site['php_version'] ?? '') !== '' ? $site['php_version'] : 'none'), !empty($site['https']) ? 'HTTPS' : 'HTTP');
            $ctx->db()->run(
                "INSERT INTO {$table} (event, website_id, domain, summary, created_at) VALUES (?, ?, ?, ?, ?)",
                [$event, (int) ($site['id'] ?? 0), (string) ($site['domain'] ?? ''), $summary, gmdate('c')]
            );
        });
    }

    $ctx->route('GET', '/', function (Request $request) use ($ctx, $ensureTable, $table, $events): Response {
        $ensureTable();
        $filter = (string) $request->query('event', '');   // a GET parameter: input() and string() read the form body, query() reads the address
        $filter = in_array($filter, $events, true) ? $filter : '';
        $rows = $filter === ''
            ? $ctx->db()->fetchAll("SELECT * FROM {$table} ORDER BY id DESC LIMIT 200")
            : $ctx->db()->fetchAll("SELECT * FROM {$table} WHERE event = ? ORDER BY id DESC LIMIT 200", [$filter]);
        $counts = [];
        foreach ($ctx->db()->fetchAll("SELECT event, COUNT(*) AS n FROM {$table} GROUP BY event") as $r) {
            $counts[(string) $r['event']] = (int) $r['n'];
        }
        return $ctx->render('index', ['rows' => $rows, 'events' => $events, 'filter' => $filter, 'counts' => $counts]);
    }, 'plugin.example-activity-log.view');

    // A page for one website: /plugins/example-activity-log/site/12. The route parameter arrives as a string.
    $ctx->route('GET', '/site/{id}', function (Request $request, string $id) use ($ctx, $ensureTable, $table, $events): Response {
        $ensureTable();
        $rows = $ctx->db()->fetchAll("SELECT * FROM {$table} WHERE website_id = ? ORDER BY id DESC LIMIT 200", [(int) $id]);
        if ($rows === []) {
            return Response::html('No activity recorded for that website.', 404);
        }
        return $ctx->render('index', ['rows' => $rows, 'events' => $events, 'filter' => '', 'counts' => []]);
    }, 'plugin.example-activity-log.view');

    $ctx->nav('Website activity', 'clock-history', '/', 'plugin.example-activity-log.view');
};
```

### `views/index.php`

```php
<?php
/** @var \NimVor\View\View $this */
/** @var list<array<string, mixed>> $rows */
/** @var list<string> $events */
/** @var string $filter */
/** @var array<string, int> $counts */
?>
<?php $this->start(); ?>Website activity<?php $this->end('title'); ?>
<?php $this->start(); ?>Example plugin<?php $this->end('subtitle'); ?>
<div class="d-flex flex-wrap gap-2 mb-3">
    <a class="btn btn-sm <?= $filter === '' ? 'btn-primary' : 'btn-outline-secondary' ?>" href="/plugins/example-activity-log">All</a>
    <?php foreach ($events as $ev): ?>
        <a class="btn btn-sm <?= $filter === $ev ? 'btn-primary' : 'btn-outline-secondary' ?>" href="/plugins/example-activity-log?event=<?= e(rawurlencode($ev)) ?>"><?= e($ev) ?> <span class="badge text-bg-light"><?= (int) ($counts[$ev] ?? 0) ?></span></a>
    <?php endforeach; ?>
</div>
<div class="card">
    <?php if ($rows === []): ?>
        <div class="card-body text-body-secondary">Nothing recorded yet. Create, change or delete a website and it appears here.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>When</th><th>Event</th><th>Website</th><th>Details</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td title="<?= e($r['created_at']) ?>"><?= e(time_ago($r['created_at'])) ?></td>
                        <td><code><?= e($r['event']) ?></code></td>
                        <td><a href="/plugins/example-activity-log/site/<?= (int) $r['website_id'] ?>"><?= e($r['domain']) ?></a></td>
                        <td class="small text-body-secondary"><?= e($r['summary']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
```

## A licensed (commercial) plugin

Cannot be enabled until the administrator has entered a licence key that its own `auth.php` accepts. Once enabled it offers a licensed feature (a server report you can download as JSON) and a settings page. The demo key is `NIMVOR-DEMO`. Read [Authentication and licensing](licensing.md).

```
/opt/nimvor/plugins/example-licensed/
├── auth.php
├── plugin.json
├── plugin.php
├── views/index.php
├── views/settings.php
```

### `auth.php`

```php
<?php

declare(strict_types=1);

/**
 * Authentication of a licensed plugin. The panel runs this when an administrator presses "Authenticate" in the plugin store, and the plugin
 * can be enabled only after it returns true.
 *
 * It receives one array with exactly the inputs declared under "auth" → "fields" in plugin.json (trimmed, checked for type and length) and
 * nothing else: no plugin context, no database, no settings. Return true to accept, or a short message (shown to the administrator) to refuse.
 * NimVor does not keep the values; remember what you need yourself (for example in your own server's records).
 *
 * A real plugin asks its own licence server here, with a short timeout, for example:
 *
 *     $ch = curl_init('https://licences.example.com/api/check');
 *     curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['key' => $values['license_key'], 'email' => $values['email'] ?? '']),
 *         CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
 *     $answer = json_decode((string) curl_exec($ch), true);
 *     return ($answer['valid'] ?? false) === true ? true : (string) ($answer['message'] ?? 'That licence key is not valid.');
 *
 * This code runs inside the panel with the administrator's rights, like plugin.php, so a reviewer reads it before a plugin is listed.
 */
return static function (array $values): bool|string {
    if (($values['license_key'] ?? '') !== 'NIMVOR-DEMO') {
        return 'That licence key is not valid. The demo key is NIMVOR-DEMO.';
    }
    return true;
};
```

### `plugin.json`

```json
{
  "name": "example-licensed",
  "title": "Example: licensed plugin",
  "version": "1.0.0",
  "description": "A licensed plugin: it cannot be enabled until the administrator enters a licence key that its own auth.php accepts (the demo key is NIMVOR-DEMO). Shows a licensed server report and a settings page.",
  "author": "NimVor contributors",
  "license": "Apache-2.0",
  "category": "developer",
  "tags": [
    "example",
    "licence"
  ],
  "price_usd": 0,
  "auth": {
    "fields": [
      {
        "name": "license_key",
        "label": "Licence key",
        "type": "password",
        "required": true,
        "help": "The demo key is NIMVOR-DEMO."
      },
      {
        "name": "email",
        "label": "Account email",
        "type": "email",
        "required": false,
        "help": "Optional: the email the licence was bought with."
      }
    ]
  },
  "permissions": {
    "plugin.example-licensed.view": "View the licensed server report",
    "plugin.example-licensed.edit": "Change the licensed plugin's settings"
  }
}
```

### `plugin.php`

```php
<?php

declare(strict_types=1);

use NimVor\Agent\AgentException;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Plugins\PluginContext;

/*
 * Example: a licensed plugin. NimVor does not let it be enabled until auth.php has accepted what the administrator typed in the
 * authentication form (see plugin.json "auth" and auth.php), so by the time this file runs the plugin is authenticated.
 * It then offers a "licensed" feature (a server report) and a settings page.
 */
return function (PluginContext $ctx): void {
    // The report is built from the agent's read-only system.info action.
    $report = static function () use ($ctx): array {
        try {
            $info = (array) $ctx->agent()->call('system.info');
        } catch (AgentException) {
            return [];
        }
        $sys = (array) ($info['system'] ?? []);
        return [
            'licensee' => $ctx->setting('licensee', ''),
            'generated_at' => gmdate('c'),
            'hostname' => $sys['hostname'] ?? '',
            'kernel' => $sys['kernel'] ?? '',
            'architecture' => $sys['architecture'] ?? '',
            'uptime_seconds' => (int) ($sys['uptime_seconds'] ?? 0),
            'agent_version' => $info['agent_version'] ?? '',
        ];
    };

    $ctx->route('GET', '/', function (Request $request) use ($ctx, $report): Response {
        $data = $report();
        if ($request->query('download') === '1') {
            $ctx->audit('report.download', ['host' => $data['hostname'] ?? '']);
            return Response::json($data)->withHeader('Content-Disposition', 'attachment; filename="server-report.json"');
        }
        return $ctx->render('index', ['report' => $data]);
    }, 'plugin.example-licensed.view');

    $ctx->route('GET', '/settings', function (Request $request) use ($ctx): Response {
        return $ctx->render('settings', ['licensee' => (string) $ctx->setting('licensee', '')]);
    }, 'plugin.example-licensed.edit');

    $ctx->route('POST', '/settings', function (Request $request) use ($ctx): Response {
        $licensee = mb_substr($request->string('licensee'), 0, 80);
        $ctx->setSetting('licensee', $licensee);
        $ctx->audit('settings.update', ['field' => 'licensee']);
        return Response::redirect('/plugins/example-licensed');
    }, 'plugin.example-licensed.edit');

    $ctx->nav('Licensed example', 'key', '/', 'plugin.example-licensed.view');
};
```

### `views/index.php`

```php
<?php
/** @var \NimVor\View\View $this */
/** @var array<string, mixed> $report */
?>
<?php $this->start(); ?>Licensed server report<?php $this->end('title'); ?>
<?php $this->start(); ?>Example plugin<?php $this->end('subtitle'); ?>
<?php $this->start(); ?><a class="btn btn-sm btn-outline-secondary" href="/plugins/example-licensed?download=1"><i class="bi bi-download me-1"></i>Download JSON</a><?php if ($this->can('plugin.example-licensed.edit')): ?> <a class="btn btn-sm btn-outline-secondary" href="/plugins/example-licensed/settings"><i class="bi bi-gear me-1"></i>Settings</a><?php endif; ?><?php $this->end('actions'); ?>
<div class="card"><div class="card-body">
    <?php if ($report === []): ?>
        <p class="mb-0 text-body-secondary">The agent could not be reached, so there is no report.</p>
    <?php else: ?>
        <p class="small text-body-secondary">Licensed to <strong><?= e($report['licensee'] !== '' ? $report['licensee'] : 'nobody yet (set it in Settings)') ?></strong></p>
        <dl class="nim-dl mb-0">
            <dt>Host</dt><dd><?= e($report['hostname']) ?></dd>
            <dt>Kernel</dt><dd><?= e($report['kernel']) ?> (<?= e($report['architecture']) ?>)</dd>
            <dt>Uptime</dt><dd><?= e(format_duration($report['uptime_seconds'])) ?></dd>
            <dt>Agent</dt><dd><?= e($report['agent_version']) ?></dd>
        </dl>
    <?php endif; ?>
</div></div>
```

### `views/settings.php`

```php
<?php
/** @var \NimVor\View\View $this */
/** @var string $licensee */
?>
<?php $this->start(); ?>Licensed example: settings<?php $this->end('title'); ?>
<?php $this->start(); ?>Example plugin<?php $this->end('subtitle'); ?>
<div class="card"><div class="card-body">
    <form method="post" action="/plugins/example-licensed/settings">
        <?= $this->csrfField() ?>
        <label class="form-label" for="licensee">Licensed to</label>
        <input class="form-control mb-3" id="licensee" name="licensee" maxlength="80" value="<?= e($licensee) ?>">
        <button class="btn btn-primary">Save</button>
        <a class="btn btn-outline-secondary" href="/plugins/example-licensed">Back</a>
    </form>
</div></div>
```

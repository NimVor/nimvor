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

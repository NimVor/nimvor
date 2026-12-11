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

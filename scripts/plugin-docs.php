#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Writes the parts of the plugin developer guide that must always match the source:
 *
 *   docs/plugins/development/agent-actions.md  every agent action, read or write, from agent/api/openapi.yaml
 *   docs/plugins/development/examples.md       the complete example plugins in plugins/, file by file
 *
 *   php scripts/plugin-docs.php          rewrite both files
 *   php scripts/plugin-docs.php --check  exit 1 if a file is out of date (the test suite runs this)
 */

$root = dirname(__DIR__);
$check = in_array('--check', $argv, true);

// ---- the agent's actions --------------------------------------------------------------------------------------------
$yaml = (string) file_get_contents($root . '/agent/api/openapi.yaml');
$actions = [];
foreach (explode("\n", $yaml) as $line) {
    if (preg_match('/^  ([a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+): \{ mutating: (true|false), description: "((?:[^"\\\\]|\\\\.)*)" \}$/', $line, $m) === 1) {
        $actions[$m[1]] = ['write' => $m[2] === 'true', 'text' => stripcslashes($m[3])];
    }
}
ksort($actions);
$writes = count(array_filter($actions, static fn (array $a): bool => $a['write']));
$md = "# Agent actions\n\n"
    . "Every named action the NimVor agent offers today, from `agent/api/openapi.yaml`. This page is generated from that file, and the test suite fails if it is out of date, so an action listed here exists and an action missing here does not.\n\n"
    . "There are **" . count($actions) . " actions**: " . (count($actions) - $writes) . " read-only and {$writes} that change the server. A plugin calls one like this (see [the Agent API](agent-api.md) for the answer and the errors):\n\n"
    . "```php\n\$ctx->agent()->call('system.info');                    // no input\n\$ctx->agent()->call('jobs.get', ['id' => \$jobId]);        // input is an array\n```\n\n"
    . "| Type | Meaning |\n|---|---|\n| **read** | Only looks. Always allowed. |\n| **write** | Changes the server. Refused with `write_disabled` when the agent is in read-only mode. Many of them start a background job: follow it with `jobs.get` and `jobs.log`. |\n\n"
    . "> **The input of an action is not listed here.** The agent's description file records each action's name, whether it changes the server, and what it does, but not its parameters. Each action's parameters are defined in its Go handler under `agent/internal/`, and the agent rejects unknown or invalid input with `invalid_params`. A running agent lists its actions with `\$ctx->agent()->call('agent.actions')`.\n\n"
    . "> **A plugin has the panel's authority.** If the agent is in write mode, a plugin can call every **write** action below, including the destructive ones. Install only plugins you trust.\n\n";
$groups = [];
foreach ($actions as $name => $a) {
    $groups[explode('.', $name)[0]][$name] = $a;
}
foreach ($groups as $group => $list) {
    $md .= "## {$group}\n\n| Action | Type | What it does |\n|---|---|---|\n";
    foreach ($list as $name => $a) {
        $md .= '| `' . $name . '` | ' . ($a['write'] ? 'write' : 'read') . ' | ' . str_replace(['|', "\n"], ['\\|', ' '], $a['text']) . " |\n";
    }
    $md .= "\n";
}
$files = ['docs/plugins/development/agent-actions.md' => rtrim($md) . "\n"];

// ---- the example plugins ---------------------------------------------------------------------------------------------
$examples = [
    ['example-status', 'A simple status plugin', "A dashboard page, a sidebar entry, the agent's `system.info` action and two permissions (view and edit). The page also saves a team note with a plugin setting and records the newest website created, using the `website.created` event.", ''],
    ['example-backup-notifier', 'A backup notification plugin', "Listens to `backup.failed` and `backup.completed`, keeps the history in a table of its own, shows it on a page, posts to a webhook when a backup fails, saves the webhook as a setting, and writes audit entries. Read [Events](events.md) first: backup events are only delivered when a web request notices the result, and their payload is the row *before* the result was saved, which is why the listener reads the row again.", ''],
    ['example-activity-log', 'A website activity logger', "Listens to the website lifecycle events (`website.created`, `.updated`, `.moved`, `.deleting`, `.deleted`), stores each in a table of its own, and shows the history with a filter taken from the address (`?event=…`) and a page for one website (`/site/{id}`).", ''],
    ['example-licensed', 'A licensed (commercial) plugin', "Cannot be enabled until the administrator has entered a licence key that its own `auth.php` accepts. Once enabled it offers a licensed feature (a server report you can download as JSON) and a settings page. The demo key is `NIMVOR-DEMO`. Read [Authentication and licensing](licensing.md).", ''],
];
$md = "# Complete examples\n\nFour complete plugins, in the repository's `plugins/` folder. Each has been installed, enabled and used by NimVor's automated tests, so the code below works as shown. This page is generated from those files: if you change an example, run `php scripts/plugin-docs.php`.\n\n"
    . "To try one on a test installation, copy its folder to `/opt/nimvor/plugins/` as root, make sure no file is writable by group or others (`chmod -R go-w`), and enable it on **Administration → Plugins**. To publish one under your own name, change `name` (and the folder), the permission names, the table names and the author. See [Packaging and publishing](publishing.md).\n\n"
    . "| Plugin | Shows |\n|---|---|\n";
foreach ($examples as [$dir, $title]) {
    $md .= "| [{$title}](#" . strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $title), '-')) . ") | `plugins/{$dir}` |\n";
}
$md .= "\n";
foreach ($examples as [$dir, $title, $intro]) {
    $base = $root . '/plugins/' . $dir;
    $paths = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $paths[] = substr((string) $f, strlen($base) + 1);
    }
    sort($paths);
    $md .= "## {$title}\n\n{$intro}\n\n```\n/opt/nimvor/plugins/{$dir}/\n";
    foreach ($paths as $p) {
        $md .= '├── ' . $p . "\n";
    }
    $md .= "```\n\n";
    foreach ($paths as $p) {
        $lang = str_ends_with($p, '.json') ? 'json' : 'php';
        $md .= "### `{$p}`\n\n```{$lang}\n" . rtrim((string) file_get_contents($base . '/' . $p)) . "\n```\n\n";
    }
}
$files['docs/plugins/development/examples.md'] = rtrim($md) . "\n";

$stale = [];
foreach ($files as $path => $content) {
    $current = is_file($root . '/' . $path) ? (string) file_get_contents($root . '/' . $path) : '';
    if ($current !== $content) {
        $stale[] = $path;
        if (!$check) {
            file_put_contents($root . '/' . $path, $content);
        }
    }
}
if ($check) {
    foreach ($stale as $s) {
        fwrite(STDERR, "$s is out of date: run php scripts/plugin-docs.php\n");
    }
    exit($stale === [] ? 0 : 1);
}
echo $stale === [] ? "up to date\n" : 'written: ' . implode(', ', $stale) . "\n";

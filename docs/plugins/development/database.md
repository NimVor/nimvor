# The database API

`$ctx->db()` returns the panel's database connection, `NimVor\Database\Connection`: a thin wrapper around PDO for the panel's **SQLite** database. A plugin may create tables of its own in it.

```php
$db = $ctx->db();
```

## The methods

| Method | Returns | Use |
|---|---|---|
| `run(string $sql, array $params = [])` | `PDOStatement` | Any statement. `->rowCount()` gives the rows changed. |
| `fetch(string $sql, array $params = [])` | `?array` | The first row as an associative array, or `null`. |
| `fetchAll(string $sql, array $params = [])` | `list<array>` | All rows. |
| `scalar(string $sql, array $params = [])` | `mixed` | The first column of the first row (`false` or `null` when there is no row). |
| `lastInsertId()` | `int` | The id of the last `INSERT`. |
| `transaction(callable $fn)` | what `$fn` returns | Runs `$fn($connection)` in a transaction; commits, or rolls back if it throws. Nested calls join the outer transaction. |
| `pdo()` | `PDO` | The underlying PDO, if you need it. |

All SQL goes through **prepared statements**. Put a `?` (or a `:name`) where a value goes and pass the values in the array; integers, booleans and `null` are bound with their proper types. Never put a value into the SQL text yourself.

```php
$db->run('INSERT INTO plugin_my_plugin_notes (title, body, created_at) VALUES (?, ?, ?)', [$title, $body, gmdate('c')]);
$id = $db->lastInsertId();

$note = $db->fetch('SELECT * FROM plugin_my_plugin_notes WHERE id = ?', [$id]);
$notes = $db->fetchAll('SELECT * FROM plugin_my_plugin_notes WHERE title LIKE :q ORDER BY id DESC LIMIT 50', ['q' => '%' . $term . '%']);
$count = (int) $db->scalar('SELECT COUNT(*) FROM plugin_my_plugin_notes');
$changed = $db->run('UPDATE plugin_my_plugin_notes SET title = ? WHERE id = ?', [$title, $id])->rowCount();
$db->run('DELETE FROM plugin_my_plugin_notes WHERE id = ?', [$id]);
```

Errors are PDO exceptions (`PDOException`): the connection is set to throw. Catch them where you can say something useful, or let them reach the panel's error page.

## Table names

Name every table `plugin_<name>_<what>`, with the plugin's dashes written as underscores: the plugin `my-plugin` uses `plugin_my_plugin_notes`. The prefix keeps your tables apart from the panel's and from other plugins'. Indexes follow the same rule (`plugin_my_plugin_notes_created`).

## Creating tables

There is no migration system for plugins. Create a table the first time it is needed, with `CREATE TABLE IF NOT EXISTS`, which does nothing when the table is already there:

```php
$ensureTable = static function () use ($ctx): void {
    static $done = false;          // once per request
    if ($done) {
        return;
    }
    $ctx->db()->run('CREATE TABLE IF NOT EXISTS plugin_my_plugin_notes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        title TEXT NOT NULL,
        body TEXT NOT NULL DEFAULT \'\',
        created_at TEXT NOT NULL
    )');
    $done = true;
};
```

Call it before the first query of a page and at the start of each listener. Do not run it on every request from `plugin.php` itself unless the plugin really needs the table on every page: `plugin.php` runs on every request, and an extra statement is a cost for every user.

To change a table in a later version, write an idempotent step: check `PRAGMA table_info(plugin_my_plugin_notes)` and run `ALTER TABLE … ADD COLUMN …` only if the column is missing.

## A complete example

A page that lists notes, adds one and deletes one.

```php
$ctx->route('GET', '/', function (Request $request) use ($ctx, $ensureTable): Response {
    $ensureTable();
    $notes = $ctx->db()->fetchAll('SELECT id, title, body, created_at FROM plugin_my_plugin_notes ORDER BY id DESC LIMIT 100');
    return $ctx->render('index', ['notes' => $notes]);
}, 'plugin.my-plugin.view');

$ctx->route('POST', '/add', function (Request $request) use ($ctx, $ensureTable): Response {
    $ensureTable();
    $title = mb_substr($request->string('title'), 0, 120);
    if ($title === '') {
        return $ctx->render('index', ['notes' => [], 'error' => 'A title is required.'], 422);
    }
    $ctx->db()->run('INSERT INTO plugin_my_plugin_notes (title, body, created_at) VALUES (?, ?, ?)', [$title, mb_substr($request->string('body'), 0, 2000), gmdate('c')]);
    $ctx->audit('note.add', ['title' => $title]);
    return Response::redirect('/plugins/my-plugin');
}, 'plugin.my-plugin.edit');

$ctx->route('POST', '/delete/{id}', function (Request $request, string $id) use ($ctx, $ensureTable): Response {
    $ensureTable();
    $ctx->db()->run('DELETE FROM plugin_my_plugin_notes WHERE id = ?', [(int) $id]);
    $ctx->audit('note.delete', ['id' => (int) $id]);
    return Response::redirect('/plugins/my-plugin');
}, 'plugin.my-plugin.edit');
```

## Things to know

- **SQLite.** Use SQLite's SQL: `INTEGER PRIMARY KEY AUTOINCREMENT`, `INSERT OR IGNORE`, `ON CONFLICT … DO UPDATE`. Store times as ISO 8601 text (`gmdate('c')`), as the panel does. SQLite has no real boolean: use `INTEGER` 0 and 1.
- **One database for everything.** Your queries can reach every table of the panel (users, websites, backups, settings…). Nothing stops a plugin from reading or changing them: see [the security model](security.md). Read only what the plugin needs, and **never write to tables you did not create.** The panel's own tables may change between versions without notice.
- **No sensitive data in plain text.** The database is not encrypted. If you must keep a secret (a token), keep as little as possible and say so in your plugin's description. See [Settings](settings.md).
- **Your tables stay when the plugin is removed.** The store removes the plugin's files, not its data. Offer a "delete my data" action if the data is large or private.
- **Concurrency.** The panel uses a busy timeout of 5 seconds; keep transactions short.

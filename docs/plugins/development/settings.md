# The settings API

Each plugin has its own small key and value store, for configuration the administrator can change.

```php
$url = $ctx->setting('api_url', 'https://example.com');   // read, with a default
$ctx->setSetting('api_url', 'https://new.example.com');   // write
```

| Method | Signature | Notes |
|---|---|---|
| `setting` | `setting(string $key, ?string $default = null): ?string` | Returns the saved text, or `$default` when nothing is saved. |
| `setSetting` | `setSetting(string $key, string $value): void` | Saves text. Throws `InvalidArgumentException` for a bad key. |

## Keys and values

- A **key** is 1 to 60 characters of `a-z`, `0-9`, `_`, `.` and `-`. Keep your own keys short and meaningful (`api_url`, `last_run`).
- A **value** is **text**. To keep a number, a boolean or a list, convert it: `(string) $n`, `'1'`/`'0'`, `json_encode($list)`, and convert back when you read (`(int) $ctx->setting('count', '0')`, `json_decode($ctx->setting('list', '[]'), true)`).
- Settings are stored in the panel's `settings` table under `plugin.<name>.<key>`, so two plugins never collide. They persist across restarts and plugin updates; they are **not** deleted when a plugin is removed.
- Reading a setting loads the panel's settings, so read what you need **once per request** and keep it in a variable, rather than calling `setting()` in a loop.

## Validation

The panel does not validate what you save. Check it before `setSetting()`:

```php
$url = $request->string('api_url');
if ($url !== '' && (!str_starts_with($url, 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false)) {
    return $ctx->render('settings', ['api_url' => $url, 'error' => 'Use a valid https:// address.'], 422);
}
$ctx->setSetting('api_url', $url);
```

## Sensitive values

Settings are **not encrypted**: they are readable by anyone with access to the panel's database, and by every other enabled plugin. There is no API for secrets. So:

- Do not store a password or a private key if you can avoid it (ask for it each time, or keep it on your own server).
- If you must store an API token, say so in your description, validate it before saving, never write it to the [audit log](audit.md), and never print it back in full on a page (show the last four characters).

## A complete settings page

```php
$ctx->route('GET', '/settings', function (Request $request) use ($ctx): Response {
    return $ctx->render('settings', [
        'api_url' => (string) $ctx->setting('api_url', ''),
        'interval' => (int) $ctx->setting('interval', '60'),
    ]);
}, 'plugin.my-plugin.edit');

$ctx->route('POST', '/settings', function (Request $request) use ($ctx): Response {
    $url = $request->string('api_url');
    $interval = (int) $request->string('interval', '60');
    if ($interval < 10 || $interval > 3600) {
        return $ctx->render('settings', ['api_url' => $url, 'interval' => $interval, 'error' => 'The interval is 10 to 3600 seconds.'], 422);
    }
    $ctx->setSetting('api_url', $url);
    $ctx->setSetting('interval', (string) $interval);
    $ctx->audit('settings.update', ['fields' => ['api_url', 'interval']]);
    return Response::redirect('/plugins/my-plugin');
}, 'plugin.my-plugin.edit');
```

`views/settings.php`:

```php
<?php /** @var \NimVor\View\View $this */ /** @var string $api_url */ /** @var int $interval */ $error ??= null; ?>
<?php $this->start(); ?>Settings<?php $this->end('title'); ?>
<?php if ($error !== null): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<form method="post" action="/plugins/my-plugin/settings" class="card card-body">
    <?= $this->csrfField() ?>
    <label class="form-label" for="api_url">API address</label>
    <input class="form-control mb-3" id="api_url" name="api_url" value="<?= e($api_url) ?>">
    <label class="form-label" for="interval">Check every (seconds)</label>
    <input class="form-control mb-3" id="interval" name="interval" type="number" min="10" max="3600" value="<?= (int) $interval ?>">
    <button class="btn btn-primary">Save</button>
</form>
```

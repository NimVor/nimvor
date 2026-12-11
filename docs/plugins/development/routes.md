# Routes and pages

A plugin adds pages with `$ctx->route()`. Each page lives under `/plugins/<name>/` and is drawn inside the panel's own layout.

```php
$ctx->route('GET',  '/',         $showDashboard, 'plugin.my-plugin.view');
$ctx->route('GET',  '/settings', $showSettings,  'plugin.my-plugin.edit');
$ctx->route('POST', '/settings', $saveSettings,  'plugin.my-plugin.edit');
```

| Route | Address |
|---|---|
| `'/'` | `/plugins/my-plugin` |
| `'/settings'` | `/plugins/my-plugin/settings` |
| `'/site/{id}'` | `/plugins/my-plugin/site/12` |

## What the panel does before your handler runs

- **Authentication.** Only logged-in users reach the route. Others are sent to the sign-in page.
- **Permission.** The user must hold the permission you named, otherwise the panel answers **403**. A plugin can use its own permissions or the panel's (see [Permissions and roles](permissions.md)).
- **CSRF.** A `POST` without a valid `_token` field is refused with **419**. Put `<?= $this->csrfField() ?>` in every form.
- **Plugin enabled.** A disabled plugin's routes do not exist (404).

You do not write any of these checks; you can rely on them.

## The handler

A handler is a `Closure`. It receives the `Request` first and then the values of the `{…}` placeholders of the path, as strings, in order. It returns a `Response` or a string of HTML (a string becomes a `200` HTML response).

```php
use NimVor\Http\Request;
use NimVor\Http\Response;

$ctx->route('GET', '/site/{id}', function (Request $request, string $id) use ($ctx): Response {
    $site = $ctx->db()->fetch('SELECT id, domain FROM websites WHERE id = ?', [(int) $id]);
    if ($site === null) {
        return Response::html('Not found', 404);
    }
    return $ctx->render('site', ['site' => $site]);
}, 'plugin.my-plugin.view');
```

A path may use only `a-z`, `0-9`, `/`, `{`, `}`, `_` and `-` (no dots, no capitals, no `..`). Only `GET` and `POST` exist: use `POST` for anything that changes data.

## The `Request`

| Method | Returns |
|---|---|
| `$request->string('name', '')` | A **form field** (from the `POST` body or a JSON body) as trimmed text. |
| `$request->input('name', $default)` | The raw form or JSON value (it may be an array). |
| `$request->all()` | All form and JSON values. |
| `$request->query('name', $default)` | A value from the **address** (`?event=website.created`). |
| `$request->queryAll()` | All values from the address. |
| `$request->method()`, `$request->path()` | The HTTP method and the path. |
| `$request->header('Name', '')` | A request header. |
| `$request->attribute('user')` | The signed-in user: an array with `id`, `username`, `email`, `display_name`, `role_id`, `role_name`, `role_label`, `role_scope`, `is_active`, and more. |
| `$request->ip()` | The client's address. |

> **A common mistake.** `string()` and `input()` read the **form body**, not the address. For `?event=…` in a `GET` request use `query()`.

## The `Response`

| Call | Result |
|---|---|
| `$ctx->render('view', $data, 200)` | The plugin's view inside the panel layout. |
| `Response::html($html, 200)` | A plain HTML body. |
| `Response::json($data, 200)` | JSON (`Content-Type: application/json`). |
| `Response::redirect('/plugins/my-plugin')` | A redirect (status 303). Only paths on the panel itself are allowed; anything else becomes `/`. |
| `$response->withHeader('Name', 'value')` | A copy of the response with a header, for example a download: `Response::json($data)->withHeader('Content-Disposition', 'attachment; filename="report.json"')`. |

## Complete examples

### Dashboard page

```php
$ctx->route('GET', '/', function (Request $request) use ($ctx): Response {
    $rows = $ctx->db()->fetchAll('SELECT domain, kind FROM websites ORDER BY domain LIMIT 50');
    return $ctx->render('index', ['rows' => $rows]);
}, 'plugin.my-plugin.view');
```

`views/index.php`:

```php
<?php /** @var \NimVor\View\View $this */ /** @var list<array<string, mixed>> $rows */ ?>
<?php $this->start(); ?>My sites<?php $this->end('title'); ?>
<div class="card"><div class="table-responsive">
    <table class="table table-sm mb-0">
        <thead><tr><th>Domain</th><th>Kind</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr><td><?= e($r['domain']) ?></td><td><?= e($r['kind']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div></div>
```

### Settings page, form submission and saving

```php
$ctx->route('GET', '/settings', function (Request $request) use ($ctx): Response {
    return $ctx->render('settings', ['api_url' => (string) $ctx->setting('api_url', '')]);
}, 'plugin.my-plugin.edit');

$ctx->route('POST', '/settings', function (Request $request) use ($ctx): Response {
    $url = $request->string('api_url');
    if ($url !== '' && (!str_starts_with($url, 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false)) {
        // Show the form again with the message, status 422.
        return $ctx->render('settings', ['api_url' => $url, 'error' => 'Use a valid https:// address.'], 422);
    }
    $ctx->setSetting('api_url', $url);
    $ctx->audit('settings.update', ['field' => 'api_url']);
    return Response::redirect('/plugins/my-plugin');
}, 'plugin.my-plugin.edit');
```

`views/settings.php`:

```php
<?php /** @var \NimVor\View\View $this */ /** @var string $api_url */ $error ??= null; ?>
<?php $this->start(); ?>Settings<?php $this->end('title'); ?>
<?php if ($error !== null): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<form method="post" action="/plugins/my-plugin/settings" class="card card-body">
    <?= $this->csrfField() ?>
    <label class="form-label" for="api_url">API address</label>
    <input class="form-control mb-3" id="api_url" name="api_url" value="<?= e($api_url) ?>">
    <button class="btn btn-primary">Save</button>
</form>
```

### Displaying database records and a filter

See `plugins/example-activity-log` in [Complete examples](examples.md): a table, a filter taken from the address with `query()`, and a page with a `{id}` parameter.

## Error handling

- Validate input yourself and return the form again with status **422**. The panel does not validate plugin forms.
- An exception that escapes a handler produces the panel's error page and is written to the panel log; it does not take the panel down. Catch the exceptions you expect (for example `NimVor\Agent\AgentException` around agent calls) and show a friendly message.
- Return `Response::html('Not found', 404)` for something that does not exist.

## Not available

- Other HTTP methods (`PUT`, `DELETE`, …).
- Routes without a permission (the permission argument is required).
- A route outside `/plugins/<name>/`.
- Static files (JavaScript, CSS, images) served from the plugin folder. See [Views and UI](views.md).

# Views and the user interface

A plugin's pages are PHP templates in its `views/` folder, drawn **inside the panel's own layout** (sidebar, top bar, theme and dark mode). A plugin does not make its own administration screens: use the panel's look so that people find your pages familiar.

## Rendering a view

```php
return $ctx->render('index', ['rows' => $rows, 'error' => null]);   // views/index.php
```

The template name is a file name without `.php` (letters, digits, `_`, `-`; no folders). The array's keys become variables in the view. The variable `$plugin` (the plugin's name) is added.

## The structure of a view

```php
<?php
/** @var \NimVor\View\View $this */
/** @var list<array<string, mixed>> $rows */
?>
<?php $this->start(); ?>Page title<?php $this->end('title'); ?>
<?php $this->start(); ?>A line under the title<?php $this->end('subtitle'); ?>
<?php $this->start(); ?><a class="btn btn-sm btn-outline-secondary" href="/plugins/my-plugin/settings">Settings</a><?php $this->end('actions'); ?>

<div class="card"> … the page … </div>
```

`$this` is the panel's `NimVor\View\View`. The sections the layout reads:

| Section | Where it appears |
|---|---|
| `title` | The page heading and the browser title. |
| `subtitle` | The grey line under the heading. |
| `actions` | Buttons at the top right of the page. |
| `scripts` | `<script src="…">` tags at the end of the page. Using it turns off the panel's page-to-page loading for that page. |

Everything else you write is the page body.

## Helpers

| Helper | Use |
|---|---|
| `e($value)` | **Escape output** (HTML). Wrap every value that came from a user, the database, a setting or the agent: `<?= e($row['domain']) ?>`. |
| `$this->csrfField()` | The hidden CSRF input. Required in every `POST` form. |
| `$this->csrfToken()` | The CSRF token as text. |
| `$this->can('permission')` | Whether the signed-in user holds a permission. Use it to show or hide parts of the page. |
| `format_bytes($bytes)` | `1536` → `1.5 KB`. |
| `format_duration($seconds)` | `90061` → a short text such as `1d 1h`. |
| `time_ago($iso8601)` | A short age such as `2 h ago`, from an ISO 8601 time. |
| `$this->statusBadge($status, $label)` | A coloured status badge (`active`, `inactive`, `error`, …). |
| `$this->asset('assets/…')` | The address of one of the panel's own static files (with a cache-busting version). |
| `$this->hint($text)` | A small "?" hint with a tooltip. |
| `$this->url('route.name')` | The address of one of the **panel's** named routes. For your own pages write the address yourself: `/plugins/<name>/…`. |

The view also has the variables the panel gives every page (for example `$user`, the signed-in user).

## Escaping

Always escape: `<?= e($value) ?>`. NimVor's strict content policy does not execute injected scripts, but an unescaped value still breaks your markup and is a bug. Never echo a value from the request, the database or a setting without `e()`.

## Forms

```php
<form method="post" action="/plugins/my-plugin/settings" class="card card-body">
    <?= $this->csrfField() ?>
    <label class="form-label" for="name">Name</label>
    <input class="form-control mb-3" id="name" name="name" value="<?= e($name) ?>" maxlength="80">
    <button class="btn btn-primary">Save</button>
</form>
```

Two attributes the panel's script understands on a form:

- `data-nim-confirm="Question?"` asks before submitting (use it on destructive buttons).
- `data-nim-busy` disables the button while the request runs.

## Tables, cards and alerts

The panel uses **Bootstrap 5**, so its classes work: `card`, `card-body`, `table table-sm`, `table-responsive`, `badge text-bg-success`, `alert alert-danger`, `btn btn-primary`, `row`/`col-md-6`, and so on. [Bootstrap Icons](https://icons.getbootstrap.com/) are available as `<i class="bi bi-gear"></i>`.

```php
<div class="card">
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead><tr><th>When</th><th>Website</th><th>Result</th></tr></thead>
            <tbody>
            <?php foreach ($events as $ev): ?>
                <tr>
                    <td title="<?= e($ev['created_at']) ?>"><?= e(time_ago($ev['created_at'])) ?></td>
                    <td><?= e($ev['domain']) ?></td>
                    <td><?= $ev['outcome'] === 'failed' ? '<span class="badge text-bg-danger">failed</span>' : '<span class="badge text-bg-success">ok</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
```

A key-value list uses `<dl class="nim-dl">`. Tell the user when there is nothing to show instead of an empty table.

## Your own JavaScript and CSS

The panel sends a **strict content security policy**: `script-src 'self'; style-src 'self'`. Inline `<script>` blocks, inline `style="…"` attributes and `onclick="…"` handlers **do not work**, and a plugin folder is not served as static files. So:

- Build pages with the panel's own classes and the attributes above; most plugins need nothing more.
- Do not rely on inline styles or scripts.
- There is no supported way to ship a plugin's own JavaScript or CSS files today. (This is a limitation; see [the reference](reference.md#limits-and-things-that-are-not-available).)

## Dashboard and settings examples

Complete pages are in [Routes and pages](routes.md) (a dashboard table and a settings form) and in the example plugins ([Complete examples](examples.md)).

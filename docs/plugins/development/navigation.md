# Sidebar navigation

`$ctx->nav()` adds an entry to the panel's sidebar, in the group called **Plugins**. The same entries are found by the **Ctrl+K** search.

```php
$ctx->nav('Backup history', 'archive', '/', 'plugin.my-plugin.view');
```

| Argument | Rules |
|---|---|
| `$label` | The text in the menu. At most 40 characters are kept. |
| `$icon` | The name of a [Bootstrap Icons](https://icons.getbootstrap.com/) icon **without** the `bi-` prefix, for example `archive`, `clock-history`, `key`, `puzzle`. Only `a-z`, `0-9` and `-`, at most 40 characters. An unknown name shows no picture but does no harm. |
| `$path` | A path **relative to the plugin**, for example `'/'` or `'/settings'`. The entry links to `/plugins/<name><path>`. |
| `$permission` | The permission needed to **see** the entry. A permission of the plugin or a core one; anything else throws `InvalidArgumentException`. |

## Visibility

An entry is shown only to users who hold its permission. Hiding the entry does not protect the page: the route has its own permission (see [Routes and pages](routes.md)). Give the entry and the page the same permission.

## Several entries

Call `nav()` more than once.

```php
$ctx->nav('Backup history', 'archive', '/', 'plugin.my-plugin.view');
$ctx->nav('Webhook', 'gear', '/settings', 'plugin.my-plugin.edit');
```

A user with only the `view` permission sees the first; an administrator sees both.

## Not available

- Sub-menus, badges or counters on an entry.
- A different sidebar group than **Plugins**.
- Entries in the top bar or in the dashboard widgets.

# Getting started

This page builds a small plugin from nothing, installs it on your own NimVor panel, and uses it. You need a NimVor installation you may experiment on (a test server is best, see [the security model](security.md)) and root access to it.

## 1. Create the folder

```bash
sudo mkdir -p /opt/nimvor/plugins/hello/views
cd /opt/nimvor/plugins/hello
```

## 2. The manifest

`plugin.json`:

```json
{
  "name": "hello",
  "title": "Hello",
  "version": "1.0.0",
  "description": "Says hello and shows the server's host name.",
  "author": "Your Name",
  "license": "MIT",
  "permissions": {
    "plugin.hello.view": "View the hello page"
  }
}
```

`name` must be the same as the folder name. The permission is named `plugin.<name>.<something>`.

## 3. The code

`plugin.php`:

```php
<?php

declare(strict_types=1);

use NimVor\Agent\AgentException;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Plugins\PluginContext;

return function (PluginContext $ctx): void {
    $ctx->route('GET', '/', function (Request $request) use ($ctx): Response {
        $host = '';
        try {
            $host = (string) ($ctx->agent()->call('system.info')['system']['hostname'] ?? '');
        } catch (AgentException) {
            // The page still works without the agent.
        }
        return $ctx->render('index', ['host' => $host]);
    }, 'plugin.hello.view');

    $ctx->nav('Hello', 'emoji-smile', '/', 'plugin.hello.view');
};
```

`views/index.php`:

```php
<?php /** @var \NimVor\View\View $this */ ?>
<?php $this->start(); ?>Hello<?php $this->end('title'); ?>
<div class="card"><div class="card-body">
    Hello from <strong><?= e($host !== '' ? $host : 'an unknown host') ?></strong>.
</div></div>
```

## 4. Permissions of the files

The files must not be writable by group or others and must not be links:

```bash
sudo chown -R root:root /opt/nimvor/plugins/hello
sudo chmod -R go-w /opt/nimvor/plugins/hello
```

## 5. Enable it

Open **Administration → Plugins**, find **Hello**, and press **Enable**. If the page shows a problem (a wrong file permission, a missing file, an error in your code), it is written under the plugin's name. A **Hello** entry appears under **Plugins** in the sidebar; open it, or go to `/plugins/hello`.

## 6. Change it and see the result

Edit a file and reload the page: `plugin.php` runs on every request, so there is nothing to restart. If the page does not change, check the panel log (`journalctl -u nimvor-panel`, or the log file the installation uses) for `plugin failed to boot`.

## 7. Next steps

- Add a second page and a form: [Routes and pages](routes.md).
- Keep data: [Settings](settings.md) and [Database](database.md).
- React to something the panel does: [Events](events.md).
- Copy a complete plugin: [Complete examples](examples.md).
- Pack and publish it: [Packaging and publishing](publishing.md).

> **Test on a disposable installation first.** Your code runs with the panel's rights while you develop it. A mistake in a plugin can read or change the panel's data.

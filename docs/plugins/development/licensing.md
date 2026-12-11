# Authentication and licensing

A plugin can require the administrator to **authenticate** it before it can be enabled. This is how paid and licensed plugins check a licence. NimVor provides the form and the gate; **you provide the check**, in a file called `auth.php`.

NimVor does not take payments and does not issue licences. You sell the licence however you like (your own site, a shop) and your `auth.php` asks your own licence service whether what the administrator typed is valid.

## How it works

1. `plugin.json` declares the form: `price_usd` (optional) and `auth` with the inputs.
2. The administrator **installs** the plugin from the store. It is installed switched off.
3. Its details window in the store shows the form, built from your declaration (a licence key, an email…). The Plugins page shows "needs authentication" and an **Authenticate** button.
4. The administrator fills the form and presses **Authenticate**. The panel checks each value's type and length (a valid email, a number, at most 500 characters), then runs your function from `auth.php` with **only the values of the inputs you declared**.
5. If your function returns `true`, the panel remembers that the plugin is authenticated, and the administrator can **enable** it. If it returns text, that text is shown (at most 300 characters) and the plugin stays off.
6. Trying to enable an unauthenticated plugin is refused: "This plugin must be authenticated before it can be enabled".

Wrong attempts are limited to **eight per ten minutes** per plugin.

## The files

`plugin.json`:

```json
{
  "name": "my-licensed-plugin",
  "title": "My Licensed Plugin",
  "version": "1.0.0",
  "license": "Proprietary",
  "price_usd": 29,
  "auth": {
    "fields": [
      {"name": "license_key", "label": "Licence key", "type": "password", "required": true, "help": "From your purchase email."},
      {"name": "email", "label": "Account email", "type": "email", "required": false}
    ]
  },
  "permissions": {"plugin.my-licensed-plugin.view": "Use the plugin"}
}
```

`auth.php` (the plugin's top folder, next to `plugin.php`):

```php
<?php

declare(strict_types=1);

return static function (array $values): bool|string {
    // $values holds exactly the declared inputs: ['license_key' => '…', 'email' => '…']
    $ch = curl_init('https://licences.example.com/api/check');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['key' => $values['license_key'], 'email' => $values['email'] ?? '', 'site' => $_SERVER['HTTP_HOST'] ?? '']),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,                 // the administrator is waiting
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    ]);
    $answer = json_decode((string) curl_exec($ch), true);
    curl_close($ch);
    if (!is_array($answer)) {
        return 'The licence server could not be reached. Try again in a moment.';
    }
    return ($answer['valid'] ?? false) === true ? true : (string) ($answer['message'] ?? 'That licence key is not valid.');
};
```

The function must be a closure returned by the file. It returns **`true`** to accept, or **a string** to refuse (the text is shown to the administrator); anything else counts as "Authentication failed.". If it throws, the administrator sees "The plugin's authentication could not run (see the panel log)" and the exception is logged.

## What NimVor stores and what it sends

This is based on the implementation:

| | |
|---|---|
| **What the administrator types** | Sent to **your `auth.php`**, in memory, for that one call. NimVor **does not store the values** and does not write them to the audit log. |
| **What NimVor stores** | Only that the plugin is authenticated: the time and the plugin's version, in the panel's settings. It is forgotten when the plugin is **removed** (installing it again asks again). An **update** does not ask again. |
| **What leaves the server** | **Nothing automatically.** NimVor itself contacts no licence service and sends no credential anywhere. Only what *your* `auth.php` sends (to your own server) leaves the panel. Be open about it in your plugin's description. |
| **What `auth.php` cannot do** | It receives only the array of values. It has **no `PluginContext`**, no `$ctx->setting()` and no database access through NimVor. If the plugin needs the licence key later (to check it again, say), ask for it on the plugin's own settings page and keep it there (see [Settings](settings.md) about secrets). |

NimVor never re-checks the licence after the first authentication: the plugin is "authenticated" until removed. If you need a licence that can expire or be revoked, the plugin must check it itself at run time (for example in a route handler, with your service).

## Plugin behaviour once authenticated

Once enabled, `plugin.php` runs as for any plugin. You can show a "licensed to" line from a setting, or check your service from a page:

```php
$ctx->route('GET', '/', function (Request $request) use ($ctx): Response {
    $licensee = (string) $ctx->setting('licensee', '');
    return $ctx->render('index', ['licensee' => $licensee]);
}, 'plugin.my-licensed-plugin.view');
```

## A complete licensed plugin

`plugins/example-licensed` is a working licensed plugin: an authentication form, an `auth.php` (its demo key is `NIMVOR-DEMO`), a settings page, and a licensed feature (a downloadable server report). Its full source is in [Complete examples](examples.md#a-licensed-commercial-plugin).

## What the store and the review do

- A plugin with a price must declare an `auth` form and include an `auth.php`.
- A reviewer reads `auth.php` as carefully as `plugin.php`: it runs inside the panel with the administrator's rights and receives what they typed.
- The price is shown in US dollars on the plugin's card and in its details.

## Limits

- The inputs are `text`, `password`, `email` and `number`; at most six.
- No "activate with a link" or OAuth flow, and no callback from your server. The administrator types the details.
- No automatic revalidation by NimVor.

<?php

declare(strict_types=1);

use NimVor\Plugins\PluginContext;

return function (PluginContext $ctx): void {
    $ctx->route('GET', '/', fn () => $ctx->render('index', []), 'plugin.example-licensed.view');
    $ctx->nav('Licensed example', 'key', '/', 'plugin.example-licensed.view');
};

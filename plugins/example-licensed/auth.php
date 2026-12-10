<?php

declare(strict_types=1);

/**
 * Authentication of a licensed plugin. The panel runs this when an administrator presses "Authenticate" in the plugin store, and the plugin
 * can be enabled only after it returns true.
 *
 * It receives one array with exactly the inputs declared under "auth" → "fields" in plugin.json (trimmed, checked for type and length) and
 * nothing else. Return true to accept, or a short message (shown to the administrator) to refuse. A real plugin asks its own licence server
 * here, for example with curl; NimVor does not keep the values.
 *
 * This code runs inside the panel with the administrator's rights, like plugin.php, so it is read by a reviewer before a plugin is listed.
 */
return static function (array $values): bool|string {
    if (($values['license_key'] ?? '') !== 'NIMVOR-DEMO') {
        return 'That licence key is not valid. The demo key is NIMVOR-DEMO.';
    }
    return true;
};

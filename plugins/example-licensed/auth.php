<?php

declare(strict_types=1);

/**
 * Authentication of a licensed plugin. The panel runs this when an administrator presses "Authenticate" in the plugin store, and the plugin
 * can be enabled only after it returns true.
 *
 * It receives one array with exactly the inputs declared under "auth" → "fields" in plugin.json (trimmed, checked for type and length) and
 * nothing else: no plugin context, no database, no settings. Return true to accept, or a short message (shown to the administrator) to refuse.
 * NimVor does not keep the values; remember what you need yourself (for example in your own server's records).
 *
 * A real plugin asks its own licence server here, with a short timeout, for example:
 *
 *     $ch = curl_init('https://licences.example.com/api/check');
 *     curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['key' => $values['license_key'], 'email' => $values['email'] ?? '']),
 *         CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
 *     $answer = json_decode((string) curl_exec($ch), true);
 *     return ($answer['valid'] ?? false) === true ? true : (string) ($answer['message'] ?? 'That licence key is not valid.');
 *
 * This code runs inside the panel with the administrator's rights, like plugin.php, so a reviewer reads it before a plugin is listed.
 */
return static function (array $values): bool|string {
    if (($values['license_key'] ?? '') !== 'NIMVOR-DEMO') {
        return 'That licence key is not valid. The demo key is NIMVOR-DEMO.';
    }
    return true;
};

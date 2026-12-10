#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * For whoever publishes a NimVor plugin catalog (the project, or an administrator with a catalog of their own). Needs PHP with sodium.
 *
 *   php scripts/plugin-catalog.php keygen <name>                       writes <name>.secret (keep it private) and prints the public key
 *   php scripts/plugin-catalog.php add <catalog.json> <plugin.tar.gz> <https download URL> [--min-nimvor=2.43.0] [--homepage=https://…]
 *                                                                      adds or replaces the plugin in the catalog from its plugin.json
 *   php scripts/plugin-catalog.php sign <catalog.json> <name>.secret   writes catalog.json.sig, the signature the panel checks
 *   php scripts/plugin-catalog.php verify <catalog.json> <public key hex>
 *
 * Publish catalog.json and catalog.json.sig side by side (the panel reads CATALOG_URL and CATALOG_URL.sig). A server trusts a catalog only
 * when its public key is listed, one per line, in /etc/nimvor/plugin-keys (or is built into PluginCatalogService::PROJECT_KEYS).
 */

function fail(string $m): never
{
    fwrite(STDERR, $m . "\n");
    exit(1);
}

$cmd = $argv[1] ?? '';
switch ($cmd) {
    case 'keygen':
        $name = $argv[2] ?? fail('usage: keygen <name>');
        if (!preg_match('/^[A-Za-z0-9._-]{1,60}$/', $name) || file_exists($name . '.secret')) {
            fail('choose a plain name that is not used yet');
        }
        $kp = sodium_crypto_sign_keypair();
        file_put_contents($name . '.secret', bin2hex(sodium_crypto_sign_secretkey($kp)) . "\n");
        chmod($name . '.secret', 0600);
        echo "Secret key: {$name}.secret (keep it private and backed up; anyone who has it can publish plugins your servers trust)\n";
        echo 'Public key: ' . bin2hex(sodium_crypto_sign_publickey($kp)) . "\n";
        break;

    case 'add':
        [$catalog, $archive, $url] = [$argv[2] ?? '', $argv[3] ?? '', $argv[4] ?? ''];
        if ($catalog === '' || !is_file($archive) || !str_starts_with($url, 'https://')) {
            fail('usage: add <catalog.json> <plugin.tar.gz> <https download URL> [--min-nimvor=X.Y.Z] [--homepage=https://…]');
        }
        $opts = [];
        foreach (array_slice($argv, 5) as $a) {
            if (preg_match('/^--(min-nimvor|homepage)=(.+)$/', $a, $m)) {
                $opts[$m[1]] = $m[2];
            }
        }
        $tmp = sys_get_temp_dir() . '/nvcat-' . bin2hex(random_bytes(4));
        mkdir($tmp);
        (new PharData($archive))->extractTo($tmp);
        $manifest = null;
        foreach ([$tmp . '/plugin.json', ...(glob($tmp . '/*/plugin.json') ?: [])] as $f) {
            if (is_file($f)) {
                $manifest = json_decode((string) file_get_contents($f), true);
                break;
            }
        }
        exec('rm -rf ' . escapeshellarg($tmp));
        if (!is_array($manifest) || !preg_match('/^[a-z][a-z0-9-]{1,39}$/', (string) ($manifest['name'] ?? '')) || !preg_match('/^\d+\.\d+\.\d+$/', (string) ($manifest['version'] ?? ''))) {
            fail('the archive has no valid plugin.json (name and a version like 1.0.0)');
        }
        $entry = ['name' => $manifest['name'], 'title' => $manifest['title'] ?? $manifest['name'], 'version' => $manifest['version'], 'description' => $manifest['description'] ?? '',
            'author' => $manifest['author'] ?? '', 'license' => $manifest['license'] ?? '', 'homepage' => $opts['homepage'] ?? '', 'min_nimvor' => $opts['min-nimvor'] ?? '',
            'download' => $url, 'sha256' => hash_file('sha256', $archive), 'size' => filesize($archive)];
        $d = is_file($catalog) ? json_decode((string) file_get_contents($catalog), true) : ['version' => 1, 'plugins' => []];
        $d['plugins'] = array_values(array_filter($d['plugins'], static fn (array $p): bool => $p['name'] !== $entry['name']));
        $d['plugins'][] = $entry;
        usort($d['plugins'], static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        file_put_contents($catalog, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        echo "{$entry['name']} {$entry['version']} added; now sign the catalog again.\n";
        break;

    case 'sign':
        [$catalog, $secret] = [$argv[2] ?? '', $argv[3] ?? ''];
        if (!is_file($catalog) || !is_file($secret)) {
            fail('usage: sign <catalog.json> <name>.secret');
        }
        $key = hex2bin(trim((string) file_get_contents($secret))) ?: fail('the secret key file is not valid');
        file_put_contents($catalog . '.sig', base64_encode(sodium_crypto_sign_detached((string) file_get_contents($catalog), $key)) . "\n");
        echo "{$catalog}.sig written.\n";
        break;

    case 'verify':
        [$catalog, $pub] = [$argv[2] ?? '', strtolower($argv[3] ?? '')];
        if (!is_file($catalog) || !is_file($catalog . '.sig') || !preg_match('/^[0-9a-f]{64}$/', $pub)) {
            fail('usage: verify <catalog.json> <public key hex>');
        }
        $sig = base64_decode(trim((string) file_get_contents($catalog . '.sig')), true);
        $ok = $sig !== false && strlen($sig) === SODIUM_CRYPTO_SIGN_BYTES && sodium_crypto_sign_verify_detached($sig, (string) file_get_contents($catalog), hex2bin($pub));
        echo $ok ? "The signature is valid.\n" : "The signature does NOT match.\n";
        exit($ok ? 0 : 1);

    default:
        fail("usage: keygen | add | sign | verify (see the comment at the top of this file)");
}

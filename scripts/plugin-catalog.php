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
 *   PLUGIN_SIGNER_TOKEN=... php scripts/plugin-catalog.php sync <name>.secret [--site=https://nimvor.com] [--keep=DIR]
 *                                                                      the nimvor.com plugin store: fetches what the reviewers approved,
 *                                                                      downloads and checks every archive, shows what you are about to
 *                                                                      sign, asks you to type "yes", signs on this computer with the secret
 *                                                                      key and posts the signed catalog to the site. The key never leaves
 *                                                                      this computer; the site checks the signature with the public key.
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

    case 'sync':
        sync($argv);
        break;

    default:
        fail("usage: keygen | add | sign | verify | sync (see the comment at the top of this file)");
}


/** @return array{0: int, 1: string} HTTP status and body */
function http(string $method, string $url, string $token, ?string $body = null): array
{
    // https only; plain http is accepted for this computer's own address (a site being tried out locally).
    if (!str_starts_with($url, 'https://') && !preg_match('#^http://(?:127\.0\.0\.1|localhost)(?::\d+)?/#', $url)) {
        fail('Only https:// addresses are used: ' . $url);
    }
    $ch = curl_init($url);
    $headers = ['Authorization: Bearer ' . $token, 'Content-Type: application/json'];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_USERAGENT => 'NimVor plugin signer']);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $out = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, is_string($out) ? $out : ''];
}

function sync(array $argv): void
{
    $secret = $argv[2] ?? '';
    $site = 'https://nimvor.com';
    $keep = '';
    foreach (array_slice($argv, 3) as $a) {
        if (preg_match('/^--site=(https:\/\/[a-z0-9.-]+|http:\/\/(?:127\.0\.0\.1|localhost)(?::\d+)?)$/i', $a, $m)) {
            $site = rtrim($m[1], '/');
        } elseif (preg_match('/^--keep=(.+)$/', $a, $m)) {
            $keep = $m[1];
        }
    }
    $token = (string) getenv('PLUGIN_SIGNER_TOKEN');
    if (!is_file($secret) || strlen($token) < 32) {
        fail("usage: PLUGIN_SIGNER_TOKEN=<token from the site's configuration> php scripts/plugin-catalog.php sync <name>.secret [--site=https://nimvor.com] [--keep=DIR]");
    }
    $key = hex2bin(trim((string) file_get_contents($secret))) ?: fail('the secret key file is not valid');
    [$code, $body] = http('GET', $site . '/api/v1/plugins/approved', $token);
    $d = json_decode($body, true);
    if ($code !== 200 || !is_array($d) || !is_array($d['plugins'] ?? null)) {
        fail("The site did not give the approved list (HTTP $code).");
    }
    // One entry per plugin: the newest approved version.
    $latest = [];
    foreach ($d['plugins'] as $p) {
        if (!isset($latest[$p['name']]) || version_compare($p['version'], $latest[$p['name']]['version'], '>')) {
            $latest[$p['name']] = $p;
        }
    }
    ksort($latest);
    echo "Approved on $site: " . count($latest) . " plugin(s)\n\n";
    $entries = [];
    foreach ($latest as $p) {
        $bytes = '';
        [$c, $bytes] = http('GET', $site . '/api/v1/plugins/archive/' . (int) $p['id'], $token);
        if ($c !== 200 || hash('sha256', $bytes) !== $p['sha256'] || strlen($bytes) !== (int) $p['size']) {
            fail("{$p['name']} {$p['version']}: the archive the site holds does not match the approved checksum (HTTP $c). Nothing was signed.");
        }
        $tmp = sys_get_temp_dir() . '/nvsign-' . bin2hex(random_bytes(4));
        mkdir($tmp);
        file_put_contents($tmp . '.tar.gz', $bytes);
        $files = [];
        $manifest = null;
        try {
            $ph = new PharData($tmp . '.tar.gz');
            foreach (new RecursiveIteratorIterator($ph) as $f) {
                $files[] = substr((string) $f, strlen('phar://' . $tmp . '.tar.gz/'));
            }
            $ph->extractTo($tmp);
            foreach ([$tmp . '/plugin.json', ...(glob($tmp . '/*/plugin.json') ?: [])] as $f) {
                if (is_file($f)) {
                    $manifest = json_decode((string) file_get_contents($f), true);
                    break;
                }
            }
        } catch (Throwable $e) {
            fail("{$p['name']} {$p['version']}: the archive cannot be read: " . $e->getMessage());
        }
        if ($keep !== '') {
            @mkdir($keep, 0700, true);
            copy($tmp . '.tar.gz', rtrim($keep, '/') . '/' . $p['name'] . '-' . $p['version'] . '.tar.gz');
        }
        exec('rm -rf ' . escapeshellarg($tmp) . ' ' . escapeshellarg($tmp . '.tar.gz'));
        if (!is_array($manifest) || ($manifest['name'] ?? '') !== $p['name'] || ($manifest['version'] ?? '') !== $p['version']) {
            fail("{$p['name']} {$p['version']}: the plugin.json inside the archive does not say this name and version. Nothing was signed.");
        }
        echo sprintf("  %-24s %-8s %s\n", $p['name'], $p['version'], $p['listed'] ? '(already published)' : 'NEW');
        echo "      title:   {$p['title']}\n      licence: {$p['license']}   size: {$p['size']} bytes   files: " . count($files) . "\n      sha256:  {$p['sha256']}\n";
        echo '      files:   ' . implode(', ', array_slice($files, 0, 12)) . (count($files) > 12 ? ', …' : '') . "\n\n";
        if (isset($p['entry']) && is_array($p['entry'])) {
            // The exact entry the site wants (store fields included): copied as it is, so a field the site adds later needs no change here.
            if (($p['entry']['name'] ?? '') !== $p['name'] || ($p['entry']['version'] ?? '') !== $p['version'] || ($p['entry']['sha256'] ?? '') !== $p['sha256']) {
                fail("{$p['name']} {$p['version']}: the entry the site gave does not match the plugin it describes. Nothing was signed.");
            }
            $entries[] = $p['entry'];
            continue;
        }
        $entries[] = ['name' => $p['name'], 'title' => $p['title'], 'version' => $p['version'], 'description' => $p['description'], 'author' => $p['author'], 'license' => $p['license'],
            'homepage' => $p['homepage'], 'min_nimvor' => $p['min_nimvor'], 'download' => $p['download'], 'sha256' => $p['sha256'], 'size' => (int) $p['size']];
    }
    $catalog = json_encode(['version' => 1, 'plugins' => $entries], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    echo "Signing this catalog makes every NimVor panel that trusts your key offer these plugins. A reviewer approved them on the site;\n"
        . "you are the second check. Use --keep=DIR to save the archives and read them first.\n";
    echo 'Type yes to sign and publish: ';
    if (trim((string) fgets(STDIN)) !== 'yes') {
        fail('Nothing was signed.');
    }
    $sig = base64_encode(sodium_crypto_sign_detached($catalog, $key));
    [$code, $res] = http('POST', $site . '/api/v1/plugins/catalog', $token, (string) json_encode(['catalog' => $catalog, 'signature' => $sig]));
    $r = json_decode($res, true);
    if ($code !== 200 || empty($r['ok'])) {
        fail("The site refused the catalog (HTTP $code): " . implode(' ', (array) ($r['problems'] ?? [$res])));
    }
    echo "Published: $site/plugins/catalog.json\n";
}

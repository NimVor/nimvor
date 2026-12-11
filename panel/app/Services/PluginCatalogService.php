<?php

declare(strict_types=1);

namespace NimVor\Services;

use Closure;
use NimVor\Agent\AgentClient;
use NimVor\Plugins\PluginManager;
use NimVor\Support\UserFacingException;

/**
 * The plugin store. A plugin is PHP that runs inside the panel with full access to it, so nothing is installed that the project (or a
 * publisher the server's administrator chose) has not signed:
 *
 *  - the catalog (`catalog.json`) has a detached Ed25519 signature (`catalog.json.sig`, base64) that must verify with one of the trusted
 *    public keys: the project's (built in, below) or those listed one per line in `plugin-keys` next to the panel's configuration, which
 *    only root can write. Without a trusted key the store is closed and says so;
 *  - the catalog gives each archive's SHA-256 and size; the archive is downloaded over HTTPS from nimvor.com or GitHub only, must match both, and is
 *    checked again by the agent, which unpacks it (files and folders only) as root's own, so the panel account cannot change a plugin
 *    afterwards;
 *  - an installed plugin stays disabled until an administrator enables it, as with a plugin put there by hand.
 */
final class PluginCatalogService
{
    /** Categories a plugin may name (plugin.json "category"); the same list the plugin store site checks. */
    public const CATEGORIES = ['monitoring' => 'Monitoring', 'security' => 'Security', 'backup' => 'Backup', 'performance' => 'Performance', 'integration' => 'Integrations', 'developer' => 'Developer tools', 'utility' => 'Utilities', 'other' => 'Other'];
    public const AUTH_TYPES = ['text', 'password', 'email', 'number'];
    /** Pictures of a store plugin live on the plugin store site only (the panel's content policy lets the store page load them from there). */
    public const MEDIA_PREFIX = 'https://nimvor.com/plugins/media/';
    public const DEFAULT_URL = 'https://nimvor.com/plugins/catalog.json';
    /** The project's catalog-signing public keys (Ed25519, hex). Only public keys belong here; the secret key stays offline with the maintainer. */
    public const PROJECT_KEYS = ['ea2d93701977b888df3782b5b9fd725b84c3d58dcaf7d8fe8701fcd51371bcbb'];
    public const MAX_AGE = 3600;
    public const MAX_CATALOG = 512 * 1024;
    public const MAX_ARCHIVE = 8 * 1024 * 1024;

    /** @var Closure(string, int): array{0: int, 1: ?string} */
    private Closure $fetch;

    /** @param (Closure(string, int): array{0: int, 1: ?string})|null $fetch returns [HTTP status, body] for a URL and a size limit */
    public function __construct(
        private readonly AgentClient $agent,
        private readonly PluginManager $plugins,
        private readonly AuditLogger $audit,
        /** The panel's data folder (where its database is): the catalog is kept in cache/ and the agent reads archives from plugin-staging/ in it. */
        private readonly string $stateDir,
        private readonly string $keyFile,
        private readonly string $currentVersion,
        private readonly string $url = self::DEFAULT_URL,
        ?Closure $fetch = null,
        /** @var list<string> the project's keys; replaced only by tests */
        private readonly array $projectKeys = self::PROJECT_KEYS,
    ) {
        $this->fetch = $fetch ?? static function (string $u, int $limit): array {
            $ch = curl_init($u);
            $body = '';
            curl_setopt_array($ch, [CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'NimVor plugin store',
                CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$body, $limit): int {
                    $body .= $chunk;
                    return strlen($body) > $limit ? 0 : strlen($chunk);
                }]);
            $ok = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return [$code, $ok === false ? null : $body];
        };
    }

    /** @return list<string> trusted public keys (hex) */
    public function trustedKeys(): array
    {
        $keys = $this->projectKeys;
        foreach (@file($this->keyFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = strtolower(trim(explode('#', $line)[0]));
            if (preg_match('/^[0-9a-f]{64}$/', $line)) {
                $keys[] = $line;
            }
        }
        return array_values(array_unique($keys));
    }

    /**
     * The signed catalog: ['state' => ok|closed|unreachable|invalid, 'plugins' => list, 'message' => string]. Kept for an hour.
     *
     * @return array{state: string, plugins: list<array<string, mixed>>, message: string}
     */
    public function catalog(bool $refresh = false): array
    {
        if ($this->trustedKeys() === []) {
            return ['state' => 'closed', 'plugins' => [], 'message' => 'No publisher key is trusted on this server, so the store is closed. To trust a catalog, put its public key (64 hex characters) in ' . $this->keyFile . '.'];
        }
        $cache = $this->stateDir . '/cache/plugin-catalog.json';
        if (!$refresh && is_file($cache) && filemtime($cache) > time() - self::MAX_AGE) {
            $d = json_decode((string) @file_get_contents($cache), true);
            if (is_array($d) && isset($d['plugins'])) {
                return ['state' => 'ok', 'plugins' => $d['plugins'], 'message' => ''];
            }
        }
        [$code, $body] = ($this->fetch)($this->url, self::MAX_CATALOG);
        [$scode, $sig] = ($this->fetch)($this->url . '.sig', 4096);
        if ($code === 404) {
            // The store answers, but nothing has been signed and published yet.
            return ['state' => 'empty', 'plugins' => [], 'message' => 'No plugin has been published to the store yet. Plugins appear here once the project has reviewed and signed them; check again later.'];
        }
        if ($code !== 200 || $body === null || $scode !== 200 || $sig === null) {
            return ['state' => 'unreachable', 'plugins' => [], 'message' => 'The catalog could not be fetched (' . ($code !== 200 ? 'HTTP ' . $code : 'HTTP ' . $scode) . ').'];
        }
        if (!$this->verified($body, trim($sig))) {
            return ['state' => 'invalid', 'plugins' => [], 'message' => 'The catalog is not signed by a trusted publisher; it was ignored.'];
        }
        $d = json_decode($body, true);
        if (!is_array($d) || (int) ($d['version'] ?? 0) !== 1 || !is_array($d['plugins'] ?? null)) {
            return ['state' => 'invalid', 'plugins' => [], 'message' => 'The catalog is not in a form this version understands.'];
        }
        $plugins = [];
        foreach ($d['plugins'] as $p) {
            $p = self::entry($p);
            if ($p !== null) {
                $plugins[$p['name']] = $p;
            }
        }
        ksort($plugins);
        $plugins = array_values($plugins);
        if (!is_dir(dirname($cache))) {
            @mkdir(dirname($cache), 0o750, true);
        }
        @file_put_contents($cache, (string) json_encode(['plugins' => $plugins]), LOCK_EX);
        return ['state' => 'ok', 'plugins' => $plugins, 'message' => ''];
    }

    private function verified(string $body, string $sigB64): bool
    {
        $sig = base64_decode($sigB64, true);
        if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }
        foreach ($this->trustedKeys() as $hex) {
            $key = hex2bin($hex);
            if ($key !== false && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES && sodium_crypto_sign_verify_detached($sig, $body, $key)) {
                return true;
            }
        }
        return false;
    }

    /**
     * One catalog entry in the form the panel uses, or null when anything about it is not as required (it is then left out, not guessed at).
     *
     * @return array<string, mixed>|null
     */
    private static function entry(mixed $p): ?array
    {
        if (!is_array($p)) {
            return null;
        }
        $name = (string) ($p['name'] ?? '');
        $ver = (string) ($p['version'] ?? '');
        $url = (string) ($p['download'] ?? '');
        $sha = strtolower((string) ($p['sha256'] ?? ''));
        $size = (int) ($p['size'] ?? 0);
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
        $hostOk = in_array($host, ['nimvor.com', 'github.com'], true) || str_ends_with($host, '.githubusercontent.com');
        if (!preg_match(PluginManager::NAME, $name) || !preg_match('/^\d+\.\d+\.\d+$/', $ver) || !str_starts_with($url, 'https://') || !$hostOk
            || !preg_match('/^[0-9a-f]{64}$/', $sha) || $size < 1 || $size > self::MAX_ARCHIVE) {
            return null;
        }
        $min = (string) ($p['min_nimvor'] ?? '');
        $category = (string) ($p['category'] ?? '');
        $tags = [];
        foreach (array_slice(is_array($p['tags'] ?? null) ? $p['tags'] : [], 0, 5) as $t) {
            if (is_string($t) && preg_match('/^[a-z0-9-]{2,20}$/', $t)) {
                $tags[] = $t;
            }
        }
        $price = is_int($p['price_usd'] ?? null) || is_float($p['price_usd'] ?? null) ? round((float) $p['price_usd'], 2) : 0.0;
        $price = $price >= 0.5 && $price <= 999.99 ? $price : 0.0;
        $shots = [];
        foreach (array_slice(is_array($p['screenshots'] ?? null) ? $p['screenshots'] : [], 0, 4) as $u) {
            if (self::media($u)) {
                $shots[] = $u;
            }
        }
        $updated = (string) ($p['updated'] ?? '');
        return [
            'name' => $name, 'version' => $ver, 'title' => mb_substr((string) ($p['title'] ?? $name), 0, 80), 'description' => mb_substr((string) ($p['description'] ?? ''), 0, 400),
            'author' => mb_substr((string) ($p['author'] ?? ''), 0, 80), 'license' => mb_substr((string) ($p['license'] ?? ''), 0, 40),
            'homepage' => str_starts_with((string) ($p['homepage'] ?? ''), 'https://') ? (string) $p['homepage'] : '',
            'min_nimvor' => preg_match('/^\d+\.\d+\.\d+$/', $min) ? $min : '', 'download' => $url, 'sha256' => $sha, 'size' => $size,
            'category' => isset(self::CATEGORIES[$category]) ? $category : '', 'tags' => $tags, 'price_usd' => $price,
            'auth_fields' => self::authFields($p['auth_fields'] ?? []),
            'icon' => self::media($p['icon'] ?? null) ? (string) $p['icon'] : '', 'screenshots' => $shots,
            'changelog' => mb_substr(trim((string) ($p['changelog'] ?? '')), 0, 2000),
            'updated' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $updated) ? $updated : '',
        ];
    }

    private static function media(mixed $u): bool
    {
        return is_string($u) && preg_match('#^' . preg_quote(self::MEDIA_PREFIX, '#') . '[a-f0-9]{32}\.(png|jpg|webp)$#', $u) === 1;
    }

    /**
     * The inputs a paid plugin asks for before it may be enabled (plugin.json "auth"). Anything not as required is left out.
     *
     * @return list<array{name: string, label: string, type: string, required: bool, help: string}>
     */
    public static function authFields(mixed $fields): array
    {
        $out = [];
        $seen = [];
        foreach (array_slice(is_array($fields) ? $fields : [], 0, 6) as $f) {
            if (!is_array($f)) {
                continue;
            }
            $name = (string) ($f['name'] ?? '');
            $type = (string) ($f['type'] ?? 'text');
            if (!preg_match('/^[a-z][a-z0-9_]{1,30}$/', $name) || isset($seen[$name]) || !in_array($type, self::AUTH_TYPES, true)) {
                continue;
            }
            $seen[$name] = true;
            $out[] = ['name' => $name, 'label' => mb_substr(trim((string) ($f['label'] ?? $name)), 0, 40), 'type' => $type, 'required' => ($f['required'] ?? true) !== false,
                'help' => mb_substr(trim((string) ($f['help'] ?? '')), 0, 200)];
        }
        return $out;
    }

    /**
     * Installs (or updates) a plugin from the catalog. It stays disabled.
     *
     * @return array{name: string, version: string}
     */
    public function install(string $name, ?int $userId): array
    {
        $c = $this->catalog();
        if ($c['state'] !== 'ok') {
            throw new UserFacingException($c['message']);
        }
        $entry = null;
        foreach ($c['plugins'] as $p) {
            if ($p['name'] === $name) {
                $entry = $p;
            }
        }
        if ($entry === null) {
            throw new UserFacingException('That plugin is not in the catalog.');
        }
        if ($entry['min_nimvor'] !== '' && version_compare($this->currentVersion, $entry['min_nimvor'], '<')) {
            throw new UserFacingException($entry['title'] . ' needs NimVor ' . $entry['min_nimvor'] . ' or newer; this is ' . $this->currentVersion . '.');
        }
        if (isset($this->plugins->discover()[$name]) && !$this->isFromStore($name)) {
            $dir = $this->plugins->directory() . '/' . $name;
            throw new UserFacingException($entry['title'] . ' was installed by hand in ' . $dir . ', and the store does not replace what it did not install. To use the store\'s copy: disable the plugin, remove that folder as root (sudo rm -rf ' . $dir . ') and install it from the store.');
        }
        [$code, $body] = ($this->fetch)($entry['download'], self::MAX_ARCHIVE);
        if ($code !== 200 || $body === null) {
            throw new UserFacingException('The plugin could not be downloaded (HTTP ' . $code . ').');
        }
        if (strlen($body) !== $entry['size'] || !hash_equals($entry['sha256'], hash('sha256', $body))) {
            $this->audit->record('plugin.store_install', 'plugin', $name, AuditLogger::FAILURE, ['reason' => 'checksum']);
            throw new UserFacingException('The downloaded file does not match the catalog (size or checksum), so it was not installed.');
        }
        $dir = $this->stateDir . '/plugin-staging';
        if (!is_dir($dir) && !@mkdir($dir, 0o700, true) && !is_dir($dir)) {
            throw new UserFacingException('The staging folder could not be created.');
        }
        $file = $dir . '/' . $name . '.tar.gz';
        if (@file_put_contents($file, $body, LOCK_EX) === false) {
            throw new UserFacingException('The download could not be saved for installation.');
        }
        @chmod($file, 0o600);
        try {
            $this->agent->call('plugins.install', ['name' => $name, 'sha256' => $entry['sha256']], 60);
        } finally {
            @unlink($file);
        }
        $this->audit->record('plugin.store_install', 'plugin', $name, AuditLogger::SUCCESS, ['version' => $entry['version'], 'sha256' => $entry['sha256']], $userId);
        return ['name' => $name, 'version' => $entry['version']];
    }

    /** Removes a plugin the store installed (it is switched off first). */
    public function remove(string $name, ?int $userId): void
    {
        if (!preg_match(PluginManager::NAME, $name)) {
            throw new UserFacingException('Unknown plugin.');
        }
        try {
            $this->plugins->setEnabled($name, false, $userId);
        } catch (\InvalidArgumentException) {
            // Not installed as far as the panel can see; the agent decides.
        }
        $this->agent->call('plugins.remove', ['name' => $name], 30);
        $this->plugins->forgetAuth($name, $userId);
        $this->audit->record('plugin.store_remove', 'plugin', $name, AuditLogger::SUCCESS, [], $userId);
    }

    /** Is this plugin one the store installed (its folder holds the store's marker)? */
    public function isFromStore(string $name): bool
    {
        return is_file($this->plugins->directory() . '/' . $name . '/.nimvor-store');
    }
}

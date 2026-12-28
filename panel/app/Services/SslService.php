<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Agent\AgentException;
use NimVor\Support\UserFacingException;

/**
 * HTTPS for NimVor websites.
 *
 * Flow: obtain/validate the certificate on the agent → switch the website
 * to HTTPS through WebsiteService (which regenerates the Nginx config and
 * only reloads after nginx -t) → on any failure the website stays as it was.
 */
final class SslService
{
    /** The DNS a wildcard certificate can be proved with: label, and what it needs. */
    public const WILDCARD_DNS = [
        'local' => ['This server\'s DNS', 'The domain\'s zone is served by NimVor\'s DNS server here and its name servers point to this server.'],
        'cloudflare' => ['Cloudflare', 'The domain is in the Cloudflare account whose API token is connected on the Cloudflare page.'],
    ];

    public function __construct(
        private readonly AgentClient $agent,
        private readonly WebsiteService $sites,
        private readonly AuditLogger $audit,
        private readonly SettingsService $settings,
        private readonly WebsiteRepository $repo,
        private readonly CloudflareService $cloudflare,
        private readonly CloudflareSiteService $siteCloudflare,
        private readonly DnsService $dns,
    ) {
    }

    /**
     * What a wildcard certificate can use for this website, and whether it has one.
     *
     * @param array<string, mixed> $site
     * @return array{local: bool, cloudflare: bool, active: bool}
     */
    public function wildcardOptions(array $site, ?array $cert): array
    {
        $names = array_map('strtolower', (array) ($cert['dns_names'] ?? []));
        return [
            'local' => $this->dns->zoneForName((string) $site['domain']) !== null,
            // The website's own Cloudflare token, or the server's (an administrator's).
            'cloudflare' => $this->siteCloudflare->connection($site) !== null || $this->cloudflare->connected(),
            'active' => in_array('*.' . strtolower((string) $site['domain']), $names, true),
        ];
    }

    /**
     * Issues example.com and *.example.com with a DNS challenge, replaces the website's certificate with it, and lets the website's
     * subdomains use it too. certbot renews it with the same DNS, with nobody present.
     *
     * @param array<string, mixed> $site
     * @return int the number of subdomain websites switched to the wildcard certificate
     */
    public function issueWildcard(array $site, string $dns, string $email, bool $staging): int
    {
        if (!isset(self::WILDCARD_DNS[$dns])) {
            throw new UserFacingException('Choose where the domain\'s DNS is.');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new UserFacingException('Enter a valid email address for expiry notices, or leave it empty.');
        }
        $domain = (string) $site['domain'];
        try {
            if ($dns === 'cloudflare') {
                // The website's own token first (a customer's), else the server's.
                $token = $this->siteCloudflare->connection($site) !== null ? $this->siteCloudflare->credential($site) : ($this->cloudflare->connected() ? $this->cloudflare->credential() : '');
                if ($token === '') {
                    throw new UserFacingException('Cloudflare is not connected.', 'Add an API token on the website\'s Cloudflare page first (it needs permission to edit DNS for this domain).');
                }
                // The token is stored on the server (readable by root only), so renewals do not need the panel.
                $this->agent->call('ssl.dns_credentials', ['provider' => 'cloudflare', 'token' => $token, 'domain' => $domain]);
            }
            $res = (array) $this->agent->call('ssl.wildcard_issue', ['cert_name' => $domain, 'dns' => $dns, 'email' => $email, 'staging' => $staging, 'provider' => $this->provider()], 520);
        } catch (AgentException $e) {
            $this->audit->record('ssl.wildcard', 'website', (string) $site['id'], AuditLogger::FAILURE, ['domain' => $domain, 'dns' => $dns, 'error' => $e->getMessage()]);
            throw $e;
        }
        $cert = ['https' => true, 'force_https' => true, 'ssl_mode' => 'letsencrypt', 'cert_file' => (string) $res['cert_file'], 'key_file' => (string) $res['key_file']];
        $this->sites->patch($site, $cert, 'ssl.enable');
        // Subdomain websites use the wildcard certificate too, unless they carry an uploaded one of their own.
        $switched = 0;
        foreach ($this->repo->children((int) $site['server_id'], (int) $site['id']) as $child) {
            if (!str_ends_with((string) $child['domain'], '.' . $domain) || $child['ssl_mode'] === 'custom') {
                continue;
            }
            try {
                $this->sites->patch($child, $cert, 'ssl.enable');
                $switched++;
            } catch (\Throwable) {
                // One subdomain that cannot be switched does not undo the certificate; it keeps what it had.
            }
        }
        $this->audit->record('ssl.wildcard', 'website', (string) $site['id'], AuditLogger::SUCCESS, ['domain' => $domain, 'dns' => $dns, 'staging' => $staging, 'subdomains' => $switched]);
        return $switched;
    }

    /** The configured ACME certificate authority (letsencrypt by default). */
    private function provider(): string
    {
        return $this->settings->string('acme_provider') ?: 'letsencrypt';
    }

    /** @param array<string, mixed> $site */
    public function issue(array $site, string $email, bool $includeAliases, bool $staging): void
    {
        if (!empty($site['is_local'])) {
            throw new UserFacingException('A public certificate authority cannot certify a local domain.', 'Use a certificate from the local CA: website Settings, Local domain.');
        }
        if (!$site['enabled']) {
            throw new UserFacingException('Enable the website first.', 'Let\'s Encrypt must reach it over HTTP to verify the domain.');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new UserFacingException('Enter a valid email address for expiry notices, or leave it empty.');
        }
        if ($this->wildcardOptions($site, $this->certificate($site))['active']) {
            throw new UserFacingException('This website has a wildcard certificate.', 'Issuing a normal certificate would drop the wildcard names. Use Renew now, or issue the wildcard certificate again.');
        }
        $names = array_merge([$site['domain']], $includeAliases ? $site['aliases'] : []);
        try {
            $res = (array) $this->agent->call('ssl.issue', ['cert_name' => $site['domain'], 'names' => $names, 'email' => $email, 'staging' => $staging, 'provider' => $this->provider()], 320);
        } catch (AgentException $e) {
            $this->audit->record('ssl.issue', 'website', (string) $site['id'], AuditLogger::FAILURE, ['domain' => $site['domain'], 'error' => $e->getMessage()]);
            throw $e;
        }
        $this->sites->patch($site, [
            'https' => true,
            'force_https' => true,
            'ssl_mode' => 'letsencrypt',
            'cert_file' => (string) $res['cert_file'],
            'key_file' => (string) $res['key_file'],
        ], 'ssl.enable');
        $this->audit->record('ssl.issue', 'website', (string) $site['id'], AuditLogger::SUCCESS, ['domain' => $site['domain'], 'names' => $names, 'staging' => $staging]);
    }

    /** @param array<string, mixed> $site */
    public function installCustom(array $site, string $cert, string $key, string $chain): void
    {
        if (trim($cert) === '' || trim($key) === '') {
            throw new UserFacingException('Paste both the certificate and its private key.');
        }
        $res = (array) $this->agent->call('ssl.custom', ['name' => $site['domain'], 'certificate' => $cert, 'private_key' => $key, 'chain' => $chain, 'domain' => $site['domain']]);
        $this->sites->patch($site, [
            'https' => true,
            'ssl_mode' => 'custom',
            'cert_file' => (string) $res['cert_file'],
            'key_file' => (string) $res['key_file'],
        ], 'ssl.custom');
    }

    /**
     * Install a certificate for a key made on the server (the CA's
     * certificate for its CSR, or its self-signed certificate).
     *
     * @param array<string, mixed> $site
     */
    public function installFromKey(array $site, string $keyId, string $cert, string $chain, bool $selfSigned): void
    {
        if (!$selfSigned && trim($cert) === '') {
            throw new UserFacingException('Paste the certificate the certificate authority issued for this key.');
        }
        try {
            $res = (array) $this->agent->call('ssl.custom', ['name' => $site['domain'], 'key_id' => $keyId, 'certificate' => $selfSigned ? '' : $cert, 'chain' => $selfSigned ? '' : $chain, 'use_self_signed' => $selfSigned, 'domain' => $site['domain']]);
        } catch (AgentException $e) {
            $this->audit->record('ssl.install_key', 'website', (string) $site['id'], AuditLogger::FAILURE, ['domain' => $site['domain'], 'key_id' => $keyId, 'error' => $e->getMessage()]);
            throw $e;
        }
        $this->sites->patch($site, [
            'https' => true,
            'ssl_mode' => 'custom',
            'cert_file' => (string) $res['cert_file'],
            'key_file' => (string) $res['key_file'],
        ], 'ssl.custom');
        $this->audit->record('ssl.install_key', 'website', (string) $site['id'], AuditLogger::SUCCESS, ['domain' => $site['domain'], 'key_id' => $keyId, 'self_signed' => $selfSigned]);
    }

    /** @param array<string, mixed> $site */
    public function renew(array $site): void
    {
        if ($site['ssl_mode'] !== 'letsencrypt') {
            throw new UserFacingException('Only Let\'s Encrypt certificates can be renewed automatically. Upload a new certificate instead.');
        }
        $this->agent->call('ssl.renew', ['cert_name' => $site['domain']], 320);
        $this->audit->record('ssl.renew', 'website', (string) $site['id'], AuditLogger::SUCCESS, ['domain' => $site['domain']]);
    }

    /** @param array<string, mixed> $site */
    public function disable(array $site, bool $deleteCertificate): void
    {
        $mode = $site['ssl_mode'];
        $this->sites->patch($site, ['https' => false, 'force_https' => false, 'hsts' => false, 'ssl_mode' => 'none', 'cert_file' => '', 'key_file' => ''], 'ssl.disable');
        if ($deleteCertificate && $mode === 'letsencrypt') {
            $this->agent->call('ssl.delete', ['cert_name' => $site['domain']]);
        }
    }

    /** @param array<string, mixed> $site */
    public function securityHeaders(array $site, bool $on): void
    {
        $this->sites->patch($site, ['security_headers' => $on], 'website.security_headers');
    }

    /** @param array<string, mixed> $site */
    public function options(array $site, bool $force, bool $hsts): void
    {
        if (!$site['https']) {
            throw new UserFacingException('Enable HTTPS first.');
        }
        $this->sites->patch($site, ['force_https' => $force, 'hsts' => $hsts && $force], 'ssl.options');
    }

    /**
     * @param array<string, mixed> $site
     * @return array<string, mixed>|null
     */
    public function certificate(array $site): ?array
    {
        if (!$site['https'] || $site['cert_file'] === '') {
            return null;
        }
        try {
            return (array) $this->agent->call('ssl.inspect', ['cert_file' => $site['cert_file'], 'key_file' => $site['key_file']]);
        } catch (AgentException) {
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    public function renewalStatus(): ?array
    {
        try {
            return (array) $this->agent->call('ssl.renewal_status');
        } catch (AgentException) {
            return null;
        }
    }
}

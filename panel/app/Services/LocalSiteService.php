<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Database\Connection;
use NimVor\Support\UserFacingException;

/**
 * Local domains as websites: a name such as project.test that resolves on this server, with an optional certificate from
 * the local CA. Only server administrators create them; a public certificate authority cannot certify these names.
 */
final class LocalSiteService
{
    /** Endings reserved for local use (the agent's list, localdns.status "suffixes"). */
    public const SUFFIXES = ['test', 'localhost', 'internal', 'lan', 'example', 'home.arpa'];

    public function __construct(
        private readonly AgentClient $agent,
        private readonly Connection $db,
        private readonly WebsiteService $sites,
        private readonly AuditLogger $audit,
    ) {
    }

    public static function isLocalName(string $name): bool
    {
        $name = rtrim(strtolower(trim($name)), '.');
        foreach (self::SUFFIXES as $suffix) {
            if ($name === $suffix || str_ends_with($name, '.' . $suffix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Make the website's name resolve on this server and, when asked, give it a certificate from the local CA.
     * The website exists already, so what fails is reported and can be done again from the website's Settings.
     *
     * @param array<string, mixed> $site
     * @return list<string> what did not work
     */
    public function enable(array $site, string $address, bool $wildcard, bool $certificate): array
    {
        $name = (string) $site['domain'];
        $this->db->run('UPDATE websites SET is_local = 1 WHERE id = ?', [(int) $site['id']]);
        $problems = [];
        try {
            $wish = ['name' => $name, 'wildcard' => $wildcard] + ($address !== '' ? ['address' => $address] : []);
            $this->agent->call('localdns.add', $wish, 90);
            $this->audit->record('localdomain.add', 'website', (string) $site['id'], AuditLogger::SUCCESS, ['name' => $name, 'wildcard' => $wildcard]);
        } catch (UserFacingException $e) {
            $this->audit->record('localdomain.add', 'website', (string) $site['id'], AuditLogger::FAILURE, ['name' => $name, 'error' => $e->getMessage()]);
            return ['The name does not resolve yet: ' . $e->getMessage()];
        }
        if ($certificate) {
            try {
                $this->certificate($site);
            } catch (UserFacingException $e) {
                $problems[] = 'HTTPS is not on: ' . $e->getMessage();
            }
        }
        return $problems;
    }

    /**
     * Issue (or reuse) the local CA's certificate for the name and switch the website to HTTPS with it.
     *
     * @param array<string, mixed> $site
     */
    public function certificate(array $site): void
    {
        $name = (string) $site['domain'];
        $issued = (array) $this->agent->call('localdns.certificate', ['name' => $name, 'create_ca' => true], 90);
        $files = (array) $this->agent->call('localca.install', ['id' => (string) ($issued['id'] ?? ''), 'domain' => $name], 60);
        $this->sites->patch($site, ['https' => true, 'ssl_mode' => 'custom', 'cert_file' => (string) ($files['cert_file'] ?? ''), 'key_file' => (string) ($files['key_file'] ?? '')], 'ssl.local');
        $this->audit->record('localdomain.certificate', 'website', (string) $site['id'], AuditLogger::SUCCESS, ['name' => $name]);
    }

    /**
     * Stop resolving the name. The website and its files stay.
     *
     * @param array<string, mixed> $site
     */
    public function disable(array $site): void
    {
        $this->agent->call('localdns.remove', ['name' => (string) $site['domain']], 90);
        $this->db->run('UPDATE websites SET is_local = 0 WHERE id = ?', [(int) $site['id']]);
        $this->audit->record('localdomain.remove', 'website', (string) $site['id'], AuditLogger::SUCCESS, ['name' => (string) $site['domain']]);
    }
}

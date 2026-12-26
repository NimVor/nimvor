<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Database\Connection;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Support\UserFacingException;
use NimVor\Support\ValidationException;

/**
 * Puts a website in front of a container or Compose application: a reverse-proxy website whose target is the application's
 * published port on 127.0.0.1. The website is created or changed through the website service (so the web server's
 * configuration is checked before it is reloaded and put back when it fails), and the link is remembered so the container's
 * page shows its websites and nothing is left pointing at a container that was removed without being told.
 */
final class ContainerSiteService
{
    public function __construct(
        private readonly Connection $db,
        private readonly WebsiteService $websites,
        private readonly WebsiteRepository $repo,
        private readonly SslService $ssl,
        private readonly AuditLogger $audit,
        private readonly ServerContext $server,
    ) {
    }

    /**
     * Ports of a container's published list that a website can reach (TCP, on this computer).
     *
     * @param list<array<string, mixed>> $ports container.inspect → ports
     * @return list<array{port: int, label: string, service: string}>
     */
    public static function containerTargets(array $ports): array
    {
        $out = [];
        foreach ($ports as $p) {
            if (strtolower((string) ($p['proto'] ?? 'tcp')) !== 'tcp' || (int) ($p['host_port'] ?? 0) < 1) {
                continue;
            }
            $out[(int) $p['host_port']] = ['port' => (int) $p['host_port'], 'label' => (int) $p['host_port'] . ' → ' . (int) ($p['container_port'] ?? 0) . '/tcp', 'service' => ''];
        }
        ksort($out);
        return array_values($out);
    }

    /**
     * Ports of a Compose application's services, from the "127.0.0.1:20001 → 80/tcp" lines of compose.status.
     *
     * @param list<array<string, mixed>> $services
     * @return list<array{port: int, label: string, service: string}>
     */
    public static function composeTargets(array $services): array
    {
        $out = [];
        foreach ($services as $s) {
            foreach ((array) ($s['ports'] ?? []) as $line) {
                if (preg_match('/:(\d{2,5}) → (\d+)\/tcp$/', (string) $line, $m)) {
                    $out[(int) $m[1]] = ['port' => (int) $m[1], 'label' => (string) ($s['name'] ?? '') . ': ' . $m[1] . ' → ' . $m[2] . '/tcp', 'service' => (string) ($s['name'] ?? '')];
                }
            }
        }
        ksort($out);
        return array_values($out);
    }

    /** @return list<array<string, mixed>> websites that serve this container or application (those since deleted are forgotten) */
    public function links(string $kind, int $refId): array
    {
        $sid = $this->server->id();
        $this->db->run('DELETE FROM container_sites WHERE server_id = ? AND website_id NOT IN (SELECT id FROM websites WHERE server_id = ?)', [$sid, $sid]);
        return $this->db->fetchAll(
            'SELECT l.*, w.domain, w.https, u.bw_month, u.bw_bytes FROM container_sites l JOIN websites w ON w.id = l.website_id LEFT JOIN website_usage u ON u.website_id = w.id WHERE l.server_id = ? AND l.kind = ? AND l.ref_id = ? ORDER BY w.domain',
            [$sid, $kind, $refId]
        );
    }

    /**
     * Existing reverse-proxy websites a container can take over: not bound to a runtime, not already serving one.
     *
     * @param array<string, mixed> $actor
     * @return list<array<string, mixed>>
     */
    public function candidates(array $actor): array
    {
        $linked = array_map('intval', array_column($this->db->fetchAll('SELECT website_id FROM container_sites WHERE server_id = ?', [$this->server->id()]), 'website_id'));
        return array_values(array_filter(
            $this->repo->all($this->server->id(), $actor),
            static fn (array $w): bool => ($w['kind'] ?? '') === 'proxy' && (string) ($w['app_runtime'] ?? '') === '' && !in_array((int) $w['id'], $linked, true) && ($w['parent_id'] ?? null) === null
        ));
    }

    /**
     * @param array<string, mixed> $actor
     * @param list<array{port: int, label: string, service: string}> $targets what the application publishes
     * @return array{site: int, ssl_error: string}
     * @throws ValidationException when the domain is not usable
     * @throws UserFacingException when the target, the website or the web server refuses
     */
    public function publish(array $actor, string $kind, int $refId, string $name, array $targets, int $port, string $scheme, string $domain, ?int $existingSite, bool $ssl, string $email, bool $ownApplication = false): array
    {
        if (!in_array($port, array_column($targets, 'port'), true)) {
            throw new UserFacingException('Choose one of the ports the application publishes.');
        }
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new UserFacingException('The application speaks HTTP or HTTPS.');
        }
        $target = $scheme . '://127.0.0.1:' . $port;
        $sid = $this->server->id();
        if ($existingSite !== null) {
            $site = $this->repo->find($sid, $existingSite, $actor);
            if ($site === null || ($site['kind'] ?? '') !== 'proxy' || (string) ($site['app_runtime'] ?? '') !== '' || ($site['parent_id'] ?? null) !== null) {
                throw new UserFacingException('That website cannot be pointed at a container.');
            }
            if ((int) $this->db->scalar('SELECT COUNT(*) FROM container_sites WHERE website_id = ?', [$existingSite]) > 0) {
                throw new UserFacingException('That website already serves another container.');
            }
            // The web server's configuration is checked before it is reloaded; if it refuses, the website is put back as it was.
            $this->websites->patch($site, ['proxy_pass' => $target], 'website.update');
            $siteId = $existingSite;
        } else {
            $siteId = $this->websites->create(['domain' => $domain, 'kind' => 'proxy', 'proxy_pass' => $target], $actor, null, $ownApplication);
        }
        $this->db->run('INSERT INTO container_sites (server_id, kind, ref_id, website_id, port, scheme, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$sid, $kind, $refId, $siteId, $port, $scheme, gmdate('c')]);
        $this->audit->record('container.publish', $kind, $name, AuditLogger::SUCCESS, ['website' => $siteId, 'target' => $target, 'created' => $existingSite === null]);
        $sslError = '';
        if ($ssl) {
            try {
                $this->ssl->issue((array) $this->repo->find($sid, $siteId, null), $email, true, false);
            } catch (UserFacingException $e) {
                // The website works over HTTP; the certificate can be asked for again from its SSL page.
                $sslError = $e->getMessage();
            }
        }
        return ['site' => $siteId, 'ssl_error' => $sslError];
    }

    /** Stops the website serving the container. The website stays (its target then answers 502 until it is changed). */
    public function unlink(int $linkId, string $name): ?array
    {
        $row = $this->db->fetch('SELECT * FROM container_sites WHERE server_id = ? AND id = ?', [$this->server->id(), $linkId]);
        if ($row === null) {
            return null;
        }
        $this->db->run('DELETE FROM container_sites WHERE id = ?', [$linkId]);
        $this->audit->record('container.unpublish', (string) $row['kind'], $name, AuditLogger::SUCCESS, ['website' => (int) $row['website_id']]);
        return $row;
    }

    /** @return array<string, mixed>|null */
    public function link(int $linkId): ?array
    {
        return $this->db->fetch('SELECT l.*, w.domain FROM container_sites l LEFT JOIN websites w ON w.id = l.website_id WHERE l.server_id = ? AND l.id = ?', [$this->server->id(), $linkId]);
    }

    /** Called when the container or application is removed: its links go, and the websites are named so the person can deal with them. */
    public function forget(string $kind, int $refId): array
    {
        $links = $this->links($kind, $refId);
        $this->db->run('DELETE FROM container_sites WHERE server_id = ? AND kind = ? AND ref_id = ?', [$this->server->id(), $kind, $refId]);
        return array_map(static fn (array $l): string => (string) $l['domain'], $links);
    }
}

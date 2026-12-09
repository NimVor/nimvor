<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Repositories\DatabaseRepository;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Support\UserFacingException;

/**
 * A staging copy of a website: its files copied to the subdomain staging.<domain>, to try changes there, and copied back when they are
 * right. Files only: a website that keeps database settings in its files is refused by the agent (its copy would go on using the live
 * database), and a website with databases of its own here is refused up front. WordPress has its own staging tool in the WordPress page.
 */
final class StagingService
{
    public const LABEL = 'staging';

    public function __construct(
        private readonly AgentClient $agent,
        private readonly WebsiteRepository $sites,
        private readonly DatabaseRepository $databases,
        private readonly WebsiteService $websites,
        private readonly AuditLogger $audit,
        private readonly ServerContext $server,
    ) {
    }

    /** The staging copy of a website, or null. @param array<string, mixed> $site @return array<string, mixed>|null */
    public function stagingOf(array $site): ?array
    {
        foreach ($this->sites->children($this->server->id(), (int) $site['id']) as $c) {
            if ($c['domain'] === self::LABEL . '.' . $site['domain']) {
                return $c;
            }
        }
        return null;
    }

    /** The live website a staging copy belongs to, or null when the site is not a staging copy. @param array<string, mixed> $site @return array<string, mixed>|null */
    public function liveOf(array $site): ?array
    {
        $pid = (int) ($site['parent_id'] ?? 0);
        $live = $pid > 0 ? $this->sites->find($this->server->id(), $pid, null) : null;
        return $live !== null && $site['domain'] === self::LABEL . '.' . $live['domain'] ? $live : null;
    }

    /** Why a staging copy cannot be made, or '' when it can. @param array<string, mixed> $site */
    public function blocker(array $site): string
    {
        if (!in_array((string) $site['kind'], ['php', 'static'], true)) {
            return 'Staging copies are for PHP and static websites.';
        }
        if ($this->liveOf($site) !== null) {
            return 'This is already a staging copy.';
        }
        if ((int) ($site['parent_id'] ?? 0) > 0) {
            return 'Make staging copies from the main website, not from a subdomain or addon domain.';
        }
        if ($this->databases->forWebsite((int) $site['id']) !== []) {
            return 'This website has databases. A files-only copy would keep using the live database, so it is not offered. For WordPress, use the WordPress page.';
        }
        return '';
    }

    /**
     * Creates staging.<domain> and copies the files into it. Returns the agent job's id.
     *
     * @param array<string, mixed> $site
     * @param array<string, mixed> $actor
     */
    public function create(array $site, array $actor): string
    {
        if (($why = $this->blocker($site)) !== '') {
            throw new UserFacingException($why);
        }
        if ($this->stagingOf($site) !== null) {
            throw new UserFacingException('This website already has a staging copy.');
        }
        $res = $this->websites->createChild($site, 'subdomain', ['subdomain' => self::LABEL], $actor);
        $staging = $this->sites->find($this->server->id(), (int) $res['id'], null) ?? throw new UserFacingException('The staging website could not be created.');
        try {
            $job = $this->copy($site, $staging, false);
        } catch (\NimVor\Agent\AgentException $e) {
            // The agent refused (for example because the files hold database settings): no empty staging website is left behind.
            try {
                $this->websites->delete($staging, true, false);
            } catch (\Throwable) {
                // The copy's website stays; it can be removed from its own Advanced page.
            }
            throw new UserFacingException($e->getMessage(), 'Nothing was copied.');
        }
        $this->audit->record('staging.create', 'website', (string) $site['id'], AuditLogger::SUCCESS, ['domain' => $site['domain'], 'staging' => $staging['domain'], 'job' => $job]);
        return $job;
    }

    /** Copies the staging copy's files over the live website (a restore point of the live files is saved first). @param array<string, mixed> $staging */
    public function push(array $staging, string $confirm): string
    {
        $live = $this->liveOf($staging) ?? throw new UserFacingException('This is not a staging copy.');
        if (trim($confirm) !== (string) $live['domain']) {
            throw new UserFacingException('Type the live website name to confirm.', 'Type ' . $live['domain'] . ' exactly as shown.');
        }
        $job = $this->copy($staging, $live, true);
        $this->audit->record('staging.push', 'website', (string) $live['id'], AuditLogger::SUCCESS, ['domain' => $live['domain'], 'staging' => $staging['domain'], 'job' => $job]);
        return $job;
    }

    /** Refreshes the staging copy from the live website (files over files; a restore point of the copy is saved). @param array<string, mixed> $live */
    public function refresh(array $live): string
    {
        $staging = $this->stagingOf($live) ?? throw new UserFacingException('This website has no staging copy.');
        $job = $this->copy($live, $staging, true);
        $this->audit->record('staging.refresh', 'website', (string) $live['id'], AuditLogger::SUCCESS, ['domain' => $live['domain'], 'staging' => $staging['domain'], 'job' => $job]);
        return $job;
    }

    /**
     * @param array<string, mixed> $from
     * @param array<string, mixed> $to
     */
    private function copy(array $from, array $to, bool $replace): string
    {
        $res = (array) $this->agent->call('sites.clone_files', [
            'source' => ['domain' => $from['domain'], 'user' => $from['system_user'], 'root' => $from['root'], 'dir' => AppInstallerService::relativeDocroot($from)],
            'target' => ['domain' => $to['domain'], 'user' => $to['system_user'], 'root' => $to['root'], 'dir' => AppInstallerService::relativeDocroot($to)],
            'replace' => $replace,
        ], 60);
        return (string) $res['job_id'];
    }
}

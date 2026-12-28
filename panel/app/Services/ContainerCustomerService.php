<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Database\Connection;
use NimVor\Repositories\ComposeAppRepository;
use NimVor\Repositories\UserRepository;
use NimVor\Support\UserFacingException;
use NimVor\Support\ValidationException;

/**
 * A hosting account's own applications: deploying a catalog template within the plan, starting, stopping and deleting it.
 * The account chooses only what the template asks; its name, ports, limits and file are decided here. Every agent request
 * carries the owner, so the agent refuses anything that is not theirs as well.
 */
final class ContainerCustomerService
{
    public function __construct(
        private readonly Connection $db,
        private readonly AgentClient $agent,
        private readonly ComposeAppRepository $apps,
        private readonly ContainerQuota $quota,
        private readonly ContainerCatalogPolicy $policy,
        private readonly ContainerSiteService $sites,
        private readonly JobTracker $jobs,
        private readonly ServerContext $server,
        private readonly AuditLogger $audit,
        private readonly UserRepository $users,
        private readonly NotificationService $notifications,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function all(int $ownerId): array
    {
        $rows = $this->db->fetchAll('SELECT * FROM compose_apps WHERE server_id = ? AND owner_user_id = ? AND containers > 0 ORDER BY name', [$this->server->id(), $ownerId]);
        return array_values(array_filter(array_map($this->settle(...), $rows)));
    }

    /** @return array<string, mixed>|null the application, only if it is this account's */
    public function find(int $ownerId, string $id): ?array
    {
        if (!ctype_digit($id)) {
            return null;
        }
        $row = $this->db->fetch('SELECT * FROM compose_apps WHERE server_id = ? AND owner_user_id = ? AND containers > 0 AND id = ?', [$this->server->id(), $ownerId, (int) $id]);
        return $row === null ? null : $this->settle($row);
    }

    /**
     * What the account may deploy, as the catalog words it.
     *
     * @return array<string, array<string, mixed>>
     */
    public function offered(int $ownerId): array
    {
        $policies = $this->policy->all();
        $out = [];
        foreach ($this->quota->allowedApps($ownerId) as $slug => $resources) {
            $t = ContainerTemplateCatalog::find((string) $slug);
            if ($t !== null) {
                $n = ContainerTemplateCatalog::serviceCount((string) $t['compose']);
                $out[$slug] = $this->policy->worded($t, $policies[$slug] ?? []) + ['containers' => $n, 'cpu_percent' => $resources['cpu_percent'] * $n, 'memory_mb' => $resources['memory_mb'] * $n];
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Local ports nothing may be given: those of other applications, running or not, and any a website already points at.
     *
     * @return list<int>
     */
    private function spokenFor(): array
    {
        $sid = $this->server->id();
        $ports = [];
        foreach ($this->db->fetchAll("SELECT ports FROM compose_apps WHERE server_id = ? AND ports <> ''", [$sid]) as $r) {
            array_push($ports, ...array_map('intval', array_filter(explode(',', (string) $r['ports']))));
        }
        foreach ($this->db->fetchAll('SELECT proxy_pass, upstream FROM websites WHERE server_id = ?', [$sid]) as $r) {
            preg_match_all('/:([0-9]{2,5})\b/', (string) $r['proxy_pass'] . ' ' . (string) ($r['upstream'] ?? ''), $m);
            array_push($ports, ...array_map('intval', $m[1]));
        }
        foreach ($this->db->fetchAll('SELECT port FROM container_sites WHERE server_id = ?', [$sid]) as $r) {
            $ports[] = (int) $r['port'];
        }
        return array_values(array_unique($ports));
    }

    /**
     * @param array<string, mixed> $template
     * @param array<string, string> $values the template's fields other than ports
     * @return int the new application
     * @throws ValidationException
     * @throws UserFacingException
     */
    public function deploy(int $ownerId, array $template, string $version, array $values, array $limits = [], string $domain = '', bool $ssl = false): int
    {
        $slug = (string) $template['slug'];
        if ($this->unavailable() !== null) {
            throw new UserFacingException('Applications cannot be deployed on this server yet.', '', 'Ask your provider.', 409);
        }
        if (!isset($this->quota->allowedApps($ownerId)[$slug])) {
            throw new UserFacingException('That application is not available on your plan.', '', 'Choose another application, or ask your provider to add it.', 403);
        }
        $versions = ContainerCatalogPolicy::versions($this->policy->get($slug));
        if ($version !== '' && !in_array($version, $versions, true)) {
            throw new UserFacingException('That version has not been approved for this application.');
        }
        $version = $version !== '' ? $version : ($versions[0] ?? '');
        $compose = $version !== '' ? ContainerTemplateCatalog::withVersion($slug, (string) $template['compose'], $version) : (string) $template['compose'];

        $domain = WebsiteService::normalizeHost($domain);
        if ($domain !== '') {
            $this->assertDomainFree($ownerId, $template, $domain);
            $values = self::withAddress($slug, $values, $domain, $ssl);
        }

        $portKeys = array_column(array_filter($template['fields'], static fn (array $f): bool => $f['type'] === 'port'), 'key');
        $ports = [];
        if ($portKeys !== []) {
            $res = (array) json_decode((string) json_encode($this->agent->call('container.free_ports', ['count' => count($portKeys), 'exclude' => $this->spokenFor()], 30)), true);
            $ports = array_map('intval', array_values((array) ($res['ports'] ?? [])));
            if (count($ports) < count($portKeys)) {
                throw new UserFacingException('No local port is free for another application.', '', 'Ask your provider.');
            }
        }
        foreach ($portKeys as $i => $key) {
            $values[$key] = (string) $ports[$i];
        }
        $env = ContainerTemplateCatalog::env($template, $values);
        if ($env['errors'] !== []) {
            throw new ValidationException($env['errors']);
        }

        $this->assertStorageFits($ownerId);

        // Made by NimVor, so it cannot collide with or imitate anyone else's.
        $name = 'u' . $ownerId . '-' . $slug . '-' . bin2hex(random_bytes(3));
        $sid = $this->server->id();
        $resources = $this->quota->limitsFor($this->quota->allowedApps($ownerId)[$slug], $limits);
        $id = $this->quota->reserve($sid, $ownerId, $slug, $version !== '' ? $version : ContainerTemplateCatalog::defaultVersion($slug), $name, ContainerTemplateCatalog::serviceCount($compose), $ports, $limits);
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('compose.deploy', [
                'name' => $name, 'yaml' => $compose, 'env' => $env['env'], 'owner' => (string) $ownerId, 'allow_public' => false, 'tenant' => $resources,
            ], 60)), true);
        } catch (\Throwable $e) {
            $this->apps->delete($id);
            throw $e;
        }
        $jobId = (string) ($res['job_id'] ?? '');
        $this->db->run('UPDATE compose_apps SET job_id = ?, pending_domain = ?, pending_ssl = ? WHERE id = ?', [$jobId, $domain, $ssl ? 1 : 0, $id]);
        $this->jobs->track($jobId, 'Deploy ' . $template['title'], 'compose', $name, $ownerId);
        $this->audit->record('compose.deploy', 'compose', $name, AuditLogger::SUCCESS, ['template' => $slug, 'version' => $version, 'account' => $ownerId]);
        return $id;
    }

    /**
     * A domain chosen at deployment is checked before anything is made, so a mistake does not cost a deployment.
     *
     * @param array<string, mixed> $template
     */
    private function assertDomainFree(int $ownerId, array $template, string $domain): void
    {
        if (($template['web_port'] ?? '') === '') {
            throw new ValidationException(['domain' => 'This application has no web page to put on a domain.']);
        }
        if (!WebsiteService::validHost($domain)) {
            throw new ValidationException(['domain' => 'Enter a domain such as app.example.com.']);
        }
        if ((int) $this->db->scalar('SELECT COUNT(*) FROM websites WHERE server_id = ? AND domain = ?', [$this->server->id(), $domain]) > 0
            || (int) $this->db->scalar('SELECT COUNT(*) FROM compose_apps WHERE server_id = ? AND pending_domain = ?', [$this->server->id(), $domain]) > 0) {
            throw new ValidationException(['domain' => 'That domain is already in use.']);
        }
        $this->quota->assertDomainFits($ownerId);
    }

    /**
     * Tells an application its address from the start where it has a setting for it. Nextcloud only ever reads this once.
     *
     * @param array<string, string> $values
     * @return array<string, string>
     */
    private static function withAddress(string $slug, array $values, string $domain, bool $ssl): array
    {
        if ($slug === 'nextcloud') {
            $listed = preg_split('/\s+/', trim((string) ($values['TRUSTED_DOMAINS'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $values['TRUSTED_DOMAINS'] = implode(' ', array_unique([...$listed, $domain]));
        }
        $setting = ContainerTemplateCatalog::ADDRESS_FIELD[$slug] ?? null;
        if ($setting !== null) {
            $values[$setting[0]] = ($ssl ? 'https://' : 'http://') . $domain . ($setting[1] === 'url/' ? '/' : '');
        }
        return $values;
    }

    /**
     * Gives each container of a deployed application new CPU and memory limits, within the plan.
     *
     * @param array<string, mixed> $app from find()
     */
    public function resize(array $app, int $cpuPercent, int $memoryMb): void
    {
        $this->assertIdle($app);
        if ((int) $app['deployed'] !== 1) {
            throw new UserFacingException('Only a deployed application can be resized.');
        }
        $n = max(1, (int) $app['containers']);
        $least = $this->quota->allowedApps((int) $app['owner_user_id'])[(string) $app['template']]
            ?? ['cpu_percent' => intdiv((int) $app['cpu_percent'], $n), 'memory_mb' => intdiv((int) $app['memory_mb'], $n)];
        $each = $this->quota->limitsFor($least, ['cpu_percent' => $cpuPercent, 'memory_mb' => $memoryMb]);
        $this->quota->resize($app, $each);
        try {
            $this->setVariables($app, [], 'Resize ', $each);
        } catch (\Throwable $e) {
            $this->quota->resized((int) $app['id'], false);
            throw $e;
        }
        $this->audit->record('compose.resize', 'compose', (string) $app['name'], AuditLogger::SUCCESS, ['cpu_percent' => $each['cpu_percent'], 'memory_mb' => $each['memory_mb']]);
    }

    /** Lets every application that waits for a job catch up, so a chosen domain is published without anyone looking. */
    public function settlePending(): void
    {
        foreach ($this->db->fetchAll("SELECT * FROM compose_apps WHERE server_id = ? AND containers > 0 AND status IN ('deploying', 'removing') AND (pending_domain <> '' OR pending_limits <> '')", [$this->server->id()]) as $row) {
            $this->settle($row);
        }
    }

    /**
     * @param array<string, mixed> $app  from find()
     * @param string               $verb start, stop or restart
     */
    public function control(array $app, string $verb): string
    {
        $this->assertIdle($app);
        $owner = (int) $app['owner_user_id'];
        $id = (int) $app['id'];
        $was = (int) $app['running'];
        if ($verb !== 'stop' && $this->quota->stopsOverStorage() && $this->quota->overStorage($owner, $this->server->id())) {
            throw new UserFacingException("The plan's container storage is used up.", '', 'Remove an application you no longer need, or ask your provider to upgrade the plan.', 403);
        }
        if ($verb !== 'stop') {
            // Counted before it starts, so two starts at once cannot both fit.
            $this->db->transaction(function () use ($app, $owner, $id): void {
                $this->db->run('UPDATE users SET id = id WHERE id = ?', [$owner]);
                if ((int) $this->db->scalar('SELECT running FROM compose_apps WHERE id = ?', [$id]) === 0) {
                    $this->quota->assertFits($owner, ['running' => (int) $app['containers']]);
                }
                $this->apps->running($id, true);
            });
        }
        $params = ['name' => $app['name'], 'tenant_owner' => (string) $owner];
        try {
            $res = (array) json_decode((string) json_encode(match ($verb) {
                'start' => $this->agent->call('compose.start', $params, 60),
                'stop' => $this->agent->call('compose.stop', $params, 60),
                'restart' => $this->agent->call('compose.restart', $params, 60),
                default => throw new UserFacingException('That is not something NimVor can do with an application.'),
            }), true);
        } catch (\Throwable $e) {
            $this->apps->running($id, $was === 1);
            throw $e;
        }
        if ($verb === 'stop') {
            $this->apps->running($id, false);
        }
        $job = (string) ($res['job_id'] ?? '');
        $this->jobs->track($job, ucfirst($verb) . ' application ' . $app['name'], 'compose', (string) $app['name'], $owner);
        $this->audit->record('compose.' . $verb, 'compose', (string) $app['name'], AuditLogger::SUCCESS, []);
        return $job;
    }

    /**
     * Deletes an application and its data. The record (and what it counts against the plan) goes when the server says
     * the removal is done.
     *
     * @param array<string, mixed> $app from find()
     */
    public function remove(array $app): void
    {
        $this->assertIdle($app);
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('compose.remove', ['name' => $app['name'], 'volumes' => true, 'tenant_owner' => (string) $app['owner_user_id']], 60)), true);
        } catch (AgentException $e) {
            if ($e->errorCode() !== 'not_found') {
                throw $e;
            }
            $this->forget($app);
            return;
        }
        $job = (string) ($res['job_id'] ?? '');
        $this->db->run("UPDATE compose_apps SET status = 'removing', job_id = ?, updated_at = ? WHERE id = ?", [$job, gmdate('c'), (int) $app['id']]);
        $this->jobs->track($job, 'Delete application ' . $app['name'], 'compose', (string) $app['name'], (int) $app['owner_user_id']);
        $this->audit->record('compose.remove', 'compose', (string) $app['name'], AuditLogger::SUCCESS, ['volumes' => true]);
    }

    /**
     * What the application's services report and their recent output (secrets removed by the agent).
     *
     * @param array<string, mixed> $app
     * @return array{services: list<array<string, mixed>>, log: string}
     */
    public function live(array $app, int $lines = 200): array
    {
        $params = ['name' => $app['name'], 'tenant_owner' => (string) $app['owner_user_id']];
        $status = (array) json_decode((string) json_encode($this->agent->call('compose.status', $params, 60)), true);
        $log = (array) json_decode((string) json_encode($this->agent->call('compose.logs', $params + ['tail' => $lines], 60)), true);
        return ['services' => array_values((array) ($status['services'] ?? [])), 'log' => (string) ($log['log'] ?? '')];
    }

    /**
     * Why this server cannot run applications for hosting accounts, or null when it can: they need a running Docker
     * with a Compose new enough for NimVor to check a file. A server that cannot be asked is not called unsupported.
     */
    public function unavailable(): ?string
    {
        try {
            $st = (array) json_decode((string) json_encode($this->agent->call('container_runtime.status', ['engine' => 'docker'], 30)), true);
        } catch (AgentException) {
            return null;
        }
        if (!isset($st['capabilities'])) {
            return null;
        }
        return match (true) {
            empty($st['installed']) => 'Docker is not installed.',
            empty($st['reachable']) => 'Docker is not running.',
            empty($st['capabilities']['compose']) => 'Docker Compose is not installed.',
            empty($st['capabilities']['compose_checks']) => 'The installed Docker Compose is too old.',
            default => null,
        };
    }

    /**
     * Newer approved versions of an application, or none when the account may not update it.
     *
     * @param array<string, mixed> $app
     * @return array{current: string, newer: list<string>}
     */
    public function updates(array $app): array
    {
        $slug = (string) $app['template'];
        $current = (string) $app['version'] !== '' ? (string) $app['version'] : ContainerTemplateCatalog::defaultVersion($slug);
        $owner = (int) $app['owner_user_id'];
        if (!isset($this->quota->allowedApps($owner)[$slug]) || !$this->quota->updatesAllowed($owner)) {
            return ['current' => $current, 'newer' => []];
        }
        // The administrator's list is what is approved; without one, the version NimVor's template pins.
        $approved = ContainerCatalogPolicy::versions($this->policy->get($slug)) ?: [ContainerTemplateCatalog::defaultVersion($slug)];
        return ['current' => $current, 'newer' => array_values(array_filter($approved, static fn (string $v): bool => $v !== '' && version_compare($v, $current, '>')))];
    }

    /**
     * Updates the application to an approved version: the agent takes a safety backup first and puts the files and the
     * data back if the new version does not stay up.
     *
     * @param array<string, mixed> $app
     */
    public function update(array $app, string $version): void
    {
        $this->assertIdle($app);
        if ((int) $app['deployed'] !== 1 || (int) $app['running'] !== 1) {
            throw new UserFacingException('Start the application before updating it, so NimVor can tell whether the new version works.');
        }
        if (!in_array($version, $this->updates($app)['newer'], true)) {
            throw new UserFacingException('That update is not available.');
        }
        $template = (array) ContainerTemplateCatalog::find((string) $app['template']);
        $res = (array) json_decode((string) json_encode($this->agent->call('compose.upgrade', [
            'name' => $app['name'], 'tenant_owner' => (string) $app['owner_user_id'], 'yaml' => ContainerTemplateCatalog::withVersion((string) $app['template'], (string) $template['compose'], $version),
        ], 60)), true);
        $job = (string) ($res['job_id'] ?? '');
        $this->apps->busy((int) $app['id'], $job, $version);
        $this->jobs->track($job, 'Update ' . $app['name'] . ' to ' . $version, 'compose', (string) $app['name'], (int) $app['owner_user_id']);
        $this->audit->record('compose.upgrade', 'compose', (string) $app['name'], AuditLogger::SUCCESS, ['version' => $version]);
    }

    /**
     * Domains and measured storage, beside what the reservations say.
     *
     * @param list<int> $owners
     * @return array{domains: int, storage_mb: int}
     */
    public function otherUse(array $owners): array
    {
        $in = implode(',', array_map('intval', $owners ?: [0]));
        $sid = $this->server->id();
        return [
            'domains' => (int) $this->db->scalar("SELECT COUNT(*) FROM container_sites s JOIN compose_apps a ON a.id = s.ref_id WHERE s.kind = 'compose' AND a.server_id = ? AND a.owner_user_id IN ({$in})", [$sid]),
            'storage_mb' => (int) ceil((float) $this->db->scalar("SELECT COALESCE(SUM(storage_mb), 0) FROM compose_apps WHERE server_id = ? AND owner_user_id IN ({$in})", [$sid])),
        ];
    }

    /**
     * How much the application's volumes hold.
     *
     * @param array<string, mixed> $app
     * @return array{volumes: list<array<string, mixed>>, total_mb: float, complete: bool}
     */
    public function storage(array $app): array
    {
        $res = (array) json_decode((string) json_encode($this->agent->call('compose.storage', ['name' => $app['name'], 'tenant_owner' => (string) $app['owner_user_id']], 90)), true);
        $this->db->run('UPDATE compose_apps SET storage_mb = ?, storage_at = ? WHERE id = ?', [(float) ($res['total_mb'] ?? 0), time(), (int) $app['id']]);
        return ['volumes' => array_values((array) ($res['volumes'] ?? [])), 'total_mb' => (float) ($res['total_mb'] ?? 0), 'complete' => (bool) ($res['complete'] ?? false)];
    }

    /** Volumes cannot be capped by the runtime, so a plan's storage is measured and blocks further deployments. */
    private function assertStorageFits(int $ownerId): void
    {
        foreach ($this->quota->storageCaps($ownerId) as [$cap, $owners]) {
            $in = implode(',', array_map('intval', $owners ?: [0]));
            $used = 0.0;
            foreach ($this->db->fetchAll("SELECT id, name, owner_user_id FROM compose_apps WHERE server_id = ? AND containers > 0 AND owner_user_id IN ({$in})", [$this->server->id()]) as $app) {
                try {
                    $used += $this->storage($app)['total_mb'];
                } catch (AgentException $e) {
                    // An application whose files were never written holds nothing; anything else must not count as nothing.
                    if ($e->errorCode() !== 'not_found') {
                        throw $e;
                    }
                }
            }
            if ($used >= $cap) {
                throw new UserFacingException("The plan's container storage of {$cap} MB is used up (" . (int) ceil($used) . ' MB).', '', 'Remove data or an application, or ask your provider to upgrade the plan.', 403);
            }
        }
    }

    /**
     * The port a website serves for this application, or null when it has no web page.
     *
     * @param array<string, mixed> $app
     */
    public function webPort(array $app): ?int
    {
        $t = ContainerTemplateCatalog::find((string) $app['template']);
        if ($t === null || ($t['web_port'] ?? '') === '') {
            return null;
        }
        $keys = array_column(array_values(array_filter($t['fields'], static fn (array $f): bool => $f['type'] === 'port')), 'key');
        $ports = array_values(array_filter(explode(',', (string) $app['ports'])));
        $i = array_search($t['web_port'], $keys, true);
        return $i === false || !isset($ports[$i]) ? null : (int) $ports[$i];
    }

    /**
     * @param array<string, mixed> $app
     * @return list<array<string, mixed>>
     */
    public function addresses(array $app): array
    {
        return $this->sites->links('compose', (int) $app['id']);
    }

    /**
     * Puts a new website on a domain of the account in front of the application, and tells the application its address
     * when it has a setting for it.
     *
     * @param array<string, mixed> $actor the signed-in account
     * @param array<string, mixed> $app   from find()
     * @param bool $addressSet the application was deployed already knowing this address
     * @return array{warning: string}
     */
    public function publish(array $actor, array $app, string $domain, bool $ssl, bool $addressSet = false): array
    {
        $this->assertIdle($app);
        $port = $this->webPort($app);
        if ($port === null || (int) $app['deployed'] !== 1 || (int) $app['running'] !== 1) {
            throw new UserFacingException('Only a running application with a web page can be put on a domain.');
        }
        $domain = strtolower(trim($domain));
        $this->quota->assertDomainFits((int) $app['owner_user_id']);
        $res = $this->sites->publish($actor, 'compose', (int) $app['id'], (string) $app['name'], [['port' => $port, 'label' => (string) $port, 'service' => '']], $port, 'http', $domain, null, $ssl, (string) ($actor['email'] ?? ''), true);
        // The website exists now, so publishing again is not the way to retry: say what is.
        $warning = $res['ssl_error'] === '' ? '' : 'The website works over HTTP, but the certificate could not be issued yet: ' . $res['ssl_error']
            . " To try again, open Websites, choose $domain and issue the certificate on its SSL page."
            . (isset(ContainerTemplateCatalog::ADDRESS_FIELD[(string) $app['template']]) ? ' Then set the application\'s address to the https:// one under Settings.' : '');
        // Nextcloud reads its trusted domains when it is first installed, never again.
        if ($app['template'] === 'nextcloud' && !$addressSet) {
            $warning = trim($warning . " Nextcloud only answers on the addresses entered when it was deployed. If $domain was not one of them it will refuse the visit: deploy it again with the domain entered.");
        }
        $setting = ContainerTemplateCatalog::ADDRESS_FIELD[(string) $app['template']] ?? null;
        if ($setting !== null && (!$addressSet || $res['ssl_error'] !== '')) {
            [$key, $form] = $setting;
            $url = ($ssl && $res['ssl_error'] === '' ? 'https://' : 'http://') . $domain . ($form === 'url/' ? '/' : '');
            try {
                $this->setVariables($app, [$key => $url], 'Update address of ');
            } catch (AgentException | UserFacingException $e) {
                $warning = trim($warning . ' The application could not be told its new address: ' . $e->getMessage());
            }
        }
        return ['warning' => $warning];
    }

    /**
     * Changes settings of a deployed application. Blank values are kept as they are.
     *
     * @param array<string, mixed>  $app    from find()
     * @param array<string, string> $values by setting
     */
    public function configure(array $app, array $values): void
    {
        $this->assertIdle($app);
        if ((int) $app['suspended'] === 1) {
            throw new UserFacingException('The application is suspended.', '', 'Contact your provider.', 409);
        }
        $changes = [];
        $errors = [];
        foreach (ContainerTemplateCatalog::editableFields((string) $app['template']) as $f) {
            $k = (string) $f['key'];
            $v = trim($values[$k] ?? '');
            if ($v === '') {
                continue;
            }
            if ($f['type'] === 'select' ? !isset($f['options'][$v]) : !preg_match('~^(?:' . $f['pattern'] . ')$~D', $v)) {
                $errors[$k] = $f['label'] . ': that value is not valid here.';
            }
            $changes[$k] = $v;
        }
        if ($errors !== []) {
            throw new UserFacingException(implode(' ', $errors));
        }
        if ($changes === []) {
            throw new UserFacingException('Nothing was changed.');
        }
        $this->setVariables($app, $changes, 'Change settings of ');
        $this->audit->record('compose.settings', 'compose', (string) $app['name'], AuditLogger::SUCCESS, ['settings' => array_keys($changes)]);
    }

    /**
     * Deploys the application again with some values changed and every other value kept, as the job of any deployment:
     * if it does not stay up, the previous settings are put back.
     *
     * @param array<string, mixed>  $app
     * @param array<string, string> $changes
     */
    private function setVariables(array $app, array $changes, string $title, ?array $limits = null): void
    {
        // Deploying starts it, so a stopped application has to fit among the running ones first.
        if ($limits === null && (int) $app['running'] !== 1) {
            $this->quota->assertFits((int) $app['owner_user_id'], ['running' => (int) $app['containers']]);
        }
        // The stored file is read and sent back unchanged; the agent keeps the owner and limits of a tenant application.
        $info = (array) json_decode((string) json_encode($this->agent->call('compose.status', ['name' => $app['name']], 60)), true);
        $env = '';
        foreach ((array) ($info['env_names'] ?? []) as $name) {
            $env .= $name . '=' . ($changes[$name] ?? '*****') . "\n";
        }
        $res = (array) json_decode((string) json_encode($this->agent->call('compose.deploy', [
            'name' => $app['name'], 'yaml' => (string) ($info['yaml'] ?? ''), 'env' => $env, 'owner' => (string) $app['owner_user_id'], 'allow_public' => false,
        ] + ($limits === null ? [] : ['tenant' => $limits]), 60)), true);
        $job = (string) ($res['job_id'] ?? '');
        $this->apps->deploying((int) $app['id'], $job, false);
        $this->jobs->track($job, $title . $app['name'], 'compose', (string) $app['name'], (int) $app['owner_user_id']);
    }

    /**
     * Stops a website belonging to the application. The website stays.
     *
     * @param array<string, mixed> $app
     * @return string its domain
     */
    public function unpublish(array $app, int $linkId): string
    {
        $link = $this->sites->link($linkId);
        if ($link === null || $link['kind'] !== 'compose' || (int) $link['ref_id'] !== (int) $app['id']) {
            throw new UserFacingException('That address does not belong to this application.', '', '', 404);
        }
        $this->sites->unlink($linkId, (string) $app['name']);
        return (string) ($link['domain'] ?? '');
    }

    /** @param array<string, mixed> $app */
    private function assertIdle(array $app): void
    {
        if ((int) $app['suspended'] === 1) {
            throw new UserFacingException('The application is suspended.', '', 'Contact your provider.', 409);
        }
        if (in_array($app['status'], ['deploying', 'removing'], true)) {
            throw new UserFacingException('It is still busy.', '', 'Try again when that has finished.', 409);
        }
    }

    /** @param array<string, mixed> $app */
    private function forget(array $app): void
    {
        $this->sites->forget('compose', (int) $app['id']);
        $this->apps->delete((int) $app['id']);
    }

    /**
     * The record as it stands now that its job may have ended; null once it has been removed.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    public function refreshed(array $row): ?array
    {
        $now = $this->settle($row);
        return $now === null ? null : array_merge($row, $now);
    }

    /**
     * Brings a record that is waiting for a job in line with it.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null null once it has been removed
     */
    private function settle(array $row): ?array
    {
        if (!in_array($row['status'], ['deploying', 'removing'], true)) {
            return $row;
        }
        $removing = $row['status'] === 'removing';
        $deployed = (int) $row['deployed'] === 1;
        $state = '';
        $error = '';
        try {
            $job = (array) json_decode((string) json_encode($this->agent->call('jobs.get', ['id' => (string) $row['job_id']], 30)), true);
            $state = (string) ($job['status'] ?? '');
            $error = (string) ($job['error'] ?? 'It failed.');
        } catch (AgentException $e) {
            if ($e->errorCode() === 'not_found' && strtotime((string) $row['updated_at']) < time() - 120) {
                $state = 'failed';
                $error = 'It was interrupted (the server agent restarted). Delete the application and try again.';
            }
        }
        if ($state === 'succeeded' && $removing) {
            $this->forget($row);
            return null;
        }
        if ($state === 'succeeded' || $state === 'failed') {
            $this->quota->resized((int) $row['id'], $state === 'succeeded');
        }
        if ($state === 'succeeded') {
            $this->apps->settled((int) $row['id'], 'ready', true, '');
        } elseif ($state === 'failed') {
            $this->apps->settled((int) $row['id'], $deployed ? 'ready' : 'failed', $deployed, $error);
        } else {
            return $row;
        }
        if ((string) ($row['pending_domain'] ?? '') !== '') {
            $this->publishPending($row, $state === 'succeeded');
        }
        return $this->db->fetch('SELECT * FROM compose_apps WHERE id = ?', [(int) $row['id']]);
    }

    /**
     * Publishes the domain chosen at deployment, once. A failure is reported to the owner, who can publish again from
     * the application's page.
     *
     * @param array<string, mixed> $row
     */
    private function publishPending(array $row, bool $deployed): void
    {
        $domain = (string) $row['pending_domain'];
        // Claimed first, so two page views at once cannot both publish it.
        if ($this->db->run("UPDATE compose_apps SET pending_domain = '' WHERE id = ? AND pending_domain = ?", [(int) $row['id'], $domain])->rowCount() !== 1 || !$deployed) {
            return;
        }
        $owner = (int) $row['owner_user_id'];
        $actor = $this->users->find($owner);
        $app = $this->db->fetch('SELECT * FROM compose_apps WHERE id = ?', [(int) $row['id']]);
        if ($actor === null || $app === null) {
            return;
        }
        try {
            $warning = $this->publish($actor, $app, $domain, (int) $row['pending_ssl'] === 1, true)['warning'];
        } catch (ValidationException $e) {
            $warning = implode(' ', $e->errors());
        } catch (UserFacingException | AgentException $e) {
            $warning = $e->getMessage();
        }
        if ($warning !== '') {
            $this->notifications->notify('container-domain-' . (int) $row['id'] . '-' . $domain, 'container', 'warning', "{$domain} needs your attention", [
                'owner_id' => $owner, 'body' => $warning, 'link' => '/my-containers/' . (int) $row['id'],
            ]);
        }
    }
}

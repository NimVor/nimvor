<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\UserRepository;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Services\JobTracker;
use NimVor\Services\ServerContext;
use NimVor\Services\WebsiteService;
use NimVor\Support\UserFacingException;
use NimVor\Support\ValidationException;
use NimVor\View\View;

/**
 * NimVor-managed websites (create, settings, enable/disable, delete).
 */
final class SitesController extends Controller
{
    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly WebsiteRepository $sites,
        private readonly WebsiteService $service,
        private readonly \NimVor\Services\SiteNginxService $nginx,
        private readonly ServerContext $server,
        private readonly AgentClient $agent,
        private readonly UserRepository $users,
        private readonly \NimVor\Services\ImportService $imports,
        private readonly JobTracker $jobs,
        private readonly \NimVor\Services\SiteOverview $overview,
        private readonly \NimVor\Services\DnsService $dns,
        private readonly \NimVor\Services\IpService $ips,
        private readonly \NimVor\Services\PlanService $plans,
        private readonly \NimVor\Services\ResourceLimitService $accountLimits,
        private readonly \NimVor\Services\AddonConversionService $conversion,
        private readonly \NimVor\Services\FeatureService $features,
        private readonly \NimVor\Services\SiteHealthService $health,
        private readonly \NimVor\Services\RuntimeService $runtimes,
        private readonly \NimVor\Services\WorkerService $workers,
        private readonly \NimVor\Services\AccountService $accounts,
        private readonly \NimVor\Services\LocalSiteService $localSites,
        private readonly ?\NimVor\Services\ScreenshotService $shots = null,
    ) {
        parent::__construct($view, $session);
    }

    /** @return array<string, mixed>|null */
    private function site(Request $request, string $id): ?array
    {
        return $this->sites->find($this->server->id(), (int) $id, $this->user($request));
    }

    private function notFound(): Response
    {
        return $this->render('errors/error', ['title' => 'Website not found', 'message' => 'This website does not exist or you do not have access to it.', 'status' => 404], 404);
    }

    public function create(Request $request): Response
    {
        return $this->render('sites/form', ['site' => null] + $this->createData($request));
    }

    /** The new-website wizard in a window (Create website on the dashboard, Add site on the websites list). */
    public function createModal(Request $request): Response
    {
        return Response::html($this->view->partial('sites/form', ['site' => null, 'modal' => true, 'old' => [], 'errors' => []] + $this->createData($request)));
    }

    /** @return array<string, mixed> */
    private function createData(Request $request): array
    {
        $php = $this->service->phpVersions();
        $user = $this->user($request);
        // Which site-creation types this account's plan includes (staff: all).
        $allowedTypes = [];
        foreach (['type_php', 'type_static', 'type_nodejs', 'type_python', 'type_proxy', 'type_java'] as $t) {
            $allowedTypes[$t] = $this->features->enabledFor($user, $t);
        }
        return [
            'phpVersions' => $php,
            'defaultPhp' => $this->service->defaultPhpVersion($php),
            'hardenDefault' => $this->service->hardenNewSites(),
            'profileDefault' => $this->service->defaultPhpProfile(),
            'owners' => \NimVor\Hosting\Scope::isAll($user) ? $this->users->all() : array_values(array_filter($this->users->manageableBy($user), static fn (array $u): bool => ($u['role_scope'] ?? '') === 'own' && ($u['role_name'] ?? '') !== 'reseller')),
            'allowedTypes' => $allowedTypes,
            'runtimes' => $this->runtimes->selectable(),
        ];
    }

    public function store(Request $request): Response
    {
        $input = $request->all();
        $appKind = in_array((string) ($input['kind'] ?? ''), ['nodejs', 'python'], true);
        // From the window (Create website): answered as JSON, so a refusal marks the fields in the window and a success goes to the site.
        $json = $request->wantsJson();
        $actor = $this->user($request);
        $newCustomer = null;
        try {
            // The wizard makes an administrator say who the website belongs to: an existing customer, a new customer account (created
            // with the website) or nobody. A customer's or reseller's websites are theirs (WebsiteService::resolveOwner).
            if (!empty($input['wizard']) && \NimVor\Hosting\Scope::isAll($actor)) {
                $mode = (string) ($input['owner_mode'] ?? '');
                if (!in_array($mode, ['existing', 'new', 'none'], true)) {
                    throw new ValidationException(['owner_mode' => 'Choose who the website belongs to: an existing customer, a new customer account, or no customer.']);
                }
                if ($mode === 'existing') {
                    $owner = $this->users->find((int) ($input['owner_id'] ?? 0));
                    if ($owner === null || ($owner['role_scope'] ?? 'all') !== 'own') {
                        throw new ValidationException(['owner_id' => 'Choose the customer this website belongs to.']);
                    }
                } else {
                    $input['owner_id'] = '';
                }
            }
            if (($mode ?? '') === 'new') {
                $newCustomer = $this->accounts->createCustomerWebsite($input, (string) ($input['new_username'] ?? ''), (string) ($input['new_email'] ?? ''), $actor);
                $id = $newCustomer['site_id'];
                $this->session->flash('secret', ['title' => 'Customer account created', 'user' => $newCustomer['username'], 'password' => $newCustomer['password']]);
            } else {
                $id = $this->service->create($input, $actor);
            }
        } catch (ValidationException $e) {
            if ($json) {
                return Response::json(['success' => false, 'error' => ['message' => $e->getMessage() !== '' ? $e->getMessage() : 'Check the highlighted fields.', 'errors' => $e->errors()]], 422);
            }
            return $this->backWithErrors('/websites/new', $e, $input);
        } catch (UserFacingException $e) {
            if ($json) {
                return Response::json(['success' => false, 'error' => ['message' => $e->getMessage()]], 422);
            }
            $this->session->flash('old', array_diff_key($input, ['_token' => 1]));
            return $this->redirectWithFailure('/websites/new', $e);
        }
        // A local domain: make the name resolve here and, when asked, turn on HTTPS with the local CA.
        if (($input['domain_kind'] ?? '') === 'local' && ($site = $this->site($request, (string) $id)) !== null) {
            $problems = $this->localSites->enable($site, trim((string) ($input['local_address'] ?? '')), ($input['local_wildcard'] ?? '') === '1', ($input['local_https'] ?? '') === '1');
            if ($problems !== []) {
                $this->session->flash('error', implode(' ', $problems) . ' The website was created; try again under its Settings, Local domain.');
            }
        }
        // For a Node.js/Python site, start the app as a Worker on the chosen
        // runtime (best effort — the Runtime page lets them fix it otherwise).
        if ($appKind) {
            $this->provisionApp($request, $id, $input);
            return $this->createdAt($json, '/sites/' . $id . '/' . ($input['kind'] === 'python' ? 'python' : 'nodejs'), 'Website created. Set up your app below.');
        }
        if ((string) ($input['kind'] ?? '') === 'java') {
            return $this->createdAt($json, '/sites/' . $id . '/java', 'Website created. Deploy your web archive below.');
        }
        if (!empty($input['after_apps']) && in_array((string) ($input['kind'] ?? ''), ['php', 'static'], true)) {
            return $this->createdAt($json, '/sites/' . $id . '/apps', 'Website created. Choose an application to install.');
        }
        return $this->createdAt($json, '/sites/' . $id, 'Website created. Nginx and PHP-FPM were validated and reloaded.');
    }

    /** Where a new website goes next: a redirect with a message, or (from the window) JSON with the address. */
    private function createdAt(bool $json, string $to, string $message): Response
    {
        if (!$json) {
            return $this->redirectWithSuccess($to, $message);
        }
        $this->session->flash('success', $message);
        return Response::json(['success' => true, 'message' => $message, 'redirect' => $to]);
    }

    /**
     * Create the "app" Worker for a new Node.js/Python site when a start
     * command was given. Never fails the site creation.
     *
     * @param array<string, mixed> $input
     */
    private function provisionApp(Request $request, int $siteId, array $input): void
    {
        $command = trim((string) ($input['app_command'] ?? ''));
        if ($command === '') {
            return;
        }
        $site = $this->sites->find($this->server->id(), $siteId, null);
        if ($site === null) {
            return;
        }
        $port = preg_match('/:(\d+)/', (string) $site['proxy_pass'], $m) ? $m[1] : '3000';
        try {
            $this->workers->save($site, null, [
                'name' => 'app',
                'command' => $command,
                'directory' => trim((string) ($input['app_dir'] ?? ''), " /"),
                'runtime' => (string) $site['app_runtime'],
                'env' => "PORT=" . $port . "\n" . (string) ($input['app_env'] ?? ''),
                'restart' => 'always',
                'procs' => 1,
                'memory_mb' => 0,
                'enabled' => true,
            ]);
        } catch (ValidationException | UserFacingException | AgentException) {
            // The site exists; the Runtime page lets them start the app.
        }
    }

    public function show(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        if (!$this->imports->refresh($site)) {
            return $this->redirectWithError('/websites', 'The import of ' . $site['domain'] . ' failed; the old website is unchanged. See the job log for details.');
        }
        $site = $this->site($request, $id) ?? $site;
        [$inspect, $inspectError] = $this->inspect($site);
        return $this->render('sites/show', [
            'site' => $site,
            'inspect' => $inspect,
            'inspectError' => $inspectError,
            'summary' => $this->overview->summary($site, $this->user($request)),
            'serverIp' => $this->overview->serverIp(),
            'dbBytes' => $this->overview->databaseBytes($site, $this->user($request)),
            'tab' => 'overview',
            'import' => $this->imports->importOf((int) $site['id']),
            'shot' => $this->shots?->takenAt([(int) $site['id']])[(int) $site['id']] ?? null,
            'shotBrowser' => $this->shots === null || !$this->view->can(\NimVor\Security\Permissions::SERVER_MANAGE) ? true : $this->shots->installed(),
        ]);
    }

    /** Subdomains created from this website (their own page). */
    public function subdomains(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        $children = $this->sites->children($this->server->id(), (int) $site['id']);
        $sub = array_values(array_filter($children, static fn (array $c): bool => str_ends_with((string) $c['domain'], '.' . $site['domain'])));
        $zone = $this->dns->forWebsite((int) $site['id']);
        return $this->render('sites/subdomains', [
            'site' => $site, 'subdomains' => $sub, 'tab' => 'subdomains',
            'hasZone' => $zone !== null && $this->dns->zone((int) $zone['id'], $this->user($request)) !== null,
        ]);
    }

    /** Addon domains created from this website (their own page). */
    public function addons(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        $children = $this->sites->children($this->server->id(), (int) $site['id']);
        $addon = array_values(array_filter($children, static fn (array $c): bool => !str_ends_with((string) $c['domain'], '.' . $site['domain'])));
        $user = $this->user($request);
        return $this->render('sites/addons', [
            'site' => $site, 'addons' => $addon, 'tab' => 'addons',
            // "Convert to account": administrators and resellers (route permission).
            'plans' => $this->plans->visible($user),
            'moves' => array_combine(array_map(static fn (array $a): int => (int) $a['id'], $addon), array_map(fn (array $a): array => $this->conversion->preview($a), $addon)) ?: [],
        ]);
    }

    /** Security overview for a website, with fix guidance. */
    public function security(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        return $this->render('sites/security', ['site' => $site, 'tab' => 'security', 'checks' => $this->health->security($site)]);
    }

    /** Health overview for a website, with fix guidance. */
    public function health(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        return $this->render('sites/health', ['site' => $site, 'tab' => 'health', 'checks' => $this->health->health($site, $this->user($request))]);
    }

    /** Per-site Memcached: connection details and status (local, shared). */
    public function memcached(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        $status = null;
        $error = null;
        try {
            $status = (array) $this->agent->call('memcached.status');
        } catch (AgentException $e) {
            $error = $e;
        }
        return $this->render('sites/memcached', ['site' => $site, 'tab' => 'memcached', 'status' => $status, 'agentError' => $error]);
    }

    public function storeSubdomain(Request $request, string $id): Response
    {
        return $this->storeChild($request, $id, 'subdomain');
    }

    public function storeAddon(Request $request, string $id): Response
    {
        return $this->storeChild($request, $id, 'addon');
    }

    private function storeChild(Request $request, string $id, string $type): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        $back = '/sites/' . (int) $id . '/' . ($type === 'subdomain' ? 'subdomains' : 'addons');
        try {
            $res = $this->service->createChild($site, $type, $request->all(), $this->user($request));
        } catch (ValidationException $e) {
            return $this->backWithErrors($back . '#new-' . $type, $e, $request->all());
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($back, $e);
        }
        $child = $this->sites->find($this->server->id(), $res['id'], null);
        return $this->redirectWithSuccess($back, ($type === 'addon' ? 'Addon domain ' : 'Subdomain ') . ($child['domain'] ?? '') . ' created. Its files are in ' . ($child['document_root'] ?? '') . '.' . ($res['dns'] ? ' A DNS record was added.' : ''));
    }

    /** Server details and the actions that change or remove the website. */
    public function advanced(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        if (\NimVor\Hosting\Scope::isAll($this->user($request))) {
            $this->ips->ensurePool();
        }
        [$inspect, $inspectError] = $this->inspect($site);
        return $this->render('sites/advanced', [
            'site' => $site,
            'inspect' => $inspect,
            'inspectError' => $inspectError,
            'jobs' => $this->jobs->recentFor('website', (string) $site['id']),
            'tab' => 'advanced',
            // Addresses the website may be bound to (administrators).
            'ipPool' => \NimVor\Hosting\Scope::isAll($this->user($request)) ? array_values(array_filter($this->ips->pool(), static fn (array $a): bool => (int) $a['reserved'] === 0
                && ($a['kind'] !== 'dedicated' || $a['sites'] === [] || (int) $a['sites'][0]['id'] === (int) $site['id']))) : null,
        ]);
    }

    /**
     * @param array<string, mixed> $site
     * @return array{0: array<string, mixed>|null, 1: AgentException|null}
     */
    private function inspect(array $site): array
    {
        try {
            return [(array) $this->agent->call('sites.inspect', ['domain' => $site['domain']]), null];
        } catch (AgentException $e) {
            return [null, $e];
        }
    }

    public function undoImport(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        try {
            $this->imports->undo($site);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/sites/' . (int) $id, $e);
        }
        return $this->redirectWithSuccess('/websites', 'Import undone: the original configuration serves ' . $site['domain'] . ' again, and the NimVor copy was removed.');
    }

    public function edit(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        return $this->render('sites/form', ['site' => $site, 'phpVersions' => $this->service->phpVersions(), 'owners' => [], 'tab' => 'settings', 'profileDefault' => $this->service->defaultPhpProfile()]);
    }

    /** The website's PHP settings: version, limits and php.ini directives. */
    public function php(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        if ($site['kind'] !== 'php') {
            return $this->redirectWithError('/sites/' . (int) $id, 'PHP settings only apply to PHP websites.');
        }
        $procProfiles = \NimVor\Hosting\Scope::isAll($this->user($request)) ? $this->procProfiles($site) : null;
        return $this->render('sites/php', ['site' => $site, 'phpVersions' => $this->service->phpVersions(), 'tab' => 'php', 'profileDefault' => $this->service->defaultPhpProfile(), 'phpConfig' => $this->service->phpConfig($site),
            'procProfiles' => $procProfiles, 'procNow' => $procProfiles === null ? null : \NimVor\Services\SitePhpProfiles::current((array) $site['php_settings'], $procProfiles)]);
    }

    /** The process-manager profiles worked out for this website (administrators), or null when they cannot be. @param array<string, mixed> $site @return array<string, mixed>|null */
    private function procProfiles(array $site): ?array
    {
        try {
            $fpm = (array) $this->agent->call('php.fpm_get', ['version' => (string) $site['php_version']]);
        } catch (\NimVor\Agent\AgentException) {
            return null;
        }
        $memory = $site['owner_id'] === null ? 0 : (int) ($this->accountLimits->forUser((int) $site['owner_id'])['memory_mb'] ?? 0);
        return \NimVor\Services\SitePhpProfiles::describe((array) ($fpm['detected'] ?? []), (int) (((array) ($fpm['settings'] ?? []))['process_max'] ?? 0), $memory);
    }

    /** Applies one process-manager profile to the website (administrators); the values are worked out again here. */
    public function phpProfile(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        $to = '/sites/' . (int) $id . '/php';
        if ($site['kind'] !== 'php' || !\NimVor\Hosting\Scope::isAll($this->user($request))) {
            return $this->redirectWithError($to, 'Only an administrator can change the process manager of a PHP website.');
        }
        $name = $request->string('profile');
        if (!in_array($name, \NimVor\Services\SitePhpProfiles::NAMES, true)) {
            return $this->redirectWithError($to, 'Unknown profile.');
        }
        $d = $this->procProfiles($site);
        if ($d === null || !$d['known']) {
            return $this->redirectWithError($to, 'The server\'s memory could not be read, so a profile cannot be worked out. Set the values yourself below.');
        }
        $p = $d['profiles'][$name];
        try {
            // Only the process-manager fields; everything else about the website stays as it is.
            $this->service->update($site, $p['settings'] + ['aliases' => implode("\n", $site['aliases'])], $this->user($request));
        } catch (ValidationException $e) {
            return $this->backWithErrors($to, $e, []);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        return $this->redirectWithSuccess($to, 'The ' . $p['label'] . ' profile was applied: ' . $p['settings']['pm'] . ', at most ' . $p['settings']['max_children'] . ' PHP processes.');
    }

    /** Looks at the website's php.ini and .user.ini now (they are also picked up on their own within seconds). */
    public function phpConfigCheck(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null || $site['kind'] !== 'php') {
            return $this->notFound();
        }
        $to = '/sites/' . (int) $id . '/php#php-config';
        try {
            $cfg = $this->service->checkPhpConfig($site);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        if (($cfg['status'] ?? '') === 'error') {
            return $this->redirectWithError($to, (string) ($cfg['message'] ?? 'The PHP configuration has a problem.'));
        }
        return $this->redirectWithSuccess($to, 'The PHP configuration was checked.' . (($cfg['status'] ?? '') === 'pending' ? ' A change is being applied.' : ''));
    }

    /** Removes the website-level PHP directives set in the panel; the customer's own files stay. */
    public function phpConfigReset(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null || $site['kind'] !== 'php') {
            return $this->notFound();
        }
        $to = '/sites/' . (int) $id . '/php#php-config';
        try {
            $this->service->resetPhpOverrides($site, $this->user($request));
        } catch (ValidationException $e) {
            return $this->backWithErrors($to, $e, []);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        return $this->redirectWithSuccess($to, 'The website-level PHP directives were reset. Your php.ini and .user.ini files were not changed.');
    }

    /**
     * A website's quick-settings window (the HTML of a Bootstrap modal) for the Websites list.
     * Only what the person may change is offered.
     */
    public function modal(Request $request, string $id, string $kind): Response
    {
        $site = $this->site($request, $id);
        $html = null;
        if ($site !== null && $kind === 'php' && $site['kind'] === 'php' && \NimVor\Hosting\Scope::isAll($this->user($request))) {
            $html = $this->view->partial('sites/modal_php', ['site' => $site, 'phpVersions' => $this->service->phpVersions()]);
        }
        if ($site !== null && $kind === 'nginx' && \NimVor\Hosting\Scope::isAll($this->user($request))) {
            $html = $this->view->partial('sites/modal_nginx', ['site' => $site]);
        }
        if ($html === null) {
            return Response::html('<div class="modal-header"><h2 class="modal-title h5">Not available</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body small">This setting is not available for this website or for your account.</div>', 404);
        }
        return Response::html($html);
    }

    public function phpUpdate(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $request->wantsJson() ? Response::json(['success' => false, 'error' => ['message' => 'Website not found.']], 404) : $this->notFound();
        }
        if ($site['kind'] !== 'php') {
            return $request->wantsJson() ? Response::json(['success' => false, 'error' => ['message' => 'PHP settings only apply to PHP websites.']], 422) : $this->redirectWithError('/sites/' . (int) $id, 'PHP settings only apply to PHP websites.');
        }
        $to = '/sites/' . (int) $id . '/php';
        // Only PHP settings come from this page; everything else about the
        // website stays as it is (the aliases are sent back unchanged because
        // the settings check replaces them as a whole).
        $input = array_intersect_key($request->all(), array_flip([
            'php_version', 'memory_limit_mb', 'upload_max_mb', 'max_execution_seconds', 'max_children', 'php_profile', 'disable_functions',
            'pm', 'start_servers', 'min_spare_servers', 'max_spare_servers', 'idle_timeout_seconds', 'max_requests', 'request_timeout_seconds',
            'slowlog_seconds', 'harden', 'lock_ini', 'ini',
        ]));
        $input['aliases'] = implode("\n", $site['aliases']);
        try {
            $this->service->update($site, $input, $this->user($request));
        } catch (ValidationException $e) {
            if ($request->wantsJson()) {
                return Response::json(['success' => false, 'error' => ['message' => $e->getMessage() !== '' ? $e->getMessage() : 'Check the highlighted fields.', 'errors' => $e->errors()]], 422);
            }
            return $this->backWithErrors($to, $e, $request->all());
        } catch (UserFacingException $e) {
            if ($request->wantsJson()) {
                return Response::json(['success' => false, 'error' => ['message' => $e->getMessage()]], 422);
            }
            return $this->redirectWithFailure($to, $e);
        }
        if ($request->wantsJson()) {
            return Response::json(['success' => true, 'message' => 'PHP settings saved and applied.']);
        }
        return $this->redirectWithSuccess($to, 'PHP settings saved and applied.');
    }

    /** Saves the Nginx window of the Websites list (administrators only); answers JSON for the window. */
    public function nginxUpdate(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null || !\NimVor\Hosting\Scope::isAll($this->user($request))) {
            return Response::json(['success' => false, 'error' => ['message' => 'Website not found.']], 404);
        }
        try {
            $this->nginx->save($site, $request->all());
        } catch (ValidationException $e) {
            return Response::json(['success' => false, 'error' => ['message' => 'Check the highlighted fields.', 'errors' => $e->errors()]], 422);
        } catch (UserFacingException $e) {
            return Response::json(['success' => false, 'error' => ['message' => $e->getMessage()]], 422);
        }
        return Response::json(['success' => true, 'message' => 'Nginx settings saved and applied.']);
    }

    public function update(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        $input = $request->all();
        try {
            $this->service->update($site, $input, $this->user($request));
        } catch (ValidationException $e) {
            return $this->backWithErrors('/sites/' . (int) $id . '/settings', $e, $input);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/sites/' . (int) $id . '/settings', $e);
        }
        return $this->redirectWithSuccess('/sites/' . (int) $id, 'Settings saved and applied.');
    }

    public function toggle(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        // The site page's and the list's buttons return there; Advanced's to Advanced.
        $back = match ($request->string('return_to')) {
            'overview' => '/sites/' . (int) $id,
            'websites' => '/websites',
            default => '/sites/' . (int) $id . '/advanced',
        };
        try {
            WebsiteService::assertMayToggle($this->user($request));
            $this->service->setEnabled($site, !$site['enabled']);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($back, $e);
        }
        return $this->redirectWithSuccess($back, $site['enabled'] ? 'Website disabled. Its files and settings are kept.' : 'Website enabled.');
    }

    public function restartPhp(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        try {
            $this->service->restartPhp($site);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/sites/' . (int) $id . '/advanced', $e);
        }
        return $this->redirectWithSuccess('/sites/' . (int) $id . '/advanced', 'PHP ' . $site['php_version'] . ' was reloaded.');
    }

    public function directoryListing(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        $on = $request->input('enabled') === '1';
        try {
            $this->service->setDirectoryListing($site, $on);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/sites/' . (int) $id . '/advanced#files', $e);
        }
        return $this->redirectWithSuccess('/sites/' . (int) $id . '/advanced#files', $on ? 'Directory listing is on: folders without an index page list their files.' : 'Directory listing is off.');
    }

    public function mailCapture(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        $on = $request->input('enabled') === '1';
        $back = '/sites/' . (int) $id . '/advanced#mail-capture';
        // The inbox is the server administrator's: a customer's mail is not routed into it.
        if (!\NimVor\Hosting\Scope::isAll($this->user($request))) {
            return $this->redirectWithError($back, 'Mail capture is set by the server administrator.');
        }
        try {
            $this->service->setMailCapture($site, $on);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($back, $e);
        }
        return $this->redirectWithSuccess($back, $on ? 'Mail capture is on: this website\'s PHP mail goes to the mail inbox and is not delivered.' : 'Mail capture is off: this website\'s PHP mail is delivered as before.');
    }

    /** Whether Apache reads the website's .htaccess files. */
    public function htaccess(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        $mode = (string) $request->input('htaccess');
        $to = '/sites/' . (int) $id . '/advanced#files';
        try {
            $this->service->setHtaccess($site, $mode);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        return $this->redirectWithSuccess($to, '.htaccess files: ' . strtolower(\NimVor\Services\WebsiteService::HTACCESS[$mode][0]) . '.');
    }

    /** Includes the website in, or leaves it out of, the dashboard's uptime checks and alerts. */
    public function monitoring(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        $on = $request->input('enabled') === '1';
        $this->service->setMonitoring($site, $on);
        return $this->redirectWithSuccess('/sites/' . (int) $id . '/advanced#monitoring', $on
            ? 'Uptime checks are on for this website.'
            : 'This website is no longer checked and raises no uptime alerts. Its open alerts close at the next monitoring pass.');
    }

    /** Checks the website's file permissions (JSON, nothing changed). */
    public function checkPermissions(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return Response::json(['error' => 'Website not found.'], 404);
        }
        try {
            return Response::json($this->service->permissions($site, false));
        } catch (UserFacingException $e) {
            return Response::json(['error' => $e->getMessage()], 502);
        }
    }

    public function repairPermissions(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        try {
            $res = $this->service->permissions($site, true);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/sites/' . (int) $id . '/advanced#files', $e);
        }
        $skipped = (int) ($res['skipped_count'] ?? 0);
        return $this->redirectWithSuccess('/sites/' . (int) $id . '/advanced#files', sprintf('Checked %d file(s) and folder(s); repaired %d.', (int) ($res['checked'] ?? 0), (int) ($res['fixed'] ?? 0)) . ($skipped > 0 ? " {$skipped} link(s) or special file(s) were left as they are." : ''));
    }

    public function reapply(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        try {
            $this->service->reapply($site);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/sites/' . (int) $id . '/advanced', $e);
        }
        return $this->redirectWithSuccess('/sites/' . (int) $id . '/advanced', 'Configuration re-applied from the panel.');
    }

    /** The website's Local domain panel (administrators): make the name resolve, give it a local certificate, or stop. */
    public function local(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        if (!\NimVor\Hosting\Scope::isAll($this->user($request))) {
            return $this->render('errors/error', ['title' => 'Access denied', 'message' => 'Local domains are for server administrators.'], 403);
        }
        $back = '/sites/' . (int) $id . '/settings';
        if (!\NimVor\Services\LocalSiteService::isLocalName((string) $site['domain'])) {
            return $this->redirectWithError($back, 'Only names ending in .' . implode(', .', \NimVor\Services\LocalSiteService::SUFFIXES) . ' can be local domains.');
        }
        try {
            switch ($request->string('do')) {
                case 'enable':
                    $problems = $this->localSites->enable($site, trim($request->string('local_address')), $request->input('local_wildcard') === '1', false);
                    return $problems === [] ? $this->redirectWithSuccess($back, $site['domain'] . ' now resolves on this server.') : $this->redirectWithError($back, implode(' ', $problems));
                case 'certificate':
                    $this->localSites->certificate($site);
                    return $this->redirectWithSuccess($back, 'HTTPS is on with a certificate from the local CA. Devices must trust that CA.');
                case 'disable':
                    $this->localSites->disable($site);
                    return $this->redirectWithSuccess($back, $site['domain'] . ' no longer resolves here. The website and its files are kept.');
                default:
                    return $this->redirectWithError($back, 'Choose what to do.');
            }
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($back, $e);
        }
    }

    public function destroy(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        try {
            WebsiteService::assertMayDelete($this->user($request), $site);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/sites/' . (int) $id, $e);
        }
        if ($request->string('confirm_domain') !== $site['domain']) {
            return $this->redirectWithError('/sites/' . (int) $id . '/advanced', 'Type the domain name to confirm deletion.');
        }
        try {
            if (!empty($site['is_local'])) {
                // The name stops resolving with the website; a failure does not keep the website.
                try {
                    $this->localSites->disable($site);
                } catch (UserFacingException) {
                }
            }
            $warnings = $this->service->delete($site, $request->input('remove_files') === '1', $request->input('remove_user') === '1');
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/sites/' . (int) $id . '/advanced', $e);
        }
        $msg = 'Website ' . $site['domain'] . ' was removed.';
        if ($warnings !== []) {
            $msg .= ' ' . implode(' ', $warnings);
        }
        return $this->redirectWithSuccess('/websites', $msg);
    }
}

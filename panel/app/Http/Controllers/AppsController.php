<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentException;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Services\AppInstallerService;
use NimVor\Services\JobTracker;
use NimVor\Services\ServerContext;
use NimVor\View\View;

final class AppsController extends SiteController
{
    public function __construct(
        View $view,
        SessionInterface $session,
        WebsiteRepository $sites,
        ServerContext $server,
        private readonly AppInstallerService $apps,
        private readonly JobTracker $jobs,
        private readonly \NimVor\Services\AppCatalogService $catalog,
        private readonly \NimVor\Services\AppInfoService $info,
        private readonly \NimVor\Services\AppUpdateService $appUpdates,
    ) {
        parent::__construct($view, $session, $sites, $server);
    }

    public function show(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->siteNotFound();
        }
        try {
            $this->apps->refresh($site);
        } catch (AgentException) {
        }
        return $this->render('sites/apps', [
            'site' => $this->site($request, $id),
            'installs' => $installs = $this->apps->history($site),
            'updates' => $this->updateNotices($installs),
            'secret' => $this->session->pullFlash('secret'),
            'docroot' => AppInstallerService::relativeDocroot($site),
            'email' => (string) ($this->user($request)['email'] ?? ''),
            'catalog' => $this->catalog->forActor($this->user($request)),
            'logos' => $this->logos($this->catalog->forActor($this->user($request))),
            'installerEnabled' => $this->catalog->installerEnabled(),
            'targets' => $this->targets($site),
        ]);
    }

    /** The dry run for one application: requirements, changes and conflicts, before anything is installed. */
    public function plan(Request $request, string $id, string $app): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->siteNotFound();
        }
        try {
            $plan = $this->apps->plan($site, $app, $this->user($request));
        } catch (\NimVor\Support\UserFacingException $e) {
            return $this->redirectWithFailure('/sites/' . (int) $site['id'] . '/apps', $e);
        }
        return $this->render('sites/app_plan', [
            'site' => $site, 'tab' => 'apps', 'plan' => $plan, 'app' => $app, 'agentError' => null,
            'title' => (string) ($this->catalog->find($app)['name'] ?? $app),
        ]);
    }

    /** The dry run as a window (the installer page opens it in place instead of leaving the list). */
    public function planModal(Request $request, string $id, string $app): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->siteNotFound();
        }
        try {
            $plan = $this->apps->plan($site, $app, $this->user($request));
        } catch (\NimVor\Support\UserFacingException $e) {
            return Response::html($this->view->partial('sites/app_modal_error', ['message' => $e->getMessage()]), 200);
        }
        return Response::html($this->view->partial('sites/app_plan_modal', [
            'site' => $site, 'plan' => $plan, 'app' => $app,
            'title' => (string) ($this->catalog->find($app)['name'] ?? $app),
        ]));
    }

    /** What an application is: description, screenshots, author, site, requirements, features, and the Install button. */
    public function details(Request $request, string $id, string $app): Response
    {
        $site = $this->site($request, $id);
        $entry = $site === null ? null : $this->catalog->find($app);
        if ($site === null || $entry === null) {
            return $this->siteNotFound();
        }
        return Response::html($this->view->partial('sites/app_details', [
            'site' => $site, 'app' => $app, 'entry' => $entry,
            'curated' => $this->info->curated($app),
            'logo' => $this->info->logo($app),
            'shots' => $this->info->screenshots($app),
            'req' => $this->info->requirements($app),
            'canInstall' => AppInstallerService::compatible($site, $app),
            'needs' => AppInstallerService::needs($app),
        ]));
    }

    /** Remove an installed application: a backup first, then its files, database and service (see AppInstallerService::beginRemoval). */
    public function remove(Request $request, string $id, string $install): Response
    {
        return $this->act($request, $id, 'apps', function (array $site) use ($request, $install): array {
            $job = $this->apps->beginRemoval($site, (int) $install, (string) $request->input('confirm'), $this->user($request));
            return ['A backup is being taken first; the application is removed when it is done.', $job];
        });
    }

    public function install(Request $request, string $id, string $app): Response
    {
        // The application may go on this website or one of its subdomains; the
        // install runs against the chosen target's own document root, and the
        // page redirects to that target so its progress is shown.
        $targetId = $this->chosenTarget($request, (int) $id);
        return $this->act($request, (string) $targetId, 'apps', function (array $site) use ($request, $app, $id, $targetId): array {
            if ($targetId !== (int) $id && (int) ($site['parent_id'] ?? 0) !== (int) $id) {
                throw new \NimVor\Support\UserFacingException('Choose this website or one of its subdomains.');
            }
            $res = $this->apps->install($site, $app, $request->all(), $this->user($request));
            $this->jobs->track($res['job'], 'Install ' . (AppInstallerService::APPS[$app]['title'] ?? $app), 'website', (string) $site['id'], $this->userId($request));
            if (isset($res['admin_password'])) {
                $this->session->flash('secret', ['title' => 'WordPress administrator', 'user' => $res['admin_user'], 'password' => $res['admin_password']]);
            }
            return [(AppInstallerService::APPS[$app]['title'] ?? $app) . ' is being installed.', $res['job']];
        });
    }

    /**
     * @param list<array<string, mixed>> $installs
     * @return array<int, string> install id => the newer version, for finished installations that have one
     */
    private function updateNotices(array $installs): array
    {
        $out = [];
        foreach ($installs as $i) {
            if ($i['status'] === 'succeeded' && ($v = $this->appUpdates->newer((string) $i['app'], (string) ($i['version'] ?? ''))) !== null) {
                $out[(int) $i['id']] = $v;
            }
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $catalog
     * @return array<string, string> slug => tile path
     */
    private function logos(array $catalog): array
    {
        $out = [];
        foreach ($catalog as $cat) {
            foreach ((array) $cat['apps'] as $a) {
                $logo = $this->info->logo((string) $a['slug']);
                if ($logo !== null) {
                    $out[(string) $a['slug']] = $logo;
                }
            }
        }
        return $out;
    }

    /** The requested install target, or this website when none/invalid was chosen. */
    private function chosenTarget(Request $request, int $id): int
    {
        $raw = (int) ($request->input('target_id') ?? 0);
        return $raw > 0 ? $raw : $id;
    }

    /**
     * Where an application may be installed from this page: the website
     * itself and each of its subdomains (each installs into its own document
     * root). Addon domains are separate websites with their own Apps page.
     *
     * @param array<string, mixed> $site
     * @return list<array{id: int, domain: string, docroot: string, is_php: bool}>
     */
    private function targets(array $site): array
    {
        $entry = static fn (array $s): array => [
            'id' => (int) $s['id'],
            'domain' => (string) $s['domain'],
            'docroot' => AppInstallerService::relativeDocroot($s),
            'is_php' => $s['kind'] === 'php' && $s['php_version'] !== '',
            'kind' => (string) $s['kind'],
            'php_version' => (string) $s['php_version'],
            'app_runtime' => (string) ($s['app_runtime'] ?? ''),
        ];
        $targets = [$entry($site)];
        foreach ($this->sites->children($this->server->id(), (int) $site['id']) as $child) {
            // Subdomains end with ".<parent domain>"; addon domains do not.
            if (str_ends_with((string) $child['domain'], '.' . $site['domain'])) {
                $targets[] = $entry($child);
            }
        }
        return $targets;
    }
}

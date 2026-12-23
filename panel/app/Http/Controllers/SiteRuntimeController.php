<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentException;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Services\RuntimeService;
use NimVor\Services\ServerContext;
use NimVor\Services\WebsiteService;
use NimVor\Services\WorkerService;
use NimVor\View\View;

/**
 * Site → Runtime: the runtime version and app for a Node.js/Python website.
 * The two routes (sites.nodejs / sites.python) share this controller so each
 * is gated by its own feature; the page adapts to the site's app type.
 */
final class SiteRuntimeController extends SiteController
{
    public function __construct(
        View $view,
        SessionInterface $session,
        WebsiteRepository $sites,
        ServerContext $server,
        private readonly WebsiteService $websites,
        private readonly WorkerService $workers,
        private readonly RuntimeService $runtimes,
        private readonly \NimVor\Services\DevToolsService $dev,
        private readonly \NimVor\Services\DeployService $deploy,
    ) {
        parent::__construct($view, $session, $sites, $server);
    }

    public function index(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->siteNotFound();
        }
        $type = WebsiteService::appType($site);
        $prefix = $type === 'python' ? 'python' : 'node';
        $app = null;
        foreach ($this->workers->forSite($site) as $w) {
            if (($w['name'] ?? '') === 'app') {
                $app = $w;
            }
        }
        $versions = array_values(array_filter($this->runtimes->selectable(), static fn (string $r): bool => str_starts_with($r, $prefix . ':')));
        $project = $type === 'python' ? $this->project($site, (string) $request->query('project', '')) : '';
        [$venv, $interpreters, $venvError] = $type === 'python' ? $this->dev->python($site, $project) : [null, [], null];
        return $this->render('sites/runtime', [
            'project' => $project, 'venv' => $venv, 'interpreters' => $interpreters, 'venvError' => $venvError,
            'site' => $site, 'tab' => $type === 'python' ? 'python' : 'nodejs', 'appType' => $type,
            'app' => $app, 'versions' => $versions,
        ]);
    }

    public function update(Request $request, string $id): Response
    {
        $type = WebsiteService::appType($this->site($request, $id) ?? []);
        $to = '/sites/' . (int) $id . '/' . ($type === 'python' ? 'python' : 'nodejs');
        return $this->act($request, $id, $type === 'python' ? 'python' : 'nodejs', function (array $site) use ($request): string {
            $runtime = $request->string('app_runtime');
            $this->websites->setRuntime($site, $runtime);
            foreach ($this->workers->forSite($site) as $w) {
                if (($w['name'] ?? '') === 'app') {
                    try {
                        $this->workers->changeRuntime($site, $w, $runtime);
                    } catch (AgentException) {
                    }
                }
            }
            return 'Runtime set to ' . $runtime . '.';
        });
    }

    /** The project folder inside the website: what was asked for, else the Git checkout's folder, else the website folder itself. */
    private function project(array $site, string $asked): string
    {
        $asked = trim($asked, '/ ');
        if ($asked !== '' && preg_match('#^[A-Za-z0-9._/-]{1,120}$#', $asked) === 1 && !str_contains($asked, '..')) {
            return $asked;
        }
        return (string) ($this->deploy->config($site)['path'] ?? '');
    }

    private function back(string $id, string $project): string
    {
        return '/sites/' . (int) $id . '/python' . ($project !== '' ? '?project=' . rawurlencode($project) : '') . '#environment';
    }

    /** @param array<string, mixed> $extra */
    private function pyAct(Request $request, string $id, string $action, array $extra, string $done): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->siteNotFound();
        }
        $project = $this->project($site, $request->string('project', ''));
        try {
            $job = $this->dev->pythonAction($site, $project, $action, $extra, $this->userId($request));
        } catch (\NimVor\Support\UserFacingException $e) {
            return $this->redirectWithFailure($this->back($id, $project), $e);
        }
        if ($job !== null) {
            $this->flashJob($job);
        }
        return $this->redirectWithSuccess($this->back($id, $project), $done);
    }

    public function venvCreate(Request $request, string $id): Response
    {
        $python = trim($request->string('python', ''));
        return $this->pyAct($request, $id, 'create', ['python' => $python === 'system' ? '' : $python, 'recreate' => $request->input('recreate') === '1'], 'The Python environment was created.');
    }

    public function venvRemove(Request $request, string $id): Response
    {
        return $this->pyAct($request, $id, 'remove', [], 'The Python environment was removed. Your project files were not touched.');
    }

    public function pipInstall(Request $request, string $id): Response
    {
        $names = preg_split('/[\s,]+/', trim($request->string('packages', ''))) ?: [];
        $extra = ['packages' => array_values(array_filter($names, static fn (string $n): bool => $n !== ''))];
        $file = trim($request->string('requirements', ''));
        if ($file !== '') {
            $extra['requirements'] = $file;
        }
        $extra['upgrade'] = $request->input('upgrade') === '1';
        return $this->pyAct($request, $id, 'install', $extra, 'Installing. The log opens while pip works.');
    }

    public function pipRemove(Request $request, string $id): Response
    {
        $name = trim($request->string('package', ''));
        return $this->pyAct($request, $id, 'uninstall', ['packages' => [$name]], $name . ' was removed.');
    }
}

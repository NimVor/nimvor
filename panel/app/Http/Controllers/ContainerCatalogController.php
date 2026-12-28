<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Services\AppUpdateService;
use NimVor\Services\AuditLogger;
use NimVor\Hosting\Scope;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\ContainerCatalogPolicy;
use NimVor\Services\ContainerQuota;
use NimVor\Services\ContainerTemplateCatalog as Catalog;
use NimVor\Support\ValidationException;
use NimVor\View\View;

/** Containers → Catalog settings and Plan allocations. For people who see the whole server. */
final class ContainerCatalogController extends Controller
{
    public function __construct(View $view, SessionInterface $session, private readonly ContainerCatalogPolicy $policy, private readonly ContainerQuota $quota, private readonly AuditLogger $audit, private readonly AppUpdateService $releases, private readonly \NimVor\Repositories\SettingRepository $settingsRepo)
    {
        parent::__construct($view, $session);
    }

    private function denied(Request $request): ?Response
    {
        return Scope::isAll($this->user($request)) ? null : $this->render('errors/error', ['title' => 'Access denied', 'message' => 'The catalog is managed by server administrators.'], 403);
    }

    private function notFound(): Response
    {
        return $this->render('errors/error', ['title' => 'Not found', 'message' => 'That template does not exist.'], 404);
    }

    public function index(Request $request): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $templates = Catalog::search('', '');
        $policies = $this->policy->all();
        $newer = [];
        foreach ($templates as $t) {
            $slug = (string) $t['slug'];
            $newer[$slug] = $this->policy->newerRelease($this->releases, $slug);
        }
        return $this->render('containers/catalog_settings', ['templates' => $templates, 'policies' => $policies, 'newer' => array_filter($newer)]);
    }

    public function edit(Request $request, string $slug): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $t = Catalog::find($slug);
        if ($t === null) {
            return $this->notFound();
        }
        $p = $this->policy->get($slug);
        return $this->render('containers/catalog_edit', ['t' => $t, 'p' => $p, 'errors' => [], 'newer' => $this->policy->newerRelease($this->releases, $slug)]);
    }

    public function save(Request $request, string $slug): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $t = Catalog::find($slug);
        if ($t === null) {
            return $this->notFound();
        }
        $input = [];
        foreach (['customer_enabled', 'deprecated', 'allow_updates', 'cpu_percent', 'memory_mb', 'title', 'description', 'versions'] as $k) {
            $input[$k] = $request->string($k);
        }
        try {
            $this->policy->save($slug, $input, $this->userId($request));
        } catch (ValidationException $e) {
            return $this->render('containers/catalog_edit', ['t' => $t, 'p' => $input + ['slug' => $slug], 'errors' => $e->errors(), 'newer' => null], 422);
        }
        return $this->redirectWithSuccess('/containers/catalog', $t['title'] . ' was saved.');
    }

    /** Container settings, General: what applies to every runtime and account. */
    public function settings(Request $request): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        return $this->render('containers/settings', ['defaultRuntime' => (string) ($this->settingsRepo->all()['containers_default_runtime'] ?? 'docker'), 'stopOverStorage' => $this->quota->stopsOverStorage()]);
    }

    public function plans(Request $request): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $offered = array_values(array_filter(Catalog::search('', ''), static fn (array $t): bool => !isset(Catalog::NOT_FOR_ACCOUNTS[$t['slug']])));
        return $this->render('containers/plan_allocations', ['plans' => $this->policy->plans(), 'templates' => $offered, 'policies' => $this->policy->all(), 'stopOverStorage' => $this->quota->stopsOverStorage()]);
    }

    public function saveEnforcement(Request $request): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $stop = $request->string('stop_over_storage') === '1';
        $this->quota->setStopOverStorage($stop);
        $this->audit->record('compose.enforcement', 'compose', 'storage', AuditLogger::SUCCESS, ['stop_over_storage' => $stop]);
        return $this->redirectWithSuccess('/containers/settings', 'Saved.');
    }

    public function savePlan(Request $request, string $id): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $input = [];
        foreach (['max_containers', 'max_running_containers', 'container_cpu_percent', 'container_memory_mb', 'container_storage_mb', 'max_container_domains', 'container_backup_mb', 'container_updates'] as $k) {
            $input[$k] = trim($request->string($k));
        }
        try {
            $this->policy->savePlan((int) $id, $input, array_values((array) $request->input('apps', [])), $this->userId($request));
        } catch (ValidationException $e) {
            return $this->redirectWithError('/containers/plans', implode(' ', $e->errors()));
        }
        return $this->redirectWithSuccess('/containers/plans', 'The plan was saved.');
    }
}

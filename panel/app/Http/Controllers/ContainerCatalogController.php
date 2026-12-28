<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentException;
use NimVor\Support\UserFacingException;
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

/** Containers → Settings (general and catalog). For people who see the whole server. */
final class ContainerCatalogController extends Controller
{
    private const STATUSES = ['offered', 'hidden', 'deprecated', 'never'];
    private const PER_PAGE = 12;

    public function __construct(View $view, SessionInterface $session, private readonly ContainerCatalogPolicy $policy, private readonly ContainerQuota $quota, private readonly AuditLogger $audit, private readonly AppUpdateService $releases, private readonly \NimVor\Repositories\SettingRepository $settingsRepo, private readonly \NimVor\Services\ContainerCustomTemplates $templates)
    {
        parent::__construct($view, $session);
    }

    /** Offer an application to accounts, or withdraw it, keeping its other settings. */
    public function offer(Request $request, string $slug): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $t = Catalog::find($slug);
        if ($t === null) {
            return $this->notFound();
        }
        $on = $request->string('offer') === '1';
        $input = [];
        foreach ($this->policy->get($slug) as $k => $v) {
            $input[$k] = (string) $v;
        }
        $input['customer_enabled'] = $on ? '1' : '0';
        try {
            $this->policy->save($slug, $input, $this->userId($request));
        } catch (ValidationException $e) {
            return $this->redirectWithError('/containers/catalog', implode(' ', $e->errors()));
        }
        return $this->redirectWithSuccess('/containers/catalog', $t['title'] . ($on ? ' is offered to hosting accounts.' : ' is no longer offered to hosting accounts.'));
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
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 60);
        $category = (string) $request->query('category', '');
        $category = isset(Catalog::CATEGORIES[$category]) ? $category : '';
        $status = (string) $request->query('status', '');
        $status = in_array($status, self::STATUSES, true) ? $status : '';
        $sort = (string) $request->query('sort', '') === 'category' ? 'category' : ((string) $request->query('sort', '') === 'offered' ? 'offered' : 'name');
        $policies = $this->policy->all();
        $rows = [];
        foreach (Catalog::search($q, $category) as $t) {
            $slug = (string) $t['slug'];
            $p = $this->policy->get($slug);
            $state = isset(Catalog::NOT_FOR_ACCOUNTS[$slug]) ? 'never' : ((int) ($p['deprecated'] ?? 0) === 1 ? 'deprecated' : ((int) ($p['customer_enabled'] ?? 0) === 1 ? 'offered' : 'hidden'));
            if ($status !== '' && $state !== $status) {
                continue;
            }
            $rows[] = $this->policy->worded($t, $p) + ['state' => $state, 'policy' => $p, 'services' => Catalog::serviceCount((string) $t['compose'])];
        }
        usort($rows, static fn (array $a, array $b): int => match ($sort) {
            'category' => [$a['category'], $a['title']] <=> [$b['category'], $b['title']],
            'offered' => [$a['state'] !== 'offered', $a['title']] <=> [$b['state'] !== 'offered', $b['title']],
            default => strcasecmp((string) $a['title'], (string) $b['title']),
        });
        $pages = max(1, (int) ceil(count($rows) / self::PER_PAGE));
        $page = max(1, min($pages, (int) $request->query('page', 1)));
        $shown = array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $newer = [];
        foreach ($shown as $t) {
            $slug = (string) $t['slug'];
            $newer[$slug] = $this->policy->newerRelease($this->releases, $slug);
        }
        return $this->render('containers/catalog_settings', ['templates' => $shown, 'total' => count($rows), 'page' => $page, 'pages' => $pages, 'newer' => array_filter($newer), 'filters' => ['q' => $q, 'category' => $category, 'status' => $status, 'sort' => $sort]]);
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

    /** The form for a new application, or for a copy of another one. */
    public function templateNew(Request $request): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $from = Catalog::find((string) $request->query('from', ''));
        $values = $from === null
            ? ['slug' => '', 'title' => '', 'description' => '', 'category' => 'web', 'compose' => "services:\n  web:\n    image: nginx:1.27\n    restart: unless-stopped\n    ports:\n      - \"127.0.0.1:\${WEB_PORT}:80\"\n    volumes:\n      - web-data:/usr/share/nginx/html\nvolumes:\n  web-data: {}\n"]
            : ['slug' => substr($from['slug'] . '-copy', 0, 30), 'title' => substr($from['title'] . ' (copy)', 0, 60), 'description' => (string) $from['description'], 'category' => (string) $from['category'], 'compose' => (string) $from['compose']];
        return $this->templateForm($values, true);
    }

    public function templateEdit(Request $request, string $slug): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $row = $this->templates->get($slug);
        return $row === null ? $this->notFound() : $this->templateForm($row, false);
    }

    public function templateSave(Request $request): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $new = $request->string('new') === '1';
        $input = [];
        foreach (['slug', 'title', 'description', 'category'] as $k) {
            $input[$k] = $request->string($k);
        }
        $input['compose'] = (string) $request->input('compose', '');
        try {
            $slug = $this->templates->save($input, $new, $this->userId($request));
        } catch (ValidationException $e) {
            return $this->templateForm($input, $new, $e->errors(), 422);
        } catch (UserFacingException | AgentException $e) {
            return $this->templateForm($input, $new, ['compose' => $e->getMessage()], 422);
        }
        return $this->redirectWithSuccess('/containers/catalog/' . $slug, $new ? 'Added. It is not offered to accounts until you say so.' : 'Saved. Applications already deployed are not changed.');
    }

    public function templateDelete(Request $request, string $slug): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        try {
            $this->templates->delete($slug, $this->userId($request));
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/containers/catalog', $e);
        }
        return $this->redirectWithSuccess('/containers/catalog', 'Deleted.');
    }

    /** @param array<string, mixed> $values @param array<string, string> $errors */
    private function templateForm(array $values, bool $new, array $errors = [], int $status = 200): Response
    {
        return $this->render('containers/custom_template', ['values' => $values, 'new' => $new, 'errors' => $errors, 'fields' => \NimVor\Services\ContainerCustomTemplates::fields((string) ($values['compose'] ?? ''))], $status);
    }

    private const SECTIONS = ['general', 'defaults', 'networking', 'storage'];
    private const RESTARTS = ['unless-stopped' => 'Unless stopped', 'always' => 'Always', 'on-failure' => 'On failure', 'no' => 'Never'];

    /** Container settings: what applies to every runtime and account, one tab per subject. */
    public function settings(Request $request, string $section = 'general'): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        if (!in_array($section, self::SECTIONS, true)) {
            return $this->render('errors/error', ['title' => 'Not found', 'message' => 'There are no such settings.'], 404);
        }
        $all = $this->settingsRepo->all();
        return $this->render('containers/settings', [
            'section' => $section, 'restarts' => self::RESTARTS,
            'defaultRuntime' => (string) ($all['containers_default_runtime'] ?? 'docker'),
            'restart' => (string) ($all['containers_default_restart'] ?? 'unless-stopped'),
            'start' => (string) ($all['containers_default_start'] ?? '1'),
            'network' => (string) ($all['containers_default_network'] ?? ''),
            'stopOverStorage' => $this->quota->stopsOverStorage(),
        ]);
    }

    /** What the create form starts with. */
    public function saveDefaults(Request $request, string $section): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        if ($section === 'defaults') {
            $values = ['containers_default_restart' => $request->string('restart'), 'containers_default_start' => $request->string('start') === '0' ? '0' : '1'];
            if (!isset(self::RESTARTS[$values['containers_default_restart']])) {
                return $this->redirectWithError('/containers/settings/defaults', 'Choose a restart policy from the list.');
            }
        } elseif ($section === 'networking') {
            $values = ['containers_default_network' => trim($request->string('network'))];
            if ($values['containers_default_network'] !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.\-]{0,62}$/D', $values['containers_default_network']) !== 1) {
                return $this->redirectWithError('/containers/settings/networking', 'That is not a network name.');
            }
        } else {
            return $this->render('errors/error', ['title' => 'Not found', 'message' => 'There are no such settings.'], 404);
        }
        foreach ($values as $key => $value) {
            $this->settingsRepo->set($key, $value, $this->userId($request));
        }
        $this->audit->record('compose.settings', 'compose', $section, AuditLogger::SUCCESS, $values);
        return $this->redirectWithSuccess('/containers/settings/' . $section, 'Saved.');
    }

    /** Plan allocations are part of the plan itself: the old address goes to Hosting plans. */
    public function plans(Request $request): Response
    {
        return Response::redirect('/plans');
    }

    public function saveEnforcement(Request $request): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $stop = $request->string('stop_over_storage') === '1';
        $this->quota->setStopOverStorage($stop);
        $this->audit->record('compose.enforcement', 'compose', 'storage', AuditLogger::SUCCESS, ['stop_over_storage' => $stop]);
        return $this->redirectWithSuccess('/containers/settings/storage', 'Saved.');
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
            return $this->redirectWithError('/plans', implode(' ', $e->errors()));
        }
        return $this->redirectWithSuccess('/plans', 'The plan was saved.');
    }
}

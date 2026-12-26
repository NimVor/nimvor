<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\ComposeAppRepository;
use NimVor\Services\AuditLogger;
use NimVor\Services\ContainerTemplateCatalog as Catalog;
use NimVor\Services\JobTracker;
use NimVor\Services\ServerContext;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/**
 * Containers → Catalog: ready-made applications (a database, a CMS, a monitoring tool …) deployed as Compose applications.
 * The form asks only what the template needs; passwords are generated and shown before deploying (the panel keeps none), and
 * local ports on 127.0.0.1 are chosen for you. What is deployed is the template's compose file, checked like any other.
 */
final class ContainerTemplatesController extends Controller
{
    private const PAGE = '/containers/compose';

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
        private readonly ServerContext $server,
        private readonly ComposeAppRepository $apps,
        private readonly JobTracker $jobs,
        private readonly \NimVor\Services\ContainerCatalogPolicy $policy,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $q = trim((string) $request->query('q', ''));
        $category = trim((string) $request->query('category', ''));
        if (!isset(Catalog::CATEGORIES[$category])) {
            $category = '';
        }
        $policies = $this->policy->all();
        $templates = array_map(fn (array $t): array => $this->policy->worded($t, $policies[$t['slug']] ?? []), Catalog::search($q, $category));
        return $this->render('containers/templates', ['templates' => $templates, 'q' => $q, 'category' => $category, 'categories' => Catalog::CATEGORIES]);
    }

    /**
     * @param array<string, mixed> $t
     * @return array<string, string> generated or default value of each field
     */
    private function defaults(array $t): array
    {
        $ports = [];
        $need = count(array_filter($t['fields'], static fn (array $f): bool => $f['type'] === 'port'));
        if ($need > 0) {
            try {
                $res = (array) json_decode((string) json_encode($this->agent->call('container.free_ports', ['count' => $need], 30)), true);
                $ports = array_values(array_map('strval', (array) ($res['ports'] ?? [])));
            } catch (AgentException) {
                // The person types the ports then.
            }
        }
        $out = [];
        foreach ($t['fields'] as $f) {
            $out[$f['key']] = match ($f['type']) {
                'password' => Catalog::password((int) ($f['length'] ?? 24)),
                'port' => (string) (array_shift($ports) ?? ''),
                default => (string) ($f['default'] ?? ''),
            };
        }
        return $out;
    }

    private function notFound(): Response
    {
        return $this->render('errors/error', ['title' => 'Not found', 'message' => 'That template does not exist.'], 404);
    }

    public function show(Request $request, string $slug): Response
    {
        $t = Catalog::find($slug);
        if ($t === null) {
            return $this->notFound();
        }
        $policy = $this->policy->get($slug);
        return $this->render('containers/template_form', ['t' => $this->policy->worded($t, $policy), 'values' => $this->defaults($t), 'name' => $slug, 'errors' => [], 'error' => null, 'versions' => \NimVor\Services\ContainerCatalogPolicy::versions($policy)]);
    }

    public function deploy(Request $request, string $slug): Response
    {
        $t = Catalog::find($slug);
        if ($t === null) {
            return $this->notFound();
        }
        $name = trim($request->string('name'));
        $values = [];
        foreach ($t['fields'] as $f) {
            $values[$f['key']] = trim($request->string('f_' . $f['key']));
        }
        $versions = \NimVor\Services\ContainerCatalogPolicy::versions($this->policy->get($slug));
        $version = $request->string('version');
        $fail = fn (string $msg, array $errors = []): Response => $this->render('containers/template_form', ['t' => $this->policy->worded($t), 'values' => $values, 'name' => $name, 'errors' => $errors, 'error' => $msg, 'versions' => $versions], 422);
        if ($version !== '' && !in_array($version, $versions, true)) {
            return $fail('That version has not been approved for this application.');
        }
        // With approved versions, the newest (first) is used unless another is chosen.
        $version = $version !== '' ? $version : ($versions[0] ?? '');
        $compose = $version !== '' ? Catalog::withVersion($slug, $t['compose'], $version) : $t['compose'];
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $name)) {
            return $fail('The name may use lower-case letters, digits, dashes and underscores (40 characters at most).');
        }
        if ($this->apps->exists($this->server->id(), $name)) {
            return $fail('An application named ' . $name . ' already exists. Choose another name.');
        }
        $env = Catalog::env($t, $values);
        if ($env['errors'] !== []) {
            return $fail('Some values need a change.', $env['errors']);
        }
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('compose.deploy', [
                'name' => $name, 'yaml' => $compose, 'env' => $env['env'], 'owner' => (string) $this->userId($request), 'allow_public' => false,
            ], 60)), true);
        } catch (UserFacingException $e) {
            return $fail($e->getMessage());
        }
        $jobId = (string) ($res['job_id'] ?? '');
        $id = $this->apps->create($this->server->id(), $this->userId($request), $name, $jobId, false);
        $this->jobs->track($jobId, 'Deploy ' . $t['title'], 'compose', $name, $this->userId($request));
        $this->audit->record('compose.deploy', 'compose', $name, AuditLogger::SUCCESS, ['template' => $slug, 'env_names' => array_column($t['fields'], 'key')]);
        return $this->redirectWithSuccess(self::PAGE . '/' . $id, 'Deploying ' . $t['title'] . '. New images can take a few minutes to download; this page shows how it went. Keep the passwords you saw: NimVor does not show them again.');
    }
}

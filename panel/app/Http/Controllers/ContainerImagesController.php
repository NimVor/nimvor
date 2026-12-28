<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Support\TableView;
use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Hosting\Scope;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\AuditLogger;
use NimVor\Services\JobTracker;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/**
 * Containers → Images: what the runtime has downloaded, which containers use each image, search the registry, download
 * (a job), remove an unused image and clean up unnamed ones. Images are shared by the whole server, so this is for people
 * with whole-server access. Nothing running changes when an image is downloaded: a container keeps the image it was
 * created from.
 */
final class ContainerImagesController extends Controller
{
    private const PAGE = '/containers/images';
    private const RUNTIMES = ['docker', 'podman'];

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
        private readonly JobTracker $jobs,
    ) {
        parent::__construct($view, $session);
    }

    private function denied(Request $request): ?Response
    {
        if (Scope::isAll($this->user($request))) {
            return null;
        }
        return $this->render('errors/error', ['title' => 'Access denied', 'message' => 'Images are shared by the whole server, so they are managed by server administrators.'], 403);
    }

    private function runtime(Request $request, bool $fromQuery = false): ?string
    {
        $rt = $fromQuery ? trim((string) $request->query('runtime', '')) : $request->string('runtime');
        return in_array($rt, self::RUNTIMES, true) ? $rt : null;
    }

    /** @return array<string, mixed> */
    private function call(string $action, array $params, int $timeout = 60): array
    {
        return (array) json_decode((string) json_encode($this->agent->call($action, $params, $timeout)), true);
    }

    public function index(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $runtimes = [];
        try {
            $runtimes = array_values(array_filter((array) ($this->call('container_runtime.detect', [])['runtimes'] ?? []), static fn ($r): bool => is_array($r) && !empty($r['reachable'])));
        } catch (AgentException $e) {
            return $this->render('containers/images', ['runtimes' => [], 'runtime' => null, 'images' => [], 'results' => null, 'term' => '', 'agentError' => $e, 'error' => null]);
        }
        $names = array_column($runtimes, 'engine');
        $rt = $this->runtime($request, true);
        if ($rt === null || !in_array($rt, $names, true)) {
            $rt = $names[0] ?? null;
        }
        $images = [];
        $results = null;
        $error = null;
        $term = trim((string) $request->query('q', ''));
        if ($rt !== null) {
            try {
                $images = (array) ($this->call('image.list', ['engine' => $rt])['images'] ?? []);
                if ($term !== '') {
                    $results = (array) ($this->call('image.search', ['engine' => $rt, 'term' => $term], 60)['results'] ?? []);
                }
            } catch (UserFacingException $e) {
                $error = $e->getMessage();
            }
        }
        $table = TableView::of(array_map(static fn ($i): array => (array) $i, array_values($images)), $request, ['name' => static fn (array $r) => (string) (((array) ($r['tags'] ?? []))[0] ?? $r['id'] ?? ''), 'size' => static fn (array $r) => (float) ($r['size_mb'] ?? 0), 'created' => static fn (array $r) => (string) ($r['created'] ?? '')]);
        return $this->render('containers/images', ['table' => $table, 'runtimes' => $runtimes, 'runtime' => $rt, 'images' => $table->rows, 'results' => $results, 'term' => $term, 'agentError' => null, 'error' => $error]);
    }

    /** What the image picker shows: the images on this server and, for a word, what the registry offers. */
    public function lookup(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $rt = $this->runtime($request, true) ?? self::RUNTIMES[0];
        $term = mb_substr(trim((string) $request->query('q', '')), 0, 100);
        $out = ['success' => true, 'local' => [], 'results' => []];
        try {
            foreach ((array) ($this->call('image.list', ['engine' => $rt])['images'] ?? []) as $im) {
                $im = (array) $im;
                foreach ((array) ($im['tags'] ?? []) as $tag) {
                    if ($term === '' || stripos((string) $tag, $term) !== false) {
                        $out['local'][] = ['ref' => (string) $tag, 'size_mb' => (float) ($im['size_mb'] ?? 0)];
                    }
                }
            }
            if ($term !== '') {
                foreach ((array) ($this->call('image.search', ['engine' => $rt, 'term' => $term], 60)['results'] ?? []) as $s) {
                    $s = (array) $s;
                    $out['results'][] = ['name' => (string) ($s['name'] ?? ''), 'description' => (string) ($s['description'] ?? ''), 'stars' => (int) ($s['stars'] ?? 0), 'official' => !empty($s['official'])];
                }
            }
        } catch (UserFacingException $e) {
            return Response::json(['success' => false, 'error' => ['message' => $e->getMessage()]], 422);
        }
        return Response::json($out);
    }

    public function pull(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $rt = $this->runtime($request);
        $image = trim($request->string('image'));
        if ($rt === null || $image === '') {
            return $this->redirectWithError(self::PAGE, 'Choose a runtime and type an image name such as nginx:1.27.');
        }
        $to = self::PAGE . '?runtime=' . $rt;
        // The image picker asks for the job so it can show how the download goes; a page's form gets a redirect.
        $picker = $request->string('picker') === '1';
        try {
            $res = $this->call('image.pull', ['engine' => $rt, 'image' => $image]);
        } catch (UserFacingException $e) {
            return $picker ? Response::json(['success' => false, 'error' => ['message' => $e->getMessage()]], 422) : $this->redirectWithFailure($to, $e);
        }
        $this->jobs->track((string) ($res['job_id'] ?? ''), 'Download image ' . $image, 'image', $image, $this->userId($request));
        $this->audit->record('image.pull', 'image', $image, AuditLogger::SUCCESS, ['runtime' => $rt]);
        if ($picker) {
            return Response::json(['success' => true, 'job_id' => (string) ($res['job_id'] ?? '')]);
        }
        return $this->redirectWithSuccess($to, 'Downloading ' . $image . '. Reload this page when it is done. Running containers keep the image they were created from.');
    }

    public function remove(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $rt = $this->runtime($request);
        $image = trim($request->string('image'));
        if ($rt === null || $image === '') {
            return $this->redirectWithError(self::PAGE, 'Choose an image.');
        }
        $to = self::PAGE . '?runtime=' . $rt;
        try {
            $this->call('image.remove', ['engine' => $rt, 'image' => $image], 120);
        } catch (UserFacingException $e) {
            $this->audit->record('image.remove', 'image', $image, AuditLogger::FAILURE, ['runtime' => $rt]);
            return $this->redirectWithFailure($to, $e);
        }
        $this->audit->record('image.remove', 'image', $image, AuditLogger::SUCCESS, ['runtime' => $rt]);
        return $this->redirectWithSuccess($to, $image . ' was removed.');
    }

    public function prune(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $rt = $this->runtime($request);
        if ($rt === null) {
            return $this->redirectWithError(self::PAGE, 'Choose a runtime.');
        }
        $to = self::PAGE . '?runtime=' . $rt;
        try {
            $this->call('image.prune', ['engine' => $rt], 150);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        $this->audit->record('image.prune', 'image', $rt, AuditLogger::SUCCESS, []);
        return $this->redirectWithSuccess($to, 'Images without a name and without a container were removed. Named images were kept.');
    }
}

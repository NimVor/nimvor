<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentException;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\ContainerCatalogPolicy;
use NimVor\Services\ContainerCustomerService;
use NimVor\Services\ContainerQuota;
use NimVor\Services\ContainerTemplateCatalog as Catalog;
use NimVor\Services\PlanLimits;
use NimVor\Support\UserFacingException;
use NimVor\Support\ValidationException;
use NimVor\View\View;

/**
 * My Containers: a hosting account's own applications. Every request works on the signed-in account only; there is no
 * way to name another one.
 */
final class MyContainersController extends Controller
{
    use ContainerBackupDownload;

    private const PAGE = '/my-containers';

    /** @var array{version: string, cpu_percent: int, memory_mb: int, domain: string, ssl: bool}|null what the deploy form held */
    private ?array $chosen = null;

    private bool $canSsl = false;

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly ContainerCustomerService $containers,
        private readonly ContainerQuota $quota,
        private readonly ContainerCatalogPolicy $policy,
        private readonly PlanLimits $limits,
        private readonly \NimVor\Services\FeatureService $features,
        private readonly \NimVor\Services\ContainerUsageService $usageHistory,
        private readonly \NimVor\Services\JobTracker $jobs,
        private readonly \NimVor\Services\ContainerBackupService $backups,
        private readonly \NimVor\Services\ContainerBackupCopies $copies,
    ) {
        parent::__construct($view, $session);
    }

    private function notFound(): Response
    {
        return $this->render('errors/error', ['title' => 'Not found', 'message' => 'That application does not exist.'], 404);
    }

    /** @return array{plan: array<string, mixed>, used: array<string, int|float>} */
    private function usage(int $userId): array
    {
        $used = $this->quota->used($this->limits->owners($userId)) + $this->containers->otherUse($this->limits->owners($userId));
        // Traffic reaches an application through its website, so it is the plan's ordinary bandwidth.
        $used['bandwidth_mb'] = (int) (array_column($this->limits->usage($userId), 'used', 'key')['bandwidth'] ?? 0);
        return ['plan' => (array) $this->limits->planFor($userId), 'used' => $used];
    }

    public function index(Request $request): Response
    {
        $uid = $this->userId($request);
        $cards = [];
        $count = ['applications' => 0, 'running' => 0, 'stopped' => 0, 'updates' => 0];
        foreach ($this->containers->all($uid) as $app) {
            $services = [];
            if ((int) $app['deployed'] === 1 && $app['status'] !== 'removing') {
                try {
                    $services = $this->usageHistory->live($app);
                } catch (AgentException) {
                    // The card then shows what the panel knows, without the use.
                }
            }
            $state = match (true) {
                (int) $app['suspended'] === 1 => 'suspended',
                $app['status'] !== 'ready' => (string) $app['status'],
                array_filter($services, static fn (array $s): bool => ($s['health'] ?? '') === 'unhealthy') !== [] => 'unhealthy',
                (int) $app['running'] === 1 => 'running',
                default => 'stopped',
            };
            $newer = $this->containers->updates($app)['newer'];
            $cards[] = [
                'app' => $app, 'state' => $state, 'services' => $services, 'addresses' => $this->containers->addresses($app), 'newer' => $newer,
                'title' => (string) (Catalog::find((string) $app['template'])['title'] ?? $app['template']),
            ];
            $count['applications']++;
            $count['running'] += $state === 'running' || $state === 'unhealthy' ? 1 : 0;
            $count['stopped'] += $state === 'stopped' || $state === 'suspended' ? 1 : 0;
            $count['updates'] += $newer !== [] ? 1 : 0;
        }
        return $this->render('containers/my_index', ['cards' => $cards, 'count' => $count] + $this->usage($uid));
    }

    public function domains(Request $request): Response
    {
        return $this->section($request, 'domains');
    }

    public function allStorage(Request $request): Response
    {
        return $this->section($request, 'storage');
    }

    public function usageNow(Request $request): Response
    {
        return $this->section($request, 'usage');
    }

    public function allBackups(Request $request): Response
    {
        return $this->section($request, 'backups');
    }

    public function history(Request $request): Response
    {
        return $this->section($request, 'history');
    }

    /** One view across the account's applications. */
    private function section(Request $request, string $section): Response
    {
        $uid = $this->userId($request);
        $apps = $this->containers->all($uid);
        $data = ['section' => $section, 'apps' => $apps, 'addresses' => [], 'latest' => [], 'events' => [], 'caps' => []] + $this->usage($uid);
        if ($section === 'domains') {
            foreach ($apps as $app) {
                foreach ($this->containers->addresses($app) as $a) {
                    $data['addresses'][] = $a + ['app' => $app];
                }
            }
        } elseif ($section === 'usage') {
            $data['latest'] = $this->usageHistory->latest();
        } elseif ($section === 'storage') {
            $data['caps'] = $this->quota->storageCaps($uid);
        } elseif ($section === 'history') {
            foreach ($apps as $app) {
                foreach ($this->jobs->recentFor('compose', (string) $app['name'], 10) as $ev) {
                    $data['events'][] = $ev + ['app' => $app];
                }
            }
            usort($data['events'], static fn (array $a, array $b): int => strcmp((string) $b['created_at'], (string) $a['created_at']));
            $data['events'] = array_slice($data['events'], 0, 50);
        }
        return $this->render('containers/my_section', $data);
    }

    public function catalog(Request $request): Response
    {
        $uid = $this->userId($request);
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 60);
        $category = (string) $request->query('category', '');
        $all = $this->containers->offered($uid);
        $templates = array_filter($all, static fn (array $t): bool => ($category === '' || (string) $t['category'] === $category)
            && ($q === '' || mb_stripos($t['title'] . ' ' . $t['description'], $q) !== false));
        $categories = array_values(array_unique(array_map(static fn (array $t): string => (string) $t['category'], $all)));
        sort($categories);
        return $this->render('containers/my_catalog', ['templates' => $templates, 'categories' => $categories, 'q' => $q, 'category' => $category, 'unavailable' => $this->containers->unavailable()] + $this->usage($uid));
    }

    /**
     * @param array<string, mixed> $t
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function wizard(array $t, array $values, array $errors = [], ?string $error = null, int $status = 200): Response
    {
        $versions = ContainerCatalogPolicy::versions($this->policy->get((string) $t['slug']));
        return $this->render('containers/my_form', [
            't' => $t, 'values' => $values, 'errors' => $errors, 'error' => $error, 'versions' => $versions,
            'chosen' => $this->chosen ?? ['version' => '', 'domain' => '', 'ssl' => true] + self::each($t),
            'canSsl' => $this->canSsl, 'least' => self::each($t),
        ], $status);
    }

    /**
     * The least each container gets: an offered application carries the totals.
     *
     * @param array<string, mixed> $t
     * @return array{cpu_percent: int, memory_mb: int}
     */
    private static function each(array $t): array
    {
        $n = max(1, (int) $t['containers']);
        return ['cpu_percent' => intdiv((int) $t['cpu_percent'], $n), 'memory_mb' => intdiv((int) $t['memory_mb'], $n)];
    }

    public function form(Request $request, string $slug): Response
    {
        $this->canSsl = $this->features->enabledFor($this->user($request), 'ssl');
        $t = $this->containers->offered($this->userId($request))[$slug] ?? null;
        if ($t === null) {
            return $this->notFound();
        }
        $values = [];
        foreach ($t['fields'] as $f) {
            $values[$f['key']] = $f['type'] === 'password' ? Catalog::password((int) ($f['length'] ?? 24)) : (string) ($f['default'] ?? '');
        }
        return $this->wizard($t, $values);
    }

    public function deploy(Request $request, string $slug): Response
    {
        $uid = $this->userId($request);
        $t = $this->containers->offered($uid)[$slug] ?? null;
        if ($t === null) {
            return $this->notFound();
        }
        $values = [];
        foreach ($t['fields'] as $f) {
            // Ports are chosen by NimVor; a posted one is ignored.
            if ($f['type'] !== 'port') {
                $values[$f['key']] = trim($request->string('f_' . $f['key']));
            }
        }
        $this->canSsl = $this->features->enabledFor($this->user($request), 'ssl');
        $hasPage = ($t['web_port'] ?? '') !== '';
        $this->chosen = [
            'version' => $request->string('version'),
            'cpu_percent' => (int) $request->string('cpu_percent') ?: self::each($t)['cpu_percent'],
            'memory_mb' => (int) $request->string('memory_mb') ?: self::each($t)['memory_mb'],
            'domain' => $hasPage ? strtolower(trim($request->string('domain'))) : '',
            'ssl' => $this->canSsl && $request->string('ssl') === '1',
        ];
        if ($request->string('review') === '1') {
            return $this->render('containers/my_review', ['t' => $t, 'values' => $values, 'chosen' => $this->chosen, 'usage' => $this->usage($uid)]);
        }
        try {
            $id = $this->containers->deploy($uid, (array) Catalog::find($slug), $this->chosen['version'], $values, ['cpu_percent' => $this->chosen['cpu_percent'], 'memory_mb' => $this->chosen['memory_mb']], $this->chosen['domain'], $this->chosen['ssl']);
        } catch (ValidationException $e) {
            return $this->wizard($t, $values, $e->errors(), 'Some values need a change.', 422);
        } catch (UserFacingException $e) {
            return $this->wizard($t, $values, [], $e->getMessage(), 422);
        }
        return $this->redirectWithSuccess(self::PAGE . '/' . $id, 'Deploying ' . $t['title'] . '. New images can take a few minutes to download. Keep the passwords you saw: they are not shown again.');
    }

    public function show(Request $request, string $id): Response
    {
        $app = $this->containers->find($this->userId($request), $id);
        if ($app === null) {
            return $this->notFound();
        }
        $live = ['services' => [], 'log' => ''];
        $error = null;
        $stats = [];
        $range = $request->query('range') === '7d' ? '7d' : '24h';
        $lines = in_array((int) $request->query('lines'), [200, 1000, 2000], true) ? (int) $request->query('lines') : 200;
        $search = mb_substr(trim((string) $request->query('q', '')), 0, 100);
        if ($app['status'] !== 'removing') {
            try {
                $live = $this->containers->live($app, $lines);
                $stats = $this->usageHistory->live($app);
            } catch (AgentException $e) {
                // A first deployment that has not written its files yet has nothing to show.
                if ($app['status'] !== 'deploying') {
                    $error = $e->getMessage();
                }
            }
        }
        if ($search !== '') {
            $live['log'] = implode("\n", array_filter(explode("\n", $live['log']), static fn (string $l): bool => mb_stripos($l, $search) !== false));
        }
        $since = time() - ($range === '7d' ? 7 : 1) * 86400;
        $template = Catalog::find((string) $app['template']);
        return $this->render('containers/my_show', [
            'stats' => $stats, 'range' => $range, 'since' => $since, 'history' => $this->usageHistory->history((int) $app['id'], $since),
            'lines' => $lines, 'search' => $search, 'events' => $this->jobs->recentFor('compose', (string) $app['name'], 10),
            'app' => $app, 'title' => (string) ($template['title'] ?? $app['template']), 'live' => $live, 'error' => $error,
            'addresses' => $this->containers->addresses($app), 'webPort' => $this->containers->webPort($app),
            'canSsl' => $this->features->enabledFor($this->user($request), 'ssl'), 'updates' => $this->containers->updates($app),
            'least' => $this->quota->allowedApps($this->userId($request))[(string) $app['template']] ?? null,
        ]);
    }

    /** The application's recent output as a file. */
    public function logs(Request $request, string $id): Response
    {
        $app = $this->containers->find($this->userId($request), $id);
        if ($app === null) {
            return $this->notFound();
        }
        try {
            $log = $this->containers->live($app, 2000)['log'];
        } catch (AgentException $e) {
            return $this->redirectWithFailure(self::PAGE . '/' . $app['id'], $e);
        }
        return new Response($log, 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Content-Disposition' => 'attachment; filename="' . $app['name'] . '.log"']);
    }

    public function publish(Request $request, string $id): Response
    {
        $app = $this->containers->find($this->userId($request), $id);
        if ($app === null) {
            return $this->notFound();
        }
        $to = self::PAGE . '/' . $app['id'];
        $user = $this->user($request);
        $domain = trim($request->string('domain'));
        try {
            $res = $this->containers->publish($user, $app, $domain, $request->input('ssl') === '1' && $this->features->enabledFor($user, 'ssl'));
        } catch (ValidationException $e) {
            return $this->redirectWithError($to, implode(' ', $e->errors()));
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        if ($res['warning'] !== '') {
            return $this->redirectWithError($to, $res['warning']);
        }
        return $this->redirectWithSuccess($to, strtolower($domain) . ' now serves this application. Point the domain\'s DNS at this server.');
    }

    public function unpublish(Request $request, string $id, string $link): Response
    {
        $app = $this->containers->find($this->userId($request), $id);
        if ($app === null || !ctype_digit($link)) {
            return $this->notFound();
        }
        $to = self::PAGE . '/' . $app['id'];
        try {
            $domain = $this->containers->unpublish($app, (int) $link);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        return $this->redirectWithSuccess($to, $domain . ' no longer belongs to this application. The website still exists: delete it under Websites.');
    }

    public function storage(Request $request, string $id): Response
    {
        $app = $this->containers->find($this->userId($request), $id);
        if ($app === null) {
            return $this->notFound();
        }
        try {
            $storage = $this->containers->storage($app);
        } catch (AgentException $e) {
            return $this->redirectWithFailure(self::PAGE . '/' . $app['id'], $e);
        }
        return $this->render('containers/my_storage', ['app' => $app, 'storage' => $storage, 'caps' => $this->quota->storageCaps($this->userId($request))]);
    }

    public function settings(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, '', function (array $app) use ($request): string {
            $values = [];
            foreach (Catalog::editableFields((string) $app['template']) as $f) {
                $values[(string) $f['key']] = $request->string('f_' . $f['key']);
            }
            $this->containers->configure($app, $values);
            return 'The settings are being applied. The application restarts.';
        });
    }

    public function resize(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, '', function (array $app) use ($request): string {
            $this->containers->resize($app, (int) $request->string('cpu_percent'), (int) $request->string('memory_mb'));
            return 'Applying the new limits. The application restarts.';
        });
    }

    public function update(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, '', function (array $app) use ($request): string {
            $this->containers->update($app, $request->string('version'));
            return 'The update has started. A safety backup is taken first, and put back if the new version does not stay up.';
        });
    }

    public function backups(Request $request, string $id): Response
    {
        $app = $this->containers->find($this->userId($request), $id);
        if ($app === null) {
            return $this->notFound();
        }
        return $this->render('containers/my_backups', $this->backupData($request, $app));
    }

    /** The Backups tab of the application's page. */
    public function backupsPanel(Request $request, string $id): Response
    {
        $app = $this->containers->find($this->userId($request), $id);
        if ($app === null) {
            return $this->notFound();
        }
        return Response::html($this->view->render('containers/_backups', $this->backupData($request, $app) + ['embedded' => true], null));
    }

    /** The Storage tab of the application's page. */
    public function storagePanel(Request $request, string $id): Response
    {
        $app = $this->containers->find($this->userId($request), $id);
        if ($app === null) {
            return $this->notFound();
        }
        $storage = null;
        $error = null;
        try {
            $storage = $this->containers->storage($app);
        } catch (AgentException $e) {
            $error = $e->getMessage();
        }
        return Response::html($this->view->render('containers/_storage', ['storage' => $storage, 'error' => $error], null));
    }

    /**
     * @param array<string, mixed> $app
     * @return array<string, mixed>
     */
    private function backupData(Request $request, array $app): array
    {
        $list = [];
        $error = null;
        try {
            $list = $this->backups->list($app);
        } catch (AgentException $e) {
            $error = $e->getMessage();
        }
        $copying = $this->copies->destinations() !== [];
        return [
            'app' => $app, 'backups' => $list, 'error' => $error, 'caps' => $this->quota->backupCaps($this->userId($request)),
            'copying' => $copying, 'remote' => $copying && $request->query('remote') === '1' ? $this->backups->onlyRemote($app, $list) : null,
            'may' => $this->copies->policy(),
        ];
    }

    public function backup(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, '/backups', function (array $app): string {
            $this->backups->create($app);
            return 'The backup has started. The application stops while its files are copied.';
        });
    }

    public function backupSchedule(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, '/backups', function (array $app) use ($request): string {
            $this->backups->schedule($app, $request->string('every'), (int) $request->input('keep'));
            return 'The schedule was saved.';
        });
    }

    public function restore(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, '/backups', function (array $app) use ($request): string {
            if ($request->input('confirm') !== '1') {
                throw new UserFacingException('Tick the box to confirm that the current data is replaced.');
            }
            $from = (int) $request->input('storage_id');
            $this->backups->restore($app, $request->string('file'), null, $from > 0 ? $from : null);
            return 'The restore has started. A safety backup of what is there now is taken first.';
        });
    }

    public function backupCopy(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, '/backups', function (array $app) use ($request): string {
            $this->backups->push($app, $request->string('file'));
            return 'The copy is being made and checked.';
        });
    }

    public function backupDownload(Request $request, string $id): Response
    {
        $app = $this->containers->find($this->userId($request), $id);
        if ($app === null || !$this->copies->policy()['download']) {
            return $this->notFound();
        }
        return $this->sendBackup($this->backups, $app, (string) $request->query('file', ''), self::PAGE . '/' . $app['id'] . '/backups');
    }

    public function backupRemove(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, '/backups', function (array $app) use ($request): string {
            if (!$this->copies->policy()['delete']) {
                throw new UserFacingException('Your provider does not let accounts delete backups.');
            }
            $this->backups->remove($app, $request->string('file'));
            return 'The backup was deleted.';
        });
    }

    /**
     * An action on the account's own application, answered on one of its pages.
     *
     * @param callable(array<string, mixed>): string $fn returns what to say
     */
    private function onApp(Request $request, string $id, string $page, callable $fn): Response
    {
        $app = $this->containers->find($this->userId($request), $id);
        if ($app === null) {
            return $this->notFound();
        }
        $to = ($request->input('back') === 'app' && $page === '/backups' ? self::PAGE . '/' . $app['id'] . '#backups' : self::PAGE . '/' . $app['id'] . $page);
        try {
            return $this->redirectWithSuccess($to, $fn($app));
        } catch (UserFacingException | AgentException $e) {
            return $this->redirectWithFailure($to, $e);
        }
    }

    public function control(Request $request, string $id, string $verb): Response
    {
        $app = $this->containers->find($this->userId($request), $id);
        if ($app === null) {
            return $this->notFound();
        }
        $to = $request->input('back') === 'list' ? self::PAGE : self::PAGE . '/' . $app['id'];
        try {
            $this->containers->control($app, $verb);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        return $this->redirectWithSuccess($to, 'Working on it. Reload this page in a moment.');
    }

    public function remove(Request $request, string $id): Response
    {
        $app = $this->containers->find($this->userId($request), $id);
        if ($app === null) {
            return $this->notFound();
        }
        $to = self::PAGE . '/' . $app['id'];
        if (trim($request->string('confirm_name')) !== $app['name']) {
            return $this->redirectWithError($to, 'Nothing was deleted: type the application\'s name to delete it and its data.');
        }
        try {
            $this->containers->remove($app);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        return $this->redirectWithSuccess(self::PAGE, $app['name'] . ' is being deleted.');
    }
}

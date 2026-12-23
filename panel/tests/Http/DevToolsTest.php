<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

/** A website's Git checkout (status, fetch, pull, branches) and Python environment (create, install, remove). */
final class DevToolsTest extends HttpTestCase
{
    private int $php;
    private int $py;
    private int $cust;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = $this->seedUser('admin', 'admin');
        $this->cust = $this->seedUser('cust', 'customer');
        $this->seedUser('other', 'customer');
        $this->agent->succeed('sites.apply', ['changed' => []]);
        $this->agent->succeed('workers.apply', ['ok' => true]);
        $this->agent->succeed('runtime.status', ['arch' => 'x64', 'node' => [], 'python' => [['version' => '3.12.1']], 'system' => []]);
        $sites = $this->app->container->get(WebsiteService::class);
        $this->login('admin');
        $a = (array) $this->app->container->get(UserRepository::class)->find($admin);
        $this->php = $sites->create(['domain' => 'shop.test', 'kind' => 'php', 'php_version' => '8.3', 'owner_id' => (string) $this->cust], $a);
        $this->post('/websites/new', ['domain' => 'py.test', 'kind' => 'python', 'app_runtime' => 'python:3.12.1', 'app_port' => '8000', 'app_command' => 'python app.py', 'owner_id' => (string) $this->cust]);
        $this->py = (int) $this->app->container->get(Connection::class)->scalar("SELECT id FROM websites WHERE domain = 'py.test'");
        $this->agent->succeed('deploy.key', ['public_key' => 'ssh-ed25519 AAAA nimvor-deploy@shop.test']);
        $this->post('/sites/' . $this->php . '/git', ['repo' => 'git@github.com:acme/shop.git', 'branch' => 'main', 'path' => 'app']);
    }

    private function repo(array $over = []): array
    {
        return $over + [
            'branch' => 'main', 'detached' => false, 'upstream' => 'origin/main', 'ahead' => 0, 'behind' => 2, 'clean' => false,
            'changes' => [['status' => 'M', 'path' => 'index.php'], ['status' => '??', 'path' => 'notes <b>.txt']],
            'remotes' => ['origin\thttps://github.com/acme/shop.git (fetch)'],
            'branches' => [
                ['name' => 'main', 'remote' => false, 'current' => true, 'hash' => 'abc1234', 'date' => '2026-09-01T10:00:00+00:00', 'subject' => 'Fix checkout'],
                ['name' => 'origin/release', 'remote' => true, 'current' => false, 'hash' => '9999999', 'date' => '2026-08-01T10:00:00+00:00', 'subject' => 'Release <1>'],
            ],
            'log' => [['hash' => str_repeat('a', 40), 'author' => 'Ann', 'date' => '2026-09-01T10:00:00+00:00', 'subject' => 'Fix checkout']],
        ];
    }

    private function lastCallOrNull(string $action): ?array
    {
        try {
            return $this->lastCall($action);
        } catch (\Throwable) {
            return null;
        }
    }

    public function testGitPageShowsTheCheckoutAndEscapesWhatItShows(): void
    {
        $this->agent->succeed('git.status', $this->repo());
        $page = $this->request('GET', '/sites/' . $this->php . '/git')->body();
        $call = $this->lastCall('git.status');
        self::assertSame(['shop.test', 'app'], [$call['domain'], $call['path']]);
        foreach (['Checkout', 'tracking', '2 behind', 'index.php', 'notes &lt;b&gt;.txt', 'Release &lt;1&gt;', 'Switch', 'Recent commits', 'Fetch'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        self::assertStringNotContainsString('notes <b>.txt', $page);
        self::assertStringContainsString('Discard changes', $page, 'changed files: switching needs an explicit confirmation');
    }

    public function testGitPageSaysWhyTheCheckoutCannotBeReadAndStillWorks(): void
    {
        $this->agent->fail('git.status', 404, 'not_found', 'app is not a Git checkout yet. Deploy once to clone the repository.');
        $page = $this->request('GET', '/sites/' . $this->php . '/git')->body();
        self::assertStringContainsString('not a Git checkout yet', $page);
        self::assertStringContainsString('Deploy now', $page);
    }

    public function testFetchPullAndCheckoutSendOnlyWhatIsAllowed(): void
    {
        $b = '/sites/' . $this->php . '/git';
        foreach (['fetch', 'pull'] as $a) {
            $this->agent->succeed('git.' . $a, $this->repo());
            $this->post($b . '/' . $a);
            self::assertSame('app', $this->lastCall('git.' . $a)['path'], $a);
        }
        $this->agent->succeed('git.checkout', $this->repo());
        $this->post($b . '/checkout', ['branch' => 'release', 'force' => '1']);
        $c = $this->lastCall('git.checkout');
        self::assertSame(['release', true, 'app'], [$c['branch'], $c['force'], $c['path']]);
        self::assertStringContainsString('Switched to release', (string) $this->flash('success'));
        $this->post($b . '/checkout', ['branch' => 'main']);
        self::assertFalse($this->lastCall('git.checkout')['force']);
    }

    public function testAnAgentRefusalOnCheckoutIsShown(): void
    {
        $this->agent->fail('git.checkout', 409, 'conflict', 'The checkout has uncommitted changes that switching would lose.');
        $this->post('/sites/' . $this->php . '/git/checkout', ['branch' => 'release']);
        self::assertStringContainsString('uncommitted changes', (string) $this->flash('error'));
    }

    public function testAnotherCustomerCannotUseTheGitTools(): void
    {
        $this->login('other');
        $this->agent->succeed('git.fetch', $this->repo());
        $this->post('/sites/' . $this->php . '/git/fetch');
        self::assertNull($this->lastCallOrNull('git.fetch'));
    }

    public function testPythonPageOffersToCreateTheEnvironment(): void
    {
        $this->agent->succeed('pyenv.status', ['environment' => ['exists' => false, 'path' => '/x/.venv', 'packages' => [], 'requirements_files' => ['requirements.txt'], 'pyproject' => false], 'interpreters' => [['selection' => 'system', 'label' => 'The system\'s Python 3', 'managed' => false], ['selection' => 'python:3.12.1', 'label' => 'Python 3.12.1 (installed by NimVor)', 'managed' => true]]]);
        $page = $this->request('GET', '/sites/' . $this->py . '/python', query: ['project' => 'app'])->body();
        self::assertSame('app', $this->lastCall('pyenv.status')['project']);
        foreach (['Python environment', 'no virtual environment yet', 'Create the environment', 'Python 3.12.1 (installed by NimVor)'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        $this->agent->succeed('pyenv.create', ['exists' => true]);
        $this->post('/sites/' . $this->py . '/python/venv', ['project' => 'app', 'python' => 'python:3.12.1']);
        $c = $this->lastCall('pyenv.create');
        self::assertSame(['py.test', 'app', 'python:3.12.1', false], [$c['domain'], $c['project'], $c['python'], $c['recreate']]);
        $this->post('/sites/' . $this->py . '/python/venv', ['project' => 'app', 'python' => 'system']);
        self::assertSame('', $this->lastCall('pyenv.create')['python']);
    }

    public function testPythonPageListsPackagesAndInstallsAndRemoves(): void
    {
        $this->agent->succeed('pyenv.status', ['environment' => ['exists' => true, 'path' => '/x/app/.venv', 'python' => '3.12.1', 'pip' => '24.0', 'packages' => [['name' => 'flask', 'version' => '3.0.0'], ['name' => 'pip', 'version' => '24.0']], 'requirements_files' => ['requirements.txt'], 'pyproject' => false], 'interpreters' => []]);
        $page = $this->request('GET', '/sites/' . $this->py . '/python', query: ['project' => 'app'])->body();
        self::assertStringContainsString('flask', $page);
        self::assertStringContainsString('3.0.0', $page);
        self::assertStringContainsString('requirements.txt', $page);
        self::assertSame(1, substr_count($page, 'python/packages/remove'), 'pip itself is not offered for removal');

        $this->agent->succeed('pyenv.install', ['job_id' => 'cccccccccccccccc']);
        $this->post('/sites/' . $this->py . '/python/packages', ['project' => 'app', 'packages' => "requests, flask==3.0.0\n--index-url=http://evil", 'requirements' => 'requirements.txt', 'upgrade' => '1']);
        $c = $this->lastCall('pyenv.install');
        self::assertSame(['requests', 'flask==3.0.0', '--index-url=http://evil'], $c['packages'], 'the panel does not decide: the agent refuses options');
        self::assertSame(['requirements.txt', true], [$c['requirements'], $c['upgrade']]);
        self::assertSame('cccccccccccccccc', $this->flash('job'));

        $this->agent->succeed('pyenv.uninstall', ['exists' => true]);
        $this->post('/sites/' . $this->py . '/python/packages/remove', ['project' => 'app', 'package' => 'flask']);
        self::assertSame(['flask'], $this->lastCall('pyenv.uninstall')['packages']);
        $this->agent->succeed('pyenv.remove', ['removed' => true]);
        $this->post('/sites/' . $this->py . '/python/venv/remove', ['project' => 'app']);
        self::assertSame('app', $this->lastCall('pyenv.remove')['project']);
    }

    public function testTheAgentRefusalForABadPackageIsShown(): void
    {
        $this->agent->fail('pyenv.install', 422, 'invalid_params', 'packages: "--index-url=http://evil" is not a package name with an optional version.');
        $this->post('/sites/' . $this->py . '/python/packages', ['project' => 'app', 'packages' => '--index-url=http://evil']);
        self::assertStringContainsString('not a package name', (string) $this->flash('error'));
    }

    public function testAnotherCustomerCannotUseThePythonTools(): void
    {
        $this->login('other');
        $this->agent->succeed('pyenv.create', ['exists' => true]);
        $this->post('/sites/' . $this->py . '/python/venv', ['project' => 'app']);
        self::assertNull($this->lastCallOrNull('pyenv.create'));
    }
}

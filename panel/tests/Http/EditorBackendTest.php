<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;
use NimVor\Services\EditorPreferences;
use NimVor\Services\SettingsService;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

/** The code editor's backend: what the panel passes to the agent (and never lets the browser decide), isolation, settings. */
final class EditorBackendTest extends HttpTestCase
{
    private int $siteId;
    private int $otherId;
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = $this->seedUser('admin', 'admin');
        $cust = $this->seedUser('cust', 'customer');
        $this->seedUser('other', 'customer');
        $svc = $this->app->container->get(WebsiteService::class);
        $users = $this->app->container->get(UserRepository::class);
        $this->siteId = $svc->create(['domain' => 'shop.test', 'kind' => 'php', 'php_version' => '8.3'], (array) $users->find($admin));
        $this->otherId = $svc->create(['domain' => 'blog.test', 'kind' => 'php', 'php_version' => '8.3'], (array) $users->find($admin));
        $this->db = $this->app->container->get(Connection::class);
        $this->db->run('UPDATE websites SET owner_id = ? WHERE id = ?', [$cust, $this->siteId]);
        $this->login('cust');
    }

    private function api(int $site): string
    {
        return '/sites/' . $site . '/files/api';
    }

    public function testRetentionAndThePhpVersionComeFromThePanelNotTheBrowser(): void
    {
        $this->agent->succeed('files.write', ['path' => 'public_html/a.php', 'size' => 1, 'mtime' => '2026-01-01T00:00:00Z']);
        $this->post($this->api($this->siteId), ['op' => 'write', 'path' => 'public_html/a.php', 'content' => 'x', 'history_keep' => '9999', 'history_days' => '9999', 'domain' => 'blog.test']);
        $call = $this->lastCall('files.write');
        self::assertSame([10, 7, 'shop.test'], [$call['history_keep'], $call['history_days'], $call['domain']]);
        $this->app->container->get(SettingsService::class)->update(['editor_history_keep' => '25'], null);
        $this->post($this->api($this->siteId), ['op' => 'write', 'path' => 'public_html/a.php', 'content' => 'y']);
        self::assertSame(25, $this->lastCall('files.write')['history_keep']);

        $this->agent->succeed('files.lint', ['ok' => true, 'php_version' => '8.3.6', 'binary' => 'php8.3', 'issues' => []]);
        $this->post($this->api($this->siteId), ['op' => 'lint', 'content' => '<?php echo 1;', 'php_version' => '5.6']);
        self::assertSame('8.3', $this->lastCall('files.lint')['php_version'], 'the website\'s own PHP version, whatever the browser sends');
    }

    public function testLintNeedsAPhpWebsite(): void
    {
        $this->db->run("UPDATE websites SET kind = 'static', php_version = '' WHERE id = ?", [$this->siteId]);
        $res = $this->post($this->api($this->siteId), ['op' => 'lint', 'content' => '<?php']);
        self::assertSame(422, $res->status());
    }

    public function testSearchAndReplacePassOnlyTheirOwnFieldsAndReplaceIsAuditedOnlyWhenApplied(): void
    {
        $this->agent->succeed('files.grep', ['files' => [], 'total' => 0, 'visited' => 3, 'truncated' => false]);
        $this->post($this->api($this->siteId), ['op' => 'grep', 'path' => 'public_html', 'query' => 'foo', 'regex' => true, 'include' => ['.php'], 'exclude' => ['vendor'], 'evil' => 'x']);
        $call = $this->lastCall('files.grep');
        self::assertSame(['public_html', 'foo', true, ['.php'], ['vendor']], [$call['path'], $call['query'], $call['regex'], $call['include'], $call['exclude']]);
        self::assertArrayNotHasKey('evil', $call);

        $this->agent->succeed('files.replace', ['files' => [['path' => 'public_html/a.php', 'count' => 2, 'matches' => []]], 'total' => 2]);
        $this->post($this->api($this->siteId), ['op' => 'replace', 'path' => 'public_html', 'query' => 'foo', 'replacement' => 'bar']);
        self::assertSame(0, (int) $this->db->scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'files.replace'"), 'a preview changes nothing');
        $this->post($this->api($this->siteId), ['op' => 'replace', 'path' => 'public_html', 'query' => 'foo', 'replacement' => 'bar', 'apply' => true, 'selected' => ['public_html/a.php']]);
        self::assertSame(1, (int) $this->db->scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'files.replace'"));
        self::assertSame(['public_html/a.php'], $this->lastCall('files.replace')['selected']);
    }

    public function testACustomerCannotReachAnotherCustomersFilesOrHistory(): void
    {
        foreach (['list', 'read', 'history_list', 'history_read', 'history_restore', 'grep', 'replace', 'lint', 'write'] as $op) {
            $res = $this->post($this->api($this->otherId), ['op' => $op, 'path' => 'public_html/index.php', 'query' => 'x', 'id' => '1234567890', 'content' => '<?php']);
            self::assertSame(404, $res->status(), $op);
        }
        self::assertSame(404, $this->request('GET', '/sites/' . $this->otherId . '/files/php-info')->status());
        self::assertSame(404, $this->request('GET', '/sites/' . $this->otherId . '/files/edit', query: ['path' => 'public_html/index.php'])->status());
    }

    public function testPhpInfoReportsTheVersionThatChecksSyntax(): void
    {
        $this->agent->succeed('php.extensions', [['name' => 'mbstring', 'enabled' => true, 'installed' => true], ['name' => 'intl', 'enabled' => false, 'installed' => true]]);
        $d = json_decode($this->request('GET', '/sites/' . $this->siteId . '/files/php-info')->body(), true)['data'];
        self::assertSame(['8.3', 'php8.3', ['mbstring']], [$d['version'], $d['binary'], $d['extensions']]);
    }

    public function testEditorSettingsAreCheckedAndKeptPerUser(): void
    {
        $res = $this->post('/files/editor-prefs', ['prefs' => ['font_size' => '99', 'tab_size' => 2, 'theme' => 'neon', 'minimap' => '1', 'php_validate' => 'off', 'junk' => 'x']]);
        $d = json_decode($res->body(), true)['data'];
        self::assertSame([28, 2, 'auto', true, 'off'], [$d['font_size'], $d['tab_size'], $d['theme'], $d['minimap'], $d['php_validate']]);
        self::assertArrayNotHasKey('junk', $d);
        self::assertStringContainsString('data-prefs', $this->request('GET', '/sites/' . $this->siteId . '/files/edit', query: ['path' => 'public_html/index.php'])->body());
        $this->switchUser('other');
        $cust = $this->app->container->get(UserRepository::class);
        self::assertSame(EditorPreferences::DEFAULTS, $cust->editorPreferences((int) $this->db->scalar("SELECT id FROM users WHERE username = 'other'")), 'another user keeps the defaults');
        self::assertSame(400, $this->post('/files/editor-prefs', [])->status());
    }

    private function switchUser(string $who): void
    {
        $this->session = new \NimVor\Http\Session\ArraySession();
        $this->app = $this->makeApp();
        $this->login($who);
    }

    public function testPreferencesNormalizeWhatTheBrowserSends(): void
    {
        $p = EditorPreferences::normalize(['font_size' => 2, 'tab_size' => '4', 'insert_spaces' => 'false', 'font_family' => 'comic', 'word_wrap' => 1]);
        self::assertSame([10, 4, false, 'mono', true], [$p['font_size'], $p['tab_size'], $p['insert_spaces'], $p['font_family'], $p['word_wrap']]);
        self::assertSame(EditorPreferences::DEFAULTS, EditorPreferences::normalize('nonsense'));
        self::assertSame(EditorPreferences::DEFAULTS, EditorPreferences::fromJson(''));
    }
}

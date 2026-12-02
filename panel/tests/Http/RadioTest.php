<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;
use NimVor\Services\RadioService;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

final class RadioTest extends HttpTestCase
{
    private const MINE = 'ic-0a1b2c3d';
    private const THEIRS = 'ic-99887766';
    private const TOKEN = '0123456789abcdef';
    private const OTHER_TOKEN = 'fedcba9876543210';

    private string $myAccount = '';
    private string $otherAccount = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $cust = $this->seedUser('cust', 'customer');
        $other = $this->seedUser('other', 'customer');
        $users = $this->app->container->get(UserRepository::class);
        $sites = $this->app->container->get(WebsiteService::class);
        $a = $sites->create(['domain' => 'mine.test', 'kind' => 'static'], (array) $users->find($cust));
        $b = $sites->create(['domain' => 'theirs.test', 'kind' => 'static'], (array) $users->find($other));
        $db = $this->app->container->get(Connection::class);
        $this->myAccount = (string) $db->scalar('SELECT system_user FROM websites WHERE id = ?', [$a]);
        $this->otherAccount = (string) $db->scalar('SELECT system_user FROM websites WHERE id = ?', [$b]);
        $this->agent->succeed('streams.status', [
            'icecast_installed' => true, 'shoutcast_installed' => false, 'port_first' => 8100, 'port_last' => 8998, 'max_per_account' => 2, 'hostname' => 'srv.test', 'proxy_ready' => true,
            'streams' => [
                ['id' => self::MINE, 'kind' => 'icecast', 'user' => $this->myAccount, 'name' => 'My Radio', 'port' => 8100, 'ports' => '8100', 'max_listeners' => 500, 'mount' => '/live', 'format' => 'mp3', 'bitrate_kbps' => 128, 'token' => self::TOKEN, 'active' => true],
                ['id' => self::THEIRS, 'kind' => 'icecast', 'user' => $this->otherAccount, 'name' => 'Their Radio', 'port' => 8102, 'ports' => '8102', 'max_listeners' => 50, 'mount' => '/live', 'format' => 'aac', 'bitrate_kbps' => 64, 'token' => self::OTHER_TOKEN, 'active' => true],
            ],
        ]);
        $this->agent->succeed('streams.stats', ['stats' => [
            ['id' => self::MINE, 'reachable' => true, 'online' => true, 'listeners' => 124, 'peak_listeners' => 200, 'bitrate_kbps' => 128, 'bytes_sent' => 5000, 'known' => ['online', 'listeners', 'peak_listeners', 'bitrate', 'bytes_sent']],
            ['id' => self::THEIRS, 'reachable' => true, 'online' => false, 'listeners' => 0, 'peak_listeners' => 0, 'bitrate_kbps' => 0, 'bytes_sent' => 0, 'known' => ['online']],
        ]]);
        $this->agent->succeed('streams.control', ['ok' => true]);
        $this->agent->succeed('streams.update', ['ok' => true]);
        $this->agent->succeed('streams.logs', ['id' => self::MINE, 'lines' => ['[err] LOGLINE-one started', '[err] LOGLINE-two source attached']]);
        $this->agent->succeed('streams.secrets', ['id' => self::MINE, 'source_password' => 'src-pw-secret', 'admin_password' => 'adm-pw-secret']);
    }

    private function svc(): RadioService
    {
        return $this->app->container->get(RadioService::class);
    }

    public function testCustomerSeesOnlyTheirOwnStreams(): void
    {
        $this->login('cust');
        $list = $this->request('GET', '/radio-services')->body();
        self::assertStringContainsString('My Radio', $list);
        self::assertStringNotContainsString('Their Radio', $list);
        self::assertSame(200, $this->request('GET', '/radio-services/' . self::MINE)->status());
        self::assertSame(404, $this->request('GET', '/radio-services/' . self::THEIRS)->status());
        self::assertSame(404, $this->request('GET', '/radio-services/not-an-id')->status());
        // The administrators' server page is not for them.
        self::assertNotSame(200, $this->request('GET', '/streaming')->status());
    }

    public function testDetailShowsRealFiguresAndNeverPasswords(): void
    {
        $this->login('cust');
        $page = $this->request('GET', '/radio-services/' . self::MINE)->body();
        foreach (['124', 'of 500 allowed', '128 kbps', 'http://localhost/radio/' . self::TOKEN, '/player/' . self::TOKEN, 'data-nim-copy="#rs-stream"', 'rs-embed', 'Show the source password'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        foreach (['src-pw-secret', 'adm-pw-secret', $this->myAccount . '/', '/var/lib', '/etc/nimvor'] as $never) {
            self::assertStringNotContainsString($never, $page, $never);
        }
    }

    public function testFiguresTheServerDoesNotReportAreUnavailable(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/radio-services/' . self::THEIRS)->body();
        // Their stream reports no traffic counter: nothing is invented.
        self::assertStringContainsString('Unavailable', $page);
        self::assertSame(0, $this->svc()->figures(self::THEIRS)['month_bytes'] ?? 0);
        self::assertNull($this->svc()->figures(self::THEIRS)['live_bitrate']);
    }

    public function testCustomerControlsOnlyTheirOwnStream(): void
    {
        $this->login('cust');
        $this->post('/radio-services/' . self::MINE . '/control', ['action' => 'restart']);
        self::assertSame(['id' => self::MINE, 'action' => 'restart'], $this->lastCall('streams.control'));
        $this->post('/radio-services/' . self::MINE . '/control', ['action' => 'rm -rf']);
        self::assertSame(1, $this->calls('streams.control'));
        self::assertSame(404, $this->post('/radio-services/' . self::THEIRS . '/control', ['action' => 'stop'])->status());
        self::assertSame(1, $this->calls('streams.control'));
    }

    public function testCustomerMayOnlyChangeTheAllowedSettings(): void
    {
        $this->login('cust');
        $this->post('/radio-services/' . self::MINE . '/settings', ['name' => 'Renamed', 'format' => 'aac', 'bitrate_kbps' => '96', 'max_listeners' => '9999', 'mount' => '/x', 'port' => '1']);
        self::assertSame(['id' => self::MINE, 'name' => 'Renamed', 'format' => 'aac', 'bitrate_kbps' => 96], $this->lastCall('streams.update'));
        foreach ([['name' => '<b>x', 'format' => 'mp3', 'bitrate_kbps' => '96'], ['name' => 'ok', 'format' => 'wav', 'bitrate_kbps' => '96'], ['name' => 'ok', 'format' => 'mp3', 'bitrate_kbps' => '9999']] as $bad) {
            $this->post('/radio-services/' . self::MINE . '/settings', $bad);
            self::assertNotEmpty($this->flash('errors'));
        }
        self::assertSame(1, $this->calls('streams.update'));
        self::assertSame(404, $this->post('/radio-services/' . self::THEIRS . '/settings', ['name' => 'Taken', 'format' => 'mp3', 'bitrate_kbps' => '0'])->status());
        // Server-level settings are the administrator's.
        $this->post('/streaming/' . self::MINE . '/update', ['max_listeners' => '9999', 'back' => 'detail']);
        self::assertSame(1, $this->calls('streams.update'));
    }

    public function testCustomerGetsOnlyTheSourcePasswordAndAdminsBoth(): void
    {
        $this->login('cust');
        $page = $this->post('/radio-services/' . self::MINE . '/secrets')->body();
        self::assertStringContainsString('src-pw-secret', $page);
        self::assertStringNotContainsString('adm-pw-secret', $page);
        self::assertSame(404, $this->post('/radio-services/' . self::THEIRS . '/secrets')->status());
        self::assertSame(1, $this->calls('streams.secrets'));
        self::assertStringNotContainsString('src-pw-secret', $this->request('GET', '/radio-services/' . self::MINE)->body(), 'nothing is kept');
    }

    public function testAdministratorsSeeEveryStreamAndTheDashboard(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/streaming')->body();
        foreach (['My Radio', 'Their Radio', 'Radio services', 'Listeners now', 'Traffic this month', 'Broadcasting now', 'All servers', 'All accounts'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        // Filters: by account, by status, by search.
        $only = $this->request('GET', '/streaming', [], [], '', ['account' => $this->otherAccount])->body();
        self::assertStringContainsString('Their Radio', $only);
        self::assertStringNotContainsString('My Radio', $only);
        $onAir = $this->request('GET', '/streaming', [], [], '', ['state' => 'online'])->body();
        self::assertStringContainsString('My Radio', $onAir);
        self::assertStringNotContainsString('Their Radio', $onAir);
        self::assertStringContainsString('No stream matches', $this->request('GET', '/streaming', [], [], '', ['q' => 'zzz-nothing'])->body());
    }

    public function testPlayerSettingsAreCheckedAndTheEmbedCodeIsEscaped(): void
    {
        $this->login('cust');
        $this->post('/radio-services/' . self::MINE . '/player', ['title' => 'My "Best" <b>Show</b> & more', 'theme' => 'light', 'width' => '640', 'height' => '999999', 'show_name' => '1', 'show_volume' => '1']);
        $s = $this->svc()->settings(self::MINE);
        self::assertSame(['light', '640', 120, true, false, false, true], [$s['theme'], $s['width'], $s['height'], $s['show_name'], $s['show_listeners'], $s['show_bitrate'], $s['show_volume']]);
        self::assertStringNotContainsString('<', $s['title']);
        self::assertStringNotContainsString('"', $s['title']);
        $embed = $this->svc()->embed('https://panel.test', ['token' => self::TOKEN, 'name' => 'My Radio'], ['title' => 'A "quoted" <title>', 'width' => '100%', 'height' => 150]);
        self::assertStringContainsString('src="https://panel.test/player/' . self::TOKEN . '"', $embed);
        self::assertStringContainsString('width="100%"', $embed);
        self::assertStringContainsString('height="150"', $embed);
        self::assertStringContainsString('title="A &quot;quoted&quot; &lt;title&gt;"', $embed);
        self::assertStringContainsString('allow="autoplay"', $embed);
        self::assertStringNotContainsString('<title>', $embed);
        self::assertSame(404, $this->post('/radio-services/' . self::THEIRS . '/player', ['theme' => 'light'])->status());
        // Width and height outside the limits fall back.
        $n = $this->svc()->normalize(['width' => '5', 'height' => '10', 'theme' => 'neon']);
        self::assertSame(['100%', 120, 'dark'], [$n['width'], $n['height'], $n['theme']]);
    }

    public function testThePublicPlayerNeedsNoSignInAndExposesOnlyPublicThings(): void
    {
        // No login at all.
        $res = $this->request('GET', '/player/' . self::TOKEN);
        self::assertSame(200, $res->status());
        $body = $res->body();
        foreach (['My Radio', 'On air', 'data-radio-player', 'data-stream="/radio/' . self::TOKEN . '"', 'radio-player.js', '124 listening', '128 kbps'] as $want) {
            self::assertStringContainsString($want, $body, $want);
        }
        foreach ([$this->myAccount, 'src-pw-secret', 'adm-pw-secret', '/var/lib', '8100', 'autoplay'] as $never) {
            self::assertStringNotContainsString($never, $body, $never);
        }
        // Embeddable by any website; nothing else is allowed in it.
        self::assertStringContainsString('frame-ancestors *', (string) $res->header('Content-Security-Policy'));
        self::assertNull($res->header('X-Frame-Options'));
        self::assertStringContainsString("script-src 'self'", (string) $res->header('Content-Security-Policy'));
        self::assertStringNotContainsString('<script>', $body);
        // The rest of the panel still refuses to be framed.
        self::assertSame('DENY', $this->request('GET', '/login')->header('X-Frame-Options'));
        // Unknown and malformed tokens.
        self::assertSame(404, $this->request('GET', '/player/' . str_repeat('0', 16))->status());
        self::assertSame(404, $this->request('GET', '/player/../../etc')->status());
        self::assertSame(404, $this->request('GET', '/player/short')->status());
    }

    public function testThePublicPlayerHonoursItsOwnersChoices(): void
    {
        $this->login('cust');
        $this->post('/radio-services/' . self::MINE . '/player', ['title' => 'Night Show', 'theme' => 'light', 'show_name' => '1']);
        $this->session = new \NimVor\Http\Session\ArraySession();
        $this->app = $this->makeApp();
        $body = $this->request('GET', '/player/' . self::TOKEN)->body();
        self::assertStringContainsString('Night Show', $body);
        self::assertStringContainsString('radio-light', $body);
        self::assertStringNotContainsString('data-radio-listeners', $body);
        self::assertStringNotContainsString('data-radio-bitrate', $body);
        self::assertStringNotContainsString('data-radio-volume', $body);
        $status = json_decode($this->request('GET', '/player/' . self::TOKEN . '/status.json')->body(), true);
        self::assertNull($status['listeners'], 'the owner hid the listener count');
        self::assertNull($status['bitrate']);
    }

    public function testThePublicStatusIsLimitedAndAsksTheServerRarely(): void
    {
        $res = $this->request('GET', '/player/' . self::TOKEN . '/status.json');
        self::assertSame(200, $res->status());
        $doc = json_decode($res->body(), true);
        self::assertSame(['online', 'listeners', 'bitrate', 'name'], array_keys($doc));
        self::assertTrue($doc['online']);
        for ($i = 0; $i < 40; $i++) {
            $res = $this->request('GET', '/player/' . self::TOKEN . '/status.json');
        }
        self::assertSame(429, $res->status());
        self::assertSame('30', $res->header('Retry-After'));
        // Dozens of viewers cost the streaming server one question.
        self::assertSame(1, $this->calls('streams.stats'));
        // Another client is not affected.
        $this->remoteIp = '198.51.100.7';
        self::assertSame(200, $this->request('GET', '/player/' . self::TOKEN . '/status.json')->status());
    }

    public function testTrafficIsTheMovementOfTheCounterAndSurvivesAReconnect(): void
    {
        $svc = $this->svc();
        $known = ['online', 'listeners', 'bytes_sent'];
        $at = static fn (int $bytes, int $listeners = 5): array => [['id' => self::MINE, 'reachable' => true, 'online' => true, 'listeners' => $listeners, 'peak_listeners' => 0, 'bitrate_kbps' => 0, 'bytes_sent' => $bytes, 'known' => $known]];
        $now = time();
        $svc->record($at(1000), $now - 900);   // the first sample has nothing to compare with
        $svc->record($at(4000), $now - 600);   // +3000
        $svc->record($at(9000), $now - 300);   // +5000
        $svc->record($at(700), $now - 100);    // the broadcaster reconnected: counted from zero, +700
        self::assertSame(8700, $svc->figures(self::MINE)['month_bytes'] ?? null);
        // A stream that does not report traffic has no figure, not a zero.
        $svc->record([['id' => self::THEIRS, 'reachable' => true, 'online' => false, 'known' => ['online']]], $now);
        self::assertNull($svc->figures(self::THEIRS)['month_bytes']);
        self::assertNull($svc->figures(self::THEIRS)['listeners']);
        // History: hourly averages of what was recorded.
        self::assertNotEmpty($svc->history(self::MINE));
        // Samples of something that is not a stream are ignored.
        $svc->record([['id' => '../x', 'known' => []]], $now);
        self::assertSame(8700, $svc->figures(self::MINE)['month_bytes']);
    }

    public function testTheStreamingServersAreAskedOncePerIntervalNotPerPage(): void
    {
        $this->login('cust');
        $this->request('GET', '/radio-services');
        $this->request('GET', '/radio-services');
        $this->request('GET', '/radio-services');
        self::assertSame(1, $this->calls('streams.stats'));
    }

    public function testTheLogIsOnlyLoadedOnRequest(): void
    {
        $this->login('cust');
        self::assertStringNotContainsString('LOGLINE', $this->request('GET', '/radio-services/' . self::MINE)->body());
        self::assertSame(0, $this->calls('streams.logs'));
        $page = $this->request('GET', '/radio-services/' . self::MINE, [], [], '', ['logs' => '1'])->body();
        self::assertStringContainsString('LOGLINE-two source attached', $page);
        self::assertSame(['id' => self::MINE, 'lines' => 100], $this->lastCall('streams.logs'));
    }

    public function testDeletingAStreamForgetsItsSettingsAndSamples(): void
    {
        $this->login('admin');
        $this->agent->succeed('streams.remove', ['removed' => self::MINE, 'ports' => '8100']);
        $this->svc()->saveSettings(self::MINE, ['title' => 'x']);
        $this->svc()->record([['id' => self::MINE, 'reachable' => true, 'online' => true, 'listeners' => 1, 'known' => ['listeners']]]);
        $this->post('/streaming/' . self::MINE . '/delete');
        $db = $this->app->container->get(Connection::class);
        self::assertSame(0, (int) $db->scalar('SELECT COUNT(*) FROM radio_settings WHERE stream_id = ?', [self::MINE]));
        self::assertSame(0, (int) $db->scalar('SELECT COUNT(*) FROM radio_samples WHERE stream_id = ?', [self::MINE]));
    }
}

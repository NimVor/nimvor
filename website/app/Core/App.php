<?php

declare(strict_types=1);

namespace NimVorSite\Core;

use NimVorSite\Cache\Cache;
use NimVorSite\Cache\CacheFactory;
use NimVorSite\Http\AccountController;
use NimVorSite\Http\TicketController;
use NimVorSite\Http\AdminController;
use NimVorSite\Http\AuthController;
use NimVorSite\Http\PageController;
use NimVorSite\Http\ApiController;
use NimVorSite\Http\ApiDocsController;
use NimVorSite\Http\TelemetryController;
use NimVorSite\Http\DocsController;
use NimVorSite\Repositories\BuildRequests;
use NimVorSite\Repositories\Docs;
use NimVorSite\Repositories\Installs;
use NimVorSite\Repositories\Tickets;
use NimVorSite\Repositories\Posts;
use NimVorSite\Repositories\Sponsors;
use NimVorSite\Repositories\Telemetry;
use NimVorSite\Services\BlogImporter;
use NimVorSite\Repositories\Videos;
use NimVorSite\Services\VideoStore;
use NimVorSite\Repositories\State;
use NimVorSite\Repositories\Users;
use NimVorSite\Repositories\Visits;
use NimVorSite\Services\Auth;
use NimVorSite\Services\Captcha;
use NimVorSite\Services\CurlHttp;
use NimVorSite\Services\ApiSpec;
use NimVorSite\Services\DocsService;
use NimVorSite\Services\GitHub;
use NimVorSite\Services\Http;
use NimVorSite\Services\NullMailer;
use NimVorSite\Services\PhpMailer;
use NimVorSite\Services\Problems;
use NimVorSite\Services\Releases;
use NimVorSite\Services\RateLimiter;
use NimVorSite\Services\Reports;
use NimVorSite\Services\Patreon;
use NimVorSite\Services\SponsorSync;
use NimVorSite\Services\Stats;
use NimVorSite\Services\TelemetryService;
use NimVorSite\Services\TicketService;

final class App
{
    public readonly Users $users;
    public readonly Posts $posts;
    public readonly Tickets $tickets;
    public readonly TicketService $ticketService;
    public readonly BuildRequests $requests;
    public readonly Sponsors $sponsors;
    public readonly \NimVorSite\Repositories\Reviews $reviews;
    public readonly BlogImporter $blogImporter;
    public readonly Videos $videos;
    public readonly VideoStore $videoStore;
    public readonly Visits $visits;
    public readonly RateLimiter $limiter;
    public readonly Reports $reports;
    public readonly State $state;
    public readonly Docs $docs;
    public readonly Installs $installs;
    public readonly GitHub $github;
    public readonly DocsService $docsService;
    public readonly \NimVorSite\Services\Catalog $catalog;
    public readonly \NimVorSite\Services\Guides $guides;
    public readonly \NimVorSite\Services\Qa $qa;
    public readonly \NimVorSite\Repositories\QaFeedback $qaFeedback;
    public readonly ApiSpec $apiSpec;
    public readonly Problems $problems;
    public readonly Releases $releases;
    public readonly SponsorSync $sponsorSync;
    public readonly Patreon $patreon;
    public readonly Stats $stats;
    public readonly Captcha $captcha;
    public readonly Telemetry $telemetry;
    public readonly TelemetryService $telemetryService;
    /** Work to do after the answer has been sent (a documentation refresh). */
    private array $afterResponse = [];
    private readonly Router $router;

    /** @param array<string, mixed> $config */
    public function __construct(public readonly array $config, public readonly Db $db, public readonly Cache $cache, private readonly string $root, ?Http $http = null)
    {
        $this->users = new Users($db);
        $this->posts = new Posts($db);
        $this->tickets = new Tickets($db);
        $mail = (array) ($config['mail'] ?? []);
        $from = (string) ($mail['from'] ?? '');
        $mailer = $from === '' ? new NullMailer() : new PhpMailer($from, (string) ($mail['name'] ?? 'NimVor'));
        $notify = array_values(array_filter(array_map('trim', explode(',', (string) ($mail['notify'] ?? ''))), static fn (string $a): bool => filter_var($a, FILTER_VALIDATE_EMAIL) !== false));
        $this->ticketService = new TicketService($this->tickets, $mailer, (string) ($config['url'] ?? ''), $notify);
        $this->state = new State($db);
        $this->blogImporter = new BlogImporter($this->posts, $root . '/content/blog', ($config['blog_autoload'] ?? true) === false ? null : $this->state);
        $this->requests = new BuildRequests($db);
        $this->sponsors = new Sponsors($db);
        $this->reviews = new \NimVorSite\Repositories\Reviews($db);
        $this->videos = new Videos($db);
        $vcfg = (array) ($config['videos'] ?? []);
        $this->videoStore = new VideoStore((string) ($vcfg['dir'] ?? $root . '/storage/videos'), (int) ($vcfg['max_mb'] ?? 500) * 1048576, $vcfg['move'] ?? null);
        $this->visits = new Visits($db);
        $this->limiter = new RateLimiter($cache);
        $this->reports = new Reports($db, $cache, $this->visits);
        $this->docs = new Docs($db);
        $this->installs = new Installs($db);
        $gh = (array) ($config['github'] ?? []);
        $ghConfig = ['repo' => (string) ($gh['repo'] ?? 'NimVor/nimvor'), 'branch' => (string) ($gh['branch'] ?? 'main'), 'token' => (string) ($gh['token'] ?? '')];
        $this->github = new GitHub($http ?? new CurlHttp(), $ghConfig);
        $this->catalog = new \NimVorSite\Services\Catalog($root . '');
        $this->guides = new \NimVorSite\Services\Guides($this->catalog, $cache, $root . '/content/guides');
        $db->healWith($root . '/database/migrations');
        $this->qaFeedback = new \NimVorSite\Repositories\QaFeedback($db, $root . '/database/migrations');
        $this->qa = new \NimVorSite\Services\Qa($cache, $root . '/content/qa');
        $this->docsService = new DocsService($this->docs, $this->state, $this->github, $ghConfig['branch']);
        $this->apiSpec = new ApiSpec($this->state, $this->github);
        $this->problems = new Problems($this->github, $cache);
        $this->releases = new Releases($this->github, $cache);
        $pt = (array) ($config['patreon'] ?? []);
        $this->patreon = new Patreon($http ?? new CurlHttp(), ['access_token' => (string) ($pt['access_token'] ?? ''), 'campaign_id' => (string) ($pt['campaign_id'] ?? '')]);
        $this->sponsorSync = new SponsorSync($this->github, $this->sponsors, $cache, (string) ($gh['sponsorable'] ?? 'NimVor'), $this->patreon);
        $this->captcha = new Captcha($this->state, $cache, $http ?? new CurlHttp(), (array) ($config['captcha'] ?? []));
        $this->telemetry = new Telemetry($db);
        $this->stats = new Stats($this->installs, $this->telemetry, $cache);
        $this->telemetryService = new TelemetryService($this->telemetry, $this->limiter, fn () => $cache->delete('stats:public:v2'));
        $this->router = new Router();
        $this->routes();
    }

    /** @param array<string, mixed> $config */
    public static function boot(array $config, string $root, ?Http $http = null): self
    {
        return new self($config, new Db($config['db']), CacheFactory::make($config['cache']), $root, $http);
    }

    /** @param callable(): void $job */
    public function after(callable $job): void
    {
        $this->afterResponse[] = $job;
    }

    /** Runs what was queued with after(); the front controller calls it once the answer is out. */
    public function finish(): void
    {
        foreach ($this->afterResponse as $job) {
            try {
                $job();
            } catch (\Throwable $e) {
                error_log('nimvor-site background: ' . $e->getMessage());
            }
        }
        $this->afterResponse = [];
    }

    /**
     * Which sponsors the public page shows (all on by default) and the Patreon page address, kept in the site's state.
     *
     * @return array{github: bool, patreon: bool, manual: bool, patreon_url: string}
     */
    public function sponsorDisplay(): array
    {
        $on = fn (string $k): bool => ($this->state->get('sponsors:show_' . $k) ?? '1') === '1';
        return ['github' => $on('github'), 'patreon' => $on('patreon'), 'manual' => $on('manual'), 'patreon_url' => (string) ($this->state->get('sponsors:patreon_url') ?? '')];
    }

    /** The social profiles an administrator can set (key => label), shown as icons in the footer. */
    public const SOCIAL = ['youtube' => 'YouTube', 'facebook' => 'Facebook', 'x' => 'X', 'reddit' => 'Reddit'];
    public const TRUSTPILOT_DEFAULT = 'https://www.trustpilot.com/review/nimvor.com';

    /**
     * The links the footer shows, from Admin → Settings: the social profiles that have an address, and where to
     * review NimVor on Trustpilot. Cached for five minutes; saving the settings clears it.
     *
     * @return array{social: array<string, string>, trustpilot: string}
     */
    public function siteLinks(): array
    {
        $links = $this->cache->get('site:links');
        if (!is_array($links)) {
            $social = [];
            foreach (array_keys(self::SOCIAL) as $k) {
                $url = (string) ($this->state->get('site:social_' . $k) ?? '');
                if ($url !== '') {
                    $social[$k] = $url;
                }
            }
            $tp = (string) ($this->state->get('site:trustpilot') ?? '');
            $links = ['social' => $social, 'trustpilot' => $tp !== '' ? $tp : self::TRUSTPILOT_DEFAULT];
            $this->cache->set('site:links', $links, 300);
        }
        return $links;
    }

    public function root(): string
    {
        return $this->root;
    }

    private function routes(): void
    {
        $r = $this->router;
        $p = new PageController($this);
        $a = new AuthController($this);
        $c = new AccountController($this);
        $m = new AdminController($this);
        $t = new TicketController($this);
        $d = new DocsController($this);
        $api = new ApiController($this);
        $apid = new ApiDocsController($this);
        $tel = new TelemetryController($this);

        $r->add('GET', '/', [$p, 'home']);
        $r->add('GET', '/features', [$p, 'features']);
        $r->add('GET', '/features/{slug}', [$p, 'feature']);
        $r->add('GET', '/services', [$p, 'services']);
        $r->add('GET', '/services/{slug}', [$p, 'service']);
        $r->add('GET', '/credits', [$p, 'credits']);
        $r->add('GET', '/get-started', [$p, 'getStarted']);
        $r->add('GET', '/install', [$p, 'installScript']);
        $r->add('GET', '/apps', [$p, 'apps']);
        $r->add('GET', '/apps/{slug}', [$p, 'app']);
        $r->add('GET', '/addons', [$p, 'addons']);
        $r->add('GET', '/addons/{slug}', [$p, 'addon']);
        $r->add('GET', '/resources', [$p, 'resources']);
        $r->add('GET', '/resources/documentation', [$p, 'documentation']);
        $r->add('GET', '/resources/blog', [$p, 'blog']);
        $r->add('GET', '/resources/blog/{slug}', [$p, 'post']);
        $r->add('GET', '/resources/community', [$p, 'community']);
        $r->add('GET', '/resources/build-services', [$p, 'buildServices']);
        $r->add('POST', '/resources/build-services', [$p, 'buildServicesSubmit']);
        $r->add('GET', '/resources/sponsors', [$p, 'sponsors']);
        $r->add('GET', '/resources/videos', [$p, 'videos']);
        $r->add('GET', '/resources/videos/{slug}', [$p, 'video']);
        $r->add('GET', '/media/videos/{file}', [$p, 'videoFile']);
        $r->add('GET', '/resources/releases', [$p, 'releases']);
        $r->add('GET', '/resources/releases/{version}', [$p, 'release']);
        $r->add('GET', '/resources/problems', [$p, 'problems']);
        $r->add('GET', '/resources/stats', [$p, 'stats']);
        $r->add('GET', '/api-reference', [$apid, 'overview']);
        $r->add('GET', '/api-reference/search', [$apid, 'search']);
        $r->add('GET', '/api-reference/{tag}', [$apid, 'tag']);
        $r->add('GET', '/docs', [$d, 'show']);
        $r->add('GET', '/docs/search', [$d, 'search']);
        $r->add('GET', '/docs/{a}', [$d, 'show']);
        $r->add('GET', '/docs/{a}/{b}', [$d, 'show']);
        $r->add('POST', '/api/v1/installs', [$api, 'install']);
        $r->add('POST', '/api/v1/qa/feedback', [$api, 'qaFeedback']);
        $r->add('POST', '/api/v1/telemetry/{endpoint}', [$tel, 'receive']);
        $r->add('GET', '/resources/about', [$p, 'about']);
        $r->add('GET', '/reviews', [$p, 'reviews']);
        $r->add('POST', '/reviews', [$p, 'reviewSubmit']);
        $r->add('GET', '/resources/blog/{slug}/cover.svg', [$p, 'postCover']);
        $r->add('GET', '/support', [$p, 'support']);
        $r->add('GET', '/support/contact', [$p, 'contact']);
        $r->add('POST', '/support/contact', [$p, 'contactSubmit']);
        $r->add('GET', '/support/tickets/{ref}/{token}', [$t, 'guestShow']);
        $r->add('POST', '/support/tickets/{ref}/{token}/reply', [$t, 'guestReply']);
        $r->add('POST', '/support/tickets/{ref}/{token}/close', [$t, 'guestClose']);
        $r->add('GET', '/support/privacy', [$p, 'privacy']);
        $r->add('GET', '/sponsor', [$p, 'sponsorRedirect']);
        $r->add('GET', '/robots.txt', [$p, 'robots']);
        $r->add('GET', '/sitemap.xml', [$p, 'sitemap']);
        $r->add('GET', '/health', [$p, 'health']);

        $r->add('GET', '/login', [$a, 'loginForm']);
        $r->add('POST', '/login', [$a, 'login']);
        $r->add('GET', '/register', [$a, 'registerForm']);
        $r->add('POST', '/register', [$a, 'register']);
        $r->add('POST', '/logout', [$a, 'logout']);

        $r->add('GET', '/account', [$c, 'dashboard'], 'user');
        $r->add('GET', '/account/requests', [$c, 'requests'], 'user');
        $r->add('GET', '/account/messages', [$p, 'legacyMessages'], 'user');
        $r->add('GET', '/account/tickets', [$t, 'accountList'], 'user');
        $r->add('GET', '/account/tickets/new', [$t, 'accountNew'], 'user');
        $r->add('POST', '/account/tickets/new', [$t, 'accountCreate'], 'user');
        $r->add('GET', '/account/tickets/{ref}', [$t, 'accountShow'], 'user');
        $r->add('POST', '/account/tickets/{ref}/reply', [$t, 'accountReply'], 'user');
        $r->add('POST', '/account/tickets/{ref}/close', [$t, 'accountClose'], 'user');
        $r->add('GET', '/account/profile', [$c, 'profile'], 'user');
        $r->add('POST', '/account/profile', [$c, 'profileSave'], 'user');

        $r->add('GET', '/admin', [$m, 'overview'], 'admin');
        $r->add('GET', '/admin/telemetry', [$tel, 'dashboard'], 'admin');
        $r->add('GET', '/admin/telemetry/export.csv', [$tel, 'export'], 'admin');
        $r->add('GET', '/admin/reports', [$m, 'reports'], 'admin');
        $r->add('GET', '/admin/reports/{type}.csv', [$m, 'csv'], 'admin');
        $r->add('GET', '/admin/users', [$m, 'users'], 'admin');
        $r->add('POST', '/admin/users/{id}/active', [$m, 'userActive'], 'admin');
        $r->add('GET', '/admin/messages', [$p, 'legacyMessages'], 'admin');
        $r->add('GET', '/admin/tickets', [$t, 'adminList'], 'admin');
        $r->add('POST', '/admin/tickets/bulk', [$t, 'adminBulk'], 'admin');
        $r->add('GET', '/admin/tickets/canned', [$t, 'cannedList'], 'admin');
        $r->add('POST', '/admin/tickets/canned', [$t, 'cannedAdd'], 'admin');
        $r->add('POST', '/admin/tickets/canned/{id}/delete', [$t, 'cannedDelete'], 'admin');
        $r->add('GET', '/admin/tickets/{id}', [$t, 'adminShow'], 'admin');
        $r->add('POST', '/admin/tickets/{id}/reply', [$t, 'adminReply'], 'admin');
        $r->add('POST', '/admin/tickets/{id}/update', [$t, 'adminUpdate'], 'admin');
        $r->add('POST', '/admin/tickets/{id}/delete', [$t, 'adminDelete'], 'admin');
        $r->add('GET', '/admin/requests', [$m, 'requests'], 'admin');
        $r->add('POST', '/admin/requests/{id}/status', [$m, 'requestStatus'], 'admin');
        $r->add('GET', '/admin/posts', [$m, 'posts'], 'admin');
        $r->add('POST', '/admin/posts/import', [$m, 'postImport'], 'admin');
        $r->add('GET', '/admin/posts/new', [$m, 'postForm'], 'admin');
        $r->add('POST', '/admin/posts/new', [$m, 'postSave'], 'admin');
        $r->add('GET', '/admin/posts/{id}/edit', [$m, 'postForm'], 'admin');
        $r->add('POST', '/admin/posts/{id}/edit', [$m, 'postSave'], 'admin');
        $r->add('POST', '/admin/posts/{id}/delete', [$m, 'postDelete'], 'admin');
        $r->add('GET', '/admin/sponsors', [$m, 'sponsors'], 'admin');
        $r->add('POST', '/admin/sponsors', [$m, 'sponsorAdd'], 'admin');
        $r->add('POST', '/admin/sponsors/sync', [$m, 'sponsorSync'], 'admin');
        $r->add('POST', '/admin/sponsors/sync-patreon', [$m, 'sponsorSyncPatreon'], 'admin');
        $r->add('POST', '/admin/sponsors/display', [$m, 'sponsorDisplay'], 'admin');
        $r->add('POST', '/admin/sponsors/{id}/update', [$m, 'sponsorUpdate'], 'admin');
        $r->add('POST', '/admin/sponsors/{id}/visibility', [$m, 'sponsorVisibility'], 'admin');
        $r->add('GET', '/admin/videos', [$m, 'videos'], 'admin');
        $r->add('POST', '/admin/videos', [$m, 'videoAdd'], 'admin');
        $r->add('GET', '/admin/videos/{id}/edit', [$m, 'videoEditForm'], 'admin');
        $r->add('POST', '/admin/videos/{id}/edit', [$m, 'videoEdit'], 'admin');
        $r->add('POST', '/admin/videos/{id}/publish', [$m, 'videoPublish'], 'admin');
        $r->add('POST', '/admin/videos/{id}/delete', [$m, 'videoDelete'], 'admin');
        $r->add('GET', '/admin/settings', [$m, 'settings'], 'admin');
        $r->add('POST', '/admin/settings', [$m, 'settingsSave'], 'admin');
        $r->add('GET', '/admin/reviews', [$m, 'reviews'], 'admin');
        $r->add('GET', '/admin/qa', [$m, 'qa'], 'admin');
        $r->add('POST', '/admin/reviews', [$m, 'reviewAdd'], 'admin');
        $r->add('POST', '/admin/reviews/{id}/status', [$m, 'reviewStatus'], 'admin');
        $r->add('POST', '/admin/reviews/{id}/delete', [$m, 'reviewDelete'], 'admin');
        $r->add('GET', '/admin/content', [$m, 'content'], 'admin');
        $r->add('POST', '/admin/content/docs-sync', [$m, 'docsSync'], 'admin');
        $r->add('POST', '/admin/sponsors/{id}/delete', [$m, 'sponsorDelete'], 'admin');
    }

    /**
     * The newest published blog post, for the news bar at the top of every page (kept for five minutes; never breaks a page).
     *
     * @return array{title: string, slug: string, date: string}|null
     */
    private function latestNews(): ?array
    {
        try {
            $hit = $this->cache->get('site:latest-news');
            if (is_array($hit)) {
                return $hit['none'] ?? false ? null : $hit;
            }
            $rows = $this->posts->published(1);
            $news = $rows === [] ? null : ['title' => (string) $rows[0]['title'], 'slug' => (string) $rows[0]['slug'], 'date' => substr((string) $rows[0]['published_at'], 0, 10)];
            $this->cache->set('site:latest-news', $news ?? ['none' => true], 300);
            return $news;
        } catch (\Throwable) {
            return null;
        }
    }

    public function handle(Request $req): Response
    {
        $session = new Session($this->cache, (int) $this->config['session_ttl']);
        $session->load($req->cookie(Session::COOKIE));
        $auth = new Auth($this->users, $session, $this->limiter);
        $view = new View($this->root . '/resources/views', $this->root . '/public', [
            'path' => $req->path, 'siteUrl' => $this->config['url'], 'flash' => null, 'user' => null, 'errors' => [], 'old' => [],
        ]);
        $ctx = new Ctx($this, $req, $session, $auth, $view);
        $view->share('v', $view);
        $view->share('captcha', $this->captcha);
        $view->share('news', $this->latestNews());

        $route = null;
        try {
            $resp = $this->dispatch($ctx, $route);
        } catch (\Throwable $e) {
            error_log('nimvor-site: ' . $e::class . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            $resp = $this->error($ctx, 500);
        }

        if ($resp->status === 200 && $req->method === 'GET' && $route !== null && $route['auth'] === null && !str_starts_with($route['pattern'], '/health') && !str_starts_with($route['pattern'], '/media/') && !in_array($route['pattern'], ['/robots.txt', '/sitemap.xml', '/login', '/register'], true)) {
            try {
                $this->visits->record($route['pattern']);
            } catch (\Throwable) {
                // A statistics failure never breaks a page.
            }
        }
        $secure = $req->isHttps((string) $this->config['trusted_proxy']);
        if (($cookie = $session->commit($secure)) !== null) {
            $resp->cookie($cookie);
        }
        return $this->secure($resp, $req, $secure, $auth->user() !== null || $resp->cookies() !== [] || !in_array($req->method, ['GET', 'HEAD'], true));
    }

    /** @param array{pattern: string, auth: ?string}|null $route */
    private function dispatch(Ctx $ctx, ?array &$route): Response
    {
        $req = $ctx->req;
        $m = $this->router->match($req->method, $req->path);
        if ($m === null) {
            return $this->error($ctx, 404);
        }
        if ($m === 'method') {
            return $this->error($ctx, 405)->header('Allow', 'GET, POST');
        }
        $route = ['pattern' => $m['route']['pattern'], 'auth' => $m['route']['auth']];
        // The install report comes from a server's installer, not a browser: it has no session or token.
        if ($req->method === 'POST' && !str_starts_with($route['pattern'], '/api/v1/') && !$ctx->session->checkCsrf($req->input('_token'))) {
            return $this->error($ctx, 419);
        }
        if ($m['route']['auth'] !== null) {
            if ($ctx->user() === null) {
                $ctx->flash('info', 'Sign in to continue.');
                return $ctx->redirect('/login?next=' . rawurlencode($req->path));
            }
            if ($m['route']['auth'] === 'admin' && !$ctx->auth->isAdmin()) {
                return $this->error($ctx, 403);
            }
        }
        return ($m['route']['handler'])($ctx, $m['params']);
    }

    public function error(Ctx $ctx, int $status): Response
    {
        $known = [403, 404, 405, 419, 429, 500];
        try {
            return $ctx->render('errors/' . (in_array($status, $known, true) ? $status : 500), [], $status);
        } catch (\Throwable) {
            return Response::text('Error ' . $status, 'text/plain', $status);
        }
    }

    private function secure(Response $r, Request $req, bool $https, bool $private): Response
    {
        $hosts = $this->captcha->cspHosts();
        $extra = $hosts === [] ? '' : ' ' . implode(' ', $hosts);
        $r->header('Content-Security-Policy', "default-src 'self'; img-src 'self' data:; style-src 'self'" . ($this->captcha->provider() === 'hcaptcha' ? " 'unsafe-inline'" : '') . "; script-src 'self'{$extra}; font-src 'self'; connect-src 'self'{$extra}; object-src 'none'; base-uri 'none'; form-action 'self'; frame-src https://www.youtube-nocookie.com{$extra}; frame-ancestors 'none'");
        $r->header('X-Content-Type-Options', 'nosniff');
        $r->header('X-Frame-Options', 'DENY');
        $r->header('Referrer-Policy', 'strict-origin-when-cross-origin');
        $r->header('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        $r->header('Cross-Origin-Opener-Policy', 'same-origin');
        if ($https) {
            $r->header('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        // Pages that depend on who is signed in, or that set a cookie, are never shared or stored.
        if (!isset($r->headers['Cache-Control']) || $private) {
            $r->header('Cache-Control', $private ? 'private, no-store' : 'public, max-age=60');
        }
        return $r;
    }
}

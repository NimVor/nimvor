<?php

declare(strict_types=1);

namespace NimVorSite\Http;

use NimVorSite\Core\Ctx;
use NimVorSite\Support\ProductPage;
use NimVorSite\Core\Response;
use NimVorSite\Repositories\BuildRequests;
use NimVorSite\Repositories\Posts;
use NimVorSite\Support\Text;
use NimVorSite\Support\Validator;

final class PageController extends Controller
{
    private const INSTALL_SCRIPT = 'https://raw.githubusercontent.com/NimVor/nimvor/main/installer/bootstrap.sh';

    /**
     * The one-line installer: `curl -fsSL https://nimvor.com/install | sudo bash`. The script itself lives in the
     * repository (installer/bootstrap.sh); this sends curl to it. The address is fixed here, never taken from the
     * request. It is a temporary (302) redirect so it can move without clients remembering the old place.
     */
    public function installScript(Ctx $ctx): Response
    {
        return new Response(302, '', [
            'Location' => self::INSTALL_SCRIPT,
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    public function home(Ctx $ctx): Response
    {
        return $ctx->render('pages/home', ['posts' => array_slice($this->posts(), 0, 3), 'servers' => $this->app->stats->headline(), 'reviews' => $this->reviewData(3)]);
    }

    public function releases(Ctx $ctx): Response
    {
        $history = $this->app->releases->history();
        $series = (string) $ctx->req->input('series');
        $known = [];
        foreach ($history['releases'] as $r) {
            $known[(string) preg_replace('/^(\d+\.\d+).*$/', '$1', $r['version'])] = true;
        }
        return $ctx->render('pages/releases', [
            'history' => $history,
            'series' => isset($known[$series]) ? $series : '',
            'seriesList' => array_keys($known),
            'inline' => fn (string $md): string => $this->app->releases->inline($md),
            'brief' => fn (string $md): string => $this->app->releases->brief($md),
            'repo' => $this->app->github->repoUrl(),
        ]);
    }

    public function release(Ctx $ctx, array $params): Response
    {
        $history = $this->app->releases->history();
        $list = $history['releases'];
        $at = null;
        foreach ($list as $i => $r) {
            if ($r['version'] === ($params['version'] ?? '')) {
                $at = $i;
                break;
            }
        }
        if ($at === null) {
            return $this->app->error($ctx, 404);
        }
        return $ctx->render('pages/release', [
            'r' => $list[$at],
            'newer' => $list[$at - 1] ?? null,
            'older' => $list[$at + 1] ?? null,
            'inline' => fn (string $md): string => $this->app->releases->inline($md),
            'repo' => $this->app->github->repoUrl(),
        ]);
    }

    public function problems(Ctx $ctx): Response
    {
        $status = $ctx->req->input('status');
        return $ctx->render('pages/problems', [
            'board' => $this->app->problems->board(),
            'status' => in_array($status, ['reported', 'progress', 'resolved'], true) ? $status : '',
            'repo' => $this->app->github->repoUrl(),
        ]);
    }

    public function stats(Ctx $ctx): Response
    {
        return $ctx->render('pages/stats', ['stats' => $this->app->stats->public()]);
    }

    public function features(Ctx $ctx): Response
    {
        $latest = null;
        foreach ($this->app->releases->history()['releases'] as $r) {
            if ($r['kind'] !== 'pre') {
                $latest = $r;
                break;
            }
        }
        return $ctx->render('pages/features', ['latest' => $latest, 'inline' => fn (string $md): string => $this->app->releases->inline($md)]);
    }

    /** @return array<string, array<string, mixed>> the feature groups, each with its details */
    private function featureCatalog(): array
    {
        return $this->app->catalog->all('features');
    }

    /** One feature group's own page. */
    public function feature(Ctx $ctx, array $params): Response
    {
        $all = $this->featureCatalog();
        $slug = (string) ($params['slug'] ?? '');
        if (!isset($all[$slug])) {
            return $this->app->error($ctx, 404);
        }
        $x = $this->extras('feature-extras', $slug);
        if ($this->app->guides->has('features', $slug)) {
            return $this->guide($ctx, 'features', $slug);
        }
        return $ctx->render('pages/feature', ['p' => ProductPage::feature($all[$slug], $all, $x), 'feature' => $all[$slug]]);
    }

    /** @return array<string, array<string, mixed>> the software NimVor works with, by slug */
    private function serviceCatalog(): array
    {
        return $this->app->catalog->all('services');
    }

    public function services(Ctx $ctx): Response
    {
        return $ctx->render('pages/services', ['services' => $this->serviceCatalog()]);
    }

    public function service(Ctx $ctx, array $params): Response
    {
        $all = $this->serviceCatalog();
        $slug = (string) ($params['slug'] ?? '');
        if (!isset($all[$slug])) {
            return $this->app->error($ctx, 404);
        }
        $x = $this->extras('service-extras', $slug);
        if ($this->app->guides->has('services', $slug)) {
            return $this->guide($ctx, 'services', $slug);
        }
        return $ctx->render('pages/service', ['p' => ProductPage::service($all[$slug], $all, $x), 'service' => $all[$slug]]);
    }

    /** A product's guide in the documentation layout: sidebar of its kind, the guide, the table of contents. */
    private function guide(Ctx $ctx, string $kind, string $slug): Response
    {
        $g = $this->app->guides->load($kind, $slug);
        $entry = $this->app->catalog->find($kind, $slug);
        if ($g === null || $entry === null) {
            return $this->app->error($ctx, 404);
        }
        [$prev, $next] = $this->app->guides->pager($kind, $slug);
        $related = [];
        foreach ((array) $g['meta']['related'] as $r) {
            foreach (array_keys(\NimVorSite\Services\Catalog::KINDS) as $k) {
                if (($e = $this->app->catalog->find($k, $r)) !== null && $this->app->guides->has($k, $r)) {
                    $related[] = ['name' => (string) ($e['name'] ?? $e['title']), 'url' => \NimVorSite\Services\Catalog::KINDS[$k][2] . '/' . $r, 'tagline' => (string) ($e['tagline'] ?? ''), 'kind' => \NimVorSite\Services\Catalog::KINDS[$k][1]];
                    break;
                }
            }
        }
        return $ctx->render('guides/page', ['kind' => $kind, 'slug' => $slug, 'entry' => $entry, 'guide' => $g, 'groups' => $this->app->guides->groups($kind), 'prev' => $prev, 'next' => $next, 'related' => $related]);
    }

    /** @return array<string, mixed> what a product page shows beyond its catalog entry (steps, audience, questions) */
    private function extras(string $file, string $slug): array
    {
        $all = (array) require dirname(__DIR__, 2) . '/content/' . $file . '.php';
        return (array) ($all[$slug] ?? []);
    }

    /** @return array<string, array<string, mixed>> the applications the installer offers, by slug */
    private function appCatalog(): array
    {
        return $this->app->catalog->all('apps');
    }

    /** @return array<string, array<string, mixed>> the add-ons, by slug */
    private function addonCatalog(): array
    {
        return $this->app->catalog->all('addons');
    }

    public function apps(Ctx $ctx): Response
    {
        return $ctx->render('pages/apps', ['apps' => $this->appCatalog()]);
    }

    public function app(Ctx $ctx, array $params): Response
    {
        $all = $this->appCatalog();
        $slug = (string) ($params['slug'] ?? '');
        if (!isset($all[$slug])) {
            return $this->app->error($ctx, 404);
        }
        if ($this->app->guides->has('apps', $slug)) {
            return $this->guide($ctx, 'apps', $slug);
        }
        $same = array_values(array_filter($all, static fn (array $o): bool => $o['category'] === $all[$slug]['category']));
        return $ctx->render('pages/app', ['p' => ProductPage::app($all[$slug], $same), 'app' => $all[$slug]]);
    }

    public function addons(Ctx $ctx): Response
    {
        return $ctx->render('pages/addons', ['addons' => $this->addonCatalog()]);
    }

    public function addon(Ctx $ctx, array $params): Response
    {
        $all = $this->addonCatalog();
        $slug = (string) ($params['slug'] ?? '');
        if (!isset($all[$slug])) {
            return $this->app->error($ctx, 404);
        }
        if ($this->app->guides->has('addons', $slug)) {
            return $this->guide($ctx, 'addons', $slug);
        }
        return $ctx->render('pages/addon', ['p' => ProductPage::addon($all[$slug], $all), 'addon' => $all[$slug]]);
    }

    /** Where the icons and logos on the site come from. */
    public function credits(Ctx $ctx): Response
    {
        return $ctx->render('pages/credits', ['credits' => require (dirname(__DIR__, 2)) . '/content/credits.php']);
    }

    public function resources(Ctx $ctx): Response
    {
        return $ctx->render('pages/resources');
    }

    public function documentation(Ctx $ctx): Response
    {
        return $ctx->render('pages/documentation');
    }

    public function getStarted(Ctx $ctx): Response
    {
        return $ctx->render('pages/get-started', []);
    }

    public function blog(Ctx $ctx): Response
    {
        return $ctx->render('pages/blog', ['posts' => $this->posts()]);
    }

    /** @param array<string, string> $params */
    public function post(Ctx $ctx, array $params): Response
    {
        $post = $this->app->posts->bySlug($params['slug'] ?? '');
        if ($post === null) {
            $this->app->blogImporter->auto();
            $post = $this->app->posts->bySlug($params['slug'] ?? '');
        }
        if ($post === null) {
            return $this->app->error($ctx, 404);
        }
        return $ctx->render('pages/post', ['post' => $post, 'cover' => Posts::cover($post), 'bodyHtml' => Text::html((string) $post['body'])]);
    }

    /**
     * The cover the site draws for a post that has no picture: a gradient chosen from its address, so a post
     * always looks the same, with the NimVor pen mark. Nothing user-supplied is printed into it.
     *
     * @param array<string, string> $params
     */
    public function postCover(Ctx $ctx, array $params): Response
    {
        $slug = (string) ($params['slug'] ?? '');
        if ($this->app->posts->bySlug($slug) === null) {
            return $this->app->error($ctx, 404);
        }
        $pairs = [['#0b1d3a', '#1d4ed8'], ['#0b1d3a', '#0f766e'], ['#1e1b4b', '#7c3aed'], ['#0b1d3a', '#c2410c'], ['#052e2b', '#15803d'], ['#172554', '#0e7490']];
        $h = crc32($slug);
        [$from, $to] = $pairs[$h % count($pairs)];
        $angle = 20 + ($h >> 8) % 50;
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1200 630" role="img" aria-label="">'
            . '<defs><linearGradient id="g" gradientTransform="rotate(' . $angle . ')"><stop offset="0" stop-color="' . $from . '"/><stop offset="1" stop-color="' . $to . '"/></linearGradient>'
            . '<pattern id="p" width="60" height="60" patternUnits="userSpaceOnUse"><path d="M60 0H0v60" fill="none" stroke="#fff" stroke-opacity=".07"/></pattern></defs>'
            . '<rect width="1200" height="630" fill="url(#g)"/><rect width="1200" height="630" fill="url(#p)"/>'
            . '<g fill="none" stroke="#fff" stroke-opacity=".9" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" transform="translate(500 175) scale(8.5)"><path d="m4 20 1-4L16 5l3 3L8 19z"/><path d="m14 7 3 3"/></g>'
            . '<text x="60" y="580" font-family="Inter, Arial, sans-serif" font-size="34" font-weight="700" fill="#fff" fill-opacity=".85" letter-spacing="1">NimVor</text></svg>';
        return Response::text($svg, 'image/svg+xml')->header('Cache-Control', 'public, max-age=86400');
    }

    /** @return array{list: list<array<string, mixed>>, summary: array{count: int, average: float}, trustpilot: string} */
    private function reviewData(int $limit): array
    {
        $d = $this->app->cache->get('reviews:public:' . $limit);
        if (!is_array($d)) {
            $d = ['list' => $this->app->reviews->published($limit), 'summary' => $this->app->reviews->summary()];
            $this->app->cache->set('reviews:public:' . $limit, $d, 300);
        }
        return $d + ['trustpilot' => $this->app->siteLinks()['trustpilot']];
    }

    public function reviews(Ctx $ctx): Response
    {
        return $ctx->render('pages/reviews', $this->reviewData(100) + ['old' => $this->prefill($ctx)]);
    }

    public function reviewSubmit(Ctx $ctx): Response
    {
        $v = new Validator($ctx->req->post);
        $v->text('name', 1, 120, 'name')->text('body', 20, 2000, 'Review');
        $rating = (int) $v->value('rating');
        if ($rating < 1 || $rating > 5) {
            $v->fail('rating', 'Choose 1 to 5 stars.');
        }
        foreach (['role' => 120, 'title' => 160] as $f => $max) {
            if (mb_strlen($v->value($f)) > $max) {
                $v->fail($f, 'At most ' . $max . ' characters.');
            }
        }
        if ($v->value('website') !== '') {
            return $this->thanksReview($ctx); // a bot filled the hidden field
        }
        if ($this->app->limiter->hit('review:ip:' . $ctx->ip(), 3, 3600)) {
            return $this->app->error($ctx, 429);
        }
        if (($bad = $this->captchaError($ctx)) !== null) {
            $v->fail('captcha', $bad);
        }
        if ($v->fails()) {
            return $this->invalid($ctx, 'pages/reviews', $v->errors(), $this->reviewData(100));
        }
        // A visitor's review is only shown after an administrator has read it.
        $this->app->reviews->add($v->value('name'), $v->value('role'), $rating, $v->value('title'), $v->value('body'), 'visitor', '', 'pending');
        return $this->thanksReview($ctx);
    }

    private function thanksReview(Ctx $ctx): Response
    {
        $ctx->flash('success', 'Thank you for your review. It will appear here once we have read it.');
        return $ctx->redirect('/reviews');
    }

    public function community(Ctx $ctx): Response
    {
        return $ctx->render('pages/community', ['categories' => $this->app->qa->categories(), 'popular' => $this->app->qa->popular(6)]);
    }

    public function buildServices(Ctx $ctx): Response
    {
        return $ctx->render('pages/build-services', ['services' => BuildRequests::SERVICES, 'old' => $this->prefill($ctx)]);
    }

    public function buildServicesSubmit(Ctx $ctx): Response
    {
        $v = new Validator($ctx->req->post);
        $v->text('name', 1, 120, 'name')->email()->in('service', array_keys(BuildRequests::SERVICES), 'Choose a service.')->text('details', 20, 5000, 'Details');
        $extra = ['services' => BuildRequests::SERVICES];
        if ($v->value('website') !== '') {
            return $this->thanks($ctx, '/resources/build-services'); // a bot filled the hidden field
        }
        if ($this->app->limiter->hit('form:ip:' . $ctx->ip(), 6, 3600)) {
            return $this->app->error($ctx, 429);
        }
        if (($bad = $this->captchaError($ctx)) !== null) {
            $v->fail('captcha', $bad);
        }
        if ($v->fails()) {
            return $this->invalid($ctx, 'pages/build-services', $v->errors(), $extra);
        }
        $this->app->requests->create($ctx->user() === null ? null : (int) $ctx->user()['id'], $v->value('name'), $v->value('email'), $v->value('service'), $v->value('details'));
        $this->app->cache->delete('report:overview');
        $ctx->flash('success', 'Thank you. We have your request and will reply by email.');
        return $ctx->redirect($ctx->user() === null ? '/resources/build-services' : '/account/requests');
    }

    public function videos(Ctx $ctx): Response
    {
        $list = $this->app->cache->get('videos:list');
        if (!is_array($list)) {
            $list = $this->app->videos->published();
            $this->app->cache->set('videos:list', $list, 300);
        }
        $groups = [];
        foreach ($list as $row) {
            $groups[(string) $row['category']][] = $row;
        }
        return $ctx->render('pages/videos', ['groups' => $groups, 'total' => count($list)]);
    }

    /** @param array<string, string> $params */
    public function video(Ctx $ctx, array $params): Response
    {
        $video = $this->app->videos->bySlug($params['slug'] ?? '');
        if ($video === null) {
            return $this->app->error($ctx, 404);
        }
        $more = array_values(array_filter($this->app->videos->published(), static fn (array $r): bool => $r['id'] !== $video['id']));
        usort($more, static fn (array $a, array $b): int => [$a['category'] !== $video['category'], $a['sort_order']] <=> [$b['category'] !== $video['category'], $b['sort_order']]);
        return $ctx->render('pages/video', ['video' => $video, 'more' => array_slice($more, 0, 4)]);
    }

    /**
     * An uploaded video or cover picture. Only files that belong to a video are served, an unpublished
     * video's only to an administrator, and a browser can ask for part of a file (seeking).
     *
     * @param array<string, string> $params
     */
    public function videoFile(Ctx $ctx, array $params): Response
    {
        $name = $params['file'] ?? '';
        $path = $this->app->videoStore->path($name);
        $row = $path === null ? null : $this->app->videos->byFile($name);
        if ($path === null || $row === null || ((int) $row['published'] !== 1 && !$ctx->auth->isAdmin())) {
            return $this->app->error($ctx, 404);
        }
        $types = ['mp4' => 'video/mp4', 'webm' => 'video/webm', 'jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        $unpublished = (int) $row['published'] !== 1;
        return Response::file($path, $types[pathinfo($name, PATHINFO_EXTENSION)], $ctx->req->server['HTTP_RANGE'] ?? '', $unpublished ? 'private, no-store' : 'public, max-age=86400');
    }

    public function sponsors(Ctx $ctx): Response
    {
        $list = $this->app->cache->get('sponsors:list');
        if (!is_array($list)) {
            $d = $this->app->sponsorDisplay();
            $list = $this->app->sponsors->shown(array_keys(array_filter(['github' => $d['github'], 'patreon' => $d['patreon'], 'manual' => $d['manual']])));
            $this->app->cache->set('sponsors:list', $list, 300);
        }
        return $ctx->render('pages/sponsors', ['sponsors' => $list, 'display' => $this->app->sponsorDisplay()]);
    }

    /** The funding link in the repository (nimvor.com/sponsor) lands on the Sponsors page. */
    public function sponsorRedirect(Ctx $ctx): Response
    {
        return Response::redirect('/resources/sponsors', 301);
    }

    public function about(Ctx $ctx): Response
    {
        return $ctx->render('pages/about');
    }

    public function support(Ctx $ctx): Response
    {
        return $ctx->render('pages/support');
    }

    public function contact(Ctx $ctx): Response
    {
        return $ctx->render('pages/contact', ['old' => $this->prefill($ctx)]);
    }

    public function contactSubmit(Ctx $ctx): Response
    {
        $v = new Validator($ctx->req->post);
        $v->text('name', 1, 120, 'name')->email()->text('subject', 3, 200, 'Subject')->text('message', 10, 5000, 'Message');
        if ($v->value('website') !== '') {
            return $this->thanks($ctx, '/support/contact');
        }
        if ($this->app->limiter->hit('form:ip:' . $ctx->ip(), 6, 3600)) {
            return $this->app->error($ctx, 429);
        }
        if (($bad = $this->captchaError($ctx)) !== null) {
            $v->fail('captcha', $bad);
        }
        if ($v->fails()) {
            return $this->invalid($ctx, 'pages/contact', $v->errors());
        }
        $category = in_array($v->value('category'), \NimVorSite\Repositories\Tickets::CATEGORIES, true) ? $v->value('category') : 'general';
        $t = $this->app->ticketService->open($ctx->user() === null ? null : (int) $ctx->user()['id'], $v->value('name'), $v->value('email'), $v->value('subject'), $v->value('message'), $category);
        $this->app->cache->delete('report:overview');
        $ctx->flash('success', 'Thank you. Your ticket number is ' . $t['ref'] . '. Keep this page\'s address: it is the private link to follow your ticket and answer us.');
        return $ctx->redirect('/support/tickets/' . $t['ref'] . '/' . $t['token']);
    }

    /** The old Messages pages became Tickets. */
    public function legacyMessages(Ctx $ctx): Response
    {
        return Response::redirect(str_starts_with($ctx->req->path, '/admin') ? '/admin/tickets' : '/account/tickets', 301);
    }

    public function privacy(Ctx $ctx): Response
    {
        return $ctx->render('pages/privacy');
    }

    public function robots(Ctx $ctx): Response
    {
        return Response::text("User-agent: *\nDisallow: /admin\nDisallow: /account\nDisallow: /login\nDisallow: /register\nSitemap: " . $this->app->config['url'] . "/sitemap.xml\n");
    }

    public function sitemap(Ctx $ctx): Response
    {
        $base = (string) $this->app->config['url'];
        $paths = ['/', '/features', '/services', '/apps', '/addons', '/credits', '/get-started', '/resources', '/resources/documentation', '/resources/blog', '/resources/community', '/resources/build-services', '/resources/sponsors', '/resources/videos', '/resources/releases', '/resources/problems', '/resources/stats', '/docs', '/api-reference', '/resources/about', '/reviews', '/support', '/support/contact', '/support/privacy'];
        foreach (array_keys($this->featureCatalog()) as $fs) {
            $paths[] = '/features/' . $fs;
        }
        foreach (array_keys($this->serviceCatalog()) as $ss) {
            $paths[] = '/services/' . $ss;
        }
        foreach (array_keys($this->appCatalog()) as $as) {
            $paths[] = '/apps/' . $as;
        }
        foreach (array_keys($this->addonCatalog()) as $ao) {
            $paths[] = '/addons/' . $ao;
        }
        foreach ($this->posts() as $p) {
            $paths[] = '/resources/blog/' . $p['slug'];
        }
        foreach ($this->app->videos->published() as $vid) {
            $paths[] = '/resources/videos/' . $vid['slug'];
        }
        foreach ($this->app->releases->history()['releases'] as $rel) {
            $paths[] = '/resources/releases/' . $rel['version'];
        }
        foreach ($this->app->apiSpec->tags() as $t) {
            $paths[] = '/api-reference/' . $t['slug'];
        }
        foreach ($this->app->docs->menu() as $d) {
            if ($d['slug'] !== 'index') {
                $paths[] = '/docs/' . $d['slug'];
            }
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        foreach ($paths as $p) {
            $xml .= '<url><loc>' . e($base . $p) . '</loc></url>';
        }
        return Response::text($xml . '</urlset>', 'application/xml');
    }

    public function health(Ctx $ctx): Response
    {
        try {
            $this->app->db->scalar('SELECT 1');
            $this->app->cache->set('health', 1, 10);
            return Response::text("ok\n")->header('Cache-Control', 'no-store');
        } catch (\Throwable $e) {
            error_log('nimvor-site health: ' . $e->getMessage());
            return Response::text("unavailable\n", 'text/plain', 503)->header('Cache-Control', 'no-store');
        }
    }

    /** @return list<array<string, mixed>> */
    private function posts(): array
    {
        $posts = $this->app->cache->get('blog:list');
        if (!is_array($posts)) {
            $this->app->blogImporter->auto();
            $posts = $this->app->posts->published();
            $this->app->cache->set('blog:list', $posts, 120);
        }
        return $posts;
    }

    /** @return array<string, string> */
    private function prefill(Ctx $ctx): array
    {
        $u = $ctx->user();
        return $u === null ? [] : ['name' => (string) $u['name'], 'email' => (string) $u['email']];
    }

    private function thanks(Ctx $ctx, string $to): Response
    {
        $ctx->flash('success', 'Thank you. Your message was sent and we will reply by email.');
        return $ctx->redirect($to);
    }
}

<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Services\ServerContext;
use NimVor\Services\SitemapService;
use NimVor\Support\UserFacingException;
use NimVor\Support\ValidationException;
use NimVor\View\View;

/** A website's Sitemap page: generate sitemap.xml now, or on a schedule. */
final class SitemapController extends Controller
{
    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly SitemapService $sitemaps,
        private readonly WebsiteRepository $websites,
        private readonly ServerContext $server,
    ) {
        parent::__construct($view, $session);
    }

    /** @return array<string, mixed>|null */
    private function site(Request $request, string $id): ?array
    {
        return $this->websites->find($this->server->id(), (int) $id, $this->user($request));
    }

    private function notFound(): Response
    {
        return $this->render('errors/error', ['title' => 'Website not found', 'message' => 'This website does not exist or you do not have access to it.', 'status' => 404], 404);
    }

    public function show(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        $this->sitemaps->reconcile($site);
        return $this->render('sites/sitemap', ['site' => $site, 'tab' => 'sitemap', 's' => $this->sitemaps->settings((int) $site['id'])]);
    }

    public function save(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        $to = '/sites/' . (int) $site['id'] . '/sitemap';
        try {
            $this->sitemaps->save($site, $request->all());
        } catch (ValidationException $e) {
            return $this->backWithErrors($to, $e, $request->all());
        }
        return $this->redirectWithSuccess($to, 'Sitemap settings saved.');
    }

    public function generate(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        $to = '/sites/' . (int) $site['id'] . '/sitemap';
        try {
            $r = $this->sitemaps->generate($site, true, $this->userId($request));
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        if (isset($r['job_id'])) {
            return $this->redirectWithSuccess('/jobs/' . $r['job_id'], 'Discovery started: the server is visiting the website\'s pages. When the job has finished, open the Sitemap page again for the result.');
        }
        return $this->redirectWithSuccess($to, sprintf('Sitemap generated: %d page(s) listed.', $r['urls']));
    }
}

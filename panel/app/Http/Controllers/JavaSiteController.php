<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Services\JavaSiteService;
use NimVor\Services\ServerContext;
use NimVor\Services\WebsiteService;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/** A Java (Tomcat) website's page: Tomcat's state and deploying a web archive from the website's folder. */
final class JavaSiteController extends Controller
{
    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly JavaSiteService $java,
        private readonly WebsiteRepository $websites,
        private readonly ServerContext $server,
    ) {
        parent::__construct($view, $session);
    }

    /** @return array<string, mixed>|null */
    private function site(Request $request, string $id): ?array
    {
        $site = $this->websites->find($this->server->id(), (int) $id, $this->user($request));
        return $site !== null && WebsiteService::isJava($site) ? $site : null;
    }

    private function notFound(): Response
    {
        return $this->render('errors/error', ['title' => 'Website not found', 'message' => 'This website does not exist, is not a Java website, or you do not have access to it.', 'status' => 404], 404);
    }

    public function show(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        return $this->render('sites/java', ['site' => $site, 'tab' => 'java', 'tomcat' => $this->java->tomcat(), 'context' => WebsiteService::javaContext($site)]);
    }

    public function deploy(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        $to = '/sites/' . (int) $site['id'] . '/java';
        try {
            return $this->redirectWithSuccess($to, $this->java->deploy($site, (string) $request->input('war')));
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
    }

    public function undeploy(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        $to = '/sites/' . (int) $site['id'] . '/java';
        try {
            return $this->redirectWithSuccess($to, $this->java->undeploy($site));
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
    }
}

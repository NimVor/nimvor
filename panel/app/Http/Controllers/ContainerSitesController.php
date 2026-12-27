<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Hosting\Scope;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\ComposeAppRepository;
use NimVor\Repositories\ContainerRepository;
use NimVor\Services\ContainerSiteService;
use NimVor\Services\ServerContext;
use NimVor\Support\UserFacingException;
use NimVor\Support\ValidationException;
use NimVor\View\View;

/**
 * Publishing a container or Compose application on a domain: a reverse-proxy website to its 127.0.0.1 port, with the web
 * server's configuration checked before it is reloaded, WebSocket upgrades passed through, and HTTPS from Let's Encrypt on
 * request. The container itself stays on 127.0.0.1, so the website is the only way in.
 */
final class ContainerSitesController extends Controller
{
    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly AgentClient $agent,
        private readonly ServerContext $server,
        private readonly ContainerRepository $containers,
        private readonly ComposeAppRepository $apps,
        private readonly ContainerSiteService $sites,
        private readonly \NimVor\Services\ContainerCustomerService $accounts,
        private readonly \NimVor\Repositories\UserRepository $users,
    ) {
        parent::__construct($view, $session);
    }

    private function ownerFilter(Request $request): ?int
    {
        return Scope::isAll($this->user($request)) ? null : $this->userId($request);
    }

    private function owns(Request $request, array $row): bool
    {
        $f = $this->ownerFilter($request);
        return $f === null || (int) $row['owner_user_id'] === $f;
    }

    private function notFound(): Response
    {
        return $this->render('errors/error', ['title' => 'Not found', 'message' => 'That does not exist.'], 404);
    }

    /** @return array<string, mixed> */
    private function agentArray(string $action, array $params): array
    {
        return (array) json_decode((string) json_encode($this->agent->call($action, $params, 60)), true);
    }

    public function container(Request $request, string $id): Response
    {
        $row = ctype_digit($id) ? $this->containers->find($this->server->id(), (int) $id) : null;
        if ($row === null || !$this->owns($request, $row)) {
            return $this->notFound();
        }
        $to = '/containers/' . $row['id'];
        try {
            $c = $this->agentArray('container.inspect', ['engine' => $row['runtime'], 'name' => $row['name']]);
        } catch (AgentException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        return $this->publish($request, 'container', (int) $row['id'], (string) $row['name'], ContainerSiteService::containerTargets((array) ($c['ports'] ?? [])), $to);
    }

    public function compose(Request $request, string $id): Response
    {
        $row = ctype_digit($id) ? $this->apps->find($this->server->id(), (int) $id) : null;
        if ($row === null || !$this->owns($request, $row)) {
            return $this->notFound();
        }
        $to = '/containers/compose/' . $row['id'];
        // An account's application: the website is the account's, and counts against its plan, whoever publishes it.
        if ((int) $row['containers'] > 0) {
            return $this->publishForAccount($request, $row, $to);
        }
        try {
            $info = $this->agentArray('compose.status', ['name' => $row['name']]);
        } catch (AgentException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        return $this->publish($request, 'compose', (int) $row['id'], (string) $row['name'], ContainerSiteService::composeTargets((array) ($info['services'] ?? [])), $to);
    }

    /** @param array<string, mixed> $row */
    private function publishForAccount(Request $request, array $row, string $to): Response
    {
        $owner = $this->users->find((int) $row['owner_user_id']);
        if ($owner === null || $request->string('mode') === 'existing') {
            return $this->redirectWithError($to, 'An account\'s application is published on a new domain, which becomes the account\'s website.');
        }
        try {
            $res = $this->accounts->publish($owner, $row, $request->string('domain'), $request->input('ssl') === '1');
        } catch (ValidationException $e) {
            return $this->redirectWithError($to, implode(' ', $e->errors()));
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        } catch (AgentException $e) {
            return $this->redirectWithError($to, $e->getMessage());
        }
        return $res['warning'] !== '' ? $this->redirectWithError($to, $res['warning']) : $this->redirectWithSuccess($to, 'The website now serves ' . $row['name'] . ' and belongs to its account.');
    }

    private function publish(Request $request, string $kind, int $refId, string $name, array $targets, string $to): Response
    {
        $existing = $request->string('mode') === 'existing';
        $email = (string) ($this->user($request)['email'] ?? '');
        try {
            $res = $this->sites->publish(
                $this->user($request), $kind, $refId, $name, $targets, ctype_digit($request->string('port')) ? (int) $request->string('port') : 0, $request->string('scheme', 'http'),
                $existing ? '' : strtolower(trim($request->string('domain'))), $existing ? (ctype_digit($request->string('site_id')) ? (int) $request->string('site_id') : 0) : null,
                $request->input('ssl') === '1', filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : ''
            );
        } catch (ValidationException $e) {
            return $this->redirectWithError($to, implode(' ', $e->errors()));
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        $msg = 'The website now serves ' . $name . '.';
        if ($request->input('ssl') === '1') {
            $msg .= $res['ssl_error'] === '' ? ' HTTPS is on.' : ' It works over HTTP, but the certificate could not be issued: ' . $res['ssl_error'] . ' Try again from the website\'s SSL page once the domain points to this server.';
        } else {
            $msg .= ' Turn on HTTPS from the website\'s SSL page once the domain points to this server.';
        }
        return $this->redirectWithSuccess($to, $msg);
    }

    public function unlink(Request $request, string $id): Response
    {
        $link = ctype_digit($id) ? $this->sites->link((int) $id) : null;
        if ($link === null) {
            return $this->notFound();
        }
        $row = $link['kind'] === 'compose' ? $this->apps->find($this->server->id(), (int) $link['ref_id']) : $this->containers->find($this->server->id(), (int) $link['ref_id']);
        if ($row === null || !$this->owns($request, $row)) {
            return $this->notFound();
        }
        $this->sites->unlink((int) $link['id'], (string) $row['name']);
        $to = ($link['kind'] === 'compose' ? '/containers/compose/' : '/containers/') . $row['id'];
        return $this->redirectWithSuccess($to, 'The website ' . $link['domain'] . ' no longer belongs to ' . $row['name'] . '. The website itself was kept; change its target or delete it under Websites.');
    }
}

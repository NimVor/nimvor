<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentException;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Services\DeployService;
use NimVor\Services\JobTracker;
use NimVor\Services\ServerContext;
use NimVor\Services\SettingsService;
use NimVor\View\View;

final class DeployController extends SiteController
{
    public function __construct(
        View $view,
        SessionInterface $session,
        WebsiteRepository $sites,
        ServerContext $server,
        private readonly DeployService $deploy,
        private readonly JobTracker $jobs,
        private readonly SettingsService $settings,
        private readonly \NimVor\Services\DevToolsService $dev,
    ) {
        parent::__construct($view, $session, $sites, $server);
    }

    public function show(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->siteNotFound();
        }
        $cfg = $this->deploy->config($site);
        $keyError = null;
        if ($cfg !== null) {
            try {
                $this->deploy->refresh($site);
            } catch (AgentException) {
            }
            if ($cfg['public_key'] === '') {
                try {
                    $cfg['public_key'] = $this->deploy->publicKey($site);
                } catch (AgentException $e) {
                    $keyError = $e->getMessage();
                }
            }
        }
        $base = rtrim($this->settings->string('panel_url'), '/');
        if ($base === '') {
            $scheme = $request->isSecure() ? 'https' : 'http';
            $base = $scheme . '://' . $request->header('host', 'localhost');
        }
        [$repo, $repoError] = $cfg === null ? [null, null] : $this->dev->repo($site, (string) $cfg['path']);
        return $this->render('sites/git', [
            'repo' => $repo, 'repoError' => $repoError,
            'site' => $site,
            'cfg' => $cfg,
            'keyError' => $keyError,
            'history' => $this->deploy->history($site),
            'webhookUrl' => $cfg === null ? '' : $base . '/hooks/deploy/' . $cfg['webhook_token'],
            'webhookSecret' => $cfg === null ? '' : $this->deploy->webhookSecret($cfg),
        ]);
    }

    public function configure(Request $request, string $id): Response
    {
        return $this->act($request, $id, 'git', function (array $site) use ($request): string {
            $this->deploy->configure($site, $request->all());
            return 'Repository settings saved. Add the deploy key to your Git host if the repository is private, then deploy.';
        });
    }

    public function run(Request $request, string $id): Response
    {
        return $this->act($request, $id, 'git', function (array $site) use ($request): array {
            $job = $this->deploy->deploy($site, 'manual', $this->userId($request));
            $this->jobs->track($job, 'Deploy ' . $site['domain'], 'website', (string) $site['id'], $this->userId($request));
            return ['Deployment started.', $job];
        });
    }

    /** Put the website back on the code of an earlier successful deployment. */
    public function rollback(Request $request, string $id, string $deployment): Response
    {
        return $this->act($request, $id, 'git', function (array $site) use ($request, $deployment): array {
            $job = $this->deploy->rollback($site, (int) $deployment, $this->userId($request));
            $this->jobs->track($job, 'Roll back ' . $site['domain'], 'website', (string) $site['id'], $this->userId($request));
            return ['Rolling back. The next deployment returns the website to the latest commit.', $job];
        });
    }

    /** Fetch, fast-forward pull or switch branch in the website's checkout. */
    public function repoAction(Request $request, string $id, string $action): Response
    {
        return $this->act($request, $id, 'git', function (array $site) use ($request, $action): string {
            $cfg = $this->deploy->config($site);
            if ($cfg === null) {
                throw new \NimVor\Support\UserFacingException('Connect a Git repository first.');
            }
            $extra = [];
            if ($action === 'checkout') {
                $extra = ['branch' => trim($request->string('branch', '')), 'force' => $request->input('force') === '1'];
            }
            $this->dev->gitAction($site, (string) $cfg['path'], $action, $extra, $this->userId($request));
            return match ($action) {
                'fetch' => 'The remote\'s branches were fetched. The files did not change.',
                'pull' => 'The branch was fast-forwarded to its upstream.',
                default => 'Switched to ' . (string) ($extra['branch'] ?? '') . '. The next deployment returns to ' . $cfg['branch'] . '.',
            };
        });
    }

    public function fetch(Request $request, string $id): Response
    {
        return $this->repoAction($request, $id, 'fetch');
    }

    public function pull(Request $request, string $id): Response
    {
        return $this->repoAction($request, $id, 'pull');
    }

    public function checkout(Request $request, string $id): Response
    {
        return $this->repoAction($request, $id, 'checkout');
    }

    public function rotate(Request $request, string $id): Response
    {
        return $this->act($request, $id, 'git', function (array $site): string {
            $this->deploy->rotateWebhook($site);
            return 'New webhook URL and secret generated. Update them on your Git host.';
        });
    }

    public function remove(Request $request, string $id): Response
    {
        return $this->act($request, $id, 'git', function (array $site): string {
            $this->deploy->remove($site);
            return 'Repository disconnected. The deployed files were left in place.';
        });
    }

    /** Public, signed push webhook (no session, no CSRF). */
    public function webhook(Request $request, string $token): Response
    {
        $headers = [];
        foreach (['x-hub-signature-256', 'x-gitlab-token', 'x-github-event'] as $h) {
            $headers[$h] = $request->header($h);
        }
        [$status, $message] = $this->deploy->webhook($token, $headers, $request->rawBody());
        return Response::json(['success' => $status < 300, 'message' => $message], $status);
    }
}

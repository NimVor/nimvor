<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Services\JobTracker;
use NimVor\Services\ServerContext;
use NimVor\Services\StagingService;
use NimVor\View\View;

/** Website → Staging: a files-only staging copy on staging.<domain>, and the way back. */
final class StagingController extends SiteController
{
    public function __construct(
        View $view,
        SessionInterface $session,
        WebsiteRepository $sites,
        ServerContext $server,
        private readonly StagingService $staging,
        private readonly JobTracker $jobs,
    ) {
        parent::__construct($view, $session, $sites, $server);
    }

    public function show(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->siteNotFound();
        }
        $live = $this->staging->liveOf($site);
        return $this->render('sites/staging', [
            'site' => $site, 'tab' => 'staging', 'live' => $live,
            'copy' => $live === null ? $this->staging->stagingOf($site) : null,
            'blocker' => $live === null ? $this->staging->blocker($site) : '',
        ]);
    }

    public function create(Request $request, string $id): Response
    {
        return $this->act($request, $id, 'staging', function (array $site) use ($request): array {
            $job = $this->staging->create($site, $this->user($request));
            $this->jobs->track($job, 'Copy ' . $site['domain'] . ' to staging', 'website', (string) $site['id'], $this->userId($request));
            return ['The staging copy ' . StagingService::LABEL . '.' . $site['domain'] . ' is being made.', $job];
        });
    }

    public function refresh(Request $request, string $id): Response
    {
        return $this->act($request, $id, 'staging', function (array $site) use ($request): array {
            $job = $this->staging->refresh($site);
            $this->jobs->track($job, 'Refresh staging of ' . $site['domain'], 'website', (string) $site['id'], $this->userId($request));
            return ['The staging copy is being refreshed from the live website. A restore point of the copy is saved first.', $job];
        });
    }

    public function push(Request $request, string $id): Response
    {
        return $this->act($request, $id, 'staging', function (array $site) use ($request): array {
            $job = $this->staging->push($site, (string) $request->input('confirm'));
            $this->jobs->track($job, 'Push staging of ' . $site['domain'] . ' to live', 'website', (string) $site['id'], $this->userId($request));
            return ['Copying to the live website. A restore point of the live files is saved first.', $job];
        });
    }
}

<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Security\Permissions as P;
use NimVor\Services\BackupService;
use NimVor\Services\JobTracker;
use NimVor\Services\ServerContext;
use NimVor\Services\SslService;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/**
 * One action for several websites chosen on the websites list. Each website is looked up for the signed-in user as for a single action (a
 * website they cannot reach counts as not found), and one that cannot take the action is skipped with the reason; the rest go on.
 */
final class BulkSitesController extends Controller
{
    /** Most websites in one request; certificate renewal takes seconds each. */
    public const MAX = ['backup' => 100, 'ssl_renew' => 25];

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly WebsiteRepository $sites,
        private readonly BackupService $backups,
        private readonly SslService $ssl,
        private readonly JobTracker $jobs,
        private readonly ServerContext $server,
    ) {
        parent::__construct($view, $session);
    }

    public function run(Request $request): Response
    {
        $action = $request->string('action');
        $need = ['backup' => P::BACKUPS_MANAGE, 'ssl_renew' => P::SSL_MANAGE][$action] ?? null;
        if ($need === null) {
            return $this->redirectWithError('/websites', 'Choose what to do with the selected websites.');
        }
        if (!$this->view->can($need)) {
            return $this->redirectWithError('/websites', 'You may not do this.');
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $request->input('ids', [])), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            return $this->redirectWithError('/websites', 'Select at least one website.');
        }
        if (count($ids) > self::MAX[$action]) {
            return $this->redirectWithError('/websites', 'Select at most ' . self::MAX[$action] . ' websites at a time for this.');
        }
        $user = $this->user($request);
        $done = 0;
        $skipped = [];
        foreach ($ids as $id) {
            $site = $this->sites->find($this->server->id(), $id, $user);
            if ($site === null) {
                $skipped[] = '#' . $id . ': not found';
                continue;
            }
            try {
                if ($action === 'backup') {
                    $job = $this->backups->createSite($site, ['encrypt' => true, 'storage_id' => null, 'keep_local' => true, 'label' => 'Bulk backup', 'files' => true, 'databases' => true], $this->userId($request));
                    $this->jobs->track($job, 'Backup ' . $site['domain'], 'website', (string) $site['id'], $this->userId($request));
                } else {
                    if (empty($site['https'])) {
                        $skipped[] = $site['domain'] . ': HTTPS is not on';
                        continue;
                    }
                    $this->ssl->renew($site);
                }
                $done++;
            } catch (UserFacingException $e) {
                $skipped[] = $site['domain'] . ': ' . $e->getMessage();
            }
        }
        $what = $action === 'backup' ? 'Backup started for ' : 'Certificate renewed for ';
        $msg = $done > 0 ? $what . $done . ' website' . ($done === 1 ? '' : 's') . '.' : 'Nothing was done.';
        if ($skipped !== []) {
            $msg .= ' Skipped: ' . implode('; ', array_slice($skipped, 0, 5)) . (count($skipped) > 5 ? '; and ' . (count($skipped) - 5) . ' more' : '') . '.';
        }
        return $done > 0 ? $this->redirectWithSuccess('/websites', $msg) : $this->redirectWithError('/websites', $msg);
    }
}

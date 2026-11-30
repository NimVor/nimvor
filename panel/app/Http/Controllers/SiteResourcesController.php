<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentException;
use NimVor\Database\Connection;
use NimVor\Hosting\Scope;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Services\AuditLogger;
use NimVor\Services\ServerContext;
use NimVor\Services\SiteResourceService;
use NimVor\View\View;

/** A website's Resource usage page (what it used, its account's limits, faults) and the server-wide ranking. */
final class SiteResourcesController extends Controller
{
    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly SiteResourceService $resources,
        private readonly WebsiteRepository $websites,
        private readonly ServerContext $server,
        private readonly Connection $db,
        private readonly AuditLogger $audit,
        private readonly \NimVor\Services\SettingsService $resourceSettings,
    ) {
        parent::__construct($view, $session);
    }

    /** @return array<string, mixed>|null a website the signed-in user may see */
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
        $range = SiteResourceService::range((string) $request->query('range', '24h'));
        $wid = (int) $site['id'];
        return $this->render('sites/resources', [
            'site' => $site, 'tab' => 'resources', 'range' => $range,
            'current' => $this->resources->current($wid),
            'events' => $this->resources->events($wid, $range),
            'accountPoints' => ($account = (string) ($this->resources->current($wid)['site']['account'] ?? '')) !== '' ? $this->resources->accountSeries($account, $range) : [],
            'first' => $this->db->scalar('SELECT MIN(taken_at) FROM site_metric_samples WHERE website_id = ?', [$wid]),
            'fpm' => $this->resources->fpmStatus(), 'timing' => $this->resources->timingStatus(), 'dbstats' => $this->resources->dbStatsStatus(),
            'admin' => Scope::isAll($this->user($request)),
        ]);
    }

    /** The chart data of the website's page, in the shape the dashboard charts read. */
    public function series(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return Response::json(['success' => false, 'error' => ['message' => 'Not found.']], 404);
        }
        $range = SiteResourceService::range((string) $request->query('range', '24h'));
        $now = time();
        $wid = (int) $site['id'];
        $first = $this->db->scalar('SELECT MIN(taken_at) FROM site_metric_samples WHERE website_id = ?', [$wid]);
        return Response::json([
            'success' => true, 'range' => $range, 'from' => $now - SiteResourceService::RANGES[$range][0], 'to' => $now,
            'since' => $first === null || $first === false ? null : (int) $first, 'points' => $this->resources->series($wid, $range, $now),
        ]);
    }

    public function ranking(Request $request): Response
    {
        $range = SiteResourceService::range((string) $request->query('range', '24h'));
        $sort = (string) $request->query('sort', 'cpu');
        $q = trim((string) $request->query('q', ''));
        $faults = $request->query('faults') === '1';
        return $this->render('resources/index', [
            'rows' => $this->resources->ranking($this->user($request), $range, $sort, ['q' => $q, 'faults' => $faults]),
            'range' => $range, 'sort' => $sort, 'q' => $q, 'faults' => $faults,
            'admin' => Scope::isAll($this->user($request)),
        ]);
    }

    /** Accounts (the customers who own websites) ranked by what their websites used. */
    public function accounts(Request $request): Response
    {
        $range = SiteResourceService::range((string) $request->query('range', '24h'));
        $sort = (string) $request->query('sort', 'cpu');
        $q = trim((string) $request->query('q', ''));
        $faults = $request->query('faults') === '1';
        return $this->render('resources/accounts', [
            'rows' => $this->resources->accounts($this->user($request), $range, $sort, ['q' => $q, 'faults' => $faults]),
            'range' => $range, 'sort' => $sort, 'q' => $q, 'faults' => $faults,
        ]);
    }

    /** One account: its websites' totals, its slice and its faults. */
    public function account(Request $request, string $id): Response
    {
        $owner = (int) $id;
        $user = $this->user($request);
        if ($owner <= 0 || !$this->resources->ownerVisible($user, $owner) || ($info = $this->resources->accountInfo($owner)) === null) {
            return $this->render('errors/error', ['title' => 'Account not found', 'message' => 'This account does not exist or you do not have access to it.', 'status' => 404], 404);
        }
        $range = SiteResourceService::range((string) $request->query('range', '24h'));
        return $this->render('resources/account', [
            'info' => $info, 'range' => $range,
            'sites' => $this->resources->ranking($user, $range, 'cpu', ['owner' => $owner]),
            'events' => $this->resources->accountEvents($owner, $range),
            'total' => ($this->resources->accounts($user, $range, 'cpu', ['owner' => $owner])[0] ?? null),
        ]);
    }

    public function accountSeries(Request $request, string $id): Response
    {
        $owner = (int) $id;
        if ($owner <= 0 || !$this->resources->ownerVisible($this->user($request), $owner)) {
            return Response::json(['success' => false, 'error' => ['message' => 'Not found.']], 404);
        }
        $range = SiteResourceService::range((string) $request->query('range', '24h'));
        $now = time();
        return Response::json([
            'success' => true, 'range' => $range, 'from' => $now - SiteResourceService::RANGES[$range][0], 'to' => $now,
            'since' => null, 'points' => $this->resources->accountTotals($owner, $range, $now),
        ]);
    }

    /** The live Current usage page: the table is filled and refreshed by public/assets/js/resources-live.js from liveData(). */
    public function live(Request $request): Response
    {
        return $this->render('resources/live', ['admin' => Scope::isAll($this->user($request))]);
    }

    public function liveData(Request $request): Response
    {
        try {
            $d = $this->resources->live($this->user($request));
        } catch (AgentException $e) {
            return Response::json(['success' => false, 'error' => ['message' => 'The server did not answer: ' . $e->getMessage()]], 503);
        }
        return Response::json(['success' => true] + $d);
    }

    /** Faults and warnings per website for a period, by resource. */
    public function faults(Request $request): Response
    {
        $range = SiteResourceService::range((string) $request->query('range', '7d'));
        $mode = in_array((string) $request->query('mode', 'all'), ['all', 'faults', 'near'], true) ? (string) $request->query('mode', 'all') : 'all';
        $q = trim((string) $request->query('q', ''));
        return $this->render('resources/faults', [
            'rows' => $this->resources->faults($this->user($request), $range, ['q' => $q, 'mode' => $mode]),
            'range' => $range, 'mode' => $mode, 'q' => $q,
        ]);
    }

    /** The three opt-in recorders and the retention (administrators). */
    public function settings(Request $request): Response
    {
        return $this->render('resources/settings', [
            'fpm' => $this->resources->fpmStatus(), 'timing' => $this->resources->timingStatus(), 'dbstats' => $this->resources->dbStatsStatus(),
            'rawDays' => $this->resourceSettings->int('resource_raw_days'), 'hourlyDays' => $this->resourceSettings->int('resource_hourly_days'), 'collecting' => $this->resourceSettings->bool('resource_monitoring'),
        ]);
    }

    /** An administrator switches PHP-FPM's status page on or off for the websites' pools (opt-in; see the page for what it changes). */
    public function fpmStatus(Request $request): Response
    {
        if (!Scope::isAll($this->user($request))) {
            return $this->render('errors/error', ['title' => 'Access denied', 'message' => 'Only server administrators can change this.', 'status' => 403], 403);
        }
        $enable = $request->input('enabled') === '1';
        try {
            $r = $this->resources->setFpmStatus($enable);
        } catch (AgentException $e) {
            $this->audit->record('resources.fpm_status', 'server', 'php-fpm', AuditLogger::FAILURE, ['enabled' => $enable, 'error' => $e->getMessage()]);
            return $this->redirectWithFailure('/resources/settings', $e);
        }
        $this->audit->record('resources.fpm_status', 'server', 'php-fpm', AuditLogger::SUCCESS, ['enabled' => $enable, 'pools' => $r['with_status'], 'skipped' => count($r['skipped'])]);
        $msg = $enable ? 'PHP-FPM status is on for ' . $r['with_status'] . ' of ' . $r['php_sites'] . ' PHP websites. The numbers appear from the next monitoring pass.' : 'PHP-FPM status is off again.';
        if ($r['skipped'] !== []) {
            $msg .= ' Left alone (edited by hand or without a pool file): ' . implode(', ', array_slice($r['skipped'], 0, 5)) . '.';
        }
        return $this->redirectWithSuccess('/resources/settings', $msg);
    }

    /** An administrator switches the response-time logs on or off (opt-in; see the page for what it changes). */
    public function timing(Request $request): Response
    {
        if (!Scope::isAll($this->user($request))) {
            return $this->render('errors/error', ['title' => 'Access denied', 'message' => 'Only server administrators can change this.', 'status' => 403], 403);
        }
        $enable = $request->input('enabled') === '1';
        try {
            $r = $this->resources->setTiming($enable);
        } catch (AgentException $e) {
            $this->audit->record('resources.timing', 'server', 'nginx', AuditLogger::FAILURE, ['enabled' => $enable, 'error' => $e->getMessage()]);
            return $this->redirectWithFailure('/resources/settings', $e);
        }
        $this->audit->record('resources.timing', 'server', 'nginx', AuditLogger::SUCCESS, ['enabled' => $enable, 'sites' => $r['with_log'], 'skipped' => count($r['skipped'])]);
        $msg = $enable ? 'Response times are logged for ' . $r['with_log'] . ' of ' . $r['sites'] . ' websites. They appear from the second monitoring pass.' : 'Response-time logging is off again.';
        if ($r['skipped'] !== []) {
            $msg .= ' Left alone (edited by hand or without an Nginx file): ' . implode(', ', array_slice($r['skipped'], 0, 5)) . '.';
        }
        return $this->redirectWithSuccess('/resources/settings', $msg);
    }

    /** An administrator switches MariaDB's per-user statistics on or off (they give database activity per website). */
    public function dbStats(Request $request): Response
    {
        if (!Scope::isAll($this->user($request))) {
            return $this->render('errors/error', ['title' => 'Access denied', 'message' => 'Only server administrators can change this.', 'status' => 403], 403);
        }
        $enable = $request->input('enabled') === '1';
        try {
            $this->resources->setDbStats($enable);
        } catch (AgentException $e) {
            $this->audit->record('resources.dbstats', 'server', 'database', AuditLogger::FAILURE, ['enabled' => $enable, 'error' => $e->getMessage()]);
            return $this->redirectWithFailure('/resources/settings', $e);
        }
        $this->audit->record('resources.dbstats', 'server', 'database', AuditLogger::SUCCESS, ['enabled' => $enable]);
        return $this->redirectWithSuccess('/resources/settings', $enable ? 'Per-user database statistics are on. Database activity per website appears from the second monitoring pass.' : 'Per-user database statistics are off again.');
    }
}

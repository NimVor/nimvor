<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentException;
use NimVor\Hosting\Scope;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\BackupService;
use NimVor\Services\ContainerBackupCopies;
use NimVor\Services\ContainerBackupService;
use NimVor\Services\ContainerRecoveryService;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/**
 * Containers → Backup destinations and Recovery: where application backups are copied, and bringing back applications
 * this server does not have. For people who see the whole server only.
 */
final class ContainerRecoveryController extends Controller
{
    private const DESTINATIONS = '/containers/backup-destinations';
    private const RECOVERY = '/containers/recovery';

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly ContainerBackupCopies $copies,
        private readonly ContainerRecoveryService $recovery,
        private readonly BackupService $storage,
    ) {
        parent::__construct($view, $session);
    }

    private function denied(Request $request): ?Response
    {
        return Scope::isAll($this->user($request)) ? null : $this->render('errors/error', ['title' => 'Access denied', 'message' => 'Only server administrators manage backup storage.'], 403);
    }

    public function destinations(Request $request): Response
    {
        return $this->denied($request) ?? $this->render('containers/destinations', [
            'storages' => $this->storage->storages(),
            'chosen' => $this->copies->destinations(),
            'policy' => $this->copies->policy(),
            'key' => $this->storage->keyInfo(),
        ]);
    }

    public function saveDestinations(Request $request): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $input = $request->all();
        $keep = [];
        foreach ((array) ($input['use'] ?? []) as $id => $on) {
            $n = filter_var(((array) ($input['keep'] ?? []))[$id] ?? '', FILTER_VALIDATE_INT);
            $keep[(int) $id] = $n === false ? -1 : $n;
        }
        try {
            $this->copies->save($keep, $request->input('download') === '1', $request->input('delete') === '1');
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure(self::DESTINATIONS, $e);
        }
        return $this->redirectWithSuccess(self::DESTINATIONS, 'Saved. New backups are copied to the chosen storages.');
    }

    public function recovery(Request $request): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $storage = (int) $request->query('storage', 0);
        $found = null;
        $error = null;
        if (isset($this->copies->destinations()[$storage])) {
            try {
                $found = $this->recovery->missing($storage);
            } catch (AgentException $e) {
                $error = $e->getMessage();
            }
        }
        return $this->render('containers/recovery', [
            'storages' => array_values(array_filter($this->storage->storages(), fn (array $s): bool => isset($this->copies->destinations()[$s['id']]))),
            'storage' => $storage, 'found' => $found, 'error' => $error, 'accounts' => $this->recovery->accounts(),
        ]);
    }

    public function recover(Request $request): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $storage = (int) $request->input('storage');
        $back = self::RECOVERY . '?storage=' . $storage;
        try {
            $this->recovery->recover($storage, $request->string('app'), $request->string('file'), (int) $request->input('owner'), $this->userId($request));
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($back, $e);
        } catch (AgentException $e) {
            return $this->redirectWithError($back, $e->getMessage());
        }
        return $this->redirectWithSuccess($back, 'The application is being recovered. Its domains are not restored: publish it again when it is ready.');
    }
}

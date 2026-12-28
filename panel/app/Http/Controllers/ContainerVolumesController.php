<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Support\TableView;
use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Hosting\Scope;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\AuditLogger;
use NimVor\Services\ContainerRuntimeContext;
use NimVor\Services\JobTracker;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/**
 * Containers → Volumes: the storage containers keep their data in. Create, back up, restore and remove volumes NimVor
 * created. Removing a volume deletes its data and asks for the volume's name to be typed; a restore into an existing
 * volume needs its own confirmation. Volumes belong to the whole server, so this is for people with whole-server access.
 */
final class ContainerVolumesController extends Controller
{
    private const PAGE = '/containers/volumes';
    private const RUNTIMES = ['docker', 'podman'];

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
        private readonly JobTracker $jobs,
        private readonly ContainerRuntimeContext $context,
    ) {
        parent::__construct($view, $session);
    }

    private function denied(Request $request): ?Response
    {
        if (Scope::isAll($this->user($request))) {
            return null;
        }
        return $this->render('errors/error', ['title' => 'Access denied', 'message' => 'Volumes belong to the whole server, so they are managed by server administrators.'], 403);
    }

    private function runtime(Request $request): ?string
    {
        $rt = $request->string('runtime');
        return in_array($rt, self::RUNTIMES, true) ? $rt : null;
    }

    /** @return array<string, mixed> */
    private function call(string $action, array $params, int $timeout = 90): array
    {
        return (array) json_decode((string) json_encode($this->agent->call($action, $params, $timeout)), true);
    }

    public function index(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $data = ['runtimes' => [], 'runtime' => null, 'volumes' => [], 'backups' => [], 'agentError' => null, 'error' => null];
        try {
            $ctx = $this->context->choose((string) $request->query('runtime', ''));
            $data['runtimes'] = $ctx['runtimes'];
            $data['runtime'] = $ctx['runtime'];
            if ($ctx['runtime'] !== null) {
                $data['volumes'] = (array) ($this->call('volume.list', ['engine' => $ctx['runtime']])['volumes'] ?? []);
                $data['backups'] = (array) ($this->call('volume.backups', ['engine' => $ctx['runtime']])['backups'] ?? []);
            }
        } catch (AgentException $e) {
            if ($data['runtimes'] === []) {
                $data['agentError'] = $e;
            } else {
                $data['error'] = $e->getMessage();
            }
        }
        $table = TableView::of(array_map(static fn ($i): array => (array) $i, array_values($data['volumes'])), $request, ['name' => static fn (array $r) => (string) ($r['name'] ?? ''), 'used' => static fn (array $r) => count((array) ($r['used_by'] ?? [])), 'backups' => static fn (array $r) => (int) ($r['backups'] ?? 0)]);
        $data['volumes'] = $table->rows;
        $data['table'] = $table;
        return $this->render('containers/volumes', $data);
    }

    public function create(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $rt = $this->runtime($request);
        $name = trim($request->string('name'));
        if ($rt === null || $name === '') {
            return $this->redirectWithError(self::PAGE, 'Choose a runtime and a volume name.');
        }
        $to = self::PAGE . '?runtime=' . $rt;
        try {
            $this->call('volume.create', ['engine' => $rt, 'name' => $name]);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        $this->audit->record('volume.create', 'volume', $name, AuditLogger::SUCCESS, ['runtime' => $rt]);
        return $this->redirectWithSuccess($to, 'The volume ' . $name . ' was created.');
    }

    public function remove(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $rt = $this->runtime($request);
        $name = trim($request->string('name'));
        $to = self::PAGE . '?runtime=' . ($rt ?? '');
        if ($rt === null || $name === '') {
            return $this->redirectWithError(self::PAGE, 'Choose a volume.');
        }
        // Deleting data is deliberate: the name has to be typed.
        if (trim($request->string('confirm_name')) !== $name) {
            return $this->redirectWithError($to, 'The volume was not removed: type its name to confirm that its data may be deleted.');
        }
        try {
            $this->call('volume.remove', ['engine' => $rt, 'name' => $name]);
        } catch (UserFacingException $e) {
            $this->audit->record('volume.remove', 'volume', $name, AuditLogger::FAILURE, ['runtime' => $rt]);
            return $this->redirectWithFailure($to, $e);
        }
        $this->audit->record('volume.remove', 'volume', $name, AuditLogger::SUCCESS, ['runtime' => $rt]);
        return $this->redirectWithSuccess($to, 'The volume ' . $name . ' and its data were deleted. Its backups were kept.');
    }

    public function backup(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $rt = $this->runtime($request);
        $name = trim($request->string('name'));
        if ($rt === null || $name === '') {
            return $this->redirectWithError(self::PAGE, 'Choose a volume.');
        }
        $to = self::PAGE . '?runtime=' . $rt;
        try {
            $res = $this->call('volume.backup', ['engine' => $rt, 'name' => $name]);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        $this->jobs->track((string) ($res['job_id'] ?? ''), 'Back up volume ' . $name, 'volume', $name, $this->userId($request));
        $this->audit->record('volume.backup', 'volume', $name, AuditLogger::SUCCESS, ['runtime' => $rt]);
        return $this->redirectWithSuccess($to, 'Backing up ' . $name . '. Reload this page when it is done. For a database, stop its container first for a consistent copy.');
    }

    public function restore(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $rt = $this->runtime($request);
        $file = trim($request->string('file'));
        $volume = trim($request->string('volume'));
        if ($rt === null || $file === '' || $volume === '') {
            return $this->redirectWithError(self::PAGE, 'Choose a backup and the volume to restore it into.');
        }
        $to = self::PAGE . '?runtime=' . $rt;
        try {
            $res = $this->call('volume.restore', ['engine' => $rt, 'file' => $file, 'volume' => $volume, 'overwrite' => $request->input('overwrite') === '1']);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        $this->jobs->track((string) ($res['job_id'] ?? ''), 'Restore ' . $file . ' into ' . $volume, 'volume', $volume, $this->userId($request));
        $this->audit->record('volume.restore', 'volume', $volume, AuditLogger::SUCCESS, ['runtime' => $rt, 'file' => $file, 'overwrite' => $request->input('overwrite') === '1']);
        return $this->redirectWithSuccess($to, 'Restoring into ' . $volume . '. Reload this page when it is done.');
    }

    public function deleteBackup(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $rt = $this->runtime($request) ?? '';
        $file = trim($request->string('file'));
        $to = self::PAGE . '?runtime=' . $rt;
        try {
            $this->call('volume.backup_remove', ['engine' => $rt ?: 'docker', 'file' => $file]);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        $this->audit->record('volume.backup_remove', 'volume', $file, AuditLogger::SUCCESS, []);
        return $this->redirectWithSuccess($to, 'The backup was deleted.');
    }
}

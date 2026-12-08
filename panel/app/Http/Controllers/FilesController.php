<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Services\AuditLogger;
use NimVor\Services\ServerContext;
use NimVor\View\View;

/**
 * Website file manager. All confinement is enforced by the agent (os.Root);
 * the panel checks that the user may access the website.
 */
final class FilesController extends Controller
{
    private const OPS = [
        'list' => ['files.list', false], 'read' => ['files.read', false], 'search' => ['files.search', false],
        'write' => ['files.write', true], 'mkdir' => ['files.mkdir', true], 'rename' => ['files.rename', true],
        'copy' => ['files.copy', true], 'delete' => ['files.delete', true], 'chmod' => ['files.chmod', true],
        'compress' => ['files.compress', true], 'extract' => ['files.extract', true],
        // The trash: deleting moves items there unless "permanent" is set.
        'trash_list' => ['files.trash_list', false], 'trash_restore' => ['files.trash_restore', true],
        'trash_delete' => ['files.trash_delete', true], 'trash_empty' => ['files.trash_empty', true],
        // The code editor: earlier versions, search and replace across the website, PHP syntax check.
        'history_list' => ['files.history_list', false], 'history_read' => ['files.history_read', false], 'history_restore' => ['files.history_restore', true],
        'grep' => ['files.grep', false], 'replace' => ['files.replace', true], 'lint' => ['files.lint', false],
    ];

    /** The most paths the agent accepts in one call. */
    private const AGENT_BATCH = 500;

    /** Parameters each operation may pass through to the agent. */
    private const FIELDS = ['path', 'content', 'expected_mtime', 'from', 'to', 'paths', 'mode', 'query', 'dest', 'overwrite', 'permanent', 'ids',
        'id', 'regex', 'case', 'word', 'include', 'exclude', 'replacement', 'selected', 'apply'];

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly WebsiteRepository $sites,
        private readonly ServerContext $server,
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
        private readonly \NimVor\Services\JobTracker $jobs,
        private readonly \NimVor\Services\SettingsService $settings,
        private readonly \NimVor\Services\AvService $av,
        private readonly \NimVor\Repositories\UserRepository $users,
    ) {
        parent::__construct($view, $session);
    }

    /** @return array<string, mixed>|null */
    private function site(Request $request, string $id): ?array
    {
        return $this->sites->find($this->server->id(), (int) $id, $this->user($request));
    }

    public function show(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->render('errors/error', ['title' => 'Website not found', 'message' => 'This website does not exist or you do not have access to it.', 'status' => 404], 404);
        }
        $start = ltrim(substr((string) $site['document_root'], strlen((string) $site['root'])), '/');
        // Opened at a folder (e.g. a WordPress installation's).
        $want = trim((string) $request->query('path', ''), '/');
        if ($want !== '' && strlen($want) <= 400 && !str_contains('/' . $want . '/', '/../') && preg_match('#^[^\x00-\x1f]+$#', $want)) {
            $start = $want;
        }
        return Response::html($this->view->render('files/manager', ['site' => $site, 'start' => $start, 'retention' => $this->settings->int('trash_retention_days')], 'layouts/tool'));
    }

    public function edit(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        $path = trim((string) $request->query('path', ''), '/');
        if ($site === null || $path === '' || str_contains('/' . $path . '/', '/../')) {
            return $this->render('errors/error', ['title' => 'File not found', 'message' => 'This file does not exist or you do not have access to it.', 'status' => 404], 404);
        }
        $folder = str_contains($path, '/') ? substr($path, 0, (int) strrpos($path, '/')) : '';
        return Response::html($this->view->render('files/editor', ['site' => $site, 'path' => $path, 'folder' => $folder, 'prefs' => $this->users->editorPreferences($this->userId($request)),
            'history' => ['keep' => $this->settings->int('editor_history_keep'), 'days' => $this->settings->int('editor_history_days')]], 'layouts/tool'));
    }

    public function api(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return Response::json(['success' => false, 'error' => ['message' => 'Website not found.']], 404);
        }
        $op = $request->string('op');
        if (!isset(self::OPS[$op])) {
            return Response::json(['success' => false, 'error' => ['message' => 'Unknown operation.']], 400);
        }
        [$action, $mutating] = self::OPS[$op];
        $params = ['domain' => $site['domain']];
        foreach (self::FIELDS as $f) {
            $v = $request->input($f);
            if ($v !== null) {
                $params[$f] = $v;
            }
        }
        // Set here, never taken from the browser: how many versions of a file are kept, and which PHP checks the syntax.
        if (in_array($op, ['write', 'history_restore', 'replace'], true)) {
            $params['history_keep'] = $this->settings->int('editor_history_keep');
            $params['history_days'] = $this->settings->int('editor_history_days');
        }
        if ($op === 'lint') {
            if ($site['kind'] !== 'php' || (string) $site['php_version'] === '') {
                return Response::json(['success' => false, 'error' => ['message' => 'This website does not run PHP, so there is nothing to check with PHP.']], 422);
            }
            $params['php_version'] = (string) $site['php_version'];
        }
        // A preview of a replacement changes nothing; only applying it is audited as a change.
        if ($op === 'replace' && empty($params['apply'])) {
            $mutating = false;
        }
        try {
            if ($op === 'delete' && isset($params['paths']) && is_array($params['paths']) && count($params['paths']) > self::AGENT_BATCH) {
                // The agent takes at most 500 paths per call, so a large selection is deleted in batches and the counts added up.
                $data = ['deleted' => 0, 'trashed' => empty($params['permanent'])];
                foreach (array_chunk(array_values($params['paths']), self::AGENT_BATCH) as $batch) {
                    $part = (array) $this->agent->call($action, ['paths' => $batch] + $params);
                    $data['deleted'] += (int) ($part['deleted'] ?? 0);
                    $data['trashed'] = $data['trashed'] && !empty($part['trashed']);
                }
            } else {
                $data = $this->agent->call($action, $params);
            }
        } catch (AgentException $e) {
            return Response::json(['success' => false, 'error' => $e->toArray()], $e->status() >= 400 && $e->status() < 600 ? $e->status() : 502);
        }
        if (is_array($data) && isset($data['job_id'])) {
            // After an extract succeeds, scan the folder it unpacked into.
            $scanPath = null;
            if ($op === 'extract') {
                $dest = trim((string) ($params['dest'] ?? ''), '/');
                $scanPath = $dest !== '' ? $dest : (str_contains((string) ($params['path'] ?? ''), '/') ? substr((string) $params['path'], 0, (int) strrpos((string) $params['path'], '/')) : '');
            }
            $this->jobs->track((string) $data['job_id'], ($op === 'compress' ? 'Compress in ' : 'Extract in ') . $site['domain'], 'website', (string) $site['id'], $this->userId($request), $scanPath);
        }
        if ($mutating) {
            $this->audit->record('files.' . $op, 'website', (string) $site['id'], AuditLogger::SUCCESS, [
                'domain' => $site['domain'],
                'files' => $op === 'replace' && is_array($data) ? count((array) ($data['files'] ?? [])) : null,
                'path' => $params['path'] ?? ($params['from'] ?? '') . (isset($params['to']) ? ' → ' . $params['to'] : '') . (isset($params['dest']) ? ' → ' . $params['dest'] : ''),
                'paths' => isset($params['paths']) ? array_slice((array) $params['paths'], 0, 20) : null,
                'ids' => isset($params['ids']) ? array_slice((array) $params['ids'], 0, 20) : null,
                'permanent' => $op === 'delete' ? !empty($params['permanent']) : null,
            ]);
        }
        return Response::json(['success' => true, 'data' => $data]);
    }

    /** What the editor shows about the website's PHP: the version that checks syntax, the pool and its extensions. */
    public function phpInfo(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return Response::json(['success' => false, 'error' => ['message' => 'Website not found.']], 404);
        }
        if ($site['kind'] !== 'php' || (string) $site['php_version'] === '') {
            return Response::json(['success' => true, 'data' => ['php' => false]]);
        }
        $ps = (array) $site['php_settings'];
        $out = ['php' => true, 'version' => (string) $site['php_version'], 'binary' => 'php' . $site['php_version'], 'pm' => (string) ($ps['pm'] ?? 'ondemand'), 'max_children' => (int) ($ps['max_children'] ?? 0),
            'memory_limit_mb' => (int) ($ps['memory_limit_mb'] ?? 0), 'max_execution_seconds' => (int) ($ps['max_execution_seconds'] ?? 0), 'profile' => (string) ($ps['profile'] ?? ''), 'extensions' => []];
        try {
            foreach ((array) $this->agent->call('php.extensions', ['version' => (string) $site['php_version']]) as $e) {
                if (is_array($e) && !empty($e['enabled']) && isset($e['name'])) {
                    $out['extensions'][] = (string) $e['name'];
                }
            }
        } catch (AgentException) {
            $out['extensions'] = [];
        }
        return Response::json(['success' => true, 'data' => $out]);
    }

    /** The signed-in user's editor settings are saved (what the browser sends is checked and bounded). */
    public function savePreferences(Request $request): Response
    {
        $raw = $request->input('prefs');
        if (!is_array($raw)) {
            return Response::json(['success' => false, 'error' => ['message' => 'No settings were sent.']], 400);
        }
        return Response::json(['success' => true, 'data' => $this->users->setEditorPreferences($this->userId($request), $raw)]);
    }

    public function upload(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        $chunk = $_FILES['chunk'] ?? null;
        if ($site === null || !is_array($chunk) || ($chunk['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $chunk['tmp_name'])) {
            return Response::json(['success' => false, 'error' => ['message' => 'Upload failed.']], 400);
        }
        $data = (string) file_get_contents((string) $chunk['tmp_name']);
        $final = $request->input('final') === '1';
        $path = $request->string('path');
        try {
            $res = $this->agent->call('files.upload', [
                'domain' => $site['domain'],
                'path' => $path,
                'offset' => (int) $request->input('offset', 0),
                'data' => base64_encode($data),
                'final' => $final,
            ]);
        } catch (AgentException $e) {
            return Response::json(['success' => false, 'error' => $e->toArray()], 400);
        }
        if ($final) {
            $this->audit->record('files.upload', 'website', (string) $site['id'], AuditLogger::SUCCESS, ['domain' => $site['domain'], 'path' => $path, 'size' => $res['size'] ?? 0]);
            // Scan the finished upload for malware (when enabled and ClamAV is
            // installed); an infected file is quarantined so it is not served.
            $scanJob = $this->av->scanUploaded($site, $this->userId($request), 'upload', [$path], (int) ($res['size'] ?? 0));
            if ($scanJob !== '') {
                $res = (array) $res + ['scan_job_id' => $scanJob];
            }
        }
        return Response::json(['success' => true, 'data' => $res]);
    }

    public function download(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        $path = (string) $request->query('path', '');
        if ($site === null || $path === '') {
            return Response::html('Not found', 404);
        }
        try {
            $first = (array) $this->agent->call('files.download', ['domain' => $site['domain'], 'path' => $path, 'offset' => 0]);
        } catch (AgentException $e) {
            return $this->redirectWithFailure('/sites/' . (int) $id . '/files', $e);
        }
        $this->audit->record('files.download', 'website', (string) $site['id'], AuditLogger::SUCCESS, ['domain' => $site['domain'], 'path' => $path]);
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($path)) ?: 'download';
        $agent = $this->agent;
        $domain = (string) $site['domain'];
        return Response::stream(static function () use ($first, $agent, $domain, $path): void {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close(); // do not block other tabs during a long download
            }
            $chunk = $first;
            $offset = 0;
            while (true) {
                $bytes = base64_decode((string) ($chunk['data'] ?? ''), true) ?: '';
                echo $bytes;
                flush();
                $offset += strlen($bytes);
                if (!empty($chunk['eof']) || $bytes === '') {
                    break;
                }
                $chunk = (array) $agent->call('files.download', ['domain' => $domain, 'path' => $path, 'offset' => $offset]);
            }
        }, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Content-Length' => (string) (int) ($first['size'] ?? 0),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }
}

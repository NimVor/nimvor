<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Hosting\Scope;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Services\ServerContext;
use NimVor\Services\SettingsService;
use NimVor\View\View;

/**
 * The administrator's root file manager: every website's folder under one root (the websites folder), and nothing else on the server.
 * The first part of a path is the website's domain; the rest is handled exactly like the website's own file manager, by the same
 * code, so each website's ownership rules, protected folders, trash and audit trail apply unchanged. A path never leaves the website
 * folder it starts in (the agent confines it), and nothing can be moved or copied from one website to another.
 */
final class RootFilesController extends Controller
{
    /** Operations of the website file manager that make sense across websites. */
    private const OPS = ['list', 'read', 'search', 'write', 'mkdir', 'rename', 'copy', 'delete', 'chmod', 'compress', 'extract'];

    /** Fields holding one path, and the field holding several. */
    private const ONE = ['path', 'from', 'to', 'dest'];

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly FilesController $files,
        private readonly WebsiteRepository $sites,
        private readonly ServerContext $server,
        private readonly SettingsService $settings,
    ) {
        parent::__construct($view, $session);
    }

    private function allowed(Request $request): bool
    {
        return Scope::isAll($this->user($request));
    }

    private function denied(bool $json): Response
    {
        $msg = 'The root file manager is for administrators.';
        return $json ? Response::json(['success' => false, 'error' => ['message' => $msg]], 403)
            : $this->render('errors/error', ['title' => 'Not available', 'message' => $msg, 'status' => 403], 403);
    }

    /**
     * Splits "shop.test/public_html/x" into the website and the path inside it; "" means the root itself.
     *
     * @return array{0: array<string, mixed>, 1: string}|null null when the path names no website
     */
    private function split(string $path): ?array
    {
        $path = trim($path, '/');
        if ($path === '' || str_contains('/' . $path . '/', '/../') || str_contains($path, "\0")) {
            return null;
        }
        $domain = strtolower(explode('/', $path, 2)[0]);
        $site = $this->sites->findByDomain($this->server->id(), $domain);
        return $site === null ? null : [$site, (string) (explode('/', $path, 2)[1] ?? '')];
    }

    public function show(Request $request): Response
    {
        if (!$this->allowed($request)) {
            return $this->denied(false);
        }
        $want = trim((string) $request->query('path', ''), '/');
        $start = ($want !== '' && $this->split($want) !== null) ? $want : '';
        return Response::html($this->view->render('files/manager', ['site' => ['id' => 0, 'domain' => 'All websites'], 'rootMode' => true, 'start' => $start, 'retention' => $this->settings->int('trash_retention_days')], 'layouts/tool'));
    }

    public function api(Request $request): Response
    {
        if (!$this->allowed($request)) {
            return $this->denied(true);
        }
        $op = $request->string('op');
        if (!in_array($op, self::OPS, true)) {
            return $this->fail('The root file manager works on files and folders inside a website. Open the website\'s own file manager for the trash, file history and search and replace.');
        }
        $body = $request->all();
        $path = trim((string) ($body['path'] ?? ''), '/');

        // The root itself: the list of websites.
        if ($op === 'list' && $path === '') {
            return Response::json(['success' => true, 'data' => $this->websiteFolders()]);
        }
        if ($path === '' && !isset($body['from']) && empty($body['paths'])) {
            return $this->fail($op === 'search' ? 'Open a website\'s folder to search it.' : 'Open a website\'s folder first: nothing can be changed at the root.');
        }

        // Every path of the request must be inside one website.
        $site = null;
        $paths = [];
        foreach (self::ONE as $f) {
            if (isset($body[$f]) && is_string($body[$f]) && ($f === 'path' || $body[$f] !== '')) {
                $paths[$f] = $body[$f];
            }
        }
        $list = isset($body['paths']) && is_array($body['paths']) ? array_values(array_map('strval', $body['paths'])) : [];
        // Where a website's own folder is allowed as a path: what is read or searched, and the folder an archive unpacks or is made into.
        $rootOk = in_array($op, ['list', 'read', 'search'], true);
        foreach ([...$paths, ...array_map(static fn (string $p): string => $p, $list)] as $field => $p) {
            $s = $this->split($p);
            if ($s === null) {
                return $this->fail('Choose a file or folder inside a website.');
            }
            if ($site !== null && (int) $site['id'] !== (int) $s[0]['id']) {
                return $this->fail('A file cannot be moved or copied from one website to another here: download and upload it, or use the website\'s own file manager.');
            }
            $site = $s[0];
            // A website's folder itself is the website: it is removed or renamed as a website, not from here.
            if ($s[1] === '' && !$rootOk && $field !== 'dest') {
                return $this->fail('A website\'s own folder cannot be changed here. Open it and work on what is inside.');
            }
        }
        if ($site === null) {
            return $this->fail('Choose a website folder first.');
        }
        $prefix = (string) $site['domain'] . '/';
        foreach ($paths as $f => $p) {
            $body[$f] = (string) ($this->split($p)[1] ?? '');
        }
        if ($list !== []) {
            $body['paths'] = array_map(fn (string $p): string => (string) ($this->split($p)[1] ?? ''), $list);
        }
        $res = $this->files->api($request->with([], $body), (string) $site['id']);
        if ($op === 'search' || $op === 'list') {
            return $this->prefixed($res, $prefix);
        }
        return $res;
    }

    public function upload(Request $request): Response
    {
        if (!$this->allowed($request)) {
            return $this->denied(true);
        }
        $s = $this->split((string) $request->input('path', ''));
        if ($s === null || $s[1] === '') {
            return $this->fail('Choose a folder inside a website to upload to.');
        }
        return $this->files->upload($request->with([], ['path' => $s[1]] + $request->all()), (string) $s[0]['id']);
    }

    public function download(Request $request): Response
    {
        if (!$this->allowed($request)) {
            return $this->denied(false);
        }
        $s = $this->split((string) $request->query('path', ''));
        if ($s === null || $s[1] === '') {
            return $this->render('errors/error', ['title' => 'File not found', 'message' => 'This file does not exist.', 'status' => 404], 404);
        }
        return $this->files->download($request->with(['path' => $s[1]], []), (string) $s[0]['id']);
    }

    public function edit(Request $request): Response
    {
        if (!$this->allowed($request)) {
            return $this->denied(false);
        }
        $s = $this->split((string) $request->query('path', ''));
        if ($s === null || $s[1] === '') {
            return $this->render('errors/error', ['title' => 'File not found', 'message' => 'This file does not exist.', 'status' => 404], 404);
        }
        return $this->files->edit($request->with(['path' => $s[1]], []), (string) $s[0]['id']);
    }

    private function fail(string $message): Response
    {
        return Response::json(['success' => false, 'error' => ['message' => $message]], 422);
    }

    /** The websites as folders (what a list of the root shows). @return list<array<string, mixed>> */
    private function websiteFolders(): array
    {
        $out = [];
        foreach ($this->sites->all($this->server->id(), ['role_scope' => 'all']) as $w) {
            $out[] = ['name' => (string) $w['domain'], 'type' => 'dir', 'size' => 0, 'mode' => '0755', 'mtime' => (string) ($w['updated_at'] ?? gmdate('c')), 'uid' => 0];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        return $out;
    }

    /** Search results come back relative to the website; the browser works with paths from the root. */
    private function prefixed(Response $res, string $prefix): Response
    {
        $decoded = json_decode($res->body(), true);
        if (!is_array($decoded) || empty($decoded['success']) || !is_array($decoded['data'] ?? null)) {
            return $res;
        }
        foreach ($decoded['data'] as $i => $e) {
            if (is_array($e) && isset($e['path']) && is_string($e['path'])) {
                $decoded['data'][$i]['path'] = $prefix . ltrim($e['path'], '/');
            }
        }
        return Response::json($decoded);
    }
}

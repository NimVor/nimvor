<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Plugins\PluginManager;
use NimVor\Services\AuditLogger;
use NimVor\View\View;

final class PluginsController extends Controller
{
    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly PluginManager $plugins,
        private readonly AuditLogger $audit,
        private readonly \NimVor\Services\PluginCatalogService $store,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $plugins = $this->plugins->discover();
        $fromStore = [];
        foreach ($plugins as $name => $_) {
            $fromStore[$name] = $this->store->isFromStore($name);
        }
        return $this->render('plugins/index', ['plugins' => $plugins, 'dir' => $this->plugins->directory(), 'fromStore' => $fromStore]);
    }

    public function toggle(Request $request, string $name): Response
    {
        $enable = $request->input('enabled') === '1';
        try {
            $this->plugins->setEnabled($name, $enable, $this->userId($request));
        } catch (\InvalidArgumentException $e) {
            return $this->redirectWithError('/admin/plugins', $e->getMessage());
        }
        $this->audit->record($enable ? 'plugin.enable' : 'plugin.disable', 'plugin', $name);
        return $this->redirectWithSuccess('/admin/plugins', $enable ? "Plugin {$name} enabled. Its pages appear in the sidebar for users with its permissions." : "Plugin {$name} disabled.");
    }

    /** The plugin store: what the signed catalog offers and what is installed. */
    public function store(Request $request): Response
    {
        $catalog = $this->store->catalog($request->query('refresh') === '1');
        $installed = $this->plugins->discover();
        $versions = [];
        foreach ($installed as $name => $p) {
            $versions[$name] = (string) ($p['manifest']['version'] ?? '');
        }
        return $this->render('plugins/store', ['catalog' => $catalog, 'installed' => $versions, 'keys' => count($this->store->trustedKeys())]);
    }

    public function storeInstall(Request $request, string $name): Response
    {
        try {
            $r = $this->store->install($name, $this->userId($request));
        } catch (\NimVor\Support\UserFacingException $e) {
            $this->audit->record('plugin.store_install', 'plugin', $name, AuditLogger::FAILURE, ['error' => $e->getMessage()]);
            return $this->redirectWithError('/admin/plugins/store', $e->getMessage());
        }
        return $this->redirectWithSuccess('/admin/plugins', 'Plugin ' . $r['name'] . ' ' . $r['version'] . ' was installed. It is off until you enable it here; read what it asks for first.');
    }

    public function storeRemove(Request $request, string $name): Response
    {
        try {
            $this->store->remove($name, $this->userId($request));
        } catch (\NimVor\Support\UserFacingException $e) {
            return $this->redirectWithFailure('/admin/plugins', $e);
        }
        return $this->redirectWithSuccess('/admin/plugins', 'Plugin ' . $name . ' was removed.');
    }
}

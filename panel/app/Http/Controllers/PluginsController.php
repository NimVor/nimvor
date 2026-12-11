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
        $needsAuth = [];
        foreach ($plugins as $name => $p) {
            $fromStore[$name] = $this->store->isFromStore($name);
            $needsAuth[$name] = $this->plugins->needsAuth($name, $p);
        }
        return $this->render('plugins/index', ['plugins' => $plugins, 'dir' => $this->plugins->directory(), 'fromStore' => $fromStore, 'needsAuth' => $needsAuth]);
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
        $discovered = $this->plugins->discover();
        $cards = [];
        foreach ($catalog['plugins'] as $p) {
            $name = $p['name'];
            $have = isset($discovered[$name]) ? (string) ($discovered[$name]['manifest']['version'] ?? '') : null;
            // The form is built from what the installed plugin asks for (its code is what will check the answers); before it is installed, from the catalog.
            $fields = $have !== null ? $this->plugins->authFields($name) : $p['auth_fields'];
            $cards[] = array_merge($p, [
                'installed' => $have, 'update' => $have !== null && version_compare($p['version'], $have, '>'), 'from_store' => $have !== null && $this->store->isFromStore($name),
                'enabled' => $have !== null && $discovered[$name]['enabled'], 'hue' => crc32($name) % 12, 'dir' => $this->plugins->directory() . '/' . $name, 'paid' => $p['price_usd'] > 0 || $p['auth_fields'] !== [],
                'auth_fields' => $fields, 'authenticated' => $have !== null && $this->plugins->isAuthenticated($name),
                'category_label' => \NimVor\Services\PluginCatalogService::CATEGORIES[$p['category']] ?? '',
                'urls' => ['install' => $this->view->url('plugins.store.install', ['name' => $name]), 'remove' => $this->view->url('plugins.store.remove', ['name' => $name]),
                    'authenticate' => $this->view->url('plugins.authenticate', ['name' => $name]), 'plugins' => $this->view->url('plugins')],
            ]);
        }
        $response = $this->render('plugins/store', ['catalog' => $catalog, 'cards' => $cards, 'keys' => count($this->store->trustedKeys()), 'open' => (string) $request->query('open', '')]);
        // The pictures of the plugins come from the store site; only this page may load them from there.
        return $response->withHeader('Content-Security-Policy', \NimVor\Http\Middleware\SecurityHeaders::policy('https://nimvor.com'));
    }

    public function storeInstall(Request $request, string $name): Response
    {
        try {
            $r = $this->store->install($name, $this->userId($request));
        } catch (\NimVor\Support\UserFacingException $e) {
            $this->audit->record('plugin.store_install', 'plugin', $name, AuditLogger::FAILURE, ['error' => $e->getMessage()]);
            return $this->redirectWithError('/admin/plugins/store', $e->getMessage());
        }
        if ($this->plugins->needsAuth($name)) {
            return $this->redirectWithSuccess('/admin/plugins/store?open=' . rawurlencode($name), 'Plugin ' . $r['name'] . ' ' . $r['version'] . ' was installed. It needs authentication before it can be enabled: fill in the form below.');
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
        return $this->redirectWithSuccess('/admin/plugins/store', 'Plugin ' . $name . ' was removed.');
    }

    /** A paid plugin's authentication: the form the plugin declared is checked by the plugin's own function. */
    public function authenticate(Request $request, string $name): Response
    {
        $back = '/admin/plugins/store?open=' . rawurlencode($name);
        $error = $this->plugins->authenticate($name, $request->all(), $this->userId($request));
        if ($error !== null) {
            $this->audit->record('plugin.authenticate', 'plugin', $name, AuditLogger::FAILURE);
            return $this->redirectWithError($back, $error);
        }
        $this->audit->record('plugin.authenticate', 'plugin', $name, AuditLogger::SUCCESS);
        return $this->redirectWithSuccess('/admin/plugins', 'Plugin ' . $name . ' was authenticated. You can enable it now.');
    }
}

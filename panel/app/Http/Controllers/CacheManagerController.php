<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentException;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Services\RedisService;
use NimVor\Services\ServerContext;
use NimVor\View\View;

/**
 * Website → Cache manager. Its first tab is Redis: how this website connects to the server's Redis (the account's own user, limited to its
 * own key prefix) and a button to the Redis browser. Memcached and the cache rules are the other two tabs (their own pages).
 */
final class CacheManagerController extends SiteController
{
    public function __construct(
        View $view,
        SessionInterface $session,
        WebsiteRepository $sites,
        ServerContext $server,
        private readonly RedisService $redis,
    ) {
        parent::__construct($view, $session, $sites, $server);
    }

    public function redis(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->siteNotFound();
        }
        $info = null;
        $error = null;
        try {
            $info = $this->redis->info();
        } catch (AgentException $e) {
            $error = $e;
        }
        $user = strtolower((string) $site['system_user']);
        $i = (array) ($info['info'] ?? []);
        return $this->render('sites/cache', [
            'site' => $site, 'tab' => 'cache', 'agentError' => $error, 'available' => $info !== null,
            'port' => (int) ($i['tcp_port'] ?? 6379), 'redisUser' => $user, 'prefix' => $user . ':',
            'hasUser' => in_array($user, array_map('strval', (array) ($info['acl_users'] ?? [])), true),
            'secret' => $this->session->pullFlash('secret'),
        ]);
    }

    /** Creates the account's Redis user, or gives it a new password. The password is shown once. */
    public function redisCredentials(Request $request, string $id): Response
    {
        return $this->act($request, $id, 'cache', function (array $site): string {
            $res = $this->redis->createSiteUser((int) $site['id']);
            $this->session->flash('secret', ['title' => 'Redis user for key prefix ' . $res['prefix'], 'user' => $res['user'], 'password' => $res['password']]);
            return 'Your Redis user is ready. It can only use keys that start with ' . $res['prefix'];
        });
    }
}

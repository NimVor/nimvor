<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Core\Config;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Services\RadioService;
use NimVor\View\View;

/**
 * The public radio player: a page that needs no sign-in, made to be embedded in other websites, and the small JSON
 * document it refreshes itself from. It shows only what the stream's owner chose to make public (name, whether it is
 * on air, listener count and bitrate) and never an account, a path or a password. The figures come from stored samples,
 * so any number of viewers costs the streaming server one question per interval; each client is also limited per minute.
 */
final class PlayerController
{
    private const PAGE_PER_MINUTE = 60;
    private const STATUS_PER_MINUTE = 30;

    public function __construct(
        private readonly View $view,
        private readonly RadioService $radio,
        private readonly Config $config,
    ) {
    }

    private function ip(Request $request): string
    {
        return $request->ip((array) $this->config->get('security.trusted_proxies', []));
    }

    /** Embedding is the point: any website may frame this page, which loads only the panel's own scripts and the stream. */
    private function embeddable(Response $r): Response
    {
        return $r->withHeader('Content-Security-Policy', "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data: https:; font-src 'self'; media-src 'self'; connect-src 'self'; frame-ancestors *; base-uri 'none'; form-action 'none'")
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    public function show(Request $request, string $token): Response
    {
        if (!$this->radio->allow('player', $this->ip($request), self::PAGE_PER_MINUTE)) {
            return Response::html('Too many requests.', 429);
        }
        $info = $this->radio->publicInfo($token);
        if ($info === null) {
            return $this->embeddable(Response::html($this->view->render('player/missing', [], 'layouts/player'), 404));
        }
        return $this->embeddable(Response::html($this->view->render('player/show', ['info' => $info], 'layouts/player')));
    }

    public function status(Request $request, string $token): Response
    {
        if (!$this->radio->allow('player-status', $this->ip($request), self::STATUS_PER_MINUTE)) {
            return Response::json(['error' => 'rate_limited'], 429)->withHeader('Retry-After', '30');
        }
        $info = $this->radio->publicInfo($token);
        if ($info === null) {
            return Response::json(['error' => 'not_found'], 404);
        }
        return Response::json([
            'online' => $info['online'], 'listeners' => $info['listeners'], 'bitrate' => $info['bitrate'], 'name' => $info['title'],
        ])->withHeader('Cache-Control', 'no-store');
    }
}

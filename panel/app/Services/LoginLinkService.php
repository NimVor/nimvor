<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;
use NimVor\Security\AuthService;
use NimVor\Security\LoginThrottle;
use NimVor\Support\UserFacingException;

/**
 * One-time sign-in links, for a billing system that has already signed its customer in and sends them on to the panel without asking for
 * the password again. The link is made through the API by an administrator (for any customer or reseller) or by a reseller (for their own
 * customers), works once, for one minute, and takes the place of the password only: an account with a second factor is still asked for it,
 * and a new address is still verified. Administrators' accounts never get a link.
 * Only a hash of the token is stored. Making and using a link are audited.
 */
final class LoginLinkService
{
    public const TTL = 60;
    private const MAX_LIVE_PER_ACCOUNT = 5;

    /** @var callable(): int */
    private $clock;

    public function __construct(
        private readonly Connection $db,
        private readonly UserRepository $users,
        private readonly ImpersonationService $impersonation,
        private readonly AuthService $auth,
        private readonly LoginThrottle $throttle,
        private readonly AuditLogger $audit,
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? time(...);
    }

    /**
     * Makes a link for the account.
     *
     * @param array<string, mixed> $actor the token's owner
     * @return array{token: string, expires_at: int, redirect: string}
     */
    public function create(array $actor, int $targetId, string $redirect = '/'): array
    {
        $target = $this->users->find($targetId);
        if ($target !== null && ($target['role_name'] ?? '') === 'admin') {
            $this->audit->record('account.login_link', 'user', (string) $targetId, AuditLogger::DENIED, ['reason' => 'administrator']);
            throw new UserFacingException('Sign-in links are not made for administrators.', status: 403);
        }
        if (($why = $this->impersonation->refusal($actor, $target)) !== null) {
            $this->audit->record('account.login_link', 'user', (string) $targetId, AuditLogger::DENIED, ['reason' => $why]);
            throw new UserFacingException($why, status: $target === null ? 404 : 403);
        }
        $redirect = self::safeRedirect($redirect);
        $now = ($this->clock)();
        $this->db->run('DELETE FROM login_links WHERE expires_at < ?', [$now - 3600]);
        $live = (int) $this->db->scalar('SELECT COUNT(*) FROM login_links WHERE user_id = ? AND used_at IS NULL AND expires_at >= ?', [$targetId, $now]);
        if ($live >= self::MAX_LIVE_PER_ACCOUNT) {
            throw new UserFacingException('Too many sign-in links for this account are waiting to be used. Try again in a minute.', status: 429);
        }
        $token = 'nvl_' . bin2hex(random_bytes(24));
        $this->db->run(
            'INSERT INTO login_links (token_hash, user_id, created_by, redirect, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?)',
            [hash('sha256', $token), $targetId, (int) $actor['id'], $redirect, $now, $now + self::TTL]
        );
        $this->audit->record('account.login_link', 'user', (string) $targetId, AuditLogger::SUCCESS, ['username' => $target['username'], 'redirect' => $redirect]);
        return ['token' => $token, 'expires_at' => $now + self::TTL, 'redirect' => $redirect];
    }

    /**
     * Uses a link: signs in as its account. Returns where to go, or null when the link is not valid (unknown, used, expired, or the
     * account can no longer sign in). Which of those it was is not told to the visitor.
     */
    public function redeem(string $token, string $ip): ?string
    {
        if ($this->throttle->retryAfter('', $ip) > 0) {
            return null;
        }
        $now = ($this->clock)();
        $hash = preg_match('/^nvl_[0-9a-f]{48}$/', $token) === 1 ? hash('sha256', $token) : '';
        // Taking the link and checking it is one statement, so two visitors with the same link cannot both get in.
        $taken = $hash !== '' && $this->db->run('UPDATE login_links SET used_at = ? WHERE token_hash = ? AND used_at IS NULL AND expires_at >= ?', [$now, $hash, $now])->rowCount() === 1;
        $link = $taken ? $this->db->fetch('SELECT user_id, created_by, redirect FROM login_links WHERE token_hash = ?', [$hash]) : null;
        $user = $link === null ? null : $this->users->find((int) $link['user_id']);
        $creator = $link === null ? null : $this->users->find((int) $link['created_by']);
        $ok = $user !== null && $creator !== null
            && (int) ($user['is_active'] ?? 0) === 1 && empty($user['suspended']) && ($user['role_name'] ?? '') !== 'admin'
            && $this->impersonation->refusal($creator, $user) === null;
        if (!$ok) {
            $this->throttle->recordFailure('', $ip);
            $this->audit->record('auth.login', 'user', $user === null ? '0' : (string) $user['id'], AuditLogger::DENIED, ['reason' => 'login_link_invalid', 'ip' => $ip]);
            return null;
        }
        try {
            $next = $this->auth->signInByLink($user, $ip, (int) $creator['id']);
        } catch (\RuntimeException) {
            return null; // for example the address could not be verified by email
        }
        // The link replaced the password only: a second factor or an address check comes next, as after a password.
        return match ($next) {
            'two_factor' => '/login/two-factor',
            'verify_ip' => '/login/verify-ip',
            default => self::safeRedirect((string) $link['redirect']),
        };
    }

    /** Only a path inside the panel: it must start with one slash and have no scheme, host or odd characters. */
    public static function safeRedirect(string $p): string
    {
        return preg_match('#^/(?!/)[A-Za-z0-9/_\-.?=&%]{0,200}$#', $p) === 1 && !str_contains($p, '..') ? $p : '/';
    }
}

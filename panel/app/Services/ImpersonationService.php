<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Hosting\Scope;
use NimVor\Repositories\UserRepository;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Security\AuthService;
use NimVor\Support\UserFacingException;

/**
 * Signing in as another account (support: "see what the customer sees"). An administrator may do it for any other account; a reseller
 * only for their own customers. It is audited at both ends with the real person named, it needs no password, it ends after an hour or
 * with "Return to my account", and while it lasts the borrowed account's password, two-factor and API tokens cannot be changed.
 */
final class ImpersonationService
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly UserRepository $users,
        private readonly WebsiteRepository $sites,
        private readonly ServerContext $server,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * Why the actor may not sign in as the target, or null when they may.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed>|null $target
     */
    public function refusal(array $actor, ?array $target): ?string
    {
        if ($target === null) {
            return 'That account does not exist.';
        }
        if ((int) $target['id'] === (int) $actor['id']) {
            return 'That is your own account.';
        }
        if (Scope::isAll($actor)) {
            if (($actor['role_name'] ?? '') !== 'admin') {
                return 'Only administrators and resellers can sign in as another account.';
            }
        } elseif (($actor['role_name'] ?? '') !== 'reseller' || (int) ($target['parent_id'] ?? 0) !== (int) $actor['id'] || ($target['role_scope'] ?? '') !== 'own' || ($target['role_name'] ?? '') === 'reseller') {
            return 'You can sign in only as your own customers.';
        }
        if ((int) ($target['is_active'] ?? 0) !== 1) {
            return 'That account is turned off. Turn it on first.';
        }
        if (!empty($target['suspended'])) {
            return 'That account is suspended. Resume it first.';
        }
        return null;
    }

    /**
     * Signs in as the account.
     *
     * @param array<string, mixed> $actor the signed-in person
     */
    public function start(array $actor, int $targetId): array
    {
        if ($this->auth->impersonator() !== null) {
            throw new UserFacingException('You are already signed in as another account. Return to your own account first.');
        }
        $target = $this->users->find($targetId);
        if (($why = $this->refusal($actor, $target)) !== null) {
            $this->audit->record('account.impersonate', 'user', (string) $targetId, AuditLogger::DENIED, ['reason' => $why]);
            throw new UserFacingException($why, status: 403);
        }
        $this->audit->record('account.impersonate', 'user', (string) $target['id'], AuditLogger::SUCCESS, ['username' => $target['username']]);
        $this->auth->impersonate($target);
        return $target;
    }

    /** The owner of a website, as the account to sign in as. @param array<string, mixed> $actor @return array{site: array<string, mixed>, owner: int} */
    public function ownerOf(array $actor, int $siteId): array
    {
        $site = $this->sites->find($this->server->id(), $siteId, $actor);
        if ($site === null) {
            throw new UserFacingException('This website does not exist or you do not have access to it.', status: 404);
        }
        if ($site['owner_id'] === null) {
            throw new UserFacingException('This website has no customer account: you already see everything it has.');
        }
        if ((int) $site['owner_id'] === (int) $actor['id']) {
            throw new UserFacingException('This website is yours.');
        }
        return ['site' => $site, 'owner' => (int) $site['owner_id']];
    }

    /** Ends the session as another account. */
    public function stop(): ?array
    {
        $real = $this->auth->impersonator();
        $borrowed = $this->auth->stopImpersonating();
        if ($borrowed !== null && $real !== null) {
            $this->audit->record('account.impersonate_end', 'user', (string) $borrowed['id'], AuditLogger::SUCCESS, ['username' => $borrowed['username']], (int) $real['id'], (string) $real['username']);
        }
        return $borrowed;
    }
}

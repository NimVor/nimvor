<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Http\Request;
use NimVor\Repositories\AuditLogRepository;
use NimVor\Support\Logger;
use NimVor\Support\Redactor;

/**
 * Records security-relevant and state-changing actions.
 *
 * The request context (IP, user agent) is attached by middleware; the actor
 * defaults to the authenticated user set via setActor().
 */
class AuditLogger
{
    public const SUCCESS = 'success';
    public const FAILURE = 'failure';
    public const DENIED = 'denied';

    private string $ip = '';
    private string $userAgent = '';
    private ?int $actorId = null;
    private string $actorName = '';
    /** @var list<\Closure(string, string, string, string, array<string, mixed>): void> */
    private array $listeners = [];

    public function __construct(
        private readonly AuditLogRepository $repository,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Something to tell about every recorded action (outgoing webhooks). A listener that fails never fails the action it is told about.
     *
     * @param \Closure(string, string, string, string, array<string, mixed>): void $listener action, target type, target id, result, details
     */
    public function listen(\Closure $listener): void
    {
        $this->listeners[] = $listener;
    }

    /** @param list<string> $trustedProxies */
    public function setRequest(Request $request, array $trustedProxies = []): void
    {
        $this->ip = $request->ip($trustedProxies);
        $this->userAgent = $request->userAgent();
    }

    public function setActor(?int $id, string $name): void
    {
        $this->actorId = $id;
        $this->actorName = $name;
    }

    /**
     * @param array<string, mixed> $details
     */
    public function record(
        string $action,
        string $targetType = '',
        string $targetId = '',
        string $result = self::SUCCESS,
        array $details = [],
        ?int $userId = null,
        ?string $username = null,
    ): void {
        $row = [
            'user_id' => $userId ?? $this->actorId,
            'username' => mb_substr($username ?? $this->actorName, 0, 190),
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => mb_substr($targetId, 0, 255),
            'result' => $result,
            'ip' => $this->ip,
            'user_agent' => $this->userAgent,
            'details' => json_encode(Redactor::redact($details), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}',
            'created_at' => gmdate('c'),
        ];
        try {
            $this->repository->insert($row);
        } catch (\Throwable $e) {
            // Audit failures must never be silent.
            $this->logger->error('audit log write failed', ['action' => $action, 'exception' => $e]);
        }
        foreach ($this->listeners as $listener) {
            try {
                $listener($action, $targetType, $targetId, $result, $details);
            } catch (\Throwable $e) {
                $this->logger->error('audit listener failed', ['action' => $action, 'exception' => $e]);
            }
        }
        $this->logger->info('audit', ['action' => $action, 'target' => $targetType . ':' . $targetId, 'result' => $result, 'user' => $row['username'], 'ip' => $this->ip]);
    }
}
